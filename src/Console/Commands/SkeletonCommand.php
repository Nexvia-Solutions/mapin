<?php

declare(strict_types=1);

namespace Mapin\Console\Commands;

use Illuminate\Console\Command;
use Mapin\Mcp\Tools\SkeletonTool;
use Mapin\Query\GitStatus;
use Mapin\Query\Query;
use Mapin\Query\RouteEffects;
use Mapin\Store\SqliteStore;

final class SkeletonCommand extends Command
{
    /** @var string */
    protected $signature = 'mapin:skeleton {screen : Route name, URL or path, screen title or key, or menu text ("Purchases > Invoices")} {--locale= : Language for texts written as translation keys} {--json : The whole answer as JSON (the default prints a summary)}';

    /** @var string */
    protected $description = 'The skeleton of a screen: fields, actions, access, neighbours and a fingerprint';

    public function handle(): int
    {
        $storagePath = (string) config('mapin.storage');
        if (! file_exists($storagePath)) {
            $this->error('Mapin: no graph found. Run mapin:build first.');

            return 1;
        }

        $query = new Query(new SqliteStore($storagePath), base_path(), new GitStatus);
        $envelope = (new SkeletonTool($query))->handle(array_filter([
            'screen' => (string) $this->argument('screen'),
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
        $this->line("Screen: {$r['screen']['key']}  ({$r['screen']['title']})");
        $this->line('Menu: '.($r['screen']['menu_paths'] === [] ? '(not in the menu)' : implode('  |  ', array_map(static fn (array $p): string => implode(' > ', $p), $r['screen']['menu_paths']))));
        $this->line('Modules: '.($r['access']['modules'] === [] ? '(none)' : implode(', ', $r['access']['modules'])).'   Permissions: '.($r['access']['permissions'] === [] ? '(none)' : implode(', ', array_column($r['access']['permissions'], 'name'))));
        $this->line('Fields: '.count($r['fields']).'   Actions: '.count($r['actions']).'   Links to: '.$r['connections']['links_to_total'].'   Reached from: '.$r['connections']['reached_from_total']);
        $this->line('Fingerprint: '.$r['fingerprint']['skeleton']);
        foreach ($r['fields'] as $field) {
            $this->line(sprintf('  field  %-28s %-9s %s%s', $field['name'] ?? $field['key'], $field['type'], $field['label'] ?? '(no label)', ($field['required'] ?? false) ? ' *' : ''));
        }
        foreach ($r['actions'] as $action) {
            $this->line(sprintf('  action %-28s %-7s -> %s', $action['label'] ?? $action['key'], $action['kind'], $action['route_name'] ?? $action['route'] ?? $action['path'] ?? '(nothing known)'));
        }
        // What a save does, in short: the writes, redirects and messages, each with when it runs.
        foreach ($r['on_save'] as $save) {
            $this->line('  save   '.$save['route'].(($save['possible'] ?? false) ? ' (possible)' : ''));
            foreach ($save['writes'] as $write) {
                $this->line(sprintf('    write    %-40s %s', $write['model'].' '.$write['op'], RouteEffects::describeWhen($write)));
            }
            foreach ($save['redirects'] as $redirect) {
                $this->line(sprintf('    redirect %-40s %s', $redirect['to'], RouteEffects::describeWhen($redirect)));
            }
            foreach ($save['messages'] as $message) {
                $this->line(sprintf('    message  %-40s %s', $message['kind'].': '.($message['text'] ?? '('.($message['source'] ?? '?').')'), RouteEffects::describeWhen($message)));
            }
        }
        foreach ($r['limits'] as $limit) {
            $this->line("  limit  {$limit['kind']}: {$limit['detail']}");
        }

        return 0;
    }
}
