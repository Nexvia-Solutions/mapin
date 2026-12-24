<?php

declare(strict_types=1);

namespace Mapin\Console\Commands;

use Illuminate\Console\Command;
use Mapin\Mcp\Tools\EffectsTool;
use Mapin\Query\GitStatus;
use Mapin\Query\Query;
use Mapin\Query\RouteEffects;
use Mapin\Store\SqliteStore;

final class EffectsCommand extends Command
{
    /** @var string */
    protected $signature = 'mapin:effects {route : Route name, URL or path, or "METHOD /uri"}
        {--depth= : Hops into the methods the handler calls (default: mapin.effects.depth)}
        {--locale= : Language for messages written as translation keys}
        {--json : The whole answer as JSON (the default prints a summary)}';

    /** @var string */
    protected $description = 'What happens when a route runs: writes, events, observers, mails, HTTP calls, redirects and messages';

    public function handle(): int
    {
        $storagePath = (string) config('mapin.storage');
        if (! file_exists($storagePath)) {
            $this->error('Mapin: no graph found. Run mapin:build first.');

            return 1;
        }

        $query = new Query(new SqliteStore($storagePath), base_path(), new GitStatus);
        $envelope = (new EffectsTool($query))->handle(array_filter([
            'route' => (string) $this->argument('route'),
            'depth' => $this->option('depth') !== null ? (int) $this->option('depth') : null,
            'locale' => $this->option('locale'),
        ], static fn ($v): bool => $v !== null));

        if ($this->option('json')) {
            $this->line((string) json_encode($envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return 0;
        }
        if (! $envelope['found']) {
            $this->warn('Mapin: not found.');
            foreach ($envelope['suggestions'] as $suggestion) {
                $this->line("  suggestion (not the answer): {$suggestion['key']}");
            }

            return 0;
        }

        $r = $envelope['result'];
        if (isset($envelope['graph']['full_build'])) {
            $this->warn('Note: '.$envelope['graph']['full_build']['advice']);
        }
        $this->line("Route: {$r['route']}".($r['name'] !== null ? "  ({$r['name']})" : ''));
        $this->line('Handler: '.($r['handler'] ?? '(none: a closure or an unknown controller)')."   methods reached: {$r['reached']} at depth {$r['depth']}");
        $columns = static fn (array $e): string => match (true) {
            isset($e['columns'], $e['columns_unknown']) => ' ['.implode(', ', $e['columns']).', and columns made at run time]',
            isset($e['columns_unknown']) => ' [columns made at run time]',
            isset($e['columns']) => ' ['.implode(', ', $e['columns']).']',
            default => '',
        };
        $lines = [
            'writes' => static fn (array $e): string => $e['model'].' '.$e['op'].(isset($e['relation']) ? ' via '.$e['relation'] : '')
                .(($e['pivot'] ?? false) ? ' (pivot'.(isset($e['pivot_table']) ? ' '.$e['pivot_table'] : '').(isset($e['pivot_columns']) ? ' ['.implode(', ', $e['pivot_columns']).']' : '').')' : '').(($e['mass'] ?? false) ? ' (query)' : '').(($e['quiet'] ?? false) ? ' (quiet)' : '').$columns($e),
            'tables' => static fn (array $e): string => $e['table'].RouteEffects::describeConnection($e).' '.$e['op'].$columns($e),
            'events' => static fn (array $e): string => $e['event'].($e['listeners'] === [] ? '' : ' -> '.implode(', ', array_map(static fn (array $l): string => $l['class'].(($l['queued'] ?? false) ? ' (queued)' : ''), $e['listeners']))),
            'jobs' => static fn (array $e): string => $e['job'].(($e['queued'] ?? false) ? ' (queued)' : ''),
            'observers' => static fn (array $e): string => $e['observer'].' on '.$e['model'].': '.implode(', ', $e['methods']),
            'hooks' => static fn (array $e): string => $e['model'].' '.$e['event'].' -> '.$e['hook'].':'.$e['hook_line'],
            'mails' => static fn (array $e): string => $e['class'],
            'notifications' => static fn (array $e): string => $e['class'],
            'http' => static fn (array $e): string => $e['client'].' '.($e['method'] ?? '(verb not seen)'),
            'redirects' => static fn (array $e): string => $e['to'],
            'messages' => static fn (array $e): string => $e['kind'].': '.($e['text'] ?? '('.($e['source'] ?? '?').')'),
        ];
        foreach ($lines as $kind => $describe) {
            if ($r[$kind] === []) {
                continue;
            }
            $this->line(ucfirst($kind).':');
            foreach ($r[$kind] as $effect) {
                $this->line(sprintf('  %-60s %s   [%s:%s]', $describe($effect), RouteEffects::describeWhen($effect), $effect['in'] ?? '', $effect['line'] ?? ''));
            }
        }
        // What the walk did not follow, so a short list is not read as the whole story.
        if ($r['limits'] !== []) {
            $this->line('Limits:');
            foreach ($r['limits'] as $limit) {
                if ($limit['kind'] === 'depth') {
                    $parts = array_filter([
                        isset($limit['not_followed']) ? 'not followed: '.implode(', ', $limit['not_followed']) : null,
                        isset($limit['calls_not_followed']) ? "calls not followed: {$limit['calls_not_followed']}" : null,
                    ]);
                    $this->line("  depth {$limit['depth']}: ".implode('; ', $parts));

                    continue;
                }
                $this->line(sprintf('  %s: %s   [%s:%s]', $limit['kind'], $limit['what'] ?? '', $limit['in'] ?? '', $limit['line'] ?? ''));
            }
        }

        return 0;
    }
}
