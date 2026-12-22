# Extending Mapin

Mapin's own core covers plain Laravel: routes, views, Eloquent, container bindings, Markdown docs,
JS-to-route calls. Anything specific to a framework built on top of Laravel - Livewire, Inertia,
Filament, or your own conventions - belongs in an `Extractor` your application or a separate
package registers, not in Mapin's own core (SPEC.md section 1.3's own non-goals, and section 15's
"scope creep toward a full static analyser" risk).

## The `Extractor` interface

```php
namespace Mapin\Extract\Contracts;

interface Extractor
{
    public function supports(SourceFile $file): bool;
    public function requiresBoot(): bool;
    public function extract(SourceFile $file, ExtractionContext $ctx): Fragment;
}
```

- **`supports()`** decides whether this extractor has anything to say about a given file. Checked
  against `$file->lang` (`'php'`, `'blade'`, `'md'`, or `'js'` - the same tag `FileDiscovery`
  already assigns by extension) or `$file->relativePath` for something more specific.
- **`requiresBoot()`** tells `mapin:build --no-boot` whether to skip this extractor. `true` if
  `extract()` needs the booted application (the router, the container) - `false` if it works from
  the file's own content alone.
- **`extract()`** returns a `Fragment`: the nodes this file declares, and the edges that are known
  without needing the rest of the codebase (`declares`, `extends`, `implements`, `uses_trait` -
  SPEC.md section 2 explains why edges needing cross-file information, like `calls` or
  `instantiates`, are a separate pipeline stage, not something a plain `Extractor` produces).

**Every extractor that supports a given file gets a turn, not just the first one that claims it.**
If your extractor also supports `.php` files, it runs alongside `PhpExtractor`, contributing its
own nodes and edges on top of what `PhpExtractor` already found - it does not replace it. Nothing
about registering your own extractor can turn off or change the core PHP/Blade extraction.

## A worked example

Say your application uses a `#[Widget]` attribute on classes that Mapin's own `PhpExtractor` has
no reason to know about, and you want each one to show up as its own node:

```php
namespace App\Mapin;

use Mapin\Extract\Contracts\{Extractor, ExtractionContext, Fragment, SourceFile};
use Mapin\Graph\{Node, NodeType, Key};

final class WidgetExtractor implements Extractor
{
    public function supports(SourceFile $file): bool
    {
        return $file->lang === 'php';
    }

    public function requiresBoot(): bool
    {
        return false;
    }

    public function extract(SourceFile $file, ExtractionContext $ctx): Fragment
    {
        // Your own detection - a regex scan, or nikic/php-parser directly (the same library
        // PhpExtractor itself uses) if you need real AST precision. Keep it to this one file's own
        // content: an Extractor never sees other files (SPEC.md section 2).
        if (! str_contains($file->contents(), '#[Widget]')) {
            return new Fragment;
        }

        $key = Key::classLike('SomeWidgetNamespace').':widget';

        return new Fragment(nodes: [
            new Node(NodeType::External, 'Widget', $key, $file->relativePath),
        ]);
    }
}
```

Register it:

```php
// config/mapin.php
'extractors' => [
    \App\Mapin\WidgetExtractor::class,
],
```

Resolved through the container on every `mapin:build`, so a constructor-injected dependency works
the same way it would for any other class Laravel resolves for you.

## When you need more than `Extractor`

`RouteExtractor`, `BindingExtractor` and `ScheduleExtractor` are not `Extractor` implementations -
their input is the booted router/container/console kernel as a whole, not one file, so they run
once per build rather than once per file. `MarkdownExtractor` and `JsExtractor` are not `Extractor`
implementations either, for a different reason: they need the store itself to resolve a reference
(a Markdown mention, a JS `fetch()` call) against nodes other files declared, split into their own
`nodes()`/`edges()` methods rather than the single `extract()` call a plain `Extractor` gets. If
your own extractor needs the same thing - resolving something against the rest of the graph, not
just this file's own content - read `MarkdownExtractor`'s class docblock first; none of these three
shapes are wired into `config('mapin.extractors')` today, so a case like this currently means
forking `BuildRunner` itself rather than a clean registration point. That gap is real, not
hypothetical - said plainly here rather than implied to already be solved.

## Adding a query tool

There is no registration point for a custom query tool (`ToolSpec`) today - `MapinServer` and
`mapin:query` both list their tools directly, and nothing in SPEC.md promises otherwise for tools
the way section 4 does for extractors. If your own extractor's nodes and edges are useful to query,
the existing generic tools (`find`, `node`, `callers`, `callees`, `impact`, `path`) already work
against anything in the graph, keyed by whatever `Key::` convention you used - a custom node type
does not need a custom tool to be reachable.

## Telling Mapin what your application shows: menu, modules, permissions

Mapin turns every GET route that renders a view into a `screen` by itself. Everything else the user
sees around a screen (the navigation menu, the module a screen belongs to) is the application's own
business, so it is handed over through two extension points. Both are registered in `config/mapin.php`
and resolved through the container, like `extractors`:

```php
'functional' => [
    'menu_providers' => [App\Mapin\ShopMenu::class],
    'access_providers' => [
        Mapin\Functional\DefaultAccessProvider::class,   // keep it: reads can: and Spatie permission:
        App\Mapin\ShopModules::class,
    ],
],
```

Mapin runs every access provider for every screen and merges the answers. It guesses no menu: a menu
can live in a Blade partial, a config array, a database table or a JS file, and a guessed menu looks
real and is not. A menu or an ACL kept in an array needs no class, only a mapping (see "A menu or an
ACL you already declare as an array" below).

### `MenuProvider`

```php
use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Functional\Contracts\MenuProvider;
use Mapin\Functional\MenuEntry;

final class ShopMenu implements MenuProvider
{
    public function menu(ExtractionContext $ctx): array
    {
        return [
            new MenuEntry('Sales', icon: 'cart', children: [
                new MenuEntry('Orders', route: 'orders.index'),
                new MenuEntry('Reports', url: '/reports/sales'),
            ]),
        ];
    }
}
```

An entry opens a route (by `route` name or by `url`), groups other entries, or both. The tree becomes
`menu_item` nodes (`menu:sales/orders`, with the labels from the root in `path`), `child_of` edges
between them, and an `opens` edge to the screen of every entry that points at a GET route. A menu
entry that points at a GET route that was not a screen yet (its controller reaches the view through
code Mapin cannot follow) makes that route a screen with `source: menu`, because the menu is what the
user sees. An entry that names a route that does not exist is counted in `mapin:stats`, not guessed.

A provider must not run the application's business logic or query its database (SPEC.md section 13,
"Never" 3). Reading a file or a config array is fine. If the menu depends on who is logged in, return
every entry that could appear: the graph describes the application, not one user's session.

### `AccessProvider`

```php
use Mapin\Functional\AccessInfo;
use Mapin\Functional\Contracts\AccessProvider;
use Mapin\Functional\ModuleRef;
use Mapin\Functional\PermissionRef;
use Mapin\Functional\RouteInfo;

final class ShopModules implements AccessProvider
{
    public function accessFor(RouteInfo $route): AccessInfo
    {
        return str_starts_with($route->uri, 'orders')
            ? new AccessInfo([new ModuleRef('orders')], [new PermissionRef('orders.view', 'custom')])
            : new AccessInfo;
    }
}
```

`RouteInfo` carries the route's method, URI (no leading slash, parameters as written, `orders/{id}`),
name, middleware as written and action. The answers become `module` and `permission` nodes and
`belongs_to_module` and `requires_permission` edges from the screen.

A `PermissionRef` may also say what a person reads for it and which permission it belongs under:
`new PermissionRef('catalog.products.edit', 'custom', label: 'Edit products', parent: 'catalog.products')`.
Both go to the permission node's meta, and a `child_of` edge joins it to its parent when the parent is
in the graph too. A provider that leaves them out works as before.

### A menu or an ACL you already declare as an array

Many applications keep the menu and the permissions in arrays: a config key, or a `menu.php` that each
package merges into one. For those there is nothing to write but a mapping that says which array and
which field is which:

```php
'functional' => [
    'declared_menus' => [
        ['config' => 'menu.admin', 'files' => ['packages/*/src/Config/menu.php'],
         'key' => 'key', 'label' => 'name', 'route' => 'route', 'icon' => 'icon', 'sort' => 'sort'],
    ],
    'declared_access' => [
        ['config' => 'acl', 'files' => ['packages/*/src/Config/acl.php'],
         'key' => 'key', 'label' => 'name', 'route' => 'route', 'when_middleware' => ['admin']],
    ],
],
```

A mapping is enough to turn its reader on: `DeclaredMenuProvider` and `DeclaredAccessProvider` run
without being listed in `menu_providers` or `access_providers`.

**Where the array comes from.** The value of `config` in the running application, when that key holds
a non-empty array: it already has what every package merged into it. Otherwise the `files` (globs
relative to the project root, merged in path order; a file whose real path, links followed, is
outside the project is skipped), read as PHP that returns literal arrays, without
running them. A literal, a concatenation of literals and `Foo::class` are read; `__('key')` and
`trans('key')` are read as their key; anything else (a variable, `config()`, `env()`, a call) is read
as null and never guessed.

**Fields.** Every field has a default: `key` => `'key'`, `label` => `'label'`, `route` => `'route'`,
`url` => `'url'`, `icon` => `'icon'`, `children` => `'children'`, `parent` => `'dotted'`. `sort` has
none: without it the declared order is kept. A field that holds a list (`'route' => ['a', 'b']`)
counts all its values for access and the first one for a menu entry. A label that is a translation
key is translated in the build language (`functional.locale`) when the language files have it.

**Hierarchy.** A row nested in another's `children` belongs to it. Otherwise `parent` says how to find
its parent: `'dotted'` (the default) takes the longest dotted prefix of its key that is the key of
another row, so `sales.orders.view` belongs to `sales.orders`; the name of a field (`'parent' =>
'parent_key'`) takes the row whose key that field holds; `null` makes every row a root.

**Access.** Each entry of an access array lists the routes it covers in `route`, by name, with `*` for
a pattern (`orders.*`). `as` says what the entries are: `permission` (the default), `module` or
`role`. An ACL is only a requirement where the middleware that checks it runs, so `when_middleware`
names that middleware (the name as the route lists it, without parameters) and an entry counts only
on a route that runs it. That middleware is then reported as handled, not unclassified, on every
route that runs it, whether the array lists the route or not. Without `when_middleware` every route
the array names counts. A permission read this way has `source: declared` and keeps its label and its
parent.

A menu whose entries come from a database or from code that decides at runtime is not a declared
array: write a `MenuProvider` for it.

### Asking

```bash
php artisan mapin:screen orders.show                  # route name
php artisan mapin:screen /orders/15                   # URL; a parameterised route matches too (url_pattern)
php artisan mapin:screen 'Orders list'                # the screen's title
php artisan mapin:screen 'Sales > Orders'             # menu text, or a menu path
```

Each answer says in `matched_by` which rule found it. A name that fits several screens, or none,
comes back as `found: false`; the candidates are listed as suggestions and never taken as the answer.

## Fields, actions and the skeleton of a screen

Mapin also reads what each screen asks of its user (SPEC.md sections 4.4 and 4.5): fields, buttons
and forms, from the Blade source of the screen's view and of every view it includes, and from the
React components its scripts mount on the page (section 4.4.1). There is nothing to register for
the common case; four settings in `config/mapin.php` under `functional` change what it reads:

```php
'functional' => [
    // Language of the labels, placeholders and help stored in the graph. null = the app's locale.
    'locale' => null,

    // Blade components Mapin should read as fields or buttons, besides the ones it recognises by
    // name (<x-input>, <x-form.select>, <x-form.control-group.control>, <x-button> ...). A React
    // component from a package is drawn as x- plus its name in kebab case: <Select> is x-select.
    'components' => [
        'x-fancy-picker' => 'select',   // select, text, textarea, checkbox, radio, date, file, label, button, form, ignore
        'x-flash'        => 'ignore',
        'x-select'       => 'select',   // react-select
    ],

    // Attributes whose value is the help text of a field.
    'help_attributes' => ['data-help', 'data-ayuda'],

    // React screens: draw the components a view's scripts mount, and follow each button's handler.
    'scripts' => ['enabled' => true, 'max_depth' => 16, 'handler_depth' => 4, 'memory_budget' => 3_000_000],
],
```

A React screen is read when the view, a view it includes or its layout loads the entry
(`@vite('resources/js/app.jsx')`) and the entry mounts on an element that view has
(`createRoot(document.getElementById('orders')).render(<Orders />)`). What a button's handler
sends is a `submits_to` edge with `via: script`; what it only may send (after a state change an
effect watches, through a custom hook, a callback given to a call it does not know, one of several
values) says `possible: true`, and the skeleton lists it apart as `possible_routes`. What a handler
leaves unknown is in the action's `limits`. A condition a piece of the screen shows under is kept
as written (`shown_when`), never evaluated. TypeScript and Vue entries, and a component of the
project that is not found, are named as limits of the screen.

A field's label is what the page ties to it: `<label for>`, a wrapping `<label>`, `aria-label`, a
component's `label="..."` or `:label="__('...')"`. A label that is only close to the field is
reported as `label_candidate` and not used, so the fix for a screen that reports one is on the
screen: give the label a `for`.

To give a control an explanation the reader cannot deduce, write it on the control:

```blade
<input name="cost_mode" data-help="{{ __('stock.cost_mode_help') }}">
```

```bash
php artisan mapin:skeleton orders.create                 # a summary
php artisan mapin:skeleton orders.create --json          # the whole document
php artisan mapin:skeleton orders.create --json --locale=es
```

The skeleton is deterministic, so two runs on the same graph give the same bytes, and its
`fingerprint` changes when, and only when, what a user sees on the screen changes (per section:
`screen`, `access`, `fields`, `actions`, `connections`). Moving a field into another partial does
not change it.
