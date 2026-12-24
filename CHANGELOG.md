# Changelog

All notable changes to this project are documented here. Format loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

Needs one `mapin:build --full`: `via`, `columns`, `hooks`, the guards and `when_more` are written
by the build, and a graph built before keeps reading the way it did (SPEC.md section 4.8).
The columns of a `DB::table()` write, the connections of queries and models and the pivot of a many-to-many need it too, and
until it runs every answer and `mapin:doctor` say so in words (`full_build` in the `graph` block).
The schema version does not change (SPEC.md section 5).

### Added

- A `DB::table()` write names its columns (SPEC.md section 4.8): the keys of its literal arrays, both arrays of `updateOrInsert()`, the column of `increment()`; a variable array, a spread or a key made at run time says `columns_unknown` instead of guessing. `DB::connection('name')->table('x')` is read like `DB::table()`, with its `connection` (`connection_unknown` when the name is made at run time), and a model's literal `$connection` is kept in the graph.
- `journey` crosses a table with its models (SPEC.md section 4.11): the screens that read a model count for a `DB::table()` write on its table, and the queries on a table count for a write of its model, only on the same connection (the model's own, a trait's or a parent's). Two models on one table both count and the group says so (`models`); a model whose connection is decided in `getConnectionName()`, is no literal or comes from a parent outside the graph is not crossed and the group says why, and a write on a connection made at run time counts no screen.
- A pivot write says its pivot (SPEC.md sections 4.8 and 4.11): `related`, `pivot_table` (the literal second argument of `belongsToMany()`, Laravel's convention, the table of a pivot model, or `pivot_table_unknown`) and `pivot_columns` (`pivot_columns_unknown` when the ids or attributes come in a variable), and `journey` gives the pivot a group of its own next to the owner's: the screens that load the relation from either model or reach a call to it (also through a method of the model that wraps it), and the queries on the pivot table on the connection of its rows (not guessed when the two models are on different connections, nor for a table named after a database). A relation method that builds the relation into a variable and returns it is read as the relation.
- A graph that lacks what a full build of this version writes says so in every answer (`graph.full_build`, with `missing` and the words of what it goes without), first in the text of `mapin:effects` and `mapin:journey`, and as a `full_build_features` warning in `mapin:doctor` (`BuildFeatures`).
- `mapin:journey` and the `journey` tool (SPEC.md section 4.11): one click from start to end. From a route, a button of a screen (`action:...`, with the verb its form or call says) or a screen (`screen:...`, which lists its actions that send something): the requests it sends, every way out of the handler with where the user lands and the messages they read (a flash with every redirect after it, the same way out under two conditions as two rows, a JSON answer and a redirect both when the handler chooses by `expectsJson()`), each place it writes with its columns and condition and what ran it (`by`: handler, hook, observer, listener), the hooks, observers, events, jobs, mails and notifications it wakes with what each writes and the trigger it runs inside, and `seen_in`: for each model written, the screens that read it within `read_depth` calls (3), or whose handler reads another model and names its relation to this one (`$bin->moves`, `with('moves')`), ordered by where the journey lands, those that show more distinctive columns it writes, fewer calls, the same module and the route name, each with the way it reads it; 5 per model the journey writes and 3 per model only a hook writes, past that only the screens that show a distinctive column up to 20 per model, 30 more by name and the rest counted by module, and what reads the model without being a screen counted by kind (command, job, listener, route, service). A column is distinctive when few models have one with its name: the cut is the 90th percentile of how many models have each column name, with each model's `$fillable` read when the journey runs and the casts and docblock the graph keeps (a model with no `$fillable`, or whose file changed since the build, says so). A GET that is no screen goes up to the screens that ask for it. `mapin.journey` sets the caps (`limit`, `hook_limit`, `column_limit`, `more_names`) and the read depth.
- `effects` has a trace mode, for `journey`: each effect says what ran it and the methods on the way, a write in a service the handler reaches by more than one way is one row per way (`from`, up to 20, then a limit `ways`), each with only its own conditions, and what is woken from two places is two effects. Without it the answer is the same as before.
- The standalone host (`host/`, docs/HOST.md): runs every Mapin command, the MCP server included, on a project without booting it, from a Docker image (`host/Dockerfile`, `host/bin/mapin-docker`) or a plain `composer install -d host`. It reads nothing of the project but its files, and keeps its settings in a `mapin.json` at the project root.
- `config('mapin.boot')`: `false` makes every build unbooted, as `--no-boot` does, and tells `mapin:doctor` and the MCP instructions so.
- JavaScript and TypeScript symbols (SPEC.md section 4.9): each module's functions, classes and methods become nodes (`function:src/db.js#query`, `method:src/queue.ts#Queue::add`), with `declares`, `imports`, `exports`, `extends`, `calls` and `instantiates` edges resolved across files the way PHP calls are: by imported name, a member of a required module, a default import of CommonJS, a barrel's `export *` or `export { x } from`, `this`, `super` and an inherited method, on the same resolution and confidence scale. What should resolve and does not (a missing module, an export or method that is not there, a specifier only known at runtime) is an unresolved row; a package, a global or a module that builds its exports at runtime says nothing. A change in a module re-resolves what reads it. A call to a member the class keeps in a field (`this.onTick = onTick`, then `this.onTick()`) is not reported as a missing method. Parsed with `mck89/peast`; TypeScript once Node 22.13+ removes its types (`mapin.node`, `MAPIN_NODE`), and the standalone host's image carries a pinned Node 22 for that. `.mjs`, `.cjs`, `.mts` and `.cts` files are read now too.
- Express routes (SPEC.md section 4.10): the routes of a Node API written with Express become route nodes (`route:GET /api/staff/:id`), put together across the routers an app mounts (by import, by a `require()` in place, as a property of a module) with the middleware in front of each one in the order Express runs it, scoped to the path it was registered under. Each route points at the function it runs: one written in place becomes a function node of its own, a wrapper such as `wrap(fn)` is followed to `fn`, and a function that builds the handler is the target at a lower confidence. A middleware that is a call to a check declared in `mapin.authorization.calls` (`requireRight('manage_staff')`), also through a constant, is a check of the route, and `access` and `route` report it. Arrays of middleware are flattened, also one a constant of the module holds, given as it is or spread; a spread of anything else is an unresolved row of kind `uses_middleware`. A route under a top-level `if` keeps the condition in `when`, and a check under one is weak. `mapin.routes` declares the routes the code does not register with Express. A registration inside a function, a callback or a loop, or on a router a function makes, is an unresolved row of kind `registers` with its line, never a route left out without a trace; so is a path only known at runtime or a handler that is not there.
- `mapin.json` reads `authorization` and `routes` (docs/HOST.md).
- A client made with `axios.create({ baseURL })` puts its base in front of every relative URL it calls, also when the base is an env var with a literal to fall back on (`import.meta.env.VITE_API || '/api'`). `RouteShape` reads Express parameters (`:id`, `:id?`, `:id(\d+)`) as parameters.
- Screens a React script draws (SPEC.md section 4.4.1): the script entries a view, its includes or its layout load are parsed, their `createRoot(...).render(<X/>)`, `hydrateRoot` and `ReactDOM.render` mounts are drawn under the element of the screen they mount on, and the drawn JSX is read like markup, so a React screen has fields, buttons, sections and labels where it had none. Child components are followed to their files with the props passed to them, spreads included (`{...props}`, `{...rest}`, an object literal; a spread it cannot read leaves the other props unknown, not absent), through `memo`, `forwardRef`, `lazy(() => import())`, a `const` holding JSX, JSX in `useMemo()` or a `useCallback()` helper, a `let` given its JSX in an `if` chain (each value under its own condition) and a class `render()`; `cond && <X/>`, ternaries and `.map()` are drawn once, with the condition kept as source text (`shown_when` in the skeleton). Each root is mounted on the element its own block names. A clickable row or box is an action (`kind: clickable`); a backdrop, a resize handle and a handler that only stops the event are not. A component from a package is read through `mapin.functional.components` (`'x-select' => 'select'`); one of the project that is not found is a limit that says why. `mapin.functional.scripts` turns it off, caps its depth and bounds its memory (`memory_budget`).
- What a React button does: each handler is followed through the component's functions, the props a parent passed, imported functions, object methods and functions passed by name to `then`, `setTimeout` and the like, up to `handler_depth` calls (a function walked again when a later way to it is surer), to the requests the JavaScript extractor matched, with literal arguments bound to parameters and, for a parameter the callee puts in front of a URL, every path a name may hold. Each route is a `submits_to` edge with `via: script` and its `chain`; what is reached only through a state an effect watches, a custom hook, a callback given to an unknown call, or one value of several (a reassigned `let` included) is `possible: true` with `how`, listed apart in the skeleton as `possible_routes`, and an `on_save` entry reached only that way says `possible: true`. Where a handler sends the browser is `navigates_to`. A TypeScript or Vue entry, a module that does not parse and a component not found are limits of the screen; a handler not found, a URL whose prefix is never known and a call left past the depth cap are `limits` of the action.
- A request whose URL starts with a value the file does not know (`` `${apiPrefix}/orders` ``, `provider.ordersUrl`) is kept on the file node as `js.prefixed_requests`, for a caller that knows the value. A graph built by an earlier version gets them on its JavaScript files with one `--full`.
- Tests (`*.test.*`, `*.spec.*`, `test/`, `tests/`, `__tests__/` ...) are marked, and `callers` and `impact` leave them out unless `--include-tests` (`include_tests` over MCP) asks for them. `impact` has a `functions` group, and on a JS file it starts from what the file declares, so it lists who calls into the module and not only who imports it.
- `effects` follows a model's hooks: `static::created(...)` and the other model events in a
  model's `boot()` or `booted()`, a trait's `boot{Trait}()`, a parent's `booted()` (what it
  registers with `static::`), or `Order::created(...)` anywhere. Only the lines of the hook are
  read, not the whole method, and its closure's first parameter is the model, so what the hook
  calls on it resolves. New `hooks` list, `hooks` edges in the graph, and the events of a
  `$dispatchesEvents` (a `dispatches` edge from the model) with their sync listeners.
- `effects` lists the `columns` a write names: the keys of its literal array, the column of an
  `increment()`, and for `save()` and `update()` the columns set on the same model before it in
  the method.
- `effects` follows calls at confidence 0.7 or more, not only at 0.8: a call on a model that a
  relation or a query returns (`$entry->account->stampLastEntry()`), or on a variable assigned
  from one (`$account = Account::where(...)->first(); $account->close()`). A model's hooks and most
  of the writes a handler starts go this way. `mapin.effects.min_confidence` sets the bar.
- `effects` says what it did not follow in `limits`: a hook, observer or listener reached again
  from inside itself (a cycle, read once), also when the cycle closes through a method read
  before by another way (the hook calls back the service method that saved), and what the depth
  left out.
- A screen's `on_save` lists the hooks each save runs, as which event of which model
  (`{model, event}`, up to 8 with `hooks_total`), and what the walk did not follow (`limits`:
  `calls_not_followed: true` when calls past the depth were left, so a new call down there does not
  move the fingerprint; `mapin:effects` has the count; and the counts `not_followed` and `cycles`).
  A sheet of a screen that gets them sees its fingerprint change once.
- `mapin:effects` without `--json` prints the hooks, each write's columns and `(quiet)`, the
  conditions an effect lost (`(+1 branch, +2 checks not shown)`) and the limits, not only the JSON
  does.

### Changed

- An HTTP call in a JS test file is no longer a `requests` edge of the application. Which files are
  tests is one list, `mapin.js.test_files`, the same one that marks their nodes `test` (so callers
  and impact leave them out): there is no second, fixed list for the mark. An entry ending in `/`
  is a folder of exactly that name at any depth (`test/` takes `app/test/`, not `latest/` or
  `contest/`); any other is an `fnmatch` pattern. By default `*.test.*`, `*.spec.*`, `__tests__/`,
  `__mocks__/`, `test/`, `tests/`, `spec/` and `e2e/`; an empty list makes no file a test. Needs one
  `--full` (SPEC.md sections 4.7 and 4.9).
- `effects` and the skeleton's `on_save` look 5 calls away from the handler by default, not 3
  (`mapin.effects.depth`): at 3, what the hooks of a write and the services they call write was
  cut off (the fee entry a saved entry's hook adds, for one). It costs about the same time per
  route; the answer is longer.
- The skeleton's `on_save` keeps in `when` only the branches an effect is on, for every kind of
  effect, and counts the guards before it in `when_more_guards`: the checks every save passes
  doubled the section without saying when a write runs. An effect with no `when` but a count runs
  after those checks, not always; the text outputs say `after 2 checks`, and only an effect with
  nothing left out says `always`. The summary of `mapin:skeleton` prints the writes, redirects and
  messages of each save route. `mapin:effects` keeps the guards (SPEC.md section 4.8).

### Fixed

- A name a docblock declares with `@template` was read as a class: `@return TValue|null` on a
  collection's `first()` became a class `Illuminate\Support\TValue` that does not exist, and a
  write on the result (`$items->first()->update(...)`) hung from it, neither in `mapin:effects` nor
  among the unresolved. A template name of the class (in all its methods and properties) or of the
  method, function or closure (only there) is no class now, even when a class imported with `use`
  has the same name; a type made only of templates gives no type, so the call is unresolved.
  Needs one `--full` (SPEC.md section 4.1).
- A view that names a script only in a comment (`{{-- drawn by OrderList.jsx --}}`, `// as in OrderList.jsx`) no longer gets the limit "the view loads OrderList.jsx: what that script draws is not read", nor that script's screen drawn into it.
- A screen's `connections` missed every plain link of its Blade views (`<a href="{{ route('orders.index') }}">`): the link is stored from the view's file node and the skeleton looked for it from the view node, so `links_to` and `reached_from` only had the screens a button or a form goes to. They have the links too now, as SPEC.md section 4.5 says. Each skeleton with such a link gets a new fingerprint.
- `mapin:install-hooks` run in a linked worktree wrote its hooks to `.git/worktrees/<name>/hooks`, which git never runs, so the graph silently stopped updating. It now asks git where the hooks go (`--git-path hooks`), which also follows `core.hooksPath`.
- A JS call to a literal URL with an id in it (`axios.delete('/books/5')`) matched no route, since a
  literal segment never stood for a parameter. It now matches the route that takes it as a
  parameter (`DELETE /books/{book}`), by verb first and then the route with the most literal
  segments; a route at the URL as it is always wins, a route made only of parameters
  (`/{slug}`) is never matched this way, and a last segment that ends like a file name
  (`/books/logo.png`) is only taken by a route that writes the extension (SPEC.md section 4.7). A graph built before gets the new
  `requests` edges with one `--full`.
- A write fires the model's hooks and wakes its observers only when Laravel fires the event:
  `increment()` on a model fires updating and updated, not saving or saved; a relation's
  `update()` or `delete()`, `Order::increment()`, `insert()` and `upsert()` go through a query and
  fire nothing; a `...Quietly()` write and anything inside `withoutEvents()` fire nothing
  (`quiet: true`). The build records how each write's receiver was typed (`via`).
- What runs after an `if` that always leaves (`return`, `throw`, `exit`, `abort()`, `continue`,
  `break`) carries the negated condition instead of reading as "always": the rest of
  `if ($transfer) { ...; return; }` runs under `else $transfer`, and after `if (! $order) return;`
  under `if $order`, also when the `if` has an `else` that does not leave. So does what runs after
  `abort_if($x, 403)` or `throw_if()` (`else $x`) and `abort_unless()` or `throw_unless()`
  (`if $x`). These conditions are marked `guard: true` and are the first to go when an edge or an
  effect has more than it shows, so the branch a write is on stays.
- Effects are ordered, and the place kept for each is picked, by the conditions that are no guard
  first, then how far from the handler, then the guards. Before, every condition counted the same:
  the main write of a route behind two checks went after one inside an `if`, and a place inside an
  `if` could be kept over one that runs whenever the checks pass.
- An edge or a method fact with more than three conditions cut the rest without a word, and cut a
  branch to make room. It keeps up to four branches now (a branch goes only when there are more),
  and says what it cut apart: `when_more` is how many branches, as in 0.7 where every condition
  was one, and `when_more_guards` how many guards. An effect's pair adds those of every edge on the
  way, so "it may be on a branch not shown" no longer reads like "it passed more checks".
- `push()` on a collection was listed as a write of the model; a collection has no write of its
  own.
- The columns of a `fill([...])` chained before a `save()` no longer pass to a later `update()` of
  the same model, and what a closure sets on its parameter no longer shows up in another closure's
  save with a parameter of the same name.
- `incrementEachQuietly()` and `decrementEachQuietly()` are quiet writes.
- A method with no return type that returns a chain on another method of the object
  (`return $this->items()->whereNull('closed_at');`) was untyped, and so was what it returned: a
  `foreach` over `$order->openItems()->get()` did not know its item. It is read now as that chain,
  helpers of helpers too; one that may also return something else stays untyped. A variable passed
  to a parameter taken by reference with a declared type (`?Request &$request`) has that type after
  the call.
- A query chain of more than nine calls (`Order::where(...)` with a few `where()`, two `orderBy()`,
  `lockForUpdate()` and `get()`) was not typed: the reading of an expression stopped at nine
  steps. A write on the item of a `foreach` over it was an unresolved call. The cap is 64 now and
  a chain is typed whole.
- A write through a query and the same write on the model were one entry, so the place kept
  decided whether it read `mass` and fired its events or not, and the other was hidden. A write
  through a query (`mass`) and a quiet one are entries of their own now.

## [0.7.1] - 2026-12-22

### Fixed

- A project file that makes a Closure out of a method, a static method or a function
  (first-class callable syntax, `$this->present(...)`, `self::compare(...)`, `strlen(...)`) or uses
  partial application (`$this->pad(?, 2)`) no longer stops the whole build with an
  `AssertionError` or an "Undefined property" error. The reference stays, as a `calls` edge with
  `callable: true` that `callers` and `impact` follow, and nothing the call would do is read where
  the Closure is made: no redirect, message, abort, access check, table, event, job, observer,
  listener or container resolution, and no write or outbound call in `effects`. A variable holding
  the Closure is not typed as what the method returns (SPEC.md sections 1.35 and 4.1 rule 13).

### Changed

- A visitor that fails on one file stops reading that file and becomes a build warning
  (`path:line: Visitor stopped and the rest of the file was not read (...)`) instead of stopping
  the build. A file whose declarations could not be read is left out like one that does not parse;
  one whose method facts or references could not be read keeps what was read before the failure.

## [0.7.0] - 2026-12-18

### Added

- A button or link with no destination of its own goes to the routes its script is told to send it
  to, when they are written in a data attribute whose name has `url`, `href`, `action`, `route` or
  `endpoint` in it (`data-url`, `data-url-prices`, `data-href`, `data-confirm-url` ...) and the
  value is built with `route()` or `url()` (SPEC.md section 4.4). Every attribute counts, and both
  branches of a ternary; the verb comes from `data-method`, and is unknown otherwise. The edge says
  `via: data` and the attribute. A skeleton action that goes to more than one route lists them in
  `routes`, and `on_save` follows each. It is read on the next build, incremental or not. On a real
  ERP, 115 actions gained their route and none changed it; on Bagisto, which writes no such
  attribute, nothing changed.

### Fixed

- A tool called without one of its required arguments (or with it null or blank) answered with a
  PHP warning, `Undefined array key "route"`, which named the key but not what to send. It is now
  turned down before it runs, with a message that names each missing argument, what it is, and how
  to send it: an MCP tool error with an example of the arguments, or exit 1 on `mapin:query` with
  the `--arg` to add. Both go through one class, so they fill in the same defaults and turn down the
  same calls (SPEC.md section 6.1).

## [0.6.0] - 2026-12-16

Upgrading: run `mapin:build --full` once, so every JS file is read again with the new rules,
every edge stores the conditions it runs under and the whole chain of its line, every
`DB::table()` write says what it writes, every redirect to a named route is a link, and every
project method stores the messages and redirects it answers with; an incremental build only does
this for the files it parses again.

### Added

- A JS call whose URL the file builds itself reaches its route (SPEC.md section 4.7): a template
  literal (`` `/admin/books/${id}` ``), a `+` chain, and a constant of the same file, alone or at
  the start of either (`` `${BASE}/books` ``). Each runtime part is matched as a route parameter,
  by the route's shape and the verb, and never stands for a literal segment. The query string is
  left out, also from a literal URL, which matched nothing before when it had one.
- Calls on a client made with `axios.create()` are read like `axios` itself: one declared in the
  file, or imported by name from a project file that exports it, also through a re-export.
- When the URL and the verb are each a ternary on the same condition (create or update in one
  call), each branch keeps its own verb. A POST whose body sets `_method` takes that verb, as
  Laravel's method spoofing does.
- The `requests` edge meta keeps `source`, the URL argument as written, when it was not a plain
  literal.

  On a real app, the JS calls linked to a route went from 73 to 197, in 41 files instead of 21,
  none lost; a screen drawn by one React component went from 2 of its 11 calls to all 11.
- `mapin:effects <route>` and the MCP tool `effects` (SPEC.md section 4.8): what a route does when it
  runs. The models and tables it writes (through a query or one by one, through a relation, on a
  pivot), the events it dispatches with their listeners (a sync one is followed), the jobs, the
  observers its writes wake (followed), the mails, notifications and outbound HTTP calls, where it
  redirects, and the messages the user reads after it (flash messages, `withErrors()`, the message
  and status of a JSON answer, `abort()`), translated with the application's translator. Each one
  says the conditions it runs under (`if`, `else`, `case`, `catch`, `loop`), outermost first, where
  it is written and how many calls away from the handler. It walks 3 calls deep by default
  (`mapin.effects.depth`); what always runs comes first. On a real ERP, 89% of the 1,149 routes that
  change data show a write, an event, a job, a mail or an HTTP call, and a route takes 1.8 ms at the
  p90.
- A screen's skeleton has an `on_save` section (SPEC.md section 4.5): for each route that changes
  data and that one of its actions goes to, what that route does, without file, line or method, at
  most `mapin.effects.listed` (8) of each kind with the total. The skeleton's `schema_version` is 2
  and its fingerprint has an `on_save` section.
- Edges that run under a condition carry it in `when` (`calls`, `instantiates`, `resolves`,
  `dispatches`, `touches_table`, `links_route`). A `calls` edge says, in `on`, when its receiver was
  a query, a collection or a relation.
- `dispatch()` and `dispatch_sync()` are read as dispatches, like `event()`.

### Fixed

- A `fetch` whose options held a call inside a call (`body: JSON.stringify(f(x))`) was not found at
  all: the arguments are now read with strings, template literals, regex literals and comments
  skipped, instead of a pattern that allowed one level of parentheses.
- A `method` that is not a literal (`{ method }`, `{ method: verb }`) or options the file does not
  spell out made the call a GET, which could link a PUT to the GET route of the same URL. The verb
  is now read from a constant of the file when there is one, and is unknown otherwise: the call
  matches by URL alone, or is listed as unresolved with every candidate.
- A chain on one line, such as `X::where()->update()`, kept only the last call the store received,
  so the write was lost. A `calls` edge now keeps every member of its line in `members`, in order.
  On a real ERP, 14,085 edges.
- `DB::table('x')->update()` (and `insert`, `delete`, `upsert`, `increment` ...) was recorded as a
  `query`: `touches_table` now says the write in `op`.
- `redirect()->route('x')`, `Redirect::route('x')` and `->to(route('x'))` on a redirector were a call
  to the redirector and not a link to the route: they are `links_route` edges now, with
  `redirect: true`, like `to_route()`. On a real ERP, 645 new links.

## [0.5.0] - 2026-12-16

Upgrading: run `mapin:build --full` once, so every project class stores its constants and the
full names of its traits, and every call on the logged-in user reaches the user model; an
incremental build only does this for the files it parses again.

### Added

- An ability written as a constant of another class is read (SPEC.md section 4.6): `Roles::ADMIN`,
  an array of them with `self::` inside, an inherited one (traits, parent, interfaces),
  `Ability::Export->value` and the backed enum case alone, and `array_merge()` or a concatenation
  of those. Only `self::` and `static::` of the same class were read before. Every project class
  keeps the constants it builds from strings in its node meta (`constants`), so this works on an
  incremental build too, and an access edge records the classes it read, so changing a constant
  reads its callers again. On a real app, the checks left dynamic went from 50 places in the code
  to 7 (all of them variables), and the role checks read on routes from 106 to 507. A vendor
  class's constants are not kept, and a pure enum case has no value: both stay dynamic.
- The access analysis reads the controller's constructor (SPEC.md section 4.6). The checks inside a
  closure given to `$this->middleware()`, and what the closure calls, count for the methods its
  `only` and `except` leave in (`via: controller`, `controller_hop_N`); before, the closure was only
  listed as a dynamic check and its routes showed no control. A check written in the constructor
  itself counts for every route of the controller when the constructor runs after the route's
  middleware: the controller has no `getMiddleware()` (the Laravel 11 skeleton) or implements
  `HasMiddleware`. A controller that extends `Illuminate\Routing\Controller` is built before the
  middleware, to ask it for its own, with no user yet, so a check written there is not counted.
  A closure middleware is no longer listed as a dynamic check. On a real app, six routes that
  showed no control now show the check of their controller's closure middleware.
- The logged-in user is typed as the app's user model (SPEC.md section 3.3): `auth()->user()`,
  `Auth::user()` and `$request->user()` return the `Authenticatable` contract or nothing typed,
  so a call to one of the model's own methods on them stopped at the contract and reached no
  method. Now it reaches the method of the user model of the guard the code names (none: the
  default one), read from the booted app's `auth` config, with the new resolution `auth_user` at
  confidence 0.8. Without a boot, `App\Models\User` when the project declares it, at 0.6. These
  calls count in `callers` and `impact`, and the access analysis follows them. The request a
  closure middleware receives untyped is typed as the request. On a real app, the calls that
  stopped at the contract went from 1,334 to 1, and the unresolved list shrank by 63. On Bagisto,
  with two guards and two user models, its 2 method calls on the admin guard's user reach the admin
  model; the rest read properties.

### Fixed

- A role or permission check that only decides what a helper answers (`if ($user->hasRole('admin'))
  { return true; }` in a method that returns a value) counted as protection of every route that
  called the helper, even when the route only stored the answer to show or hide something. It now
  takes the gate of the call that reached the helper, like a check whose result the helper returns
  directly (SPEC.md section 4.6). A branch that aborts or throws still counts where it is written.
  On a real app, once the logged-in user was typed, a public route showed the role check of a
  helper whose answer it only used to hide some figures. With this rule, at `handler_depth` 2, six
  routes lost a control that was not one (the role checks only chose where to redirect, or which
  lists to show), and the routes of a controller with a closure middleware show its check instead
  of the branches of the helper that picked the redirect.
- A call assigned inside a condition, `if ($denied = $this->rejection()) { return $denied; }`, was
  read as a stored value, so the checks of the helper it called were weak. It is now the
  condition's `branch`.

- A check two helpers away was weak when the first helper was called as a statement: with
  `$this->authorizeX()` in the handler, and `abort_if(! $this->mayX(), 403)` inside it, what
  `mayX()` returns was read as a value only. A call made inside `abort_if()` stops the request
  however its caller was reached, so it now keeps `strict`. On a real app at `handler_depth` 2,
  37 routes have a check that went from weak to blocking.
- The walk from a handler went into the body of a declared check (`hasModuleAccess()` on the user,
  an overridden `can()`) and reported what it does inside as more checks of the route, such as a
  role it compares on the way. A declared check is read where it is called; its body is
  no longer walked. On the same app at depth 2, this removes 30 controls on 5 routes, and one
  route that counted as protected only through them now shows unprotected: its own check is a
  value.
- A trait was recorded with its name as written in the class (`use GuardsShelves;`), not its full
  name, since the first version: the declaration pass read it before the name resolver reached it.
  An imported trait, the usual case, matched no class, so there was no `uses_trait` edge, a call
  to one of its methods resolved to the class that uses it instead of the method (and the access
  analysis never followed it), and its properties, its constants and `SoftDeletes` were not found
  through it. Only a trait written with its full name worked. On a real app, the `uses_trait`
  edges went from 80 to 1,053, about 1,200 calls now reach the trait method, and the unresolved
  references went down by 580. A group import (`use App\Traits\{A, B};`) is now read too, for
  every name the declaration pass resolves on its own.
- A declared array's `files` could be read from outside the project through a link inside it: the
  globs refused `..` and absolute paths, but a symlink under the project root pointing elsewhere was
  followed. A file is now read only when its real path is inside the project.

## [0.4.0] - 2026-12-16

Upgrading: run `mapin:build --full` once. Views are now named with their namespace (`admin::x`) and
method and function nodes gain their line, which an incremental build only fills for files it parses again.

### Added

- Access controls (SPEC.md sections 3, 4.6 and 6.1): every way a Laravel application decides who may
  do what, read for every route and not only for GET screens. New node type `role` and new edges
  `checks_permission`, `checks_role`, `requires_role` and `defines_permission`. Reads `authorize()`,
  `Gate::*`, `Gate::define`, `->can()` and `->cannot()`, Spatie permission and role methods, `@can`,
  `@cannot`, `@canany` and `@role` in Blade, `can:`, `role:` and `permission:` middleware, and
  `$this->middleware()` in controller constructors. A host declares its own helpers in
  `mapin.authorization.calls`.
- Per route analysis: the handler plus `handler_depth` hops, the controller's middleware (with `only`
  and `except`) and the route's middleware, each control with its mechanism, how strict it is
  (`strict`, `branch`, `value`) and where it is. A check that only returns a value is reported as
  weak and not counted as protection. Middleware is classified by `authentication_middleware` and
  `access_middleware`; the rest is reported as unclassified.
- `mapin:access` and the MCP tool `access`: one route, or the routes without protection, writes only,
  by prefix, as table, JSON or CSV. `mapin:stats` reports roles and the access summary.

- The functional layer, stage 2 (SPEC.md sections 3, 4.4, 4.5 and 1.31): the fields and actions of
  every screen. New node types `field` and `action` and new edges `has_field`, `has_action` and
  `submits_to`. Read from the Blade source of the screen's view and of every view it includes
  (`@include` and its variants, with the literals of the data array bound to the included view's
  variables), without compiling or running anything. Covers native inputs, selects, textareas,
  radio groups, buttons and button-like links, forms (with a `@method` verb), and Blade components
  by the name they carry (`<x-input>`, `<x-form.select>`, a `control` inside a `control-group`);
  more components are declared in `functional.components`.
- Labels are only what the page ties to the field (`for`, wrapping label, `aria-label`, a component's
  `label`, a label component in its group, a fieldset's `legend`); a label that is merely nearby is
  reported as `label_candidate` and never used. Translation keys in labels, placeholders, help and
  sections are resolved with the host's translator, or from `lang/` when nothing is booted, and
  kept as a template so they can be shown in another language later. A key that looks like a key
  and is not found is reported, not shown as a label.
- `data-help` (and `data-ayuda`, configurable in `functional.help_attributes`) on a control is its
  help text.
- `mapin:skeleton` and the MCP tool `skeleton`: everything the graph knows about a screen in one
  deterministic document (menu paths, access, forms, fields, actions and their routes, neighbouring
  screens, the limits of what was read) with a fingerprint, for the whole and per section. Takes
  `--locale` to render translation keys in another language without a build. Calls no model.
- `mapin:stats` reports screens with fields, fields with a label and actions going to a known route.
- `auto_paths` (on by default): `mapin:build` also indexes the code the application declares as its
  own, the root composer.json `autoload` (psr-4, psr-0, classmap, files; never `autoload-dev`,
  `vendor/`, `database/` or `tests/`) and every directory inside the project it loads views from.
  An app with its modules in `packages/` had 37 of its 3,417 files indexed, without a word.
  `--paths` and `auto_paths => false` keep indexing exactly the configured paths.
- Declared arrays (SPEC.md section 4.3): a menu, an ACL, a module or role map the application
  already declares as an array is read through a short mapping in `mapin.functional.declared_menus`
  and `mapin.functional.declared_access`, with no provider class to write. The array comes from the
  booted config key, which also holds what several packages merged into it, or else from the files
  the mapping names, read as literal arrays without running them (`__('key')` is read as its key, any
  other call as nothing). The hierarchy comes from nesting, a parent field or the dotted key; labels
  are translated. An access entry counts only on a route that runs the middleware that enforces it
  (`when_middleware`), and that middleware is reported as handled. A mapping turns its reader on
  (`DeclaredMenuProvider`, `DeclaredAccessProvider`). On an e-commerce app with a menu and an ACL
  in config, two mappings gave it a menu and the permission of almost every admin screen.
- `PermissionRef` takes an optional `label` and `parent` (added at the end of the constructor, so a
  provider written for the current one keeps working). They are stored in the permission node's meta,
  and a `child_of` edge joins a permission to its parent when both are in the graph.

- The field reader reads forms written inside a `<script>` that holds a template: Vue's
  `text/x-template`, `text/html`, Handlebars, Mustache and the like. A framework renders them into
  the page, and an open-source shop wrote 77% of its form controls that way: its fields went from
  220 to 847 and its create and edit screens with fields from 27 of 43 to 43 of 43. A script the
  browser runs, or one holding JSON, is still not read.

### Changed

- `clearFunctionalData()` no longer deletes `module`, `permission` and `role` nodes, which also come from code; it deletes screens, menu items, fields and actions and the route-level access edges, and unused access nodes are dropped after the layer writes.
- `functional.locale`, `functional.components` and `functional.help_attributes` in `config/mapin.php`.
  No schema change: a graph from 0.3.0 gets the new nodes on the next build, incremental included.
- `mapin:build --full` is faster, with the same graph, and the more Markdown an app has the more it
  gains: a real app of 6,180 files went from 846 s to 50 s, an open-source one of 5,437 files with
  little documentation from 53 s to 31 s. Nodes, edges and unresolved rows came out identical. Two things took the time: every file row was its own commit
  (one fsync per file, 31 to 41% of a build), and every capitalised word in Markdown prose ran a
  `LIKE '%word%'` over all class nodes to look for a class mention. File rows now go in one
  transaction, and class and route lookups for mentions are read once per build.
- A Blade file under a directory registered with `loadViewsFrom($path, 'admin')` is now the view
  `admin::...`, the name the code renders it by, instead of a name made of its path. Before, a
  controller rendering `admin::catalog.index` reached a view with no file and the screen had no
  title or fields. The deepest registered directory decides, so `resources/views/vendor/admin`
  overrides also get `admin::`. Run `mapin:build --full` after upgrading: an incremental build only
  renames the files it parses again.

### Fixed

- A mention that starts with `//` no longer links to a route. A commented-out line quoted in a doc
  (`//`) became a mention of the home route, and the host of a URL (`http://login...`) one of
  `/login`: on a real app, 4 false `documents` edges. `findRoutesByUri()` answers nothing for it
  either, so a protocol-relative URL in JS is not taken for a route.
- A controller whose constructor fails took the whole build down. To read the middleware a
  constructor declares, Laravel builds the controller, and one that reads a setting from an empty
  database throws (`php artisan route:list` fails the same way). Each route is now read on its
  own: a failure keeps the middleware declared on the route, marks the route
  `middleware_incomplete`, and leaves one warning per controller with the error (database errors
  without their SQL and bindings) and what to do about it.

- A view rendered from PHP lost the file that declares it. Resolving `view('x')` created the view
  node as a bare reference and overwrote the existing one, file included, so 508 of 927 views of a
  real app had no file and the functional layer could not read their titles. Referenced nodes
  (views, tables, external classes) are now only created when missing and never overwrite one.
- An incremental build deleted every link to a route from the files it did not touch. Route nodes
  were dropped and recreated on each booted build, and the cascade took `links_route` (from
  `route()`), `requests` (from JS) and route mentions from Markdown with them. Routes still
  registered now keep their node and its id; only the ones that are gone are removed.
- Method and function nodes had no line: only classes kept the line they are declared on, so a
  lookup of a method answered the file and nothing else. They now carry it, with the same rule as a
  class (the line of the first attribute when there is one), and an incremental build moves it when
  the method moves.

## [0.3.0] - 2026-12-16

### Added

- The functional layer, stage 1 (SPEC.md sections 3, 4.3 and 1.30): what the application shows its
  user, derived from the graph without running the application. New node types `screen`,
  `menu_item`, `module` and `permission`, and new edges `served_by`, `displays`, `opens`,
  `child_of`, `belongs_to_module` and `requires_permission`. A GET route whose handler renders a
  view, directly or through one method it calls (and a `Route::view`), is a screen; its title is
  read from the view (`@section('title')`, `<title>`, the first `<h1>`).
- Two extension points, registered in `config/mapin.php` under `functional`: `MenuProvider` (the
  host hands over its navigation menu as a tree; Mapin ships none, because guessing a menu produces
  one that looks real and is not) and `AccessProvider` (module and permissions of a route; the
  default reads the route's `can:` and Spatie `permission:` middleware). See docs/EXTENDING.md.
- `mapin:screen` and the MCP tool `screen`: the technical sheet of a screen, found by route name,
  URL (with parameters), title, key or menu text (`Purchases > Invoices`). Same contract as the
  rest: `found: false` with labelled suggestions, never a look-alike as the answer, and the `graph`
  staleness block.
- `mapin:stats` reports the functional layer and its coverage: GET routes, screens, how many are in
  the menu and how many have a module or a permission. `impact` groups screens and menu items.
- A route created with `Route::view()` now records its view in the route's meta.

### Changed

- The schema version is now 5. Nothing in the tables changed (node and edge types are plain text),
  but a graph built by an earlier version is rebuilt from scratch on first use, with the build,
  query-miss and warning history kept, as with every version bump. Run `mapin:build --full` after
  upgrading to do it in one controlled step instead of during the next incremental build.

## [0.2.6] - 2026-11-08

### Fixed

- `mapin:build --full` no longer deletes the graph before it knows the build will finish. It builds
  `graph.sqlite.building` next to the live graph and moves it over the live one at the end, so a
  build that throws or runs out of memory leaves the graph it was replacing as it was, and cleans up
  its own file. Before, a `--full` that died left no graph, and took with it the query misses, build
  warnings and build history recorded in it (found when a `--full` of a 5,000-file project ran out
  of memory). The rebuild now carries those three tables across with their ids, so what was already
  exported stays exported. See SPEC.md section 1.28.
- A schema version change no longer drops `builds`, `query_misses` and `build_warnings` either. The
  graph is still rebuilt from scratch; the history is kept.
- `mapin:build --full` needs a fraction of the memory it did. It kept the parsed tree of every PHP
  file and Blade template until the end of the build, about 48 times the size of the source, so a
  5,000-file project did not fit in 1.5 GB. The tree is now parsed again when the resolve pass needs
  it and dropped right after. On a real 5,197-file application the peak went from over 1.5 GB (it
  did not finish) to 236 MB, and on the two subsets that did finish with both versions the graphs
  were identical row by row. See SPEC.md section 1.29.

## [0.2.5] - 2026-11-02

### Added

- `find` now resolves every exact name a thing goes by, not only its key, full name and a class's
  short name: `Class::method` (also `Class@method`), a route name or URI, a middleware alias
  (`module.access` for `module.access:reports`), a trailing run of namespace segments
  (`Api\V1\AuthController`), a leading-backslash FQCN, and an Artisan command name
  (`emails:send`). Every row carries `matched_by` with the rule that found it (`fuzzy` for a
  look-alike). These came out of the query-miss log: 13 of 58 recorded misses had an exact answer
  the graph held under another spelling. A partial URI, a prefix of an alias or a name cut in the
  middle of a namespace segment is still `found: false`. See SPEC.md section 1.26.
- Class nodes record a literal `$signature` in their meta so a command can be found by name. A
  graph built by an earlier version has none until the files change, so run
  `php artisan mapin:build --full` once after upgrading if you want command lookup.
- A Laravel Boost skill, `resources/boost/skills/mapin/SKILL.md`. `php artisan boost:install` picks
  it up from the package by itself and tells the agent when to ask the graph (before editing or
  deleting a symbol, to see who uses it and what breaks) and how to read `found: false`. The README
  has a new "Using Mapin with Laravel Boost" section.
- A `memory_limit` config key (`MAPIN_MEMORY_LIMIT`, default `1G`). See "Fixed" below.
- Laravel 13 is now a regular leg of the CI matrix, with Orchestra Testbench 11.

### Changed

- `mapin:doctor` marks each check `pass`, `fail` or `unknown` (`status` in `--json`, `?` in the
  terminal). `graph_staleness` was `current` whenever git could not be read, because it had
  nothing to compare; it is `unknown` now, with the reason, and does not fail the exit code.
- `unresolved_ratio` counts the project's own files only. On a fresh app the framework made it
  fail the last line of the quick start; the whole-graph figure is still there as `all_files`.
- The MCP `serverInfo.version` is the installed package version instead of `0.0.1`.
- `route` accepts a bare URI (`api/v1/cart`). One method serving it resolves; several return the
  `METHOD /uri` candidates as suggestions instead of picking one.
- Installing is `composer require nexvia-solutions/mapin --dev` and nothing else. The README used
  to tell you to lower `minimum-stability` because `laravel/mcp` had no stable release. It has had
  one since 1.0.0, so that step is gone from both READMEs.
- `laravel/mcp` is now `^1.0` (was `^1.0.0-beta.1`), which no longer allows the beta. The full
  suite passes on 1.0.0 and on the latest 1.1.x.
- `orchestra/testbench` now also allows `^11.0`.

### Removed

- The MCP handshake shim added in 0.2.1 and corrected in 0.2.3 (`LegacyInitialize`, and the
  `boot()` and `validateProtocolMeta()` overrides in `MapinServer`). `laravel/mcp` 1.0.0 answers
  `initialize` and `ping` and accepts requests without a protocol version on its own, so the
  shim did nothing. What a client sees is the same, and the handshake tests stay to catch a future
  `laravel/mcp` release that drops this. See SPEC.md section 1.25.

### Fixed

- Git detection in a linked git worktree. `.git` is a file there, and both the staleness check and
  the build treated that as "not a repository". The build also read `.git/HEAD` by hand, which
  gives nothing once the branch ref is packed; it asks git first now.
- A build warning stayed in the table after its file compiled. `mapin:build` now removes the rows
  of files that were fixed or deleted. A warning fixed before `mapin:warnings` ever exported it
  is not exported.
- `mapin:query` rejected `--json`, the flag the README quick start and the SPEC both show. It is
  accepted now (the output was always JSON).
- `mapin:build` died with a fatal out-of-memory error, exit code 255, on a stock PHP CLI (128M
  `memory_limit`) in any app that indexes `vendor/`, which is every app by default. A fresh Laravel
  skeleton peaks around 490 MB. It went unnoticed because the containers it was developed in set a
  higher limit. The build now raises its own limit to `memory_limit` for that run. It never lowers
  a limit, and inside a container with a hard memory limit it stays under half of it, so a small
  container is not killed by the kernel. Set `MAPIN_MEMORY_LIMIT=null` to leave PHP's limit alone.

## [0.2.4] - 2026-09-10

### Fixed

- `mapin:impact` on a whole class silently returned almost nothing - `found: true` with real doc
  mentions but `routes`/`methods`/`classes` all empty, even for a controller with dozens of real
  routes reaching it. No edge type but `documents` ever points at a class node directly - every
  `routes_to`/`calls`/etc. targets the class's own method nodes - so a class-key query's backward
  walk, seeded only with the class's own id, structurally never reached them. Fixed by seeding the
  walk with the class's id and every method it declares, at the same starting depth. See SPEC.md
  section 1.24.

## [0.2.3] - 2026-09-09

### Fixed

- The MCP `_meta` fix from 0.2.1 (`MapinServer::validateProtocolMeta()`) used `_meta`'s outright
  absence as the "this is a legacy client" signal - wrong, found from a real client session: a
  classic client can carry a non-empty `_meta` for something else entirely (a progress token on a
  `tools/call`), which the old check couldn't distinguish from a modern client actually declaring
  `_meta.protocolVersion`. Every real tool call failed with the same "_meta is missing the required
  protocolVersion member" error the handshake used to fail with, just moved one step later. Fixed
  by checking that specific key's presence instead of `_meta`'s own. See SPEC.md section 1.23.

## [0.2.2] - 2026-09-08

### Added

- `mapin:warnings`: `mapin:misses`'s sibling for the other kind of signal a build already
  produces and used to lose - a file that fails to parse/compile (never aborts the build itself,
  but the warning only ever lived inside that one build's own row in `builds`, easy to miss and
  never deduplicated across however many builds a real file keeps failing on until someone fixes
  it). Keyed by the warning text itself and upserted, not appended, so the same recurring problem
  stays one row (`last_seen_at` moving forward) instead of flooding the table. Same host-project
  export boundary and the same "never write outside storage/, never a network call" discipline as
  `mapin:misses`. See SPEC.md section 1.22.

- `BladeExtractor` is compiler-based now, the design section 4 always described but phase 2 never
  built (regex was "enough to pass every case tested" at the time). The regex scanner survives as
  `DirectiveScanner`, still the structural source (`@include`/`@extends`/component tags - Blade
  compiles these to calls on its own `$__env` runtime variable, not `view()`, so a generic PHP
  reference visitor has nothing to recognize there) and still the documented `--no-boot` fallback.
  What compiling adds: `route()`, `view()`, `app()`, method calls, `new` - anything written as
  literal PHP inside `{{ }}`, `{!! !!}`, or an `@php` block, invisible to regex by construction.
  Closes the real gap disclosed since section 1.8. See SPEC.md section 1.21 for the full write-up,
  including two problems found only by testing against a real application at scale: Blade's own
  compiled runtime calls (`$__env->`, `$attributes->`, `$errors->`, others) would have flooded
  `unresolved` with pure noise without an explicit filter, and `.blade.php` files never had a
  generic `file:` node the way `.php` files do - a pre-existing, previously-disclosed gap that
  silently dropped this extractor's own `Declares` edge and would have dropped every new edge the
  same way; both fixed as part of this change.

## [0.2.1] - 2026-09-08

### Added

- `mapin:install-hooks`: installs `post-commit`/`post-merge` git hooks that rebuild the graph
  incrementally in the background (never blocking the commit/merge itself), closing the gap
  disclosed since the first release - unlike its retired predecessor, this package never rebuilt
  itself automatically. `--command` is configurable rather than hardcoded to a bare `php artisan`
  call, since a real host application may run entirely inside Docker. Never overwrites an existing
  hook wholesale - the installed block is uniquely marked and only that block is touched on
  reinstall. See SPEC.md section 1.16.

### Fixed

- A vendor (non-project) class's own methods - and their return types - were extracted correctly
  but never persisted to `nodes.meta`, and the only mechanism that could rebuild them on an
  incremental build (per-method `method:` nodes) has only ever existed for project classes. In
  practice: after a project's first `--full`, every incremental build silently resolved chained
  calls through vendor code (`redirect()->back()->withInput()`, or any similar chain through any
  vendor method) a little worse than the one before, with no file of the caller's own needing to
  change. Found auditing unresolved calls against a real application - `redirect()`/`back()` alone
  accounted for 3.4% of them. Fixed by persisting a vendor class's own methods (only vendor -
  project classes already get this back for free from their `method:` nodes, so this avoids
  duplicating it there). See SPEC.md section 1.17.

- `SqliteStore::findNodes()`'s own `ORDER BY` compared a short-name search (e.g. `"ServiceOrder"`)
  against a node's full `key` (`"class:App\Models\ServiceOrder"`), which can never match - a
  silent no-op for the single most common way `find()` is actually called. On a real application
  with hundreds of nodes sharing a common substring, the exact node could land outside the
  `LIMIT 25` cut before `Query::exactMatches()` (itself correct) ever got a chance to see it.
  Reported from real use: `mapin:find "ServiceOrder"` answered not-found for a plain Eloquent
  model that genuinely existed, with the graph fully up to date. Fixed by adding two more ranking
  terms mirroring the same rules `exactMatches()` already applies in PHP. See SPEC.md section 1.18.

- `mapin:mcp` never completed a handshake with a classic MCP client (Claude Code's included, per a
  real report) - `laravel/mcp` v1.0.0-beta.1 dropped the `initialize` method entirely in favor of
  MCP 2026-07-28's per-request `_meta.protocolVersion`, an upstream, deliberate BC break
  (github.com/laravel/mcp pull #296), not a Mapin bug. Fixed entirely inside `MapinServer`: a
  registered classic `initialize` handler, plus treating `_meta`'s outright absence on any request
  as the legacy-client signal it actually is, so the rest of a legacy session (`tools/list`,
  `tools/call`, ...) isn't held to a per-request mechanism that protocol never had. The modern
  `2026-07-28` path is untouched - still validated exactly as strictly as before. See SPEC.md
  section 1.19.

- `mapin:doctor`'s `graph_staleness` check reported stale on every graph, including one built the
  same second the check ran - it compared `built_commit` (a 12-char prefix,
  `BuildRunner::currentCommit()`) against `head_commit` (the full 40-char SHA,
  `GitStatus::headCommit()`) with plain `!==`, which can never be equal even for the same commit.
  Fixed with `str_starts_with()`, correct regardless of which length `built_commit` happens to be.
  See SPEC.md section 1.20.

## [0.2.0] - 2026-09-08

### Added

- `mapin:misses`: tracks every query the graph answered with `found: false` (never a merely-empty
  result on a real node - see SPEC.md section 1.15 for how that distinction is preserved) in a new
  local `query_misses` table (schema bump to version 3), and exports what hasn't been exported yet
  to a JSONL file inside the *host* project (default `docs/mapin-misses.jsonl`) so a team can review
  real gaps together. Purely local start to finish - no network call, ever; see SPEC.md section 13
  point 7.

## [0.1.1] - 2026-09-08

### Fixed

- `mapin:build`'s own reported node/edge counts (and what it records into `builds`) could
  significantly overstate the graph's real size - found 2026-09-08 running it twice against a real
  application, before and after a `git rebase`, and seeing the reported total drop in a way that
  looked like data loss but wasn't: `SqliteStore::counts()` (a real `SELECT COUNT(*)`) was correct
  the whole time. Three real sources of the same shape of bug, all in how a count was computed, not
  in what got written: `RouteExtractor` pushed one `Node` per route×middleware combination instead
  of deduplicating by middleware alias (inflated a real application's own report by roughly 11,000);
  extraNodes (`view()`, `DB::table()`, external classes) are only deduplicated within the one file
  that produced them, so two files referencing the same one each counted it as new; and
  `SqliteStore::insertEdges()` counted every row it attempted rather than the rows that actually
  landed - including, once fixed to deduplicate by the same tuple the table's own `UNIQUE` index
  resolves on, a second bug that fix itself introduced: `line` is nullable, and SQLite treats every
  `NULL` as distinct from every other `NULL` in a `UNIQUE` index, so a PHP-side tuple dedup silently
  undercounted rows that share `line: null` (or a null `file_id`, the shape route/binding edges take)
  by treating two such rows as one. Fixed by counting what `upsertNodes()` actually returns (a
  key-to-id map, deduplicated by construction, tracked across the whole build so a key repeating in
  a later file doesn't count twice either) for nodes, and by measuring a real `COUNT(*)` delta
  around `insertEdges()`'s own inserts for edges, rather than reproducing SQLite's own null-handling
  in PHP. Verified against a real application: reported totals now match `counts()` exactly
  (25,706 nodes, 74,250 edges, both previously overstated).

## [0.1.0] - 2026-09-08

First public release. Everything below shipped in the same initial development push - phases 0
through 8 of [SPEC.md](SPEC.md), each with its own results write-up (SPEC.md section 1) covering
what was built, what was verified against a real Laravel application, and every real bug found
along the way. Phase numbers below match those write-ups.

### Added

- **Core** (phase 1): incremental, content-hash-based graph build over a Laravel application's
  classes, methods, functions, calls, `new`, and dependency injection, stored in SQLite.
  `mapin:build`, `mapin:stats`, `mapin:find`, `mapin:callers`.
- **Laravel extractors** (phase 2): routes and their middleware, container bindings, Blade views
  (includes, components, layouts), Eloquent relations, table mapping, migrations, dispatched
  jobs and events, listeners, observers, scheduled commands. `mapin:route`, `mapin:view`,
  `mapin:model`, `mapin:impact`.
- **Query layer and MCP server** (phase 3): every query as one shared service behind both the CLI
  and an MCP server (`mapin:mcp`) exposed to Claude Code, Cursor, or any MCP client - a CLI answer
  and an MCP answer to the same question never diverge. `mapin:query`, `mapin:doctor`.
- **Markdown module** (phase 4): `doc`/`section` nodes, links between docs, and mentions of a
  known class, route, table, view or file in section text - an ambiguous short name lands in
  `unresolved`, never a guess. `mapin:docs`, the `docs` tool.
- **Community detection and hubs** (phase 5): Louvain community detection and hub/bridge degree
  over the call and injection graph, deterministic across runs, run on demand and never during a
  plain build. `mapin:communities`, the `hubs` and `communities` tools.
- **Semantic docs** (phase 6, opt-in via `mapin:docs --with-llm`): concepts and relations between
  them extracted from Markdown section text only, never PHP source, and never without the flag.
  Local by default (`NullClient`); one provider driver ships (Ollama).
- **JavaScript extraction** (phase 7): `fetch`/`axios`/jQuery `$.ajax` calls with a literal URL,
  matched to the route they request and included in `impact`.
- **Release polish** (phase 8): third-party extractors, registered via `config('mapin.extractors')`
  and run alongside the built-in ones rather than replacing them; README, README.es, CONTRIBUTING,
  and `docs/EXTENDING.md`; a working CI matrix across Laravel 11/12/13 and PHP 8.2-8.4.

### Fixed

Real bugs found while verifying each phase against a real Laravel application, not hypothetical -
the most consequential are documented in their own SPEC.md sections, not buried here. A sample of
what "verified against something real" actually caught: forward-reference edges silently dropped
across files in the same build; `model()` returning an unrelated class on an ambiguous short-name
search instead of reporting not-found; a Markdown-module bug that let 10,000+ documentation nodes
pollute an unrelated community-detection analysis; a community/hub filter that was a denylist
instead of an allowlist, letting framework noise through; a JS extractor that discarded an
explicit `axios.get`/`axios.post` verb in favor of guessing from the URL alone; and the project's
own CI, which had never actually been run against real GitHub infrastructure until this release
was being prepared, and needed three separate real fixes once it was.

[Unreleased]: https://github.com/Nexvia-Solutions/mapin/compare/v0.7.1...main
[0.7.1]: https://github.com/Nexvia-Solutions/mapin/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/Nexvia-Solutions/mapin/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/Nexvia-Solutions/mapin/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/Nexvia-Solutions/mapin/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/Nexvia-Solutions/mapin/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/Nexvia-Solutions/mapin/compare/v0.2.6...v0.3.0
[0.2.6]: https://github.com/Nexvia-Solutions/mapin/compare/v0.2.5...v0.2.6
[0.2.5]: https://github.com/Nexvia-Solutions/mapin/compare/v0.2.4...v0.2.5
[0.2.4]: https://github.com/Nexvia-Solutions/mapin/compare/v0.2.3...v0.2.4
[0.2.3]: https://github.com/Nexvia-Solutions/mapin/compare/v0.2.2...v0.2.3
[0.2.2]: https://github.com/Nexvia-Solutions/mapin/compare/v0.2.1...v0.2.2
[0.2.1]: https://github.com/Nexvia-Solutions/mapin/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/Nexvia-Solutions/mapin/compare/v0.1.1...v0.2.0
[0.1.1]: https://github.com/Nexvia-Solutions/mapin/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/Nexvia-Solutions/mapin/releases/tag/v0.1.0
