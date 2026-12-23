<?php

declare(strict_types=1);

namespace Mapin\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Mapin\BuildRunner;
use Mapin\Extract\Blade\ViewRoots;
use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Extract\Js\JsExtractor;
use Mapin\Extract\Js\TypeStripper;
use Mapin\Functional\DeclaredAccessProvider;
use Mapin\Functional\DeclaredMenuProvider;
use Mapin\Functional\DefaultAccessProvider;
use Mapin\Support\MemoryLimit;
use Mapin\Support\ProjectPaths;

final class BuildCommand extends Command
{
    /** @var string */
    protected $signature = 'mapin:build
        {--full : Rebuild everything from scratch; the existing graph is replaced only once the new one is finished}
        {--no-boot : Skip route and container binding extraction, which need a booted app}
        {--paths= : Comma-separated project paths, overriding config(mapin.paths)}
        {--json : Print the build report as JSON}';

    /** @var string */
    protected $description = 'Build or incrementally update the Mapin code graph';

    public function handle(): int
    {
        $target = config('mapin.memory_limit');
        $raised = $this->laravel->make(MemoryLimit::class)->raiseTo(is_string($target) ? $target : null);
        if ($raised !== null && $this->output->isVerbose()) {
            $this->line("Mapin: memory_limit raised from {$raised['from']} to {$raised['to']} for this build.");
        }

        $root = base_path();
        $runner = new BuildRunner(new TypeStripper((string) config('mapin.node', 'node')));

        $viewRoots = $this->viewRoots($root);
        $projectPaths = $this->option('paths') !== null
            ? array_filter(array_map('trim', explode(',', (string) $this->option('paths'))))
            : (array) config('mapin.paths');
        if ($this->option('paths') === null && (bool) config('mapin.auto_paths', true)) {
            $projectPaths = ProjectPaths::merge($projectPaths, [...ProjectPaths::fromComposer($root), ...array_keys($viewRoots)]);
        }

        $configuredVendorPaths = config('mapin.vendor_paths');
        $vendorPaths = is_array($configuredVendorPaths) ? $configuredVendorPaths : $runner->autoDetectVendorPaths($root);

        // Command::$laravel is typed against the Application contract, but the object behind it is
        // always the real Illuminate\Foundation\Application, which extends the concrete container -
        // BindingExtractor needs getBindings(), which only exists on the concrete class.
        $container = $this->laravel instanceof Container ? $this->laravel : null;

        // View roots are read in both modes: a file's view name must not depend on whether the
        // build that last parsed it was booted, or an incremental build would rename it.
        // config('mapin.boot') false: the standalone host, whose router and container are its own.
        $ctx = $this->option('no-boot') || config('mapin.boot') === false
            ? new ExtractionContext($root, booted: false, viewRoots: $viewRoots)
            : new ExtractionContext($root, booted: true, router: $this->laravel->make('router'), container: $container, viewRoots: $viewRoots);

        // config('mapin.extractors'): a host app or third-party plugin's own Extractor
        // implementations (SPEC.md section 4 - "registered through the service provider"),
        // resolved through the container here rather than in BuildRunner itself, which stays
        // usable with no Laravel application booted at all (bin/benchmark, tests).
        $extraExtractors = array_map(
            fn (string $class) => $this->laravel->make($class),
            (array) config('mapin.extractors', []),
        );

        // config('mapin.functional'): the host's MenuProvider and AccessProvider implementations
        // (SPEC.md section 4.3), resolved through the container for the same reason. Read key by
        // key because mergeConfigFrom() is shallow: a host that publishes only one of them still
        // gets the default for the other.
        // A declared menu or access mapping is enough to turn its reader on: listing the class
        // as well is allowed, and it still runs once.
        $menuClasses = (array) config('mapin.functional.menu_providers', []);
        if ((array) config('mapin.functional.declared_menus', []) !== [] && ! in_array(DeclaredMenuProvider::class, $menuClasses, true)) {
            $menuClasses[] = DeclaredMenuProvider::class;
        }
        $accessClasses = (array) config('mapin.functional.access_providers', [DefaultAccessProvider::class]);
        if ((array) config('mapin.functional.declared_access', []) !== [] && ! in_array(DeclaredAccessProvider::class, $accessClasses, true)) {
            $accessClasses[] = DeclaredAccessProvider::class;
        }
        $menuProviders = array_map(fn (string $class) => $this->laravel->make($class), $menuClasses);
        $accessProviders = array_map(fn (string $class) => $this->laravel->make($class), $accessClasses);

        $report = $runner->run(
            $root,
            (string) config('mapin.storage'),
            $projectPaths,
            $vendorPaths,
            (array) config('mapin.exclude'),
            (bool) $this->option('full'),
            $ctx,
            $extraExtractors,
            $menuProviders,
            $accessProviders,
            array_filter([
                'authorization' => (array) config('mapin.authorization', []),
                'routes' => (array) config('mapin.routes', []),
                'locale' => config('mapin.functional.locale'),
                'components' => (array) config('mapin.functional.components', []),
                'help_attributes' => (array) config('mapin.functional.help_attributes', ['data-help', 'data-ayuda']),
                'scripts' => (array) config('mapin.functional.scripts', []),
            ], static fn ($v): bool => $v !== null && $v !== [])
                // Outside the filter: an empty list is a choice (read the calls of every JS file).
                + ['js_test_files' => (array) config('mapin.js.test_files', JsExtractor::TEST_FILES)],
        );

        if ($this->option('json')) {
            $this->line((string) json_encode($report->toArray(), JSON_PRETTY_PRINT));
        } else {
            $this->info(sprintf(
                'Mapin: %s build in %.2fs, %d files seen, %d changed, %d affected, %d deleted, %d nodes, %d edges, %d unresolved.',
                $report->mode,
                $report->durationSeconds,
                $report->filesSeen,
                $report->filesChanged,
                $report->filesAffected,
                $report->filesDeleted,
                $report->nodes,
                $report->edges,
                $report->unresolved,
            ));
            foreach ($report->warnings as $warning) {
                $this->warn($warning);
            }
        }

        return 0;
    }

    /** @return array<string,string> */
    private function viewRoots(string $root): array
    {
        try {
            $finder = $this->laravel->make('view')->getFinder();
        } catch (\Throwable) {
            return ViewRoots::DEFAULT;
        }

        return ViewRoots::fromFinder($finder, $root);
    }
}
