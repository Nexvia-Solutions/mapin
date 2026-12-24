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
    | Read the booted application
    |--------------------------------------------------------------------------
    |
    | Routes, container bindings and the Blade compiler come from the running
    | application. The standalone host (SPEC.md section 9.1) sets this to false:
    | the application running there is the host, not the project, so what its
    | router and container hold says nothing about the project. A build then
    | runs as if --no-boot had been given.
    |
    */
    'boot' => true,

    /*
    |--------------------------------------------------------------------------
    | Node, for TypeScript
    |--------------------------------------------------------------------------
    |
    | TypeScript files are read once their types are removed, which Node does
    | (`module.stripTypeScriptTypes`, Node 22.13 or newer). Nothing else runs in
    | it. Without it the TypeScript files are left out with a warning and the
    | rest of the build goes on.
    |
    */
    'node' => env('MAPIN_NODE', 'node'),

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
    | JavaScript tests
    |--------------------------------------------------------------------------
    |
    | The one list of the JS files that are tests. They are still read, but
    | their nodes carry `test` (callers and impact leave them out unless asked)
    | and an HTTP call in them is a test's and not a request of the
    | application, so it gets no `requests` edge. An entry ending in `/` with
    | no wildcard is a folder of exactly that name at any depth (`test/` takes
    | `app/test/` and not `latest/`); any other is an fnmatch pattern on the
    | path from the project root, where `*` also crosses folders. An empty
    | list makes no file a test. A change here needs `--full`.
    |
    */
    'js' => [
        'test_files' => ['*.test.*', '*.spec.*', '__tests__/', '__mocks__/', 'test/', 'tests/', 'spec/', 'e2e/'],
    ],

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
    |   (select, text, textarea, checkbox, radio, date, file, label, button, form or ignore). A
    |   React component that comes from a package is drawn as the same kind of tag, its name in
    |   kebab case (`<Select>` from react-select is `x-select`), so it is declared here too.
    |
    | 'scripts': a view whose React entry point (named in the view, an include or its layout)
    |   mounts a component on one of its elements gets that component drawn there and read like
    |   its markup: fields, buttons, sections, the condition each one shows under, and the routes
    |   each button's handler reaches. 'max_depth' caps how deep components are followed,
    |   'handler_depth' how many calls deep a handler is, and 'memory_budget' how many bytes of
    |   script source stay parsed at once (3,000,000 by default). Off with 'enabled' => false.
    |
    | 'help_attributes': attributes whose value is the help text of a field. `data-help` is the
    |   convention; `data-ayuda` is the same in Spanish.
    |
    | 'declared_menus' and 'declared_access': a menu, an ACL, a module or role map your
    |   application already declares as an array (a config key, or a file that returns one), read
    |   through a short mapping instead of a provider class. A mapping turns its reader on. Example:
    |       'declared_menus' => [['config' => 'menu.admin', 'label' => 'name', 'sort' => 'sort']],
    |       'declared_access' => [['config' => 'acl', 'label' => 'name', 'when_middleware' => ['admin']]],
    |   See docs/EXTENDING.md for every field.
    |
    */
    'functional' => [
        'locale' => null,
        'components' => [],
        'help_attributes' => ['data-help', 'data-ayuda'],
        'scripts' => [
            'enabled' => true,
            'max_depth' => 16,
            'handler_depth' => 4,
        ],
        'menu_providers' => [],
        'access_providers' => [
            DefaultAccessProvider::class,
        ],
        'declared_menus' => [],
        'declared_access' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization (what protects each route)
    |--------------------------------------------------------------------------
    |
    | Mapin reads `authorize()`, the Gate, `can()`, Spatie's `hasPermissionTo()` and `hasRole()`, `@can`
    | in Blade and `$this->middleware()` in a controller by itself. What your application adds is
    | declared here (see docs/EXTENDING.md and SPEC.md section 4.4):
    |
    | 'calls': your own methods and functions that ask whether the user may. Each one names the call
    |   (`name`, any receiver; add `class` to limit a static call to one class) and which argument
    |   holds what it asks about (`kind` is `permission`, `module` or `role`; `arg` is the position,
    |   starting at 0; `action_arg` the position of an action such as `view` or `edit`). Example:
    |       ['name' => 'userMay', 'checks' => [['kind' => 'permission', 'arg' => 0]]],
    |   The same entry reads an Express middleware that is a call (`requireRight('x')`, or a
    |   constant that holds one), named by the function's bare name (SPEC.md section 4.10).
    |
    | 'authentication_middleware': route middleware that only checks who you are or shapes the
    |   request, never what you may do. `auth`, `throttle`, `verified` and the like are built in.
    |
    | 'access_middleware': route middleware that is an access control by itself, with nothing for a
    |   provider to read (a `role.admin` that only lets administrators through). Middleware on
    |   neither list, and not read by an access provider, is reported as unclassified.
    |
    | 'handler_depth': how many calls away from a route's handler Mapin looks for a check. 1 (the
    |   default) covers the usual `$this->authorizeSomething()` helper; 2 also reaches a check that
    |   helper delegates to.
    |
    */
    'authorization' => [
        'calls' => [],
        'authentication_middleware' => [],
        'access_middleware' => [],
        'handler_depth' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes the code does not register through a router Mapin reads
    |--------------------------------------------------------------------------
    |
    | Laravel's routes and an Express app's are read by themselves (SPEC.md sections 4.1 and 4.10).
    | A route served some other way (a raw `http` server, a framework Mapin does not read) can be
    | declared here, with its handler as `path#name` (the path relative to the project, the name a
    | function the file declares or exports). It becomes a route node like any other, so a call
    | from the browser finds it:
    |     ['method' => 'POST', 'uri' => '/webhook', 'handler' => 'src/webhook.js#handleEvent'],
    | `middleware` (a list of names) and `name` are optional.
    |
    */
    'routes' => [],

    /*
    |--------------------------------------------------------------------------
    | What happens when a route runs
    |--------------------------------------------------------------------------
    |
    | `mapin:effects` (and a screen skeleton's `on_save`) walks from a route's handler into the
    | methods it calls and collects what they write, dispatch, send and answer (SPEC.md section 4.8).
    |
    | 'depth': how many calls away from the handler it looks. 5 reaches what a service's hooks and
    |   the services they call write (the fee entry a saved entry's hook adds), at about
    |   the same time per route as 3; lower it for a shorter answer.
    |
    | 'listed': how many effects of each kind a skeleton's `on_save` lists for a route; the rest is
    |   counted. `mapin:effects` lists them all.
    |
    */
    'effects' => [
        'depth' => 5,
        // The confidence a call needs for effects to go into it. 0.7 takes in a call on a
        // model a relation or a query returns; 0.8 is the access analysis's bar.
        'min_confidence' => 0.7,
        'listed' => 8,
    ],

    /*
    |--------------------------------------------------------------------------
    | Journeys
    |--------------------------------------------------------------------------
    |
    | mapin:journey: what a click writes and where it is seen after. `limit`
    | screens are shown per model the journey writes and `hook_limit` per model
    | only a hook, observer or listener writes. Past that, a screen that shows a
    | distinctive column the journey writes (one few models have) is shown too,
    | up to `column_limit` screens per model; the next `more_names` are listed
    | by name and the rest counted by module. A read counts up to `read_depth`
    | calls away from the GET handler of a screen.
    |
    */
    'journey' => [
        'limit' => 5,
        'hook_limit' => 3,
        'column_limit' => 20,
        'more_names' => 30,
        'read_depth' => 3,
    ],

];
