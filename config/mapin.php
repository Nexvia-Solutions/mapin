<?php

declare(strict_types=1);
use Mapin\Functional\DefaultAccessProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Storage path
    |--------------------------------------------------------------------------
    |
    | Where the SQLite graph lives. Mapin never writes anywhere else in the host
    | project - see SPEC.md section 13 ("never write outside storage/").
    |
    */
    'storage' => env('MAPIN_STORAGE', storage_path('mapin/graph.sqlite')),

    /*
    |--------------------------------------------------------------------------
    | Memory limit for mapin:build
    |--------------------------------------------------------------------------
    |
    | A first build indexes the framework under vendor/ too and peaks around
    | 500 MB on an empty Laravel app, while PHP's stock CLI limit is 128M.
    | mapin:build raises its own process to this value when PHP's is lower; it
    | never lowers a limit and never touches an unlimited one. Inside a
    | container with a hard memory limit it stays under half of it. Set it to
    | null (MAPIN_MEMORY_LIMIT=null) to leave PHP's limit alone, or raise it
    | (2G, -1) for a very large codebase.
    |
    */
    'memory_limit' => env('MAPIN_MEMORY_LIMIT', '1G'),

    /*
    |--------------------------------------------------------------------------
    | Project paths
    |--------------------------------------------------------------------------
    |
    | Paths, relative to the application base path, that make up "your code" -
    | these get full Node entries (classes, methods, functions) and are what
    | queries like impact/callers report against.
    |
    */
    'paths' => ['app', 'routes', 'config', 'resources/views', 'resources/js', 'docs'],

    /*
    |--------------------------------------------------------------------------
    | Add the application's other code to the paths above
    |--------------------------------------------------------------------------
    |
    | When true, mapin:build also indexes what the application itself declares
    | as its code: the root composer.json `autoload` (psr-4, psr-0, classmap,
    | files; not autoload-dev, and never vendor/, database/ or tests/) and every
    | directory inside the project it loads views from (`loadViewsFrom()`).
    | That is where an app keeps `packages/` or `Modules/`. Set it to false to
    | index exactly `paths`. `--paths` on the command line always means exactly.
    |
    */
    'auto_paths' => true,

    /*
    |--------------------------------------------------------------------------
    | Vendor paths indexed for type resolution only
    |--------------------------------------------------------------------------
    |
    | Indexed so calls into the framework (Eloquent, facades, Carbon) resolve
    | correctly, but never treated as "your code": no per-method nodes, never
    | reported by find/callers/impact. Leave null to auto-detect the framework
    | source under vendor/ at build time (see BuildCommand::vendorPaths()).
    |
    */
    'vendor_paths' => null,

    /*
    |--------------------------------------------------------------------------
    | Excluded paths
    |--------------------------------------------------------------------------
    |
    | Glob patterns, matched against the path relative to the project root, for
    | files to skip even if they fall under one of the paths above.
    |
    */
    'exclude' => [],

    /*
    |--------------------------------------------------------------------------
    | Heuristic resolution
    |--------------------------------------------------------------------------
    |
    | Off by default per SPEC.md section 4.1: a method name defined by exactly
    | one class in the project is not, on its own, strong enough evidence to
    | link a call to it with confidence.
    |
    */
    'heuristics' => false,

    /*
    |--------------------------------------------------------------------------
    | Semantic layer (phase 6, opt-in via --with-llm)
    |--------------------------------------------------------------------------
    |
    | Never consulted unless `mapin:docs --with-llm` is run - see SPEC.md section
    | 13's "never send code to an LLM without an explicit flag" rule. 'driver' is
    | 'null' (the default: no network calls, ever) or 'ollama'.
    |
    */
    'llm' => [
        'driver' => env('MAPIN_LLM_DRIVER', 'null'),

        'ollama' => [
            'base_url' => env('MAPIN_OLLAMA_URL', 'http://127.0.0.1:11434'),
            'model' => env('MAPIN_OLLAMA_MODEL', 'phi3:mini'),
            'timeout' => 30,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Analysis (phase 5, mapin:communities)
    |--------------------------------------------------------------------------
    |
    | 'hub_percentile': nodes at or above this degree percentile are excluded
    | from Louvain and reattached afterward to their strongest neighbour's
    | community - SPEC.md section 16's own open question, closed here at the
    | proposed default (top 1%) rather than left unset.
    |
    */
    'communities' => [
        'hub_percentile' => 0.99,
    ],

    /*
    |--------------------------------------------------------------------------
    | Extra extractors
    |--------------------------------------------------------------------------
    |
    | Fully qualified class names implementing Mapin\Extract\Contracts\Extractor
    | (see docs/EXTENDING.md), resolved through the container and run alongside
    | PhpExtractor/BladeExtractor on every changed file. A host app or a
    | third-party package (a Livewire or Inertia adapter, for example) adds its
    | own here rather than Mapin needing to know about every framework on top
    | of Laravel.
    |
    */
    'extractors' => [],

    /*
    |--------------------------------------------------------------------------
    | Functional layer (screens, menu, modules, permissions)
    |--------------------------------------------------------------------------
    |
    | Mapin turns every GET route that renders a view into a `screen` node by itself. The rest of
    | what the user sees comes from the host (see docs/EXTENDING.md):
    |
    | 'menu_providers': classes implementing Mapin\Functional\Contracts\MenuProvider. Mapin
    |   ships none: a menu can live anywhere, and a guessed menu looks real and is not.
    |
    | 'access_providers': classes implementing Mapin\Functional\Contracts\AccessProvider. Every
    |   one runs for every screen and the answers are merged. The default reads the route's own
    |   `can:` and Spatie `permission:` middleware; add your own next to it to report modules.
    |
    | 'locale': the language the field reader resolves translation keys in (labels, placeholders,
    |   help). Null (the default) is the application's own locale. `mapin:skeleton --locale=` asks
    |   for another one without a rebuild.
    |
    | 'components': Blade components the field reader should know, as `'x-my-select' => 'select'`
    |   (select, text, textarea, checkbox, radio, date, file, label, button, form or ignore).
    |
    | 'help_attributes': attributes whose value is the help text of a field. `data-help` is the
    |   convention; `data-ayuda` is the same in Spanish.
    |
    */
    'functional' => [
        'locale' => null,
        'components' => [],
        'help_attributes' => ['data-help', 'data-ayuda'],
        'menu_providers' => [],
        'access_providers' => [
            DefaultAccessProvider::class,
        ],
    ],

];
