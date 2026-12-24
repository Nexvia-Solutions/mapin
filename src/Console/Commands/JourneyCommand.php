<?php

declare(strict_types=1);

namespace Mapin\Console\Commands;

use Illuminate\Console\Command;
use Mapin\Mcp\Tools\JourneyTool;
use Mapin\Query\GitStatus;
use Mapin\Query\Query;
use Mapin\Query\RouteEffects;
use Mapin\Store\SqliteStore;

final class JourneyCommand extends Command
{
    /** @var string */
    protected $signature = 'mapin:journey {start : Route name, URL or "METHOD /uri"; an action key (action:...); or a screen key (screen:...)}
        {--depth= : Hops into the methods the handler calls (default: mapin.effects.depth)}
        {--limit= : Screens shown per model the journey writes (default: mapin.journey.limit)}
        {--read-depth= : Calls between a GET handler and a read that still count as seeing it (default: mapin.journey.read_depth)}
        {--locale= : Language for messages written as translation keys}
        {--json : The whole answer as JSON (the default prints a summary)}';

    /** @var string */
    protected $description = 'A journey from a click: what it writes and wakes, where the user lands, and where what it saved is seen';

    public function handle(): int
    {
        $storagePath = (string) config('mapin.storage');
        if (! file_exists($storagePath)) {
            $this->error('Mapin: no graph found. Run mapin:build first.');

            return 1;
        }

        $query = new Query(new SqliteStore($storagePath), base_path(), new GitStatus);
        $envelope = (new JourneyTool($query))->handle(array_filter([
            'start' => (string) $this->argument('start'),
            'depth' => $this->option('depth') !== null ? (int) $this->option('depth') : null,
            'limit' => $this->option('limit') !== null ? (int) $this->option('limit') : null,
            'read_depth' => $this->option('read-depth') !== null ? (int) $this->option('read-depth') : null,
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
        $this->line("Start: {$r['start']['key']}".(isset($r['start']['screen']) ? "  on {$r['start']['screen']}" : ''));
        if (isset($r['actions'])) {
            $this->line('Actions that write (ask again with one of their keys):');
            foreach ($r['actions'] as $action) {
                $this->line(sprintf('  %-50s %s %s', $action['action'], $action['verb'], $action['route']));
            }

            return 0;
        }
        foreach ($r['requests'] as $request) {
            $this->line('Sends: '.$request['route'].(isset($request['via']) ? " ({$request['via']})" : '').(($request['certain'] ?? true) ? '' : ' (possible)'));
        }
        $this->line('Outcomes:');
        foreach ($r['outcomes'] as $outcome) {
            $to = match (true) {
                isset($outcome['redirect']['back']) => 'back',
                isset($outcome['redirect']) => $outcome['redirect']['screen'] ?? $outcome['redirect']['name'] ?? $outcome['redirect']['route'] ?? $outcome['redirect']['path'],
                isset($outcome['response']) => 'status '.$outcome['response']['status'],
                default => '(stays)',
            };
            $messages = implode('; ', array_map(static fn (array $m): string => $m['kind'].': '.($m['text'] ?? '('.($m['source'] ?? '?').')'), $outcome['messages']));
            $this->line(sprintf('  %-45s %s   when %s', $to, $messages, RouteEffects::describeWhen($outcome)));
        }
        $this->line('Writes:');
        foreach ($r['writes'] as $write) {
            $columns = match (true) {
                isset($write['columns'], $write['columns_unknown']) => ' ['.implode(', ', $write['columns']).', and columns made at run time]',
                isset($write['columns_unknown']) => ' [columns made at run time]',
                isset($write['columns']) => ' ['.implode(', ', $write['columns']).']',
                default => '',
            };
            $where = $write['at'].(isset($write['from']) ? ' from '.implode(' > ', $write['from']) : '').(isset($write['ways']) ? ", {$write['ways']} ways" : '');
            $pivot = isset($write['pivot']) ? ' (pivot'.(isset($write['pivot_table']) ? ' '.$write['pivot_table'] : '').(isset($write['pivot_columns']) ? ' ['.implode(', ', $write['pivot_columns']).']' : '').')' : '';
            $this->line(sprintf('  %-60s %-9s %s   [%s]', ($write['model'] ?? $write['table'].RouteEffects::describeConnection($write)).' '.$write['op'].$columns.$pivot, $write['by'], self::when($write), $where));
        }
        if ($r['triggers'] !== []) {
            $this->line('Triggers:');
            foreach ($r['triggers'] as $trigger) {
                $names = array_count_values(array_map(static fn (array $w): string => ($w['model'] ?? $w['table']).' '.$w['op'], $trigger['writes']));
                $writes = implode(', ', array_map(static fn (string $name, int $n): string => $n > 1 ? "{$name} ({$n} places)" : $name, array_keys($names), $names));
                $inside = isset($trigger['inside']) ? '  (inside '.$trigger['inside'].')' : '';
                $ways = isset($trigger['ways']) ? "  {$trigger['ways']} ways, when ".self::when($trigger) : '';
                $this->line(sprintf('  %-12s %-50s %s%s%s', $trigger['kind'], $trigger['name'], $writes === '' ? '' : '-> '.$writes, $inside, $ways));
            }
        }
        $this->line('Seen in:');
        if (isset($r['distinctive'])) {
            $d = $r['distinctive'];
            $apart = array_filter([
                $d['without_fillable'] > 0 ? "{$d['without_fillable']} with no \$fillable, only casts and docblock" : null,
                $d['from_graph'] > 0 ? "{$d['from_graph']} whose file changed since the build or is gone, only what the graph keeps" : null,
            ]);
            $this->line("  a written column tells a screen apart when at most {$d['at_most']} of the {$d['models']} models have it".($apart === [] ? '' : ' ('.implode('; ', $apart).')'));
        }
        foreach ($r['seen_in'] as $group) {
            $what = isset($group['pivot'])
                ? 'pivot '.($group['table'] ?? '(its table is made at run time)').' of '.$group['pivot']['relation'].RouteEffects::describeConnection($group)
                : $group['model'] ?? $group['table'].RouteEffects::describeConnection($group);
            $this->line("  {$what} (".implode(', ', $group['ops']).")   {$group['screens']} screens");
            if (isset($group['models'])) {
                $this->line(count($group['models']) > 1
                    ? '    '.count($group['models']).' models map this table and the screens of each count: '.implode(', ', $group['models'])
                    : '    the screens of its model count too: '.$group['models'][0]);
            }
            if (isset($group['columns_unknown'])) {
                $this->line('    some of the columns written are made at run time');
            }
            foreach ($group['limits'] ?? [] as $limit) {
                if ($limit['kind'] === 'columns_without_fillable') {
                    $this->line('    it has no $fillable: its columns are its casts and docblock');
                } elseif ($limit['kind'] === 'columns_from_graph') {
                    $this->line('    its file '.($limit['file'] === 'missing' ? 'is gone' : 'changed since the build').': its columns are what the graph keeps');
                } elseif ($limit['kind'] === 'connection_unknown') {
                    $this->line('    '.$limit['model'].' is not crossed with the queries on '.$limit['table'].': '.match ($limit['why']) {
                        'method' => $limit['class'].' decides its connection in getConnectionName()',
                        'value' => $limit['class'].' declares a $connection that is no literal',
                        default => 'its parent '.$limit['class'].' is not in the graph',
                    });
                } elseif ($limit['kind'] === 'models_on_another_connection') {
                    $this->line('    on another connection, not counted: '.implode(', ', array_map(static fn (string $m, ?string $c): string => $m.' ('.($c ?? 'the default one').')', array_keys($limit['models']), $limit['models'])));
                } elseif ($limit['kind'] === 'pivot_table_in_another_database') {
                    $this->line('    its table is named with a database before it: only the screens that go through the relation count');
                } elseif ($limit['kind'] === 'pivot_table_unknown') {
                    $this->line('    its table is made at run time: only the screens that go through the relation count');
                } elseif ($limit['kind'] === 'pivot_models_on_other_connections') {
                    $this->line('    its two models are on different connections ('.implode(', ', array_map(static fn (string $m, ?string $c): string => $m.' '.($c ?? 'the default one'), array_keys($limit['models']), $limit['models'])).'): only the screens that go through the relation count');
                } elseif ($limit['kind'] === 'write_connection_unknown') {
                    $this->line('    its connection is made at run time: it could be any table of that name, no screen counted');
                }
            }
            if ($group['shown'] === []) {
                $this->line("    found no screen within {$r['read_depth']} calls");
            }
            foreach ($group['shown'] as $screen) {
                $this->line(sprintf('    %-50s %s', $screen['screen'], implode('; ', $screen['why'])));
                $this->line('      '.implode(' > ', $screen['path']));
            }
            if (isset($group['more'])) {
                $this->line('    and '.implode(', ', $group['more']));
            }
            if (isset($group['left_out'])) {
                $this->line("    and {$group['left_out']['total']} more: ".implode(', ', array_map(static fn (string $m, int $n): string => "{$m} {$n}", array_keys($group['left_out']['by_module']), $group['left_out']['by_module'])));
            }
            if (isset($group['not_screens'])) {
                $parts = $group['not_screens'];
                $reads = $parts['reads'];
                unset($parts['reads']);
                $this->line("    no screen within {$r['read_depth']} calls: {$reads} reads (".implode(', ', array_map(static fn (string $k, int $n): string => "{$k} {$n}", array_keys($parts), $parts)).')');
            }
        }
        if ($r['limits'] !== []) {
            $this->line('Limits: '.count($r['limits']).' (see --json)');
        }

        return 0;
    }

    /**
     * The conditions of a row; for one more than one way reaches, also that each way has more.
     *
     * @param  array<string,mixed>  $row
     */
    private static function when(array $row): string
    {
        if (! ($row['when_per_way'] ?? false)) {
            return RouteEffects::describeWhen($row);
        }

        return ($row['when'] ?? []) === [] ? 'on each way, under its own conditions' : RouteEffects::describeWhen($row).', and more on each way';
    }
}
