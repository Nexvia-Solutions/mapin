<?php

declare(strict_types=1);

namespace Mapin\Console\Commands;

use Illuminate\Console\Command;
use Mapin\Query\Query;
use Mapin\Store\SqliteStore;

final class AccessCommand extends Command
{
    /** @var string */
    protected $signature = 'mapin:access {route? : Route name, URL or path, or route key ("POST /orders"); omit to list}
        {--unprotected : Only routes nothing protects}
        {--protected : Only routes with at least one control}
        {--writes : Only routes that change data (POST, PUT, PATCH, DELETE)}
        {--prefix= : Only routes whose URL starts with this}
        {--limit=200 : Most routes to list}
        {--format=table : table, json or csv (csv ignores --limit)}';

    /** @var string */
    protected $description = 'What protects each route: permissions, modules and roles, and where each check is';

    public function handle(): int
    {
        $storagePath = (string) config('mapin.storage');
        if (! file_exists($storagePath)) {
            $this->error('Mapin: no graph found. Run mapin:build first.');

            return 1;
        }

        $format = (string) $this->option('format');
        $args = [
            'route' => $this->argument('route'),
            'only' => $this->option('unprotected') ? 'unprotected' : ($this->option('protected') ? 'protected' : 'all'),
            'writes' => (bool) $this->option('writes'),
            'prefix' => $this->option('prefix'),
            'limit' => $format === 'csv' ? PHP_INT_MAX : (int) $this->option('limit'),
        ];
        $query = new Query(new SqliteStore($storagePath), base_path());
        $result = $query->access($args);
        $envelope = $query->envelope('access', $args, $result);

        if ($format === 'json') {
            $this->line((string) json_encode($envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return 0;
        }
        if (! $result->found) {
            $this->warn('Mapin: not found, or the graph has no access analysis yet (run mapin:build --full).');
            foreach ($envelope['suggestions'] as $suggestion) {
                $this->line("  suggestion (not the answer): {$suggestion['key']}");
            }

            return 0;
        }

        $r = $result->result;
        $records = isset($r['route']) ? [$r['route']] : $r['routes'];

        if ($format === 'csv') {
            $out = fopen('php://memory', 'w+');
            fputcsv($out, ['route', 'methods', 'uri', 'name', 'screen', 'modules', 'permissions', 'roles', 'mechanisms', 'where', 'weak', 'view_checks', 'unclassified_middleware', 'protected'], ',', '"', '');
            foreach ($records as $record) {
                fputcsv($out, $this->csvRow($record), ',', '"', '');
            }
            rewind($out);
            $this->output->write((string) stream_get_contents($out));
            fclose($out);

            return 0;
        }

        if (isset($r['route'])) {
            $this->line('Route: '.$records[0]['route'].'  '.$records[0]['uri']);
            $this->line('Protected: '.($records[0]['protected'] ? 'yes' : 'NO'));
            foreach ($records[0]['controls'] as $c) {
                $this->line(sprintf('  %-10s %-32s %-26s %-8s %s', $c['kind'], $c['name'], $c['mechanism'], $c['via'], $c['file'] !== null ? $c['file'].':'.$c['line'] : ''));
            }
            foreach ($records[0]['weak'] as $c) {
                $this->line(sprintf('  weak       %-32s %-26s %-8s %s', $c['name'], $c['mechanism'], $c['via'], $c['file'] !== null ? $c['file'].':'.$c['line'] : ''));
            }
            foreach ($records[0]['ui'] as $c) {
                $this->line(sprintf('  view       %-32s %-26s %s', $c['name'], $c['mechanism'], $c['file'] !== null ? $c['file'].':'.$c['line'] : ''));
            }
            if ($records[0]['unclassified_middleware'] !== []) {
                $this->line('  unclassified middleware: '.implode(', ', $records[0]['unclassified_middleware']));
            }

            return 0;
        }

        $s = $r['summary'];
        $this->line("Routes: {$s['routes']} ({$s['protected']} with a control, {$s['unprotected']} without). Writes: {$s['write_routes']} ({$s['write_protected']} with a control, {$s['write_unprotected']} without).");
        $this->line("Matching: {$r['matching']}".($r['truncated'] ? ' (list truncated, use --limit or --format=csv)' : ''));
        $this->table(['Methods', 'URI', 'Controls', 'Protected'], array_map(static fn (array $x): array => [
            implode('|', $x['methods'] ?? [$x['method']]),
            $x['uri'],
            implode(', ', array_map(static fn (array $c): string => $c['kind'].':'.$c['name'], array_slice($x['controls'], 0, 3))),
            $x['protected'] ? 'yes' : 'NO',
        ], $records));
        if ($r['unclassified_middleware'] !== []) {
            $this->line('Middleware nobody classified (routes): '.implode(', ', array_map(static fn (string $n, int $c): string => "{$n} ({$c})", array_keys($r['unclassified_middleware']), $r['unclassified_middleware'])));
        }

        return 0;
    }

    /**
     * @param  array<string,mixed>  $x
     * @return array<int, string>
     */
    private function csvRow(array $x): array
    {
        $names = static fn (array $controls, string $kind): string => implode('; ', array_values(array_unique(array_map(
            static fn (array $c): string => $c['name'].($c['action'] !== null ? ':'.$c['action'] : ''),
            array_filter($controls, static fn (array $c): bool => $c['kind'] === $kind),
        ))));
        $where = static fn (array $controls): string => implode('; ', array_values(array_unique(array_map(
            static fn (array $c): string => $c['file'] !== null ? $c['file'].':'.$c['line'] : $c['via'],
            $controls,
        ))));

        return [
            (string) $x['route'],
            implode('|', $x['methods'] ?? [$x['method']]),
            (string) $x['uri'],
            (string) ($x['name'] ?? ''),
            (string) ($x['screen']['title'] ?? ''),
            $names($x['controls'], 'module'),
            $names($x['controls'], 'permission'),
            $names($x['controls'], 'role'),
            implode('; ', array_values(array_unique(array_column($x['controls'], 'mechanism')))),
            $where($x['controls']),
            implode('; ', array_map(static fn (array $c): string => $c['mechanism'].' '.$c['name'], $x['weak'])),
            implode('; ', array_values(array_unique(array_map(static fn (array $c): string => $c['mechanism'].' '.$c['name'], $x['ui'])))),
            implode('; ', $x['unclassified_middleware']),
            $x['protected'] ? 'yes' : 'no',
        ];
    }
}
