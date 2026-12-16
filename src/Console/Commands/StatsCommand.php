<?php

declare(strict_types=1);

namespace Mapin\Console\Commands;

use Illuminate\Console\Command;
use Mapin\Query\Query;
use Mapin\Store\SqliteStore;

final class StatsCommand extends Command
{
    /** @var string */
    protected $signature = 'mapin:stats {--json}';

    /** @var string */
    protected $description = 'Show graph size and the last build report';

    public function handle(): int
    {
        $storagePath = (string) config('mapin.storage');
        if (! file_exists($storagePath)) {
            $this->error('Mapin: no graph found. Run mapin:build first.');

            return 1;
        }

        $query = new Query(new SqliteStore($storagePath), base_path());
        $result = $query->stats();
        $envelope = $query->envelope('stats', [], $result);

        if ($this->option('json')) {
            $this->line((string) json_encode($envelope, JSON_PRETTY_PRINT));

            return 0;
        }

        $counts = $result->result['counts'];
        $lastBuild = $result->result['last_build'];

        $this->table(['Metric', 'Count'], [
            ['Files', $counts['files']],
            ['Nodes', $counts['nodes']],
            ['Edges', $counts['edges']],
            ['Unresolved', $counts['unresolved']],
        ]);

        $functional = $result->result['functional'];
        if ($functional['nodes']['screen'] > 0 || $functional['nodes']['menu_item'] > 0) {
            $c = $functional['coverage'];
            $this->line('');
            $this->table(['Functional layer', 'Count'], [
                ['GET routes', $c['get_routes']],
                ['Screens', "{$c['screens']} ({$c['screens_from_view']} from a rendered view, {$c['screens_from_menu']} only from the menu)"],
                ['Screens in the menu', $c['screens_in_menu']],
                ['Screens with a module', $c['screens_with_module']],
                ['Screens with a permission', $c['screens_with_permission']],
                ['Menu items', $functional['nodes']['menu_item']],
                ['Menu entries that open no known route', $functional['menu_unresolved']],
                ['Modules', $functional['nodes']['module']],
                ['Permissions', $functional['nodes']['permission']],
                ['Roles', $functional['nodes']['role']],
                ['Screens with fields', $c['screens_with_fields']],
                ['Fields', "{$functional['nodes']['field']} ({$c['fields_with_label']} with a label, {$c['fields_with_label_candidate_only']} with only a nearby label)"],
                ['Actions', "{$functional['nodes']['action']} ({$c['actions_with_route']} going to a known route)"],
            ]);
            if (is_array($functional['access'])) {
                $a = $functional['access'];
                $this->line('');
                $this->table(['Access (routes)', 'Count'], [
                    ['Routes analysed', $a['routes']],
                    ['With a control', $a['protected']],
                    ['Without any control', $a['unprotected']],
                    ['Routes that change data', $a['write_routes']],
                    ['... with a control', $a['write_protected']],
                    ['... without any control', $a['write_unprotected']],
                ]);
            }
        }

        if ($lastBuild !== null) {
            $this->line('');
            $this->line(sprintf(
                'Last build: %s mode, %s, commit %s, %d files changed, %d warnings.',
                $lastBuild['mode'],
                $lastBuild['finished_at'],
                $lastBuild['commit_hash'] ?? 'unknown',
                $lastBuild['files_changed'],
                $lastBuild['warnings'] !== null ? count(json_decode((string) $lastBuild['warnings'], true)) : 0,
            ));
        }

        return 0;
    }
}
