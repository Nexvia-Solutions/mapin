<?php

declare(strict_types=1);

namespace Mapin\Console\Commands;

use Illuminate\Console\Command;
use Mapin\Query\Query;
use Mapin\Store\SqliteStore;

final class ScreenCommand extends Command
{
    /** @var string */
    protected $signature = 'mapin:screen {screen : Route name, URL or path, screen title or key, or menu text ("Purchases > Invoices")} {--json}';

    /** @var string */
    protected $description = 'Show a screen: menu path, module, permissions, view, controller and method';

    public function handle(): int
    {
        $storagePath = (string) config('mapin.storage');
        if (! file_exists($storagePath)) {
            $this->error('Mapin: no graph found. Run mapin:build first.');

            return 1;
        }

        $input = (string) $this->argument('screen');
        $query = new Query(new SqliteStore($storagePath), base_path());
        $result = $query->screen($input);
        $envelope = $query->envelope('screen', ['screen' => $input], $result);

        if ($this->option('json')) {
            $this->line((string) json_encode($envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return 0;
        }

        if (! $result->found) {
            $this->warn('Mapin: not found.');
            foreach ($envelope['suggestions'] as $suggestion) {
                $this->line("  suggestion (not the answer): {$suggestion['key']}");
            }

            return 0;
        }

        $r = $result->result;
        $this->line("Screen: {$r['key']}");
        $this->line('Title: '.($r['title'] ?? '(none)'));
        $this->line('URI: '.($r['uri'] ?? '(none)').'  Route: '.($r['route_name'] ?? '(unnamed)'));
        $this->line('Menu: '.($r['menu_paths'] === [] ? '(not in the menu)' : implode('  |  ', array_map(static fn (array $m): string => implode(' > ', $m['path']), $r['menu_paths']))));
        $this->line('Modules: '.($r['modules'] === [] ? '(none)' : implode(', ', $r['modules'])));
        $this->line('Permissions: '.($r['permissions'] === [] ? '(none)' : implode(', ', array_column($r['permissions'], 'name'))));
        $this->line('View: '.($r['view'] ?? '(none)'));
        if ($r['handler'] !== null) {
            $this->line("Handler: {$r['handler']['controller']}::{$r['handler']['method']} ({$r['handler']['file']}:{$r['handler']['line']})");
        }

        return 0;
    }
}
