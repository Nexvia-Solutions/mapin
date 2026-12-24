# Mapin - Specification

**Status:** draft v0.1, pending approval
**Package:** `nexvia-solutions/mapin`
**Namespace:** `Mapin`
**License:** MIT
**Language policy:** code, comments, commits and README in English. `README.es.md` carries the Spanish translation.

---

## 1. Objective

Mapin builds a queryable graph of a Laravel application: files, classes, methods, routes, views, models, tables, jobs, events and documentation, connected by the edges that actually matter in Laravel (dependency injection, container bindings, route to controller, controller to view, Blade includes, Eloquent relations, dispatched jobs and events).

Generic code graph tools (tree-sitter based) only see what is visible in the syntax of a single file. In Laravel, most wiring happens through the container, through strings (`route('name')`, `view('name')`) and through conventions (`hasMany`, `$listen`, `Route::get`). Measured on a real application of about 900 PHP files, a generic extractor captured static calls and nothing else: zero edges for injection, `new`, member calls, routes, views, Blade or relations. Mapin exists to cover exactly that gap.

### 1.1 Target users

1. **AI coding agents** (Claude Code, Cursor, any MCP client) that need to answer "what breaks if I change this" and "where is this used" with low token cost and honest uncertainty.
2. **Developers** doing impact analysis, onboarding or refactoring on a Laravel codebase they do not fully know.
3. **Teams** that keep architecture docs in Markdown and want them linked to the code they describe.

### 1.2 Success criteria (measurable)

| Criterion | Target |
|---|---|
| Member calls whose receiver resolves to a class declared in the project (not a library) | 100% resolved at confidence 0.7 or higher; at least 15% at confidence 0.8 or higher |
| Member calls overall (project and library receivers combined) | at least 75% resolved at any confidence, at least 45% at confidence 0.8 or higher |
| Full build on about 1,000 PHP files plus 650 Blade views | under 60 seconds on a 2 core machine |
| Incremental rebuild after touching one file | under 5 seconds |
| Route to handler coverage | 100% of routes reported by the router |
| `impact` query for a method returns the routes, views, jobs and docs that reach it | in one call, grouped by type, with confidence |
| Not-found queries | always return `found: false`, never a substituted fuzzy match |
| Staleness | every answer carries the commit the graph was built from and the number of files changed since |

### 1.3 Non-goals (what Mapin does not cover)

Mapin is static analysis with a read-only peek at the booted container. It does not and will not cover:

- Targets computed at runtime: `view($name)`, `route($x)`, `app($class)`, `$model->$relation()`, `call_user_func`, `__call`. These are recorded as unresolved with the expression text.
- Full data flow through local variables. Chains are followed only through declared return types and a small set of Laravel-aware rules.
- Conditional container bindings (per environment, per tenant). The binding present in the booted environment is recorded.
- Eloquent magic by property access (`$order->customer`) unless the receiver type is known; accessors, casts and dynamic scopes.
- Anything stored in the database: enabled modules per tenant, permissions, feature flags, menu tables.
- Raw SQL at column level. `DB::table('x')` and `Schema::create('x')` yield table names; a `DB::table()` write adds the keys of its literal arrays (section 4.8), never what a raw SQL string or a `whereRaw()` names.
- JavaScript in depth. Phase 7 maps HTTP calls in JS files to routes by URL, also a URL the file builds itself (section 4.7), and the functions, classes, methods, imports and calls of JS and TS modules are read the way a PHP file is (section 4.9), with the routes of an Express app (section 4.10). Since section 4.4.1, the React components a screen's view mounts are drawn into the screen (elements, the props passed to child components, the condition each piece shows under as source text) and each button's handler is followed to the requests it sends. What stays out: React state is not simulated (a condition is kept as written, never evaluated), TypeScript types, TSX and Vue single-file components, markup built from HTML strings at runtime (a SweetAlert body), and listeners added outside JSX (keyboard shortcuts, `addEventListener`).
- Runtime behaviour: real dead code, executed paths, performance. "No callers found" is never proof that something can be deleted.
- Third-party code in `vendor/`. References to it become `external` nodes without content.
- Business meaning. The Markdown module links docs to code; it does not infer intent from code.

### 1.4 Phase 1 results, and the incremental invalidation gap (closed)

Phase 1 built the package described in section 14's phase table: the extraction and resolution pipeline from the spike, now real code behind `Extractor`, `SymbolIndex` and `Resolver`, persisted to SQLite, driven by `mapin:build` and queried by `mapin:stats`, `mapin:find` and `mapin:callers`. It was verified two ways: 13 Pest tests (9 unit tests exercising every resolver rule in section 4.1 against an invented fixture app with no Laravel booted, 4 feature tests running the real Artisan commands through Orchestra Testbench) all pass, and `bin/benchmark.php` was run against the real Laravel application from section 4.2 (3,596 files once the vendor paths it indexes are included): a full build took 33 to 43 seconds, an incremental build after touching exactly one file took 0.14 seconds, and an incremental build with nothing changed took 0.87 seconds. Both timing targets in section 1.2 are met with comfortable margin, on a codebase over three times the file count the target names.

Three bugs the tests caught before this reached anyone are worth recording, because they are exactly the kind static review would not have found: `SymbolIndex::isInterface()`-driven substitution was implemented in the chain-continuation path (`returnOf`) but not in the direct edge-recording path (`record`), so a call straight through an injected interface was never substituted with its concrete implementation, only a further chain off that call was; a synthetic `relation<kind,Target>` marker returned by a found method was mislabelled with the generic `return_type` resolution instead of `eloquent`, understating its confidence; and `FileDiscovery`'s vendor-directory exclusion matched the full absolute filesystem path rather than the path relative to the project root, so every file was silently excluded whenever the project itself happened to live under a directory literally named `vendor` - which is exactly Testbench's own layout, not a contrived edge case.

**The gap (as first shipped, now closed).** Incremental correctness was not complete against the design in section 5: when a changed file's declaration affected a symbol used by an *unchanged* file - a method gaining a return type, say - the unchanged file's already-stored edges were never re-resolved, because nothing tracked which stored edges depended on which target symbols. `mapin:build --full` was always fully correct; incremental builds were fast and correct for the common case but could leave a stale edge in an unrelated file until the next full build.

**The fix.** `SymbolIndex` now records, on demand (`startTracking()`/`stopTracking()`), every symbol any lookup method touches - `get()`, `has()`, `singleImplementation()` and `functionReturn()` are the only places a symbol is ever consulted, and every other lookup (`findMethod`, `findProp`, `isModel`, `isInterface`, ...) is built on top of them, so instrumenting these four is enough to capture a reference's complete dependency set regardless of how deep the resolution recursed. `ReferenceVisitor` wraps each of its four top-level reference sites (member call, static call, `new`, `app()`/`resolve()`) in a tracking scope and attaches the result to the `Edge` or `UnresolvedRow` it produces (`Edge::$dependsOn`, `UnresolvedRow::$dependsOn`). `SqliteStore::symbol_deps` stores this as a plain `(file_id, symbol)` table, replaced per file on every (re-)resolution. Before an incremental build touches anything, it reads each changed file's previously stored declared symbols (each class's own FQCN, its interfaces, each function's name) and unions that with what the fresh extraction now declares - additions, removals and changes are all covered by this union - then queries `symbol_deps` for every other file depending on any symbol in that set. Those files are re-parsed and re-resolved alongside the genuinely changed ones, reported separately as `files_affected` in the build report (`BuildReport::$filesAffected`), and this closes the loop with no transitive second pass needed: an affected file's own declared symbols never change (only its outgoing references are re-resolved), so nothing it declares can itself need a further round.

Verified with a feature test (`tests/Feature/IncrementalInvalidationTest.php`) built specifically to fail without the fix, and confirmed to actually fail when the fix was temporarily disabled: a method with no return type is called across two files; a chained call off its result is unresolved; the method gains a return type in an incremental build that touches only its own file; the chained call in the *other*, untouched file resolves on the very next build, and that file's stored content hash is asserted unchanged throughout, proving it was never treated as "changed" - only re-resolved because it depended on what did change.

Measured against the real application from 4.2: touching a single static-utility class called from dozens of places across the codebase produced 58 affected files and took 1.46 seconds incremental - still comfortably inside the 5 second target, and the case this mechanism exists for.

One real bug surfaced only at this scale, not in the small fixture: `array_diff()` preserves the original array keys of survivors, and `PDOStatement::execute()` with positional `?` placeholders requires a sequential 0-indexed array - the first version of the affected-files query threw "column index out of range" the moment `array_diff` actually removed an element from the middle of a real, multi-file result set, something a one- or two-file fixture test never exercised. Every method in `SqliteStore` that builds an `IN (...)` clause now normalizes its input array with `array_values()` at the top, not just at whichever call site happened to remember to.

Not yet done, tracked rather than skipped: the CI workflow (`.github/workflows/ci.yml`) is written but has not run on real GitHub Actions infrastructure; the golden-test apparatus in section 12 (a single `tests/Golden/expected.json` diffed against build output) is not built yet, the current tests assert specific expected edges directly instead; and the fixture app covers the rules in section 4.1, not the full exhaustive pattern list section 12 describes for later phases (routes, Blade, jobs, events, migrations are phase 2 extractors that do not exist yet).

---

### 1.5 Phase 2 results

Phase 2 added the Laravel-specific extractors from section 14's phase table: `RouteExtractor` and `BindingExtractor` (both `requiresBoot(): true`, reading the booted `Router`/`Container` directly, no source parsing), `BladeExtractor` (regex-based against `@extends`/`@include`/`@includeIf`/`@each`/`@includeWhen`/`@includeUnless`/`@includeFirst`/`@component` and `<x-*>`/`<x:*>` component tags - not the "compiler based plus fallback" the phase table originally named; regex was enough to pass every case tested and is simpler, so the compiler-based approach was not built until 1.21), plus new detection inside the existing `PhpExtractor`/`ReferenceVisitor` pair: Eloquent relation methods (`relates`), table naming convention and `$table` override (`maps_table`), migration `Schema::` calls (`touches_table`), job/event dispatch (`dispatches`), `Event::listen()` and provider `$listen` properties (`listens`), `Model::observe()` (`observes`), `Schedule::command()`/`->job()` (not yet asserted by a dedicated test, built alongside the others per the same pattern). `mapin:route`, `mapin:view`, `mapin:model` and `mapin:impact` were added, `mapin:impact` being the phase's gate centerpiece: a BFS over 13 reverse edge types, classifying each result into routes/views/jobs/commands/methods/classes with a one-hop heuristic (checks `meta.interfaces` for a `ShouldQueue` suffix, `meta.parent` for a `\Command` suffix) - a lightweight stand-in for the full class-category system section 3.4 describes, not that system itself.

Verified with 27 Pest tests (the 15 from phase 1 plus 5 more unit tests for relation/table/migration/dispatch/observer/listener detection against the invented fixture app, still unbooted; 7 feature tests running `mapin:build` through a real Orchestra Testbench application boot - real `Route::get()`/`Route::post()` registration, a real container `bind()`, real Blade files on disk) - all green, PHPStan level 6 and Pint both clean.

Two real bugs, again exactly the kind a passing test suite with loose assertions does not catch on its own:

**Forward-reference edges silently dropped.** `BuildRunner`'s per-file loop upserted one file's nodes, then immediately resolved that same file's edges' target keys to database IDs, then moved to the next file - so an edge from file A to a class declared in file B, processed later in the same build, looked up an ID that did not exist in the store yet and was silently dropped (`insertEdges` skips edges it cannot resolve an ID for, by design, since a resolution can legitimately point outside the indexed set). This was invisible in phase 1 because DAGs of extraction order rarely mattered for the smaller edge set tested there; phase 2 surfaced it hard, because `RouteExtractor`/`BindingExtractor` ran and tried to resolve their `routes_to`/`binds` edges' target class nodes *before the per-file node-upsert loop had run at all* - on a fresh build every one of those edges was dropped, not just the unlucky ones. Root-caused by instrumenting `BuildRunner` with temporary `fwrite(STDERR, ...)` tracing (removed before this section was written) that printed the node-ID lookup result for every edge from one fixture method, showing `fromId=<real id>, toId=MISSING` for every single cross-file target. Fixed by splitting the build into three ordered passes inside the same overall build: upsert every file's own nodes first (its own transaction), *then* run route/binding extraction (their targets now exist), *then* resolve each file's references and only look up target IDs once every node any of them could point at - across every file *and* the routes/bindings - has been upserted.

**Relation targets stored under the wrong key.** `relates`, constructor-assignment property types, and the `$listen` provider property were all extracted via `PhpParser\NodeFinder`, searching a method's or property's already-parsed subtree for a matching node - which runs entirely outside the shared `NodeTraverser`'s own traversal, so `NameResolver` (registered ahead of the extraction visitor in that same traverser) had not yet reached those nested `Name` nodes and had not resolved them. A relation like `$this->hasMany(Book::class)`, with `Book` imported via `use App\Models\Book;`, extracted the edge's target as the literal string `Book` rather than `App\Models\Book` - a node key nothing in the graph actually declares, so the edge pointed nowhere and (after the fix above) failed the ID lookup exactly like a real forward reference, just for a different underlying reason. Every one of phase 1 and phase 2's own unit test assertions for these edges used `str_contains($edge->toKey, 'Book')` rather than an exact match, and a bare `"Book"` satisfies that substring check exactly as well as `"App\Models\Book"` does - so the bug shipped with the tests that should have caught it passing throughout. Root-caused by comparing a direct, no-database call into `PhpExtractor`/`Resolver` (which produced the correct FQCN) against the same fixture run through `mapin:build` (which produced `class:Book`), then tracing `DeclarationVisitor`'s three `NodeFinder`-based call sites by hand. Fixed with a `resolveName()` helper on `DeclarationVisitor` that applies the same `uses`/namespace resolution `NameResolver` would have, used at all three sites (`findRelationCall`, `scanConstructorAssignments`'s two branches, `classConstName`). The existing test assertions were left as `str_contains()` - they still pass, now for the right reason - rather than widened while fixing an unrelated bug in the same pass.

Measured against real code, not just the fixture: an unbooted, read-only extraction pass (no Laravel boot, so `routes_to`/`binds` are not exercised here) against a snapshot of the application from section 4.2 - 1,599 PHP and Blade files under `app/`, `routes/`, `config/`, `resources/views/` - completed in 12.3 seconds, producing 11,239 nodes and 39,999 edges (23,348 `calls`, 6,978 `declares`, 732 `relates`, 730 `includes`, 545 `instantiates`, 527 `renders`, 323 `touches_table`, 260 `maps_table`, 229 `extends`, 60 `resolves`, 47 `uses_trait`, 23 `dispatches`, 11 `implements`, 7 `observes`, 7 `uses_component`) and 666 `view` nodes. Sampled `relates` edges at this scale resolve to full FQCNs correctly, confirming the `resolveName()` fix holds beyond the fixture, not just on the case it was written against. One file failed to parse (a pre-existing PHP syntax error unrelated to Mapin) and was correctly reported as a build warning rather than aborting the run.

**The booted-router gap, closed the same day.** `RouteExtractor`/`BindingExtractor` were then run against the same real application, this time fully booted - its own `Illuminate\Foundation\Application`, its own `vendor/autoload.php` required after Mapin's own (so Mapin's own dependency versions win for anything it ships, while app-only classes like `Illuminate\Foundation\Application` still resolve), the real console kernel bootstrapped exactly as `artisan` itself does it, against its own already-running local dev database (not shared, not production). This surfaced one real crash, not caught by any fixture: `RouteExtractor` assumed every entry in `Route::gatherMiddleware()` was a string alias, but Laravel also allows registering a middleware as a bare `Closure` directly, and this application does that on at least one route - `Cannot access offset of type Closure on array` at the exact line indexing `$middlewareAliases` by it. Fixed by skipping non-string middleware entries: a closure has no name stable across builds to key a graph node on, so there is nothing to record for it, the same reasoning already applied elsewhere for anything without a resolvable identity.

With that fixed, the gate: **1,589 route nodes in the graph against 1,589 routes in the real, booted `Router::getRoutes()` - exactly matching, the phase's "100% of router routes present" wording met precisely, not approximately.** `routes_to` linked 1,536 of 1,579 controller-backed routes (the other 10 of 1,589 are closures, which correctly get no `routes_to` edge at all - there is no controller method to link to). The 43 unlinked controller-backed routes were sampled, not exhaustively audited - 11 were checked by hand - and every one checked resolved to either a route correctly outside Mapin's project scope (a `Route::controller()` group here wraps its actions in closures for a deliberately disabled module, and Laravel's own `route:list` reports the *group's* controller class as the action name with no `@method` even though the actual registered handler is a closure - `controllerTarget()` correctly declines to link this, since there genuinely is no controller method involved) or - the larger bucket - a route whose action names a method that grep confirms does not exist anywhere in `app/` at all: a real, pre-existing dead route in the application itself (would 500 if ever requested), not a Mapin gap. `binds` produced only 3 edges, all framework-internal (`Illuminate\Contracts\Console\Kernel`, `Illuminate\Contracts\Http\Kernel`, `Illuminate\Contracts\Pipeline\Hub`) - confirmed correct, not a gap, by grepping the real `app/` for `->bind(`/`->singleton(`: zero results, this application does not use explicit container bindings anywhere in its own code.

Not yet done, tracked rather than skipped: `BladeExtractor` is regex-based, not compiler-based, as noted above; the golden-test apparatus from section 12 is still not built; `mapin:impact`'s job/command classification is the one-hop heuristic described above, not section 3.4's full category system; and the 14,793 unresolved rows the unbooted real-codebase run produced were not analyzed the way phase 0's spike numbers were - phase 2 did not repeat that measurement discipline, so there is no confidence rate to report here the way section 4.2 reports one for phase 0.

### 1.6 What stands between phase 2 and practical daily use

Assessed 2026-09-07, at Brandon's request, for what it would take to actually rely on Mapin day to day rather than as a project that passes its own tests. Consolidated here as one list because the individual items are otherwise scattered across 1.4, 1.5 and section 14 - this section adds nothing new to those, except the installation gap, which was not tracked anywhere before now.

1. ~~No MCP server yet (phase 3 itself).~~ **Closed the same day, see 1.7** - `mapin:mcp` now exists and was verified with a real JSON-RPC round-trip, not just the CLI.
2. ~~Not installed anywhere it would actually be used.~~ **Closed in 1.9** - real `require-dev` entry in a real host application (on its own Laravel-upgrade branch, not its main working branch), real `.mcp.json` entry, checked by actually running it. No build hook analogous to the previous tool's post-deploy rebuild exists yet, though - `mapin:build` still needs to be run by hand, or from a manually-added git hook (section 16's open question about `--install-hook`).
3. ~~`BladeExtractor` is regex-based, not the compiler-based approach section 4 originally named - see 1.5.~~ **Closed in 1.21** - the regex scanner (renamed `DirectiveScanner`) stays the structural source, composed inside a new compiler-based `BladeExtractor` that also resolves `route()`/`view()`/method calls written as literal PHP inside a template, the real gap 1.8 named below.
4. **No golden-test apparatus** (section 12) - regressions are only caught by the specific edges each test happens to assert, not a broad snapshot diff.
5. **~27% of references in the real, unbooted benchmark landed in `unresolved`, unaudited** - phase 0's spike bucketed every unresolved case by cause before calling the number acceptable; phase 2 has not repeated that discipline, so this fraction is unexplained, not necessarily concerning.

---

### 1.7 Phase 3 results

Built the same day, immediately after 1.6 identified the MCP gap as the highest-value remaining piece. `Mapin\Query\Query` is now the one service backing every tool (SPEC.md section 6): one method per tool in section 6.1's table (`find`, `node`, `callers`, `callees`, `impact`, `path`, `route`, `view`, `model`, `unresolved`, `stats`), each returning a `QueryResult`, plus `envelope()` wrapping that in the `{found, query, result|suggestions, graph}` contract - including the `graph` staleness block (`built_commit` vs. `head_commit` via `Mapin\Query\GitStatus` shelling out to `git`, `files_changed_since_build`), which section 8 always described but nothing built until now. `find`, `callers`, `route`, `view`, `model`, `impact` and `stats` (the existing CLI commands from phases 1-2) were refactored onto this shared service rather than left with their own ad-hoc query logic and response shapes; `node`, `callees`, `path` and `unresolved` are new. `mapin:query {tool} --arg=key=value` is the generic dispatcher section 9 describes, driving the exact same `ToolSpec` instances the MCP server calls - a CLI answer and an MCP answer to the same question share code, not just a contract.

The MCP side is `laravel/mcp` v1.0.0-beta.1 (its actual installed API read directly from `vendor/laravel/mcp`, including its own Boost skill documentation, rather than assumed from training data, given its beta status flagged as a risk in section 15) behind the two-layer split section 6.1 always specified: `src/Mcp/Tools/*` (11 `ToolSpec` implementations, one per tool, each depending only on `Query`) and `src/Mcp/Adapters/*` (an `AbstractToolAdapter extends Laravel\Mcp\Server\Tool` handling schema-building and request/response translation generically, plus one one-line concrete subclass per tool - the only classes that import anything from `laravel/mcp` outside the adapters directory itself). `MapinServer extends Laravel\Mcp\Server` registers all 11. `mapin:mcp` starts it over stdio directly - `new StdioTransport; $server->start(); $transport->run();`, mirroring `Laravel\Mcp\Server\Registrar::startServer()`'s own internal pattern - so a host app needs nothing registered in its own `routes/ai.php`; the command is self-sufficient, matching section 9's listing. `mapin:doctor` checks PHP/extension requirements, whether the router is bound, graph existence and staleness, and the unresolved ratio.

Verified with 9 new Pest tests (`tests/Feature/Phase3Test.php`) exercising the real MCP protocol path via `laravel/mcp`'s own testing helper (`MapinServer::tool(SomeToolAdapter::class, [...])->assertOk()->assertStructuredContent(...)`, the pattern the package's own documentation recommends) - not a mock, an actual `tools/call` JSON-RPC request handled by `CallTool`/`ToolInvoker` and answered through `AbstractToolAdapter::handle()`. Covers: the full envelope shape including the `graph` block, a route lookup resolving through to a real controller method, an impact query, a no-argument stats call, the `found: false` + labelled-`suggestions` contract for a name that matches nothing, and `find`'s exact-vs-fuzzy behavior. Two more tests drive `mapin:query` and one drives `mapin:doctor`. All 36 tests in the suite (27 carried over from phases 1-2, 9 new) pass, PHPStan level 6 and Pint are clean. Beyond the automated suite, the exact stdio wiring `mapin:mcp` uses (`StdioTransport` + `MapinServer::start()`, not the test helper's separate code path) was checked by hand with a raw JSON-RPC string fed straight to the transport's registered handler inside a real Testbench boot - confirmed a well-formed `tools/call` response comes back with the full envelope nested correctly under `structuredContent`, so the command itself, not just the tool logic behind it, is known to work.

Three real issues surfaced building this, not from imagining edge cases in advance:

1. **`find` needed a genuine behavior change, not just a new response shape.** Every existing caller of `findNodes()` used its LIKE-based matching unconditionally - exactly the "approximate match with full confidence" failure mode section 6's "never answer with an approximate match without saying so" rule exists to prevent. Query::find() now requires an exact hit (key, full name, or - since a class node's own `name` is its FQCN, not its short name - the segment after the last backslash) unless `fuzzy: true` is passed, with LIKE-based hits demoted to labelled `suggestions` otherwise. The first version of this was too strict: it initially failed a phase 1/2 test doing a plain short-class-name search, because "short class name" is explicitly one of `find`'s exact-match targets in section 6.1's own table, not something that should need `fuzzy: true`.
2. **The container didn't know how to build `Query` or `SqliteStore`.** CLI commands construct both manually (`new Query(new SqliteStore($storagePath), base_path())`) because they already have `$storagePath` and `base_path()` in hand. `laravel/mcp`'s `ToolInvoker` resolves a tool's `handle()` through `Container::getInstance()->call(...)`, which needed both bound as singletons in `MapinServiceProvider::register()` - caught immediately by every MCP test throwing `BindingResolutionException` before the binding was added, not a subtle bug.
3. **The known `docker cp` directory-nesting pitfall (documented in this project's own memory from phase 1) bit again, compounded by a bash heredoc escaping mistake.** Generating the 11 adapter classes from a shell loop produced a broken `use Mapin\Mcp\Tools${tool};` line (a literal, unexpanded `${tool}`) in every one of them - an escaping error in the heredoc. Fixed on disk, then synced with `docker cp .../Adapters dev-container:/tmp/mapin/src/Mcp/Adapters` (no trailing `/.`/`/`) - which, because source and destination both end in `Adapters`, nested the whole directory one level deeper instead of overwriting it, so PHPStan kept reporting the exact same syntax error against the untouched stale copy underneath. Re-synced correctly (`rm -rf` the container's copy first, then `docker cp .../Adapters/. dev-container:/tmp/mapin/src/Mcp/Adapters/`) before it was traced to two separate mistakes stacked on each other rather than one.

Not yet done, tracked rather than skipped: `hubs`, `communities` and `docs` are not registered on `MapinServer` - they need phase 4/5 data (Markdown module, community detection) that does not exist yet, so leaving them out is accurate, not a stub; `impact`'s `types?` filter from section 6.1's table was never implemented (`ImpactCommand` didn't have it before this phase either - not a regression, just still open); and the MCP server has only been verified against Testbench's invented fixture, not run against a real application the way phase 2's extractors were - closing that gap, and installing Mapin somewhere it would actually be reached from a normal session (section 1.6 item 2), are the two concrete items left before this is more than a project that passes its own tests.

---

### 1.8 Hardening pass

The real application from section 4.2 was mid-edit in another working session at the time, so validating Mapin against it (the two items 1.7 closed with) was deliberately deferred; this pass closes debt already on the books instead, at Brandon's explicit request to harden rather than add new phase surface while that window is closed.

**The golden-test apparatus from section 12 now exists.** `tests/Feature/GoldenTest.php` builds the fixture app in full and dumps every node key and every `{type, from, to, resolution}` edge, sorted for determinism, diffed against a committed `tests/Golden/expected.json` (103 nodes, 97 edges as of this pass) - regenerated deliberately with `MAPIN_UPDATE_GOLDEN=1`, never to silence a failure without first understanding why the graph changed shape. Building this required first auditing the fixture app against section 12's own exhaustive pattern list, since a golden snapshot of an incomplete fixture only locks in what was already being tested, not what section 12 actually asks for.

That audit found real gaps, not just missing test decoration - four patterns had working extractor/resolver code behind them with zero coverage anywhere, and one had no code behind it at all:

1. **Invokable controllers routed to nothing.** `RouteExtractor::controllerTarget()` treated any action without an `@method` as an unresolvable closure - true for a real closure, but also exactly the shape of `Route::get($uri, SomeInvokableController::class)`, a legitimate, common Laravel pattern. Fixed to resolve the bare-class case against the controller's own `__invoke` method, the same way Laravel itself does at dispatch time. This is the one item in this pass that is a genuine bug fix, not just added coverage - verified with a dedicated fixture (`Fixture\Http\Controllers\ReportController`) and its own test, independent of the golden snapshot.
2. **`$table` override had no fixture exercising it at all** - `Book` now declares `protected $table = 'library_books';`, verified against the naming-convention case already covered by `Author`.
3. **Scheduled-command detection (`Schedule->job()`/`->command()`) had no fixture or test since it was built alongside the rest of phase 2's detection code** - added `Fixture\Providers\BookScheduleProvider` and a dedicated test.
4. **Middleware alias resolution to its bound class had no fixture or test** - added `Fixture\Http\Middleware\EnsureTenant`, aliased and applied to a new route, with a test asserting the middleware node's `meta.class` resolves correctly, not just that the edge exists.

Wiring the invokable-controller fixture surfaced a second, unrelated gap: `Fixture\*` classes had never had a real PSR-4 autoload mapping (`composer.json`'s `autoload-dev` only mapped `Mapin\Tests\` to `tests/`) - every existing test worked anyway because `SomeClass::class` and `[Controller::class, 'method']` route actions never trigger autoloading, only a bare-class-string route action does (Laravel calls `method_exists()` on it immediately at registration, which does trigger autoloading). Added `"Fixture\\": "tests/Fixtures/app/"` to `autoload-dev.psr-4` - a fixture app whose classes were never really autoloadable was itself a small, latent gap between "the fixture behaves like a real Laravel app" and what was actually true.

Four new named tests (`tests/Feature/HardeningTest.php`) assert each of the four patterns above independently of the golden snapshot - discoverable and specific if the golden file ever needs regenerating for an unrelated reason, rather than relying on a diff of a 200-line JSON file to communicate what changed and why. All 41 tests (37 carried over, 4 new, golden test included) pass, PHPStan level 6 and Pint are clean.

**Deliberately not done in this pass**, to keep it bounded rather than open-ended: section 12's fixture list also asks for method injection (as distinct from constructor injection), a static factory method, Eloquent local scopes, every relation kind (only `hasMany`/`belongsTo` are exercised, of the nine `RELATION_KINDS` supports), route groups and `Route::resource()`, and untyped constructor injection - none of these have a known gap in the underlying code the way the four items above did, so adding fixture coverage for them is lower-value busywork rather than hardening, and was left for whenever it is next convenient rather than done here for completeness's own sake. `route()`/`view()` calls written inside a `.blade.php` file (as opposed to PHP) are not detected by `BladeExtractor` at all - a real, not cosmetic, gap, but building that detection is new extractor surface, not hardening of what exists, so it was named rather than built; see the open item below. Closed in 1.21.

---

### 1.9 The two phase 3 gaps, closed

Done the same day, once Brandon's other working session finished editing the real application from section 4.2 and the window this whole spec keeps insisting on respecting (never touch a repo mid-edit in another session) opened back up.

**Gap 1: the MCP server, run for real, not just against the fixture.** Booted the real application (read-only - never wrote anything under its own path beyond Mapin's own throwaway build during this check) and drove `MapinServer` over the exact `StdioTransport` wiring `mapin:mcp` uses, sending real `tools/call` requests. `find` resolved a real class by short name; `route` returned a real route's full middleware stack (nine aliases deep) and the view it renders; `impact` on the same heavily-called static method phase 0's spike measured at 104 call sites correctly listed 20+ real routes reachable from it at depth 2; `stats` and the `graph` staleness block both reported correctly. This is the confirmation phase 2's extractor-level validation could not give on its own: the full query layer, over the actual MCP wire protocol, answering real questions about real code.

That same check surfaced a fourth real bug, in `model()` this time, not caught by the fixture because the fixture has no two classes whose short names collide with a search term the way real, large-scale code does: searching for a real Eloquent model by its short name returned an unrelated console command whose class name happened to contain the same substring, instead of the actual model. `Query::model()` had never been updated to use the exact-short-name matching `find()` got in 1.7 - it just took `findNodes()`'s first LIKE-ranked row unconditionally, so a search term matching several classes by substring, none of them exactly, silently returned whichever one SQLite happened to return first. Fixed by extracting `find()`'s matching rule into a shared `Query::exactMatches()` and using it in `model()` too; unlike `find()`, `model()` has no `fuzzy` argument to fall back to (section 6.1 gives it only `name`), so anything other than exactly one exact match - zero, or more than one short name colliding across namespaces - is now reported as not found with candidates, never a silent pick. Covered by a new fixture-based regression test reproducing the same ambiguity ("Controller" matches four fixture controllers, none of them exactly). 42 tests total, PHPStan and Pint clean.

**Gap 2: installed somewhere a normal session actually reaches it - genuinely, not a demo.** This surfaced a real blocker before it surfaced a real result: the host application's main working branch is still on Laravel 10 (`laravel/framework: ^10.8`), and Mapin's own compat floor is `illuminate/* ^11.45|^12.0|^13.0` - a version conflict, not a workaround-able one, since `laravel/mcp` and the JSON Schema support it needs are themselves Laravel 11+-only. A Laravel 10→13 upgrade this project's own compat decision assumed already existed turned out to live on unmerged branches instead (one per target version - Laravel 11, 12 and 13 - all committed the same day). Installed against the Laravel 13 branch (PHP 8.3, matching the notebook's own container PHP version exactly), at Brandon's explicit choice over waiting for the merge or lowering Mapin's own floor.

Getting there took three real infrastructure changes, not just a `composer require`:

1. `~/mapin` was not visible inside the host application's own dev container at all (it only ever mounted the host application's own working copy) - a `composer path` repository needs the target directory actually readable from wherever `composer install` runs. Brandon chose mounting over copying Mapin's source into the host application's own tree, so `~/mapin` is now bind-mounted into that container at the identical absolute path, added to the notebook-dev pilot project's own compose file (a separate, personal "one stack per developer" setup, not the host application's own compose files) and applied with a scoped, single-service recreate, not a full stack restart.
2. Mapin's own git repo has zero commits (still true - "git init hecho, sin commits" from the very first day of this project). A `path` repository still works against an uncommitted git working tree, but Composer reports its version as the synthetic `dev-main`, which `minimum-stability: stable` rejects outright, and which then exposed that `laravel/mcp` itself is only available as a beta release with no stable tag - a `stability-flags` entry does not apply to a transitive dependency pulled in by another package, only to something required directly, so the fix was project-wide `minimum-stability: beta` (kept safe by the `prefer-stable: true` already in place, which still prefers a stable release for every other package that has one).
3. Both the host application's own working copy and `~/mapin` needed a git `safe.directory` exception inside the container - bind-mounted repos owned by the host user look "dubious" to git running as the container's own user, and Composer shells out to git for path-repository version detection.

`nexvia-solutions/mapin` is now a real `require-dev` entry, symlinked from `~/mapin`, and `mapin:build`/`mapin:doctor`/`mapin:mcp` all run as ordinary `artisan` commands against the host application's own real graph at `storage/mapin/graph.sqlite` (added to `.gitignore` - a rebuildable artifact, never meant to be committed). The host application's own `.mcp.json` (already tracked, already had an unrelated MCP server entry) got a `mapin` entry running `mapin:mcp` inside its own container - verified by running that exact command line with a piped raw JSON-RPC request, not just trusting the config, so this is the same command a client actually invokes, checked end to end, not merely declared.

**One thing to flag, not hide:** closing this gap required checking out the Laravel 13 upgrade branch in the host application, so Brandon's working branch there changed as a side effect of this work, not something decided in advance - worth knowing about before doing anything else there.

**A second, unrelated operational gap surfaced once the dev container was recreated for gap 2's mount** (this section, above): `phpstan.neon` had never actually made it into `~/mapin` on the host at all. Every "PHPStan clean" claim across this entire spec, from phase 0 onward, was true against a config file that only ever existed inside the container's ephemeral working copy - never synced back alongside `src/`, `tests/` and `config/` the way this project's own established sync habit called for, because sync passes were always scoped to those specific directories, never root-level files. It surfaced now, not earlier, because recreating the container for gap 2's mount destroyed that ephemeral copy for good. Reconstructed from scratch (`level: 6`, `paths: [src]` only - confirmed by process of elimination: adding `tests/` or `bin/` back in immediately produced 33 and 1 pre-existing errors respectively, neither of which this spec ever reported, so neither was ever actually in scope) and verified clean again. A companion `pint.json` (also never present before) now excludes `spike/` for the same reason - `spike/resolve.php`'s one style violation was real and pre-existing, just never caught, since Pint's own cache file lived in the same now-gone ephemeral copy. Both are ordinary config files now committed to the tree like everything else, not a special case going forward - this was a one-time consequence of relying on a disposable location as the only home for either of them.

---

### 1.10 Phase 4 results

Built at Brandon's explicit request ("arranquemos con la Fase 4 (Markdown)"), the deterministic half of section 7 only - the semantic/LLM half (`LlmClient`, `NullClient`, `--with-llm`) is phase 6 and was not touched.

**`Mapin\Extract\Markdown\MarkdownExtractor`** is not an `Extractor` implementation, for the same reason `RouteExtractor`/`BindingExtractor` are not: it needs more than one file's own content. It is split into `nodes()` (pure text parsing - a `doc` node per file, a `section` node per heading with a GitHub-style unique anchor, no store access) and `edges()` (`declares` from doc to section, `links_doc` for relative Markdown links, `documents` for a mention in section text that resolves to exactly one real node), mirroring `PhpExtractor`/`Resolver`'s own declare-then-resolve split and for the identical reason: a same-page anchor link, or a link to another Markdown file in the same build batch, needs that target's own `doc` node to already exist, which is only true once every file's `nodes()` pass has run, not just this one's. Wired into `BuildRunner`'s existing three-pass structure (section 2) rather than as a second, parallel pipeline: `config('mapin.paths')` already defaulted to include `docs`, so Markdown files go through the exact same discover-hash-changed-files cycle as PHP and Blade, for free inheriting incremental invalidation and the `graph` staleness block - a doc file edited since the last build is "changed" exactly the way a controller is.

Match resolution is exact-only, the same standard section 6's whole "never answer with an approximate match without saying so" rule sets elsewhere: a backticked or plain class mention resolves via the identical key-or-full-name-or-short-name rule `Query::exactMatches()` uses for `find()`/`model()` - reimplemented rather than shared across the extract/query boundary on purpose (build-time over the graph being built, read-time over a finished one; documented in `MarkdownExtractor`'s own docblock, not an oversight). A dotted name checks both a route name and a view name and keeps every hit; a leading `/` checks every route URI regardless of HTTP method (`SqliteStore::findRoutesByUri()`, new - `findRouteByName()` moved from a private duplicate in `Query` to a shared public method on the store, same rename). File paths and table names are gated behind backticks specifically - the two least distinctive shapes (a bare identifier, or a path-looking string), given a `.md` file's own prose is far more likely to contain incidental text shaped like either than shaped like an FQCN. Zero matches is not recorded at all (most capitalized prose is not a reference to project code); more than one match - the dotted name matching both a route and a view is the fixture's real example, not a contrived one - is recorded in `unresolved` with every candidate, never guessed.

**The `docs` tool** (`Mapin\Query\Query::docs()`, `DocsTool`/`DocsToolAdapter`, registered on both `MapinServer` and `mapin:query`) is two directions of the same `documents` edge read off whichever side the given key turns out to be: `documented_by` for a class/route/view/table/file key, `documents` for a section key - section 6.1's own phrasing ("sections that document the node, and nodes documented by a section") taken literally rather than expanded into something larger. `impact` also picks up a `docs` bucket now (`documents` added to `REVERSE_IMPACT_EDGE_TYPES`, a `section` -> `docs` grouping case) - section 6.1's own table already promised impact would group "methods, classes, routes, views, jobs, commands, docs" together, a promise with no data behind the last one until this phase; closing it is completing something already specified, not new scope.

**`mapin:docs`** is a real, disclosed design call, not an oversight: since Markdown already builds through `mapin:build`, this command currently delegates to it (`callSilently`, not `call` - a real bug caught writing it, not hypothetical: `call()` mixes the nested build's own human-readable report into the outer command's output stream, which broke `--json`'s promise of one parseable object the first time this was tested) and reports a docs-specific slice of the result (`SqliteStore::docsCounts()` / `Query::docsSummary()` - CLI sugar, not a section 6.1 tool in its own right, the same relationship `mapin:doctor` has to `stats`). Today it is functionally "`mapin:build` plus a docs-shaped report," stated plainly rather than dressed up as more - it earns a real, distinct reason to exist once phase 6 adds `--with-llm`, a network-touching flag `mapin:build` itself must never grow.

**Fixture and verification.** Extended the same canonical invented fixture GoldenTest.php already snapshots (`tests/Fixtures/docs/architecture.md`, `models.md`) rather than a separate one, per section 12/531's own instruction that one fixture app carries every pattern. Covers, each with its own named test in `tests/Feature/Phase4Test.php` rather than relying on the golden diff alone to say what changed and why (following 1.8's own precedent): a backticked FQCN mention, a plain short-class-name mention, a backticked route name, a plain route URI (resolved straight off the plain-text regex, not backticks), a backticked file path, backticked mentions of both an overridden and a conventionally-named table, a same-file anchor link (a genuine self-loop `links_doc` edge - `doc:docs/architecture.md` linking to itself - correct output, not a bug), a cross-file link exercised in both directions, and a real ambiguous short name: `dashboard.index` is already both a route name and a view name in the existing fixture, so the unresolved-with-candidates path is exercised without inventing an artificial class collision. Also covers the `docs` tool both ways, `impact`'s new `docs` bucket, and `mapin:docs`'s own summary output.

Golden snapshot regenerated deliberately and reviewed by hand, not trusted blind: 8 new nodes (2 `doc`, 6 `section`), 6 new `declares`, 9 new `documents`, 3 new `links_doc`, nothing removed or changed anywhere else in the graph - the module is purely additive, exactly as section 7's "separate extractor, same graph" framing describes. 56 tests total (42 carried over, 14 new), PHPStan level 6 and Pint clean.

**One thing carried forward, not introduced here:** only `PhpExtractor` creates a generic `file` node; `BladeExtractor` already emitted a `declares` edge from a Blade file's own `file:` key that silently drops for exactly this reason, and `MarkdownExtractor::edges()` emits the same-shaped edge for a `.md` file's own `file:` key, which drops the same way - not fixed, not worsened, disclosed once here rather than left to be rediscovered as if new.

**Not yet done, tracked rather than skipped:** the semantic layer (phase 6) does not exist, so `--with-llm` is not an accepted flag anywhere yet - deliberately, rather than accepting a flag with nothing behind it. `docs` reports only direct `documents` edges, no transitive discovery. And - matching exactly how phases 2 and 3 each called out "verified against the fixture" and "verified against a real application" as two separate, sequential steps - this phase has only done the first: the Markdown module has not yet been run against a real application's real documentation, only Testbench's invented fixture.

---

### 1.11 Phase 6 results (semantic layer), phase 5 deliberately skipped for now

Built the same day at Brandon's explicit request ("sigamos" after choosing to test locally against Ollama rather than the community-detection phase 5), which was itself preceded by a real infra decision: Celeron already runs Ollama with `phi3:mini`, `llama3.2:3b` and `nomic-embed-text` installed, confirmed live (`systemctl is-active` → active, listening on `*:11434`, answered a real `curl` in under a second) rather than assumed from a half-remembered model name ("creo que uno era phb3mini"). Brandon chose bringing a model to the notebook instead of pointing at Celeron, specifically to avoid loading a machine that already does other real work. That surfaced a real resource check before any code: the notebook was down to 324MB free RAM with the dev stack running - not something to add local LLM inference on top of - resolved by closing unrelated background work, not by proceeding anyway, which left 6.8GB free before continuing. `docker-compose.ollama.yml` (new, separate from `docker-compose.notebook.yml` - no `CODE_DIR` dependency, its own `vendor-ollama-dev` container on the shared `notebook-dev-network` so `vendor-app-dev` reaches it at `http://ollama:11434`) with `phi3:mini` pulled (2.2GB) and confirmed answering real prompts before any Mapin code was written.

**`Mapin\Extract\Markdown\Semantic\LlmClient`** is the one-method contract SPEC.md section 7 names: `extractConcepts(string $sectionText): ConceptExtractionResult` plus `modelIdentifier(): string` (needed for both the `source: llm` + model-identifier storage requirement and, as it turned out, for correct cache invalidation - see below). `NullClient` is the config default and the only implementation the container ever sees unless `config('mapin.llm.driver')` is explicitly set to `ollama` - two independent reasons nothing is ever sent anywhere by accident: `LlmConceptExtractor` is never even instantiated except from `DocsCommand`'s own `--with-llm` branch, and even if it were, the default driver is a no-op. `Drivers\OllamaClient` is the one shipped provider driver (SPEC.md section 7's "one provider driver"), built against Ollama's real `/api/generate` endpoint on a live, locally running v0.33.3 server, using `format: "json"` to constrain output to the `{"concepts": [...], "relations": [[...]]}` shape it parses - plain `curl`, no new Composer dependency, since a provider driver is optional pluggable surface, not core.

**`LlmConceptExtractor`** (input: "sections", per SPEC.md section 4's own extractor table) never runs as part of `mapin:build` - it re-reads every `.md` file already known to the graph directly off disk via `SqliteStore::docNodes()` (itself only ever populated by `MarkdownExtractor`), which makes "never sends PHP source to an LLM" a structural fact, not a discipline: there is no code path in this class that ever opens a `.php` file. Per-section caching by content hash, the same shape the deterministic build already uses at the file level, applied one level down: every section is hash-compared on every run, and only a changed or never-processed section calls the client. Two new `SqliteStore` methods make the store side of this work without disturbing anything else: `mergeNodeMeta()` merges into a node's existing meta rather than replacing it (unlike `upsertNodes()`'s blind overwrite), so the `llm_hash` this extractor stamps on a section node can never be clobbered by `MarkdownExtractor` re-writing that same node's `anchor`/`level` fields on some later, unrelated build; `clearSectionConceptEdges()` deletes a section's own `mentions`/`relates_concept` edges before regenerating them, keyed by `(file_id, line)` - the section's own heading line, the exact same attribution `MarkdownExtractor` already uses to scope `documents`/`links_doc` edges to one section, reused rather than inventing a second convention.

Two real problems surfaced building and verifying this, one caught before shipping and one only findable by actually running it against a real model:

1. **The cache key was wrong before any test ran against it.** The first version hashed only the section's own text. Designing the cache-invalidation tests surfaced the real failure mode this misses: a section already processed once by the default `NullClient` (nothing configured yet, or deliberately testing with `--with-llm` before a real driver exists) would read as "already handled" the moment a real driver got configured later, since the text never changed - silently producing nothing forever instead of actually running the configured model. Fixed by hashing `modelIdentifier() . '|' . $sectionText` instead of the text alone, so switching provider or model is treated exactly like the text changing. Covered by a dedicated test (`it('regenerating with a different model invalidates the cache instead of reading it as already handled')`) that fails without the fix.
2. **`temperature: 0` made a real model hang mid-response, not this driver's parsing.** Manually verifying `OllamaClient` against the actual local server (not the automated suite, which never touches a real network - see below) with `temperature: 0` set for reproducibility produced a syntactically complete, valid JSON answer followed by hundreds of trailing newline characters and `"done": false` - Ollama's own signal that generation had not actually finished. `json_decode()` correctly rejected the malformed result and the driver correctly fell back to reporting zero concepts for that section - the parsing and error-handling logic worked exactly as designed against what it was actually given; the bug was in asking for greedy decoding at all. Dropping the `temperature` option entirely (Ollama's own default sampling) produced a clean, complete response on every subsequent run. Determinism was never a promise this layer makes - SPEC.md's reproducibility guarantees are about the deterministic extractors - so it was not worth keeping at the cost of a driver that can hang on valid input from a real model.

**Verification.** `tests/Feature/Phase6Test.php` (7 tests) uses its own small, dedicated fixture (`tests/Fixtures/docs-semantic/notes.md`, two sections, no PHP at all - concepts are LLM-invented labels, not resolved code symbols, so nothing here needed the shared library-domain fixture, and nothing here touches or needs to regenerate the golden snapshot) and a `FakeLlmClient` test double (`tests/Support/FakeLlmClient.php`) for deterministic, network-free coverage of: concept/edge creation with correct `source`/`model` meta, a second run producing a full cache hit with zero further client calls, the model-identifier cache-invalidation fix above, reprocessing exactly the one section whose content changed while the other stays cached, and a client failure on one section producing a warning while the rest of the run still completes. One test drives the real `mapin:docs` command end to end: configuring `driver: ollama` pointed at an address nothing listens on (`http://127.0.0.1:1`) and asserting the command still succeeds normally without `--with-llm` - proof by actual behavior, not just code inspection, that a configured-but-unused driver is never touched. 63 tests total (56 carried over, 7 new), PHPStan level 6 and Pint clean.

Matching the project's own established split between the automated fixture suite and a real backend checked separately by hand (phases 2 and 3 both did this for their own real-world dependencies): `OllamaClient` and the full `LlmConceptExtractor` pipeline were both run for real against the actual local `vendor-ollama-dev` container, outside the test suite (a standalone script needing no Laravel boot at all, since none of this code depends on the framework being present). Fed the same two-section fixture through the real driver: correctly extracted `billing service`, `customer`, `credit`, `refunds` from the Refunds section and `calculator`, `shipping estimates` from Shipping, four `relates_concept` edges, every `mentions`/`relates_concept` edge meta correctly stamped `{"source":"llm","model":"ollama:phi3:mini"}`, and a second run against the same content reported a full cache hit (`processed=0, skipped=2`) with no further calls to Ollama - the caching mechanism verified against a real model's real output, not only against a fake one.

**Not yet done, tracked rather than skipped:** phase 5 (community detection, `hubs`/`communities`) remains untouched - phase 6 was built first at Brandon's explicit choice, not because 5 turned out to be unnecessary. `Query::docs()` was not extended to surface concepts or `mentions` edges - section 6.1's `docs` tool is specifically about the deterministic `documents` edge, and phase 6's own acceptance criteria (section 8's table) names no new query tool, so this stays a possible future addition rather than assumed scope. Only one provider driver exists (Ollama), matching "one provider driver" from that same acceptance row - nothing here generalizes to a second provider without writing one. Concept quality is a function of the configured model and prompt, not something this layer polices: `phi3:mini`'s real answers above include some overlapping concepts a stronger model might merge (`credit` and `customer` as separate ideas from what is arguably one relationship) - a small-model characteristic, not a driver defect. A concept node that stops being mentioned by anything after a section's content changes is never pruned - harmless clutter, not incorrect data, and not solved here. `--full` deletes the entire SQLite file before rebuilding, so it resets the semantic cache exactly the way it resets everything else - not a new limitation this phase introduces, just the existing behavior applying here too.

---

### 1.12 Phase 5 results (community detection and hubs)

Built at Brandon's explicit request ("vamos con la fase 5?"), out of numeric order - phase 6 (semantic docs) was built first, at Brandon's own earlier explicit choice (see 1.11), not because phase 5 turned out to be unnecessary.

**`Mapin\Analysis\WeightedGraph`** is a plain undirected weighted graph over integer node ids, with no dependency on `SqliteStore` or any Mapin-specific concept - Louvain itself is unit-testable against a hand-built graph with a known correct answer, independent of how a real codebase graph gets projected into one. Self-loops are tracked separately from ordinary edges rather than as a same-id adjacency entry, because Louvain's own multi-level aggregation needs them: collapsing a community into one node folds every edge that used to be internal to that community into a self-loop on the resulting meta-node, and the next level's modularity computation has to count that correctly (a self-loop contributes its full weight once to the graph's total weight but twice to its own node's degree - the standard convention) or every level after the first would silently be wrong.

**`Mapin\Analysis\Louvain`** is the standard two-phase algorithm (Blondel et al. 2008): local moving (each node joins whichever neighbouring community gives the best modularity gain, evaluated with the well-known simplified gain formula, or stays put) until a full pass moves nothing, then aggregation, repeated on the smaller graph until it stops shrinking. Deterministic by construction, not by convention: node iteration is always ascending id order, and a tied modularity gain always prefers the lower community id, with an epsilon guard against floating-point noise registering as a real difference - SPEC.md section 14's own gate for this phase ("same graph, same result across runs") holds regardless of PHP's own array-iteration or floating-point evaluation order, neither of which is otherwise guaranteed stable.

**`Mapin\Analysis\GraphProjection`** builds the projection section 8 describes, reused as-is by the `hubs` tool so its degree always means the same thing `mapin:communities` itself computed against. Node inclusion is an allowlist (`class`, `method`, `route`, `view`, `function` - cross-checked against every row of section 3.2's own edge table for which node types can ever be an endpoint of the nine tracked edge types), not a denylist - the real bug this phase's real-app check found, covered below.

**`Mapin\Analysis\CommunityDetector`** orchestrates: project the graph, pull nodes at or above the configured degree percentile (`config('mapin.communities.hub_percentile')`, defaulted to the top 1% section 16 itself proposed - closing that open question rather than leaving it unset) out before Louvain ever sees them, run Louvain on what remains, then reattach every excluded hub to whichever neighbour (from its real, full edge set, not the reduced graph) it shares the most weight with - processing hubs in a fixed order so an already-reattached hub can serve as another hub's own strongest neighbour too. Per-node membership is written to `nodes.meta.community` (as the community's representative node's own key, not an opaque internal id) via `mergeNodeMeta()` - the exact method phase 6 introduced for stamping a section's `llm_hash` without disturbing other meta a different extractor already wrote, reused here for the identical reason. A community-level summary (size, top five members by degree, dominant namespaces among class members) is written to the generic key-value `meta` table (`SqliteStore::setMeta()`/`getMeta()`, new - existing so far only for `schema_version`), since a community's own aggregate stats are not naturally one node's fact the way membership is.

**`hubs`** (`Query::hubs()`, `HubsTool`) reports degree always and `bridges` (SPEC.md section 8's "betweenness-lite": distinct neighbouring communities) only once `mapin:communities` has run - `null`, not zero, before then, so a caller can tell "not computed" apart from "genuinely bridges nothing". **`communities`** (`Query::communities()`, `CommunitiesTool`) reports the stored summary, or `found: false` before `mapin:communities` has ever run - per-node membership is not duplicated here, since it already surfaces through `node()`'s own generic `meta.community` field for free. Section 6.1's own table lists a `resolution?` argument for the `communities` tool; resolution is a Louvain parameter `mapin:communities` itself already takes (`--resolution=1.0`), and this tool only ever reads what that command last computed, so a resolution argument here would do nothing - treated as the same class of copy-paste drift already found and corrected once in section 3.1's node key table, not implemented as a dead parameter for the sake of matching the row literally.

**Two real bugs, both found only by running this against a real application, not by the automated fixture suite:**

1. **The first node filter was a denylist, and a ~20-node invented fixture could never have exposed how wrong that was.** The original `GraphProjection` excluded only `external` nodes and vendor-backed classes, which let every `table`, `middleware`, `doc`, `section`, `concept`, `component` and `file` node into the graph as a permanently isolated singleton - none of their own edge types (`maps_table`, `uses_middleware`, `documents`, `mentions`, `uses_component`, `declares`, ...) are among the nine SPEC.md section 8 actually tracks, so they were structurally incapable of ever merging with anything. Against the fixture, this just added a handful of harmless extra singletons, invisible to any of Phase5Test.php's assertions. Against the real application, it inflated the community count from a plausible 2,733 to a nonsensical 17,130 - roughly 10,000 of those were literally Markdown `section` nodes alone, the Markdown module's own byproduct nodes polluting an analysis that has nothing to do with documentation. Fixed by replacing the denylist with the allowlist described above.
2. **Fixing the filter did not retroactively clean up what the buggy version had already written.** `mergeNodeMeta()` only ever adds or updates a key, never removes one nothing in a given run touches - so the roughly 14,000 stale `meta.community` values the first (buggy) real run had already written to now-ineligible nodes survived the fix untouched, and kept showing up in `communityMembership()` right alongside the newly-correct ones. Found immediately after fixing bug 1, verifying against the same real graph a second time. Fixed with a new `SqliteStore::clearCommunityMeta()`, called at the start of every `CommunityDetector::write()` before writing fresh assignments, plus a dedicated regression test that reproduces the exact stale-state scenario by hand (no need for the old buggy code to still exist to prove the fix works).

**Verification.** `tests/Unit/LouvainTest.php` (7 tests): the textbook two-triangles-joined-by-one-bridge case splits correctly, determinism across repeated runs on the same graph, disconnected components each get their own community, an isolated node gets its own, relabeling anchors every community at its own lowest member id, and `WeightedGraph`'s own self-loop and repeated-edge-weight arithmetic. `tests/Unit/CommunityDetectorTest.php` (5 tests, store-level, no app boot): a seven-node hand-built graph with one deliberately unambiguous hub (weight-2 edge to one specific neighbour, so reattachment has exactly one correct answer regardless of SQL row order or PHP array iteration order) correctly excludes it, splits the two triangles it was bridging, and reattaches it to the right one; external and vendor-indexed nodes never get a community; two runs on the same graph produce identical membership and an identical summary; the summary itself reports size, top nodes and dominant namespaces correctly; and the stale-metadata regression test above. `tests/Feature/Phase5Test.php` (8 tests) exercises the real command/tool/MCP layer against the shared fixture - mechanical correctness only (a run completes and is deterministic, external/vendor nodes stay unassigned, `node()` surfaces membership through its own generic meta, `hubs`/`communities` behave correctly both before and after `mapin:communities` has run, `--json`/`--resolution` work, `mapin:query` drives the identical tool instances) - deliberately not claiming the fixture's own communities "align with known modules", since section 14's own acceptance gate for this phase is inherently a manual-review claim a 20-node toy app cannot make either way. 83 tests total (70 carried over, 13 new), PHPStan level 6 and Pint clean.

**Real-application verification**, matching this project's own established pattern (phases 2, 3 and 4 each did the identical fixture-then-real-app split): both fixes verified against the real application from section 4.2's benchmark (read-only against its own source; every write scoped to Mapin's own gitignored `storage/mapin/graph.sqlite`, its rebuildable artifact). After both fixes: 9,426 eligible nodes (down from the bogus 23,375), 2,733 communities (down from 17,130), 98 hub nodes excluded and reattached, computed in under a second. Manually reviewing the largest communities by size: each one's dominant namespaces clearly correspond to a single recognizable functional area of the real application (without naming real classes here, consistent with this document's own security discipline - see the GitHub-publish audit in the project's history) - a reporting module, a cash/billing module, a point-of-sale variant module, each appearing as its own distinct, correctly-separated community rather than one undifferentiated blob. The single highest-degree hub was the application's core transaction-record model, exactly the node real domain knowledge would predict; the highest bridge count of anything belonged not to that model but to the application's shared page layout template - correct and expected, since a template nearly every view in the app extends is definitionally the node that touches the most distinct communities, not necessarily the one with the most raw connections. Determinism was re-verified at this real scale too, not just in the unit tests: a full diff of every node's community assignment across two separate `mapin:communities` runs on the unchanged graph came back identical.

**Not yet done, tracked rather than skipped:** the fixture-based automated suite cannot and does not claim "aligns with known modules" - that is inherently a manual-review judgment, now made once against real data (above) rather than never made at all, but not something a future code change automatically re-verifies without doing the same real-app check again. Phase 7 (`JsExtractor`, `requests` edges) does not exist, so JS-originated calls are invisible to `impact`, `hubs` and `communities` alike - unchanged from every earlier phase's own disclosure of this. Community detection is manually triggered (`mapin:communities`) and never runs as part of a plain build, exactly matching section 8's own framing ("runs on the stored graph, never during extraction") - not a limitation, the documented design.

---

### 1.13 Phase 7 results (JS extraction)

Built at Brandon's explicit request ("fase 7 (JS)"), the phase 6 acceptance criteria closed the same day and the last remaining phase before release polish (phase 8).

**`Mapin\Extract\Js\JsExtractor`** matches section 1.3's own non-goal precisely: "Phase 7 maps HTTP calls in JS files to routes by URL; component trees and state flow are out of scope." Regex based, not a real JS/TS/JSX parser - the identical "good enough, not a full parser" call `BladeExtractor` already made for Blade directives, applied to a narrower surface still: `fetch(...)`, `axios.<verb>(...)`, `axios({...})`/`axios.request({...})`, `$.ajax({...})` and jQuery's `$.get`/`$.post` shorthand, matching only a literal string URL - a computed, templated or interpolated one is invisible on purpose, the same "no runtime-computed targets" non-goal every other extractor already respects. `.js`, `.jsx`, `.ts` and `.tsx` all discover under a shared `js` lang tag (`FileDiscovery`); `resources/js` joins the default `paths` list (Vite/Mix's own conventional source location), the identical kind of disclosed scope decision phase 4 made adding `docs`. Not an `Extractor` implementation, split into `nodes()`/`edges()` like `MarkdownExtractor`, for the same store-access reason: resolving a call whose verb does not match any route needs `SqliteStore::findRoutesByUri()`, which nothing in the plain `Extractor` interface's signature can reach. Wired into `BuildRunner`'s existing per-lang branching (the same shape phase 4 added for `'md'`, now joined by `'js'`) rather than a third pipeline. `requests` joins `impact`'s reverse edge types, grouped under a new `js_files` bucket (a `file` node, the only node type a `requests` edge's source is ever shaped as).

**Two real problems, both found only by running this against the real application - not the automated fixture suite, which is too small to reproduce either:**

1. **A `--full` rebuild of the real application now crashes on 512MB and needs several minutes even at 2GB - unrelated to this phase, but discovered while trying to verify it.** Reproduced identically with `resources/js` explicitly excluded from `--paths`, ruling out anything JS-related before looking further; the crash is `nikic/php-parser` exhausting memory mid-parse of an ordinary PHP file. The real application has grown from the 3,596 files phase 1's original benchmark measured to 4,657 now, with total nodes and edges roughly tripling (12,641 to 38,532 nodes at the time of this check) - not a Mapin defect, a real, disclosable finding that this application's own current size has outgrown the memory/time assumptions that benchmark was run under. Not fixed here (out of scope for JS extraction specifically), but worth flagging plainly rather than working around it silently: a `--full` rebuild on this application now needs a raised `memory_limit` and several minutes, not the original 33-43 seconds at 512MB.
2. **The first version matched every call by URL alone, discarding a verb an explicit `axios.<verb>(...)` call already states with full confidence.** Checked against the real application (read-only; every write scoped to Mapin's own gitignored `storage/mapin/graph.sqlite`): the single largest source of "ambiguous" URLs turned out to be `axios.get('/admin/cart', ...)` and `axios.post('/admin/cart', ...)` as two deliberate, separate calls a few hundred lines apart in the same real POS component - not vague or interpolated code, exactly the shape this extractor exists to resolve. `axios.<verb>(...)` names the verb as directly and unambiguously as `new X()` names a class, not a heuristic to be distrusted, so matching by URL alone threw away real information for no reason. Fixed by trying the exact `(verb, URL)` route key first, falling back to URL-only matching (a clean single match, or a genuine ambiguity reported in `unresolved`) only when the detected verb does not resolve. A related, smaller fix found the same way: a bare `fetch(url, { headers: {...} })` with no `method` key, or an `axios`/`$.ajax` object-form call with no `method`/`type` key, now defaults the verb to GET - each library's own documented default, not a guess, the same standard section 3.3 already applies to a `catch` type guaranteed by `Throwable`.

**Verification.** `tests/Feature/Phase7Test.php` (9 tests) uses its own small fixture (`tests/Fixtures/js/api.js`), reusing the shared library fixture only for its routes (which `JsExtractor`'s edges need to already exist) - the JS fixture is copied separately, so this phase never touches or needs to regenerate the golden snapshot. Covers every call shape above, both directions of the verb-priority fix (an explicit verb resolving cleanly despite a shared URI, and the URL-only fallback still reporting a genuine ambiguity when neither registered verb is GET, so the new default cannot silently paper over it), the GET default itself, a literal URL matching no route at all (silently ignored, the identical "zero matches = not a reference" rule the Markdown module already follows), and `impact`'s new `js_files` bucket. `mapinEdgeExists()`, previously declared inside `Phase4Test.php` alone, moved to `tests/Pest.php` alongside `mapinCopyPhase2Fixtures()` while writing this phase's own tests - the identical latent fragility that function's own docblock already warned against (a global function declared inside one test file is only defined when that specific file is required, which running a single other file by path does not guarantee), simply never hit until a second phase needed the same helper. 92 tests total (83 carried over, 9 new), PHPStan level 6 and Pint clean.

Re-verified against the real application after both fixes (forcing only the 101 JS files to be re-seen as changed - deleting their `files` rows, which `ON DELETE CASCADE` also clears their stale nodes/edges for, rather than another multi-minute `--full` rebuild unrelated to what changed): 101 `requests` edges, zero `requests` rows left in `unresolved` - every real call in the application resolved correctly. `impact` on a real controller method reached by a route a real JS component requests correctly listed that component under `js_files` at the expected depth, end to end through the real command, not just the extractor in isolation.

**Not yet done, tracked rather than skipped:** component trees and state flow remain explicitly out of scope, per section 1.3's own non-goal - this was never attempted. A URL built from string concatenation or template-literal interpolation is invisible, matching every other extractor's "no runtime-computed targets" non-goal - not a JS-specific gap. The real application's own `--full`-rebuild memory/time regression (finding 1 above) is disclosed, not fixed - it belongs to `PhpExtractor`/`Resolver`'s own memory profile at the application's current size, not to this phase's actual scope.

---

### 1.14 Phase 8 results (release polish)

Built at Brandon's explicit request ("fase 8 (release)"), the last phase - documentation, an extractor-pluggability gap found while writing that documentation and fixed rather than just disclosed, CI actually made to pass rather than assumed to, and a real fresh-install verification on both supported major Laravel versions. Tagging `v0.1.0`, publishing to Packagist, and any CI secret change are explicitly not part of this section's own work - section 13's own "ask first" list, honoured by stopping short of them here rather than doing them and asking forgiveness.

**CI had never actually been run since the very first commit.** Discovered by checking `gh run list` after pushing phase 7's commit and finding the first commit's own workflow run had already failed, three-plus hours earlier, unnoticed - the workflow file existing was never evidence it worked, exactly the same "verify, don't assume" discipline every other phase's real-app check already applies, just aimed at CI instead of a real Laravel application this time. Five real, distinct problems, each reproduced locally first (an isolated `/tmp` copy, never the real application), then fixed, then confirmed green on the actual GitHub Actions run rather than by re-reading the YAML:

1. `pestphp/pest-plugin-laravel` was required but never used (confirmed by grep for its own namespace across the whole test suite) and its own release matrix cannot simultaneously span Laravel 11, 12 and 13 once problem 3 below is in the mix - removed outright.
2. Testbench's own bundled skeleton views (`welcome.blade.php`, `errors/*.blade.php`) leaked into a genuinely fresh install's golden snapshot - invisible in a long-lived local dev container that had never run the test suite from a truly clean state, only visible in CI's own fresh checkout. Fixed via `config('mapin.exclude')`, set in `TestCase::defineEnvironment()`.
3. Every current Laravel 11.x patch release is flagged by a Packagist security advisory, and Composer's own install-time `policy.advisories.block` (a different, newer mechanism than `composer audit`) refuses to resolve any of them as a result - reproduced identically against a genuinely fresh `laravel/laravel` skeleton, confirming this is a real, current, widespread condition affecting any Laravel 11 install right now, not something specific to this package's own dependencies. Scoped around with `COMPOSER_NO_BLOCKING: 1` in the workflow's own `env:` block.
4. No release of `orchestra/testbench` supports Laravel 13 at all, confirmed from the actual Composer error listing every testbench version's own `laravel/framework` constraint, none reaching `13.*` - a genuine, currently unfixable external limitation, not a bug here. Handled with `continue-on-error: ${{ matrix.laravel == '13.*' }}`, chosen deliberately over excluding that matrix leg outright so the expected failure stays visible in every run rather than silently disappearing.
5. The committed golden snapshot itself included two Laravel-version-conditional default routes (`storage/{path}` GET and PUT) not present in every supported Laravel version - fixed with an allowlist filter in `GoldenTest.php`'s own snapshot function, keeping only routes whose `meta.action` starts with `Fixture\`, and excluding any edge touching a route the filter drops.

**The extractor-pluggability gap:** about to document the `Extractor` interface in `docs/EXTENDING.md`, and deliberately checking section 4's and section 11's own promise ("extractors are registered through the service provider and can be added by the host app or by third-party packages" / "keep extractors behind the `Extractor` interface so host apps and plugins can add their own") against the real code before writing it down, rather than assuming a promise this document itself already made had actually been kept. It had not: `BuildRunner::run()` hardcoded exactly `[$phpExtractor, new BladeExtractor]`, with no registration path at all. Fixed properly, not just disclosed as a gap the way the JS/Markdown limitation below is:
- `config('mapin.extractors')`, a list of FQCNs implementing `Extractor`, resolved through the container in `BuildCommand::handle()` and passed into a new `array $extraExtractors = []` parameter on `BuildRunner::run()`.
- A second, deeper problem surfaced while designing how to actually test the first fix rather than just claim it: `extractWith()`'s original "first supporting extractor wins" short-circuit meant a plugin extractor also supporting `.php` files could never get a turn at all, since `PhpExtractor` would always claim `.php` files first. Rewritten from first-match-wins to accumulate-and-merge - every extractor whose `supports()` returns true for a file contributes its own nodes, edges and warnings, all merged into one `Fragment` - unchanged behaviour for the two built-in extractors, whose own `supports()` checks are mutually exclusive by language anyway, so at most one of them ever matched a given file regardless.
- Verified end to end, not just unit-tested in isolation: `tests/Support/PluginTagExtractor.php`, a minimal test-only `Extractor` registered solely through `config(['mapin.extractors' => [...]])` inside one test, proves the real wiring (`BuildCommand` resolving config through the container, `BuildRunner` actually invoking it) rather than that the interface can merely be implemented. The test asserts both the plugin's own `external:plugin-tag:...` node and `PhpExtractor`'s own completely ordinary `class:Fixture\Services\TenantContext` node exist after one build - the plugin adds to core extraction, it does not replace it.
- `RouteExtractor`, `BindingExtractor` and `ScheduleExtractor` (whole-router/container/kernel input, not per-file) and `MarkdownExtractor`/`JsExtractor` (need store access to resolve a reference against the rest of the graph, hence their own `nodes()`/`edges()` split) remain genuinely unreachable through `config('mapin.extractors')` - `docs/EXTENDING.md` says so plainly rather than implying the gap above closed all of it. No `ToolSpec` (query/MCP tool) plugin mechanism exists either, and grepping this document's own history confirms none was ever promised - `docs/EXTENDING.md` does not claim one, and points out the existing generic tools already reach any node type by its own key convention without needing a dedicated tool.

**Documentation written:** `README.md` and `README.es.md` (why, requirements, install, quick start, MCP client setup, what it builds, the boundaries this package holds itself to, matching section 13's own Never list), `CONTRIBUTING.md` (setup, checks, code style, and - explicitly - why fixture-only tests are not the whole story, naming the real bugs this phase and phases 5/7 alike found only against a real application), `CHANGELOG.md` (Keep a Changelog format, one `[Unreleased]` section), `docs/EXTENDING.md` (above). `docs/MCP.md` itself was found to be stale while cross-checking it against `README.md`'s own MCP section - its tools table still claimed `hubs`, `communities` and `docs` "are not registered yet", true when first written, false since phase 5 and phase 6 landed; corrected.

**Real fresh-install verification, the phase's own acceptance gate ("fresh install on a clean Laravel 11 and 13 app works from the README alone") - done literally, not assumed.** A genuinely fresh `composer create-project laravel/laravel ... "^11.0"` and a second, separate `"^13.0"` skeleton, each in its own throwaway directory inside `vendor-app-dev`, each requiring this package only through a Composer path repository pointing at the real local checkout (`"options": {"symlink": false}`, a real file copy rather than a symlink, for realism) - the only concession to this package not being tagged and published yet, and the reason `dev-main` rather than a version constraint had to be named explicitly. Two real, install-blocking findings, both applying identically to Laravel 11 and Laravel 13 - neither is Laravel-version-specific:

1. *(Out of date since 2026-09-14, when `laravel/mcp` 1.0.0 shipped. See section 1.25.)* **`laravel/mcp ^1.0.0-beta.1` has no stable release, and a fresh Laravel app's own default `minimum-stability: stable` rejects it outright** - independent of whether this package itself is tagged: even a real, stable `v0.1.0` git tag would satisfy Composer's own stability rules for *this* package, but the transitive `laravel/mcp` requirement would still fail under a consumer's default settings regardless. Not a temporary pre-tag artifact - a real, permanent requirement for every future installer until `laravel/mcp` itself ships a stable release. `README.md`/`README.es.md`'s Install sections were missing this entirely; fixed with an explicit `composer config minimum-stability beta` + `composer config prefer-stable true` step, explained as ongoing rather than a one-time setup quirk. This is the single most important finding of this phase - without it, the README as originally written would have failed for every real reader at the very first command.
2. *(Changed in section 1.27: the ratio now counts the project's own files only.)* **`mapin:doctor`'s `unresolved_ratio` check fails on both fresh skeletons** (0.622 on Laravel 11, 0.628 on Laravel 13, against a `< 0.5` threshold) - confirmed as expected, not a bug, by contrast with the real application's own `unresolved_ratio` of 0.122 on the same check: a skeleton with almost no first-party code has almost nothing for a call to resolve against, so the ratio is naturally high right after install and becomes a meaningful signal only once real application code exists. `README.md`/`README.es.md`'s Quick start sections now say so, so a first-time reader isn't alarmed by a failing health check before writing a single line of their own code.

With both applied, the full quick-start pipeline was run for real against each fresh skeleton, not assumed from the Laravel 11 result alone: `vendor:publish --tag=mapin-config` (config copied correctly), `mapin:build --full` (Laravel 11: 2,408 files, 4,992 nodes, 2,531 edges, 4,155 unresolved, 13.91s; Laravel 13: 2,668 files, 5,654 nodes, 2,926 edges, 4,919 unresolved, 17.19s - no crash, no anomaly, both comfortably fast against a trivial app), `mapin:find User --json` (found both the app's own `App\Models\User` and the framework's `Illuminate\Foundation\Auth\User`, correctly distinguished by `project: true/false`), and `mapin:mcp` (starts and exits cleanly on stdin EOF, confirming no boot-time fatal error, the appropriate bounded check for a command whose real job is to block on stdio forever). Both throwaway directories were deleted afterward; nothing under this verification touched the real application beyond its own gitignored `storage/mapin/graph.sqlite`, matching every other phase's own real-app discipline.

**Verification.** The existing 92-test suite (Pest, PHPStan level 6, Pint) re-run clean after every change in this phase, same as every prior phase - this phase's own new coverage is the CI matrix itself going green on the actual GitHub Actions run (not locally reproduced alone) and the two fresh-install runs above, neither of which fits naturally into the fixture-based automated suite (a fresh Composer install, by definition, cannot be exercised by a test running inside an already-installed package's own repository).

**Not yet done, deliberately, per section 13's own boundary:** `v0.1.0` is not tagged, this package is not published to Packagist, and no CI secret was touched - all three require asking Brandon first and getting a clear go-ahead, not something this phase does on its own initiative even though everything else it needed is now in place.

---

### 1.15 Query misses tracking (built 2026-09-08, post-release)

Built at Brandon's explicit request, after v0.1.1 shipped: he wants every session that queries the graph and comes up empty to leave a trace, so he and Lauti can periodically review what the graph couldn't answer and close real gaps in the extractor - not something either of them has to remember to write down by hand.

**`query_misses`** (section 5), a new table bumping schema to version 3. `Query::envelope()` (section 6) writes one row here on every `found: false` answer - the one place CLI and MCP already converge, so this covers all 14 tools without touching any of them individually. Getting the semantics right meant reading `Query.php` closely first, not assuming a uniform rule: a `found: false` in this codebase specifically means the *node/key/route being searched for* does not exist - `callers`/`callees`/`impact`/`docs`/`hubs`/`unresolved`/`stats` all treat an empty result on a real node as `found: true` (SPEC.md's own "never answer with an approximate match" discipline already required this distinction to exist; this feature only had to respect it, not invent it), and `path()` treats "both nodes exist, no route within `max_depth`" the same way. None of those legitimate empty results write a row here - confirmed by a dedicated test asserting a real method with zero real callers produces zero misses.

**`mapin:misses`** (section 9), the one deliberate exception to section 13's "never write outside `storage/`" - and only when a human runs it. Exports every unexported row to a JSONL file inside the *host* project (default `docs/mapin-misses.jsonl`), one line per miss, then marks those rows exported (`exported_at`) so a second run reports zero and never duplicates a line. This is also why the file lives in the host project's own repo, never inside this package's own `vendor/` directory: multiple teammates across different machines need to write to the *same* file and commit it together, which only works if it is versioned in *their* repository, not shipped as part of this one.

**The privacy question this raised, and how it's answered for good, not just for now.** Brandon asked directly, before any of this was built: if the capture mechanism lived inside this package's own code, would a third party who installs Mapin end up reporting their own project's route names and gaps back to us? The answer had to be an unambiguous no, and section 13 point 7 now says so as a first-class boundary, not an afterthought: `query_misses` never leaves the *local* `graph.sqlite` on its own, `mapin:misses` never makes a network call, and it only ever writes into the project that is running it - there is no path in this feature, today or by design, for one installation's misses to reach another party.

**Verification.** 5 new tests (2 unit, store-level, in `SqliteStoreTest.php` - recording a miss round-trips its JSON correctly, and `markQueryMissesExported` scopes to exact ids rather than a point in time; 3 feature, in the new `QueryMissesTest.php` - the empty-result-is-not-a-miss distinction above, `mapin:misses` exporting then reporting nothing new, and a second batch appending rather than overwriting). 101 tests total, PHPStan level 6 and Pint clean.

**Real-application verification**, same discipline as every other phase: schema bump against the real application forced the full rebuild the schema change always promises (292s, 25,754 nodes and 74,432 edges - both figures still matching `SqliteStore::counts()` exactly, confirming the 1.14 count-accuracy fix holds under this change too), then two real misses generated on purpose (`mapin:find` and `mapin:route` against names invented not to exist), exported for real to `docs/mapin-misses.jsonl` inside the real application's own repository, and a second `mapin:misses` run confirmed idempotent (`exported: 0`, file unchanged at 2 lines). The test file was deleted afterward and the real application's own `vendor/` restored to its normal Composer-managed state - nothing under this verification was left behind.

**Not yet done, tracked rather than skipped:** no size cap or rotation on `query_misses` or the exported JSONL - left as an open question for whenever it becomes a real problem, not solved speculatively. No configuration to disable the capture (SPEC.md's own "don't design for hypothetical future requirements" - nothing has asked for an opt-out yet, and the mechanism is purely local and low-cost by construction).

---

### 1.16 Automatic rebuild via git hooks (built 2026-09-08, closing a gap disclosed since phase 8)

Built at Brandon's explicit request ("avancemos con el hook"), closing the gap every phase since release has disclosed plainly: unlike graphify, this package never rebuilt itself automatically. graphify's own history (retired predecessor, section 13's own reasoning) is the direct precedent and the direct reason this is a *local*, per-developer hook rather than a shared one: graphify originally ran via a git hook too, until it started saturating a *shared* server's CPU and had to move to a post-deploy hook instead. That risk doesn't apply here - this package has no shared graph to begin with (`graph.sqlite` is local and gitignored per developer, SPEC.md section 13 point 2), so each developer's own git hook only ever spends their own machine's own resources, on their own graph.

**`mapin:install-hooks`** writes a `post-commit` and a `post-merge` hook that run `mapin:build` in the background (`(cd "$(git rev-parse --show-toplevel)" && <command> > /dev/null 2>&1 &)`) - backgrounded on purpose, so a commit or merge is never blocked waiting for a rebuild, even though the common case (an incremental build touching a handful of files) is already fast enough not to need that. `--command` is deliberately not hardcoded to `php artisan mapin:build`: a real host application may run entirely inside Docker (this project's own real verification target does), where the actual command is `docker exec <container> php artisan mapin:build` - assuming a bare host PHP would have been wrong for the one real application this was tested against.

**Two real design questions, resolved by reading how git itself behaves rather than assuming:**
1. **Never overwrite an existing hook wholesale.** A project may already have its own `post-commit`/`post-merge` for something unrelated. The installed block is wrapped in a unique marker comment (`# mapin:auto-build ... # mapin:auto-build end`) and only *that* block is replaced on reinstall (a `preg_replace` scoped to the markers) - everything else in the file, before or after, survives untouched. Confirmed with a dedicated test that plants a fake hook with unrelated content first.
2. **Where the git hooks directory actually is.** Not assumed to be `<base_path>/.git/hooks` - resolved via `git rev-parse --git-dir` run from `base_path()`, the same command git itself uses, so a project with a relocated or worktree-style `.git` still resolves correctly.

**Verification.** 5 new tests in `InstallHooksCommandTest.php`: hooks are created, executable, and contain both the marker and the exact `--command` given; running the install twice does not duplicate the block; an existing hook's own unrelated content survives a (re)install; reinstalling with a *different* `--command` replaces only mapin's own block, not content added around it; and a genuine non-repository fails with exit 1. That last test needed a real standalone temp directory rather than just deleting `.git` from Testbench's own skeleton app - that skeleton lives inside this package's own `vendor/`, itself inside this package's own real git repository, so git found the real repo by walking up the directory tree exactly as git is supposed to, the same way it would for any file genuinely nested inside a real project's repo. Not a bug in the command; a reminder that "delete the marker of the thing I'm testing" and "genuinely isolate the test" are not always the same action. 106 tests total, PHPStan level 6 and Pint clean.

**Real-application verification**, deliberately without leaving a throwaway commit in the real application's own history: hooks were installed for real (`--command="docker exec vendor-app-dev php artisan mapin:build"`, since the real target runs entirely inside Docker), a real file was touched, and the installed `post-commit` script was run directly (`sh .git/hooks/post-commit`) - the same thing git itself runs after a real commit, without needing to create one. It returned immediately (backgrounded, confirmed non-blocking) and the graph updated itself within a few seconds, confirmed by `mapin:stats`'s own `last_build.finished_at` moving forward with no command run by hand. The touched file was reverted, `vendor/` was restored to its normal Composer-managed state, and the hooks themselves were left installed in the real repository, since that is the actual point of this feature - the first hook is now the same one Brandon works under day to day, not a demo.

---

### 1.17 Vendor class methods surviving an incremental build (built 2026-09-08, the real cause behind a slice of the unresolved audit)

Started as an audit of the ~11,000 unresolved `calls` rows against the real application - Brandon wanted to know whether `BladeExtractor`'s own regex-not-a-parser gap was worth closing before anything else. It wasn't (zero of those rows came from a `.blade.php` file - confirmed by joining `unresolved` against `files` and grouping by extension), and the dominant pattern (variables losing their type through long Eloquent/query-builder chains) is the same non-goal this document already accepted since the spike. But one real, sizeable pattern stood out: 371 of those rows (about 3.4% of all unresolved calls) began with `redirect()` or `back()`. That number turned into a much larger finding once actually chased down, not assumed.

**First hypothesis, disproven by reading Laravel's own real source before writing anything.** The obvious guess - "Mapin doesn't know what `redirect()`/`back()` return" - is wrong. `redirect()` has a native union return type (`Redirector|RedirectResponse`), and `TypeExpr::fromNode()` already takes the first union member; `Redirector::back()`/`to()`/`route()` have a plain, unconditional `@return \Illuminate\Http\RedirectResponse` docblock, exactly the simple case `TypeExpr::extractReturnExpr()`/`fromDoc()` already handles. Confirmed empirically before touching any code: a fresh `mapin:build --full` resolved a real `redirect()->back()->withInput()` chain perfectly, edge for edge, no special case needed.

**The real bug, found by comparing that same chain across a full build and the very next incremental one.** `ClassMeta->methods` (return types included) is extracted correctly for every class, vendor or project - `DeclarationVisitor::visitMethod()` has no `isProject` gate. But `ClassMeta::toMeta()` (what actually gets written to `nodes.meta`) never serialized `methods`, for any class. The only way `SqliteStore::hydrateIndex()` can rebuild `->methods` on an incremental build (one that doesn't re-parse a given file) is from that class's own `method:` nodes - and those are only ever created for `project: true` classes (`PhpExtractor::buildClass()`'s own `if ($class->project)` gate, a deliberate choice from phase 1 so the graph isn't saturated with thousands of Illuminate methods). A vendor file only gets re-parsed when its content hash changes (rare - essentially only `composer update`) or on `--full`. The practical consequence: after a project's first `--full`, every incremental build silently forgets a little more about what vendor classes can do - not because a type was ever genuinely unknown, but because it was known once, during whichever build last happened to touch that exact file, and then had no way to survive being remembered. This degrades monotonically with normal, correct use of the tool - the more incremental builds a project runs, the worse chained calls through vendor code resolve, with no file of the caller's own ever needing to change. Exactly the class of problem section 13's own "never leave a stale graph silently" boundary exists to catch, just not the shape anyone had gone looking for yet.

**Fix, kept to the one place this needed to change:** `ClassMeta::toMeta()` now includes `methods` in the persisted JSON, but only when `! $this->project` - project classes already get this back for free from their own `method:` nodes, so persisting it twice there would just be dead weight on every project class's own node. `ClassMeta::fromMeta()` loads it back when present. `SqliteStore::hydrateIndex()` needed no change at all: for project classes its own `method:`-node query still repopulates `->methods` from scratch exactly as before; for vendor classes that query now simply finds nothing to add, because there was never anything to add - the vendor class already arrived with its methods intact from `fromMeta()`.

**Verification.** A dedicated fixture (`tests/Fixtures/vendor-degradation/`, its own `FakeVendor\Redirector`/`RedirectResponse` with a docblock-only return, deliberately outside the shared golden fixture) and a new test, `VendorMethodPersistenceTest.php`, that does exactly what exposed the bug: full build, confirm the chain resolves; touch only the caller; incremental build; confirm it still resolves. Written to fail without the fix and confirmed it actually does - reverted the fix via a tagged git stash, watched the test fail at exactly the incremental-build assertion (not the full-build one), restored the fix, watched it pass again. 107 tests total, PHPStan level 6 and Pint clean.

**Real-application verification, twice, in two different real environments - not the same fixture-then-real-app split as usual, because the fix touches how vendor code is remembered across builds specifically, which no single fixture-scale project could exercise as convincingly as an actual full-size vendor tree.** First, against the real application directly (before its own working tree moved to other work mid-session): a full build resolved the real chain perfectly; the very next incremental one lost it, exactly as the bug predicted - not a fixture recreation, the actual failure, caught live. Second, once the fix was written, against a second real Laravel 13 application (a separate, deliberately-isolated pentesting lab environment, refreshed for this verification with a real `composer install` under PHP 8.3): full build, then an incremental build touching only one new file - `Illuminate\Routing\Redirector` was not re-parsed in that second build - and the chain still resolved end to end, edge for edge, zero unresolved for that file. Both throwaway files and directories were removed afterward, and the second environment's own `composer.json` was restored to depend on the published package rather than the local path used to test the unreleased fix.

**Not yet done, disclosed rather than assumed away:** the audit that started this only fully explains a slice of the ~11,000 unresolved calls - the `redirect()`/`back()` pattern specifically, and by extension any other vendor method chain a future incremental build might have been silently forgetting the same way. The bulk of the remainder is still the accepted non-goal (untyped parameters, long builder chains) this document has named since the spike, unchanged by this fix. No attempt was made to retroactively re-audit the full unresolved count against a graph rebuilt with this fix in place - that number will now naturally improve on the real application's own next `--full`, not something worth re-measuring by hand here.

---

### 1.18 `findNodes()` ranking a short-name search against the wrong column (found 2026-09-08, reported from real use)

Reported by a separate Claude session doing real work against this graph, not found by this project's own testing: `mapin:find "ServiceOrder"` answered `found: false` for a plain Eloquent model that genuinely exists, with the graph fully up to date. Brandon named it explicitly as the one to fix first, ahead of two other reports in the same message, because "es el caso de uso más básico de la herramienta" - a short-name search is the primary way section 6.1 itself documents `find()` being called, not an edge case.

**Confirmed the node was never actually missing** before looking at ranking logic at all - `class:App\Models\ServiceOrder` existed in `nodes` with id 6694. So the bug was somewhere between "the row exists" and "the query returns it," not in extraction.

**Root cause, found by reading `SqliteStore::findNodes()` next to `Query::exactMatches()` rather than assuming they agreed.** `exactMatches()` (1.17's neighbor in this same file, unrelated bug) correctly treats a key match, a full-name match, or a match on the segment after the last `\` as exact - but it can only rank rows `findNodes()` actually hands it, and that method's own `ORDER BY (nodes.key = :exact2) DESC` compares the search term against a node's *full* `key` (`"class:App\Models\ServiceOrder"`), which a bare short name like `"ServiceOrder"` can never equal. For every short-name search, that `ORDER BY` was a silent no-op - rows came back in whatever order SQLite's own query plan happened to produce, then got cut at `LIMIT 25`. Confirmed empirically, not assumed: a direct SQL query replicating `findNodes()`'s exact `WHERE`/`LIMIT` against the real application's graph returned 226 rows matching `LIKE '%ServiceOrder%'` (other classes it's a substring of, their methods, their files, route and doc mentions), and the real node was not among the first 25.

**Fix.** Two more `ORDER BY` terms, mirroring in SQL the same two extra rules `exactMatches()` already applies in PHP: `(nodes.name = :name2) DESC` (full-name match, e.g. a function or route key without a class prefix) and `(nodes.name LIKE :suffix) DESC` with `:suffix = '%\' . $name` (the node's own `name` ending in `\` + the search term - the short-class-name case that was the actual failure). This only changes which 25 rows survive the cut and their order among themselves - `exactMatches()` itself needed no change, it was already correct, just starved of the row it needed to see.

**Verification.** A new test in `SqliteStoreTest.php`: 30 decoy nodes each containing `"ServiceOrder"` as a substring (never an exact key or short-name match) plus the real node inserted last (highest rowid, the one a plain insertion-order `LIMIT 25` would drop first), asserting the real node survives. Deliberately calls `findNodes()` with no `$type` filter, matching how `Query::find()` actually calls it in the common case - an earlier version of this test passed a `NodeType` filter and, by coincidence, kept passing even with the bug still in place: filtering by type let SQLite walk the `nodes_type(type, name)` index in name order, and `"ServiceOrder"` (no numeric suffix) sorts before `"ServiceOrder0"..."ServiceOrder29"` lexicographically, masking the exact failure mode this fix targets. A test that passes for the wrong reason is worse than no test - re-verified by reverting the fix via a tagged git stash and confirming the corrected (no-`$type`) test fails at exactly the assertion it should, then restoring the fix and confirming it passes again. 108 tests total, PHPStan level 6 and Pint clean.

**Real-application verification.** The fixed `SqliteStore.php` was copied directly into the real application's installed `vendor/nexvia-solutions/mapin` (no `composer.json`/`composer.lock` changes, since this application depends on the published package rather than a local path repository) and `mapin:find "ServiceOrder"` was re-run against the same on-disk graph used to discover the bug (`files_changed_since_build: 0`, no rebuild needed - this is a query-layer fix, not an extraction one): `found: true`, `class:App\Models\ServiceOrder`, confidence 1.0. Afterward `vendor/nexvia-solutions/mapin` was deleted and reinstalled from scratch via `composer install` to confirm the real application's own runtime state was restored to exactly the published package, not left holding the unreleased fix.

---

### 1.19 The MCP server never completing a classic handshake (found 2026-09-08, reported from real use)

*Superseded: `laravel/mcp` 1.0.0 handles this natively and the shim described here was removed. See section 1.25.*

The second of three real bugs reported in the same message from a separate Claude session doing real work against `mapin:mcp` - the other two are 1.18 (fixed first, named explicitly as higher priority: "es el caso de uso más básico de la herramienta") and the `graph_staleness` hash-length mismatch (open). Reported symptom: the MCP connection never completes at all - not a wrong answer, no answer.

**Reproduced directly, not inferred from the report.** A raw `initialize` JSON-RPC request piped over stdio into `php artisan mapin:mcp` (bypassing any client entirely) came back:
```json
{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"The [initialize] handshake was removed in MCP 2026-07-28. Send the protocol version in the request [_meta] instead.","data":{"supported":["2026-07-28"]}}}
```

**Root cause: an upstream, deliberate BC break, not a Mapin bug.** `laravel/mcp` v1.0.0-beta.1 (Mapin's own pinned dependency, `composer.json`'s `^1.0.0-beta.1`) shipped [PR #296](https://github.com/laravel/mcp/pull/296), which drops the classic `initialize` handshake entirely in favor of MCP `2026-07-28`'s per-request `_meta.protocolVersion` - `Laravel\Mcp\Server::handle()` rejects any `initialize` call outright unless a handler has been explicitly registered for it (`! isset($this->methods['initialize'])`), and no built-in handler exists for it in this release; `ProtocolVersion::serverSupported()` also returns only the newest version by default. Confirmed this is not accidental: the same PR's own description names the exact escape hatch - "A server that still needs the old handshake can register it with `addMethod('initialize', ...)`; the rejection only fires when no handler is registered." Checked `dev-main` (unreleased, ahead of the tagged beta) too, in case this had already been addressed there - [PR #304](https://github.com/laravel/mcp/pull/304) does add legacy-era negotiation, but only to the package's own MCP *client* (`Laravel\Mcp\Client`, for a Laravel app calling *out* to other MCP servers) - the *server* role Mapin actually uses gained no such fallback.

**Registering a handler alone is not enough, found by reading `Server::handle()` past the first check rather than assuming the fix stops there.** Every request - not just `initialize` - goes through `validateProtocolMeta()` right after, which unconditionally demands `_meta.protocolVersion` and `_meta.clientCapabilities`. A classic client never sends `_meta` at all, on `initialize` or on anything after it: it negotiates the protocol version once, up front, and expects that to hold for the rest of the session - the entire point of the new per-request `_meta` mechanism is to replace that session-level assumption. A handler for `initialize` alone would pass that first message and then break on the very next one (`tools/list`, `tools/call`, ...).

**Fix, both pieces contained inside Mapin's own `MapinServer` - no vendor patching, no dependency downgrade (the user-facing alternative considered and declined: pinning to a pre-1.0 `laravel/mcp` release that still speaks classic `initialize` natively, at the cost of rewriting `MapinServer`/the fourteen `ToolAdapter` classes against a different, older API surface):**
1. `Mapin\Mcp\Methods\LegacyInitialize` (`Laravel\Mcp\Server\Contracts\Method`), registered via `MapinServer::boot()`'s `$this->addMethod('initialize', LegacyInitialize::class)`. Answers with `protocolVersion` (echoing the client's requested version when it's one `ProtocolVersion::initializeSupported()` actually lists, falling back to the newest of those otherwise - never inventing a version outside what the package itself claims to still understand), `capabilities`, `serverInfo`, and `instructions` - the classic `InitializeResult` shape, not the newer `server/discover` one `Laravel\Mcp\Server\Methods\Discover` already answers with for `2026-07-28` clients.
2. `MapinServer::validateProtocolMeta()` overridden to return immediately when `$request->meta()` is `null` - `_meta`'s outright *absence* is itself the signal a `2026-07-28`-aware client would never produce (that client always sends it, on every request, by construction), so no per-session state needs tracking to tell a legacy request from a modern one; a request that does carry `_meta` still goes through the full, unmodified `parent::validateProtocolMeta()` check, `ErrorCode::UNSUPPORTED_PROTOCOL_VERSION` included.

`notifications/initialized` (the classic handshake's own closing message) needed no handling at all: `Server::handle()` already returns immediately for any JSON-RPC message with no `id`, regardless of method name, before either check in this fix ever runs.

**Verification.** Three new tests in `McpLegacyHandshakeTest.php`, driving raw JSON-RPC through `MapinServer::handle()` via a minimal in-memory `Transport` fake (`MapinServer::tool()`, what every other MCP test in this suite uses, calls a tool directly and never exercises `handle()`/`validateProtocolMeta()` at all - the exact layer this bug lives in): a classic `initialize` now answers correctly; a full session (`initialize` → `notifications/initialized` → a `tools/list` carrying no `_meta`) completes end to end with a real tool list back; and a modern request whose `_meta.protocolVersion` names an unsupported version is still rejected exactly as before - confirming the relaxation is legacy-only; and does not weaken the strict path any client speaking `2026-07-28` still relies on. Reverted the fix via a tagged git stash first and confirmed the first two tests fail with exactly the original upstream error surfaced as a JSON-RPC `error` response (the third, modern-path test correctly keeps passing either way), then restored the fix and confirmed all three pass. 111 tests total, PHPStan level 6 and Pint clean.

**Real-application verification.** Both new files copied directly into the real application's installed `vendor/nexvia-solutions/mapin` (`composer dump-autoload -o` after, so the new `LegacyInitialize` class resolves), then a full three-message classic session piped over stdio into the real `php artisan mapin:mcp`: `initialize` answered with the negotiated version, server info, and instructions; the `initialized` notification produced no response, correctly; `tools/list` (no `_meta`) answered with the real application's full fourteen-tool list. A separate run confirmed the modern path is untouched: a `server/discover` carrying valid `_meta` succeeded, and a `tools/list` whose `_meta.protocolVersion` named an unsupported version was still rejected with the same `UNSUPPORTED_PROTOCOL_VERSION` error as before this fix. `vendor/nexvia-solutions/mapin` was deleted and reinstalled from scratch via `composer install` afterward, restoring the real application's runtime state to exactly the published package.

**Not yet done, disclosed rather than assumed away:** `ProtocolVersion::initializeSupported()` (the package's own list of versions the classic handshake still answers for) names only `2025-11-25` and `2025-06-18`; a client opening with an older classic version (`2025-03-26`, `2024-11-05`) still gets a version it didn't ask for in the response, matching how the package's own `Discover` method already treats version selection - not a gap this fix introduced. If `laravel/mcp` ever ships its own native backward-compatible server handshake in a later release, this shim becomes redundant, not wrong; nothing here assumes it is permanent.

---

### 1.20 `graph_staleness` comparing hashes of two different lengths (found 2026-09-08, reported from real use)

The third of three real bugs reported together in one message from a separate Claude session doing real work against Mapin - 1.18 (fixed first, "el caso de uso más básico") and 1.19 (fixed second, "nunca conecta") are the other two. Symptom: `mapin:doctor`'s `graph_staleness` check reported the graph stale immediately after a fresh, real build with zero files changed - not intermittent, every time.

**Root cause, found by reading where each side of the comparison actually comes from, not assuming they'd match.** `built_commit` (`Query::graphBlock()`, sourced from the `builds` table) is written by `BuildRunner::currentCommit()`, which deliberately truncates to `substr($head, 0, 12)` - a 12-character prefix. `head_commit` is `GitStatus::headCommit()`, a real `git rev-parse HEAD`, always the full 40-character SHA. `DoctorCommand`'s own staleness check (`$graph['built_commit'] !== $graph['head_commit']`) is a plain string comparison - a 12-character string can never equal a 40-character string, even when both name the exact same commit, so this check reported stale on literally every graph, including one built the same second the check ran.

**Fix.** One comparison, `DoctorCommand.php`: `! str_starts_with($graph['head_commit'], $graph['built_commit'])` in place of `!==`. A short git hash is by construction always a strict prefix of its own full hash, so this is correct regardless of which length `built_commit` happens to be - a 12-character prefix from an existing graph, or (hypothetically) a full hash, without needing to know or care which. Nothing about what gets stored changed; the fix is confined to how the two already-correct values get compared.

**Verification.** A real-git-repo test was needed, not an incidental one - `base_path()` in this project's own Feature tests has no `.git` of its own by default (established in `InstallHooksCommandTest.php`), so `built_commit`/`head_commit` both come back `null` and the existing `mapin:doctor` test (`Phase3Test.php`, present since phase 3) never actually exercised a real comparison between two real hashes at all: a first version of this regression test, written before noticing this, "passed" identically with and without the fix - both sides `null`, the buggy comparison never even reached. A dedicated test using the same `git init` inside `base_path()` pattern `InstallHooksCommandTest.php` already established (scoped to just this one test, torn down after, since every other test in that file relies on `base_path()` *not* being a repo) makes a real commit, runs a real `--full` build, and asserts `graph_staleness.ok` is `true` with `detail: 'current'`. Reverted the fix via a tagged git stash and confirmed the test now fails against real hashes (`built at cc50c1fcd929, HEAD is cc50c1fcd9297830e1c45e6f43815c849d6c8732 (0 files changed)` - the two values genuinely are the same commit, cc50c1fcd929 being the literal first 12 characters of the full hash), then restored the fix and confirmed it passes. 112 tests total, PHPStan level 6 and Pint clean.

**Real-application verification.** The fixed `DoctorCommand.php` copied directly into the real application's installed `vendor/nexvia-solutions/mapin`; `mapin:doctor --json` against the real, already-current graph now reports `"graph_staleness": {"ok": true, "detail": "current"}` (previously always `false` regardless of actual staleness). `vendor/nexvia-solutions/mapin` deleted and reinstalled via `composer install` afterward, restoring the real application's runtime state to exactly the published package.

**Not yet done:** this fix only touches the one place this comparison happens (`DoctorCommand`). Nothing else in the codebase compares `built_commit` against `head_commit` directly (confirmed by search) - every other consumer of the `graph` block (MCP clients, the CLI's `--json` output) already receives both raw values and is left to interpret them itself, which `filesChangedSince()`'s own `git diff --name-only <builtCommit>` already does correctly regardless of hash length, since git itself resolves an abbreviated SHA.

---

### 1.21 `BladeExtractor` becomes compiler-based, closing the gap 1.8 named (built 2026-09-08, at Brandon's explicit request)

Section 4's original design always described `BladeExtractor` as compiler-based - compile the template with the app's real `BladeCompiler`, run the same reference visitor every `.php` file already goes through over the compiled output - with the regex scanner as only the documented `--no-boot` fallback. Phase 2 (1.5) never built that: regex passed every case tested and was simpler, so the compiler path was skipped, and 1.6/1.8 both disclosed the gap that left open - `route()`/`view()` written as literal PHP inside a `.blade.php` file (`{{ }}`, `{!! !!}`, an `@php` block) was invisible, because nothing ever parsed that PHP. Earlier the same day, the audit that led to 1.17 asked a narrower question - "does BladeExtractor's regex gap explain any of the ~11,000 unresolved calls against a real application" - and answered no (zero of those rows came from a `.blade.php` file, because nothing Blade-related was ever parsed as PHP to *become* unresolved either). That answered a different question than "is there a real, disclosed gap here" - there is, in 1.8 - and Brandon asked directly to close it by building what section 4 always intended, not to patch the regex scanner further.

**Composition, not a full rewrite - and why.** The new `BladeExtractor` (`requiresBoot(): true`) keeps the regex scanner, renamed `DirectiveScanner`, as the authoritative source for structural edges (`Includes`, `UsesComponent`, `Declares`) and composes it internally; it *adds* compiling the template and resolving the compiled PHP through the same `Resolver`/`ReferenceVisitor` pipeline every `.php` file already uses, for what a regex scanner structurally cannot see: `route()`, `view()`, `app()`, method calls, `new`. Read all 1105 lines of `ReferenceVisitor` before deciding this, not assuming: Blade compiles `@include`/`@extends` to calls on the `$__env` runtime variable (`$__env->make(...)`, `$__env->startSection(...)`), never to `view()` - `ReferenceVisitor` is generic PHP-AST walking with zero Blade awareness, so getting the *same* structural edges from compiled output would mean teaching it `$__env`'s real type, a framework-runtime special case, not a generalizable improvement. Two sources, each authoritative for what it is actually good at.

**Mechanically, this works because `PhpExtractor`/`Resolver` already separate "parse" from "resolve" by design** (section 2): `PhpExtractor::extract()` caches a `NameResolver`-processed AST in memory, keyed by relative path, and `Resolver::resolveFile()` consumes whatever AST it is handed - no re-parse, no filesystem access, `$file` is a pure string label attached to every edge/unresolved row. `BladeExtractor::extract()` mirrors this exactly: resolve `Illuminate\View\Compilers\BladeCompiler` from `$ctx->container` (already the real, booted `Illuminate\Foundation\Application` by the time this runs - `BuildCommand.php` passes `$this->laravel` directly, and `blade.compiler` is a standard binding any booted app already has, so nothing new needed wiring into `ExtractionContext`), `compileString()` the source (the stateless method - not `compile($path)`, which writes disk cache files), parse the result, run just `NameResolver` (Blade output never declares classes/functions, so no `DeclarationVisitor`), and cache it behind its own `parsedStatementsFor()`. `BuildRunner`'s pass-2 resolve branch now picks whichever extractor's cache applies by `$file->lang`, and the extractor-construction line picks `BladeExtractor` or `DirectiveScanner` based on `$ctx->booted` - `requiresBoot()` itself is documentation only everywhere in this codebase (confirmed nothing reads it, including on `RouteExtractor`/`BindingExtractor`, which are gated by `ExtractionContext` null-checks instead), so this is the first place that flag's *intent* actually gets acted on.

**A real, blocking bug found while designing this, not after shipping it: `.blade.php` files never got a generic `file:` node.** Every `.php` file gets one from `PhpExtractor::buildFragment()`; a `.blade.php` file never has, so the existing `Declares` edge (file → view) `BladeExtractor` already emitted has always silently dropped in `SqliteStore::insertEdges()` - its `from` key never resolved to a real node. 1.8 disclosed this once ("not fixed, not worsened") and moved on. Every edge this rewrite's new compiled-PHP path produces would have been attributed to that same missing node and dropped exactly the same way, so this was a genuine prerequisite, not scope creep: `DirectiveScanner` now emits that `file:` node too (mirroring `PhpExtractor`'s own construction line for line), fixing both the pre-existing gap and giving the new edges somewhere real to land.

**A real, would-have-shipped-broken problem found the same way: Blade's own compiled runtime calls would have flooded `unresolved`.** Traced `ReferenceVisitor::record()` precisely: it only stays silent on an unresolvable receiver when that receiver is literally `$this` (`$direct`); every other unresolvable member call - including `$__env->make(...)`, `$attributes->except(...)`, `$component->...` - gets recorded. A real application with 650+ Blade views, most using `@extends`/`@section`/`@include`/component tags, would have added thousands of rows that are pure Blade-runtime plumbing, not real gaps - directly distorting `mapin:doctor`'s `unresolved_ratio` check and burying the signal `mapin:unresolved` exists to surface. Fixed with `BladeExtractor::filterRuntimeNoise()`, called by `BuildRunner` only for the Blade branch of its resolve pass: drops any `UnresolvedRow` whose `expression` starts with `$__env->`, `$attributes->`, or `$component->` - a narrow, explicit allowlist of known Blade-runtime variable names, not a broad heuristic (the same "denylist versus allowlist" lesson this project's own community/hub filter bug already taught it once).

**Known, disclosed limitation, not solved here: line numbers.** `BladeCompiler` has no source-map mechanism back to the original template at all - checked the vendored compiler directly; the only marker it adds is a single whole-file `/**PATH...ENDPATH**/` comment (and only via `compile($path)`, not `compileString()`), and component-tag expansion does not even preserve line counts across the transform. Edges from the compiled-PHP path carry whatever line the compiled PHP string put them on, not the original Blade source line. Building a faithful custom line-mapper is real, non-trivial work Laravel gives no support for; rather than attempt a fragile one, or touch the shared `Edge`/`UnresolvedRow` value objects to special-case a degraded line, this stays a disclosed imprecision - consistent with the project's existing "don't guess, say so" discipline rather than fabricating false precision.

**Verification.** Four new tests in `BladeCompilerTest.php`, against a dedicated fixture (`tests/Fixtures/blade-compiler/`, outside the shared golden fixture on purpose - the same precedent 1.17's `vendor-degradation/` set: a change that would add noise to the golden snapshot's diff gets its own small fixture instead): a template with a literal `route()`/`view()` call and an `@php` block calling a real fixture method produces real `links_route`/`renders`/`instantiates`/`calls` edges from the Blade file's own `file:` key; the shared golden fixture's own real structural directives (`@extends`/`@section`/`@include`/a component tag) never produce a single `$__env->`/`$attributes->` row in `unresolved`; `--no-boot` still falls back to `DirectiveScanner` (the `file:` node lands, no compiled-PHP edges do); a deliberately invalid `@php` block degrades to a build warning naming the file, never aborts the build (mirrors `PhpExtractor`'s own parse-failure precedent). The golden snapshot needed regenerating and was reviewed by hand, not blindly accepted: exactly the three shared-fixture Blade files' own new `file:` nodes, and their `Declares` edges now actually landing - no new `calls`/`renders`/`links_route` edges, because none of that shared fixture's three Blade files contain a literal `route()`/`view()`/method call. 116 tests total, PHPStan level 6 and Pint clean.

**Real-application verification, twice - the second run because the first one changed the plan.** Both against the real application's own copied-in package, never `composer.json`/`composer.lock` (this application depends on the published package, not a local path repository), `vendor/nexvia-solutions/mapin` deleted and reinstalled via `composer install` afterward both times.

First run, `--full` (4,671 files, needed - a brand-new capability against every existing Blade file, not an incremental touch): 452s, up from the roughly 5-minute baseline earlier full rebuilds in this project's own history report - compiling and resolving 650+ real Blade views for the first time is real, expected added cost, not a regression to chase down. 14,806 unresolved rows total. Broken down by receiver prefix before deciding anything: `$__env->` and `$attributes->` were correctly absent already (the planned filter), but `$errors->` (20.3% of every new Blade-sourced unresolved row) and `$__bag->` (28.7%) were not - together essentially half of the new noise, found only by actually looking at what a real application's real templates produce, not assumed from the design phase. Both are framework/Blade runtime, the identical reasoning that justified the first three: `$errors` is auto-shared into every view by `Illuminate\View\Middleware\ShareErrorsFromSession`, never application code; `$__bag` is `@error`'s own compiled local (confirmed by finding a real `@error(...)` usage and tracing what it compiles to). Added both to the same explicit allowlist, re-verified.

Second run, `--full` again (same 4,671 files, same reason - the filter change itself needed re-verifying against the same real data, not a subset): 445s. Unresolved dropped to 12,553 (the expected ~2,253-row reduction, matching the `$errors`/`$__bag` count from the first run almost exactly), confirmed zero remaining `$__env->`/`$attributes->`/`$component->`/`$errors->`/`$__bag->` rows by direct query. `unresolved_ratio` end to end: 12,553 / (93,947 + 12,553) ≈ 0.118 - *lower* than the 0.124 this same application reported before this change entirely (an unrelated incremental snapshot, not a perfectly matched baseline, but directionally clear): thousands of newly-resolved real edges from Blade content outweigh the residual genuine unresolved rows, this is a net improvement to the ratio `mapin:doctor` gates on, not a regression traded for new capability.

New edge types now exist from `.blade.php` files that never had any before beyond `includes`/`declares`: `calls` (16,135), `links_route` (2,285), `instantiates` (45), `resolves` (21), `uses_component` (30, now correctly attributing which backing class tag usage like `<x-simple-alert>` resolves to, a capability the structural regex path never had - Blade's own component-tag compilation for a class-based component genuinely does produce a real, literal PHP construct, unlike `@include`/`@extends`). One concrete example, verified by hand: `resources/views/frontend/authentication/reset.blade.php` line 35 (real source) writes `{{ route('frontend.home') }}` - invisible to `DirectiveScanner` regardless of boot state, never producing any edge before this change - now produces a real `links_route` edge to `route:GET /`.

The five build warnings this produced are worth reporting honestly rather than only citing the count: one (`app/Jobs/ProcessPadronImportJob.php`, a `.php` file, pre-existing, unrelated to this change) is `PhpExtractor`'s own parse-failure path, already covered by phase 2's own precedent. The other four are new, and three of those are not a limitation of this extractor at all - dumping the actual compiled PHP at the reported line (necessary, since the line number is compiled-space per the limitation above, not the original template's line) found three genuinely invalid PHP snippets already sitting in three real `.blade.php` files in the real application, each one a real bug that would break at Blade-compile time in production too, not something this change introduced: a `number_format(..., \',\', \'.\')` inside a `{{ }}` expression with JS-style backslash-escaped quotes that are not valid PHP syntax outside a string literal, and a `->map(fn ($count, $status) => [...])` with a missing closing `]` before the call's own closing `)`. `mapin:build` correctly reported each as a warning and kept building everything else - exactly the graceful-degradation path this change was designed to need, now confirmed necessary by real, not hypothetical, broken input. These three template bugs are outside this package's own scope to fix and were left exactly as found; not silently patched.

---

### 1.22 `mapin:warnings`, tracking what a build already finds and used to lose (built 2026-09-08, at Brandon's explicit request)

Verifying 1.21 against the real application surfaced five build warnings - three of them real, previously-unknown bugs in the real application's own Blade templates (1.21's own closing paragraph). Finding them required opening the raw `--json` output and reading the `warnings` array by hand; nothing about the existing design made that easy to do routinely, or as a team, rather than by accident during one specific verification pass. Asked directly afterward: "podria mapin tambien analizar sintaxis de codigo y reportarle este tipo de errores al usuario?" Answered narrowly and honestly rather than oversold: Mapin already detects this (a file failing to parse/compile, nothing broader - not type errors, not undefined variables, not style; PHPStan and Pint already exist and are better at that), the real gap is that the detection was ephemeral. The fix is `mapin:misses`'s own pattern (section 1.15), adapted for how a build warning actually recurs.

**Why this needed a different recurrence model than `query_misses`, not a copy of it.** `query_misses` appends a fresh row per occurrence - reasonable there, because nothing usually asks the identical missing symbol over and over in a tight loop. A build warning is the opposite: the *same* broken file produces the *identical* warning on every single subsequent build until someone actually fixes it, and with `mapin:install-hooks` (section 1.16) already wired into a real repository, that can be many times a day. Appending would flood the table with duplicates of the same three real problems, not surface new ones. `build_warnings.warning` is `UNIQUE`, and `SqliteStore::recordBuildWarnings()` upserts (`ON CONFLICT(warning) DO UPDATE SET last_seen_at = excluded.last_seen_at`) rather than inserts - one row per distinct problem, `last_seen_at` moving forward on every build it still occurs on, `first_seen_at` untouched from whenever it was first found. Schema bump to version 4 for the new table.

**Where it hooks in.** `BuildRunner::run()` already accumulates every warning any extractor produced into `$report->warnings` (unchanged); one new line right after the existing `$store->recordBuild(...)` call passes that same array to `$store->recordBuildWarnings(...)`. No extractor changed at all - this reads a signal that already existed, it does not create a new one.

**`mapin:warnings`**, mirroring `MissesCommand` closely (same `{--output=docs/mapin-warnings.jsonl}` default, same host-project export boundary - never inside this package's own `vendor/`, same "purely local, no network call ever" discipline, SPEC.md section 13 point 7): exports every row `exported_at IS NULL` to a JSONL file inside the *host* project, then marks those rows exported so a second run reports nothing new - unless the same warning genuinely recurred, whose `last_seen_at` moved forward without needing re-export (already exported once is still true; the row does not need seeing again just because the underlying file is still broken).

**Verification.** Nine new tests: five unit (`SqliteStoreTest.php`) proving the upsert behavior directly - the same warning recorded three times across three separate calls stays one row; `first_seen_at` survives a later call while `last_seen_at` moves (backdated directly via SQL rather than sleeping past `gmdate('c')`'s one-second resolution, still a real assertion, not a weaker one); two genuinely different warnings land as two separate rows; export-marking is scoped to the exact ids passed in. Reverted the `ON CONFLICT` clause alone (kept every other change) and confirmed the two upsert tests fail with a real `UNIQUE constraint failed` `PDOException`, not passing for the wrong reason - restored and re-confirmed green. Four feature (`BuildWarningsTest.php`, reusing the `blade-compiler` fixture's own `broken.blade.php` - already exercised in `BladeCompilerTest.php` for the graceful-degradation path itself, so no second broken fixture was invented just for this): a real build warning is recorded once, and a second full build hitting the exact same still-broken file does not duplicate it; `mapin:warnings` exports to the host project and reports nothing new on a second run. 122 tests total, PHPStan level 6 and Pint clean.

**Real-application verification**, against vendor-brandon's own real `--full` rebuild (438s, 4,671 files - both this feature and 1.21 verified together in one real run, since they ship in the same release; `vendor/nexvia-solutions/mapin` deleted and reinstalled via `composer install` afterward, same as every other real-application check this session). The five real warnings 1.21 already found (one pre-existing `.php` parse failure, three genuine bugs in real Blade templates, one restated from a prior run) landed as exactly five rows in `build_warnings` - confirmed directly against the real database, not inferred from the build's own JSON output alone. `mapin:warnings --json` exported all five to `docs/mapin-warnings.jsonl` inside the real project (`{"exported": 5, ...}`), each line carrying the real warning text and both timestamps; the exported file was deleted afterward along with everything else this verification touched, since it was never a real request, only a check that the mechanism produces a real, readable file in the real place. The two-builds-don't-duplicate behavior itself was not re-verified a second time at this same real scale on top of that - the upsert mechanism already has two independent real proofs (the reverted-`ON CONFLICT` unit test, and `BuildWarningsTest.php`'s two real `--full` builds against a genuinely broken fixture) that do not depend on database size to hold, so a second ~7-minute real rebuild solely to re-confirm the identical SQL behavior at larger scale was judged not worth its own cost.

**Not yet done, disclosed rather than assumed away:** this only ever tracks "the file failed to parse/compile at all" - a blunt, binary signal, not general syntax or style linting, and not something meant to compete with PHPStan/Pint, which already do that far better. No size cap or rotation on `build_warnings` or its exported JSONL, the same open question section 1.15 already left for `query_misses` - still not a real problem at the scale either has been seen at.

---

### 1.23 The MCP `_meta` fix from 1.19 was wrong about what "legacy" meant (found 2026-09-09, reported from a real client session)

*Superseded along with 1.19: `laravel/mcp`'s own `JsonRpcRequest::isLegacy()` now draws this line. See section 1.25.*

Brandon updated `vendor-brandon`'s `composer.json` to the real `^0.2.2` tag and asked another live session to try the MCP connection. The handshake itself now worked (1.19's own fix) - a real improvement, confirmed independently - but every actual tool call, `stats` and `find` both, failed with `Invalid params: The request [_meta] is missing the required [io.modelcontextprotocol/protocolVersion] member`. Progress over 1.19 (the server used to reject the connection outright; now it connects and lists tools), but the same underlying symptom had just moved from the handshake to the first real call - not a different bug, the same one, still open.

**Root cause: 1.19's own fix used the wrong signal.** `MapinServer::validateProtocolMeta()` treated `_meta`'s outright absence as "this is a legacy client, skip strict validation" - reasoning that held for the fixture-driven tests that verified it (a hand-built classic `initialize` and a `tools/list` with no `_meta` at all), but not for a real client: `_meta` is a general-purpose bag that classic, pre-2026-07-28 clients already use for other things - a progress token on a `tools/call`, confirmed as the actual shape once reproduced (`_meta: {progressToken: ...}`, no `protocolVersion` key anywhere in it). A legacy request carrying *some* `_meta` for an unrelated reason is not the same as a modern request declaring a protocol version, but the old check could not tell them apart - both have non-null `_meta`, so both fell through to the base class's strict check, which then failed on the one key that was never going to be there either way.

**Fix.** Check the specific key the base class's own validation actually requires (`MetaKey::PROTOCOL_VERSION`, `"io.modelcontextprotocol/protocolVersion"`) rather than `_meta`'s presence as a whole: `$meta === null || ! array_key_exists(MetaKey::PROTOCOL_VERSION->value, $meta)` now both count as "not a modern request," legacy `_meta` content included. A request that does declare that key still goes through `parent::validateProtocolMeta()` unchanged - the strict, modern path 1.19's own test already covered is untouched.

**Verification.** One new test in `McpLegacyHandshakeTest.php`: a `tools/call` for `stats` carrying `_meta: {progressToken: 'abc123'}` and no `protocolVersion` now succeeds (previously the exact reported failure, reproduced first before writing the fix - reverting just this fix via a tagged git stash reproduces the identical error message the real report quoted, confirming this is the same bug, not a new one). 123 tests total, PHPStan level 6 and Pint clean.

**Real-application verification.** The fixed `MapinServer.php` copied into the real application's installed package; a full three-message session over stdio replicating the exact real failure - `initialize`, `notifications/initialized`, then `tools/call` for both `stats` and `find` (`{"name": "ServiceOrder"}`, the same tool and argument the real report used), each with `_meta: {progressToken: ...}` and no `protocolVersion` - both now return real results (`stats`'s real counts, `find`'s real `class:App\Models\ServiceOrder` node) instead of the error. `vendor/nexvia-solutions/mapin` deleted and reinstalled via `composer install` afterward.

**Not yet done:** this is now the second time a fix in this area was verified only against hand-built fixture requests and turned out to miss a real client's actual shape (1.19's own `_meta`-absence assumption before this). No further `_meta` usages are known to exist in current MCP clients beyond `protocolVersion`/`clientCapabilities` (the modern keys) and `progressToken` (confirmed here) - if another one surfaces from real use, the same fix shape (check the specific key that matters, not `_meta`'s presence) applies again.

---

### 1.24 `impact()` on a whole class silently returned almost nothing (found 2026-09-10, reported from real use)

A session reviewing documentation accuracy ran `mapin_impact` on a real controller class (`CartController`) to check what still depends on it, got `found: true` with `routes`/`methods`/`classes` all empty (only `docs` had real content), and guessed the cause was a Mapin limitation with array-callable route bindings - reasonable, but wrong, and disclosed as a guess rather than asserted as fact, which is exactly what led to it being checked here instead of quietly believed. Brandon asked directly: why, and can it be improved.

**Root cause, confirmed by querying the real database directly before touching any code.** The class in question has real data: 205 edges reference it, including 40+ real `routes_to` edges. But every one of them targets the class's own **method** nodes (`method:App\...\CartController::index`, etc.), never the class node itself - the only edge type that ever points at a class node directly is `documents` (a Markdown section mentioning the class by name). `Query::impact()`'s backward BFS seeds its frontier with exactly one id - the node passed in - so a class-key query only ever asks "what points at this exact class id," which for `routes_to`/`calls`/every edge type except `documents` is structurally always empty, for *any* class, not something specific to `CartController` or route-binding style. `found: true` with real doc mentions but a silently empty `routes`/`methods`/`classes` is a misleading answer, not an honest one - it reads as "nothing depends on this," not "this query shape doesn't reach what you're asking about," for a class real routes clearly do depend on.

**Fix.** When the resolved node is a `class` (`NodeType::ClassLike`), seed the BFS frontier with the class's own id *and* every method id it `declares` (one extra query, `edges.type = 'declares' AND target.type = 'method'` from the class), all at the same starting depth - a route or call reaching one of those methods now reports `depth: 1`, matching how a direct hit on the original seed already worked. Nothing else about the walk changed; `documents` edges targeting the class directly still contribute exactly as before, just no longer the only thing that does. SPEC.md's own requirements language (line 32) only ever promised `impact` for a *method* key - this was never a broken contract so much as a gap in what the contract covered, one intuitive enough that a real user hit it immediately.

**Verification.** One new test (`Phase2Test.php`): `mapin:impact` on a fixture controller's class key now reaches the real route registered against one of its methods, which it did not before. Reverted the fix via a tagged git stash and confirmed the test fails with the exact real symptom (`routes` empty), then restored it. 124 tests total, PHPStan level 6 and Pint clean.

**Real-application verification.** The fixed `Query.php` copied into the real application's installed package; `mapin:impact` on `class:App\Http\Controllers\Backend\Pos\CartController` (the exact class the real report used) now returns 60 routes and 18 methods, up from zero of either - `docs` (37) and the empty `views`/`jobs`/`commands`/`classes` buckets were unaffected, confirming the fix only ever adds what a class's own methods reach, nothing else. `vendor/nexvia-solutions/mapin` deleted and reinstalled via `composer install` afterward.

**A separately-flagged item turned out to already be resolved, not a second bug.** The same request asked to check `docs/mapin-misses.jsonl` (SPEC.md 1.15) for anything unresolved. One real entry existed: a `find` for `"App\Models\ServiceOrder"` (the full FQCN, not the short name) recorded `found: false` at `2026-09-08T21:59:34Z`. Reproduced against the current graph before assuming anything - it now resolves correctly (`found: true`), because that timestamp predates 1.18's own `findNodes()` ranking fix reaching this application's installed package; 1.18's fix covers full-FQCN searches equally well as short-name ones (same `ORDER BY`, `nodes.name = :name2` matches a full FQCN exactly), confirmed rather than assumed. No action needed - kept as a real, if now-historical, data point that 1.18's bug was slightly broader than its own write-up measured.

---

### 1.25 Clean install against stable `laravel/mcp`, and what it turned up (verified 2026-11-02, ahead of announcing the package)

Before telling the Laravel community about Mapin the install had to be boring, so it was tested the way a stranger would do it: disposable PHP 8.3 containers, a fresh `composer create-project laravel/laravel` for Laravel 11, 12 and 13, Mapin from a path repository pinned to `0.2.5` and copied rather than symlinked, Composer's default `minimum-stability: stable` untouched, and PHP's stock 128M CLI `memory_limit`.

**1. The beta caveat in the README was out of date, and the constraint was never the problem.** `laravel/mcp` shipped `v1.0.0` on 2026-09-14 and `v1.1.2` on 2026-10-26. A constraint of `^1.0.0-beta.1` is satisfied by a stable release, so `composer require nexvia-solutions/mapin --dev` resolved `laravel/mcp v1.1.2` on all three Laravel versions with no stability change. Item 1 of section 1.14 was true on the day it was written (only the beta existed) and false from 2026-09-14. Both READMEs now say to run `composer require nexvia-solutions/mapin --dev` and nothing else. The constraint is `^1.0`, which no longer allows the beta.

**2. The handshake shim from 1.19 and 1.23 became dead code.** Reading the installed `laravel/mcp` 1.1.2 and then testing 1.0.0 directly: the library has its own `Methods\Initialize` and `Methods\Ping`, registers both by default, and `JsonRpcRequest::isLegacy()` treats a request whose `_meta` carries neither `io.modelcontextprotocol/protocolVersion` nor `clientCapabilities` as classic, skipping the strict protocol-version check for it. That is the same line 1.23 ended up drawing by hand. `LegacyInitialize`, `MapinServer::boot()` and the `validateProtocolMeta()` override were removed. `tests/Feature/McpLegacyHandshakeTest.php` stays and now documents the behaviour Mapin depends on from the library (classic `initialize`, a full classic session, `ping`, a `tools/call` with a progress token in `_meta`, strict checking for a modern request), plus one new test for `ping`. The whole suite passes on `laravel/mcp` 1.0.0 and on 1.1.2, which is why the constraint is `^1.0` and not `^1.1`.

**3. A real bug found by the clean install: `mapin:build` died at PHP's default memory limit.** On a stock CLI (`memory_limit` 128M) the first `mapin:build` on a bare Laravel skeleton ended in a fatal error inside the php-parser lexer, exit code 255. The build indexes the framework under `vendor/` as well, so a fresh app peaks at roughly 500 MB. It never showed up before because the dev containers it was built in run with a higher limit. The fix is `Mapin\Support\MemoryLimit`, called at the start of `BuildCommand`: it raises `memory_limit` to the `mapin.memory_limit` config value (`MAPIN_MEMORY_LIMIT`, default `1G`) for that process only. It never lowers a limit that is already higher, leaves `-1` alone, and when a cgroup memory limit is visible (v2 or v1) it caps the target at half of it. That last rule exists because of a real incident: asked to run at 2 GB inside an 800 MB container, PHP never stops itself before the container does, and the kernel killed the whole container. `MAPIN_MEMORY_LIMIT=null` opts out. Unit tests cover the parsing, the decision table and the cgroup reading; two feature tests cover the command.

**4. Laravel 13 is now a real CI leg.** Section 1.14 said Testbench had no Laravel 13 release. `orchestra/testbench` 11.3.0 supports it (PHP 8.3 or newer), so the matrix is PHP 8.2 to 8.4 against Laravel 11, 12 and 13, minus 8.2 with 13, and the `continue-on-error` that hid the Laravel 13 leg is gone. Making it real surfaced two things: the golden snapshot picked up `config/image.php` and `config/images.php` from the Testbench 11 skeleton (the golden test now excludes `config/*`, and the snapshot was regenerated with only those entries removed), and on PHP 8.4 with Laravel 13 Composer resolves `symfony/console` 8.1, where PHPStan 1.12 cannot resolve `self::SUCCESS`. `McpCommand` was the only command using the constant, every other command returns a literal exit code, so it now does too.

**5. Verification.** Full CI matrix reproduced locally in containers, `laravel/mcp` at its latest and, on Laravel 13, pinned to 1.0.0: 144 tests, Pint and PHPStan clean on every cell. Clean install with Laravel Boost 2.10.4 in the three skeletons, at the default 128M limit and a 1400 MB container (the helper raised the limit to 700M): Laravel 13 built 5,085 nodes in 17s, Laravel 12 4,654 nodes in 15.6s, Laravel 11 4,385 nodes in 14.3s, with a peak of 483 to 561 MB; `mapin:stats` reported nodes above zero and the `printf ... | php artisan mapin:mcp` handshake returned a result with `protocolVersion` in all three.

**6. Boost skill.** `resources/boost/skills/mapin/SKILL.md` ships with the package. Boost discovers third-party skills only from packages the project requires directly, and `boost:list-skills` showed `mapin` in all three apps. `boost:install` offers it in an interactive list ("Which third-party AI guidelines/skills would you like to install?"); with `-n` it installs only what `boost.json` already names, so a non-interactive run needs `"packages": ["nexvia-solutions/mapin"]` first. With that set, the installed `.claude/skills/mapin/SKILL.md` was identical to the packaged one. The READMEs say all of this. Boost registers only its own MCP server, so Mapin's stays a second server added by hand.

**Left alone on purpose.** *(Changed afterwards, see section 1.27.)* `mapin:doctor`'s `unresolved_ratio` is computed over the whole graph, vendor code included, so it fails on a fresh skeleton (0.58 against a `< 0.5` threshold) although the project's own code sits at 0.107. On the real application it is 0.175 globally and 0.166 for the project alone, so there the two agree. Section 1.14 decided to document this rather than change the semantics, and that stands; counting project-only is an option if the first-run failure keeps surprising people. Also noted, not changed: the MCP `serverInfo.version` reports `0.0.1`, not the package version.

### 1.26 `find` said `found: false` for names the graph held under another spelling (found 2026-11-02, from the query-miss log)

`mapin:misses` exists to show where the graph fails real use, so before announcing the package its log was read for what it says. The Vendor ERP project had 58 exported misses. Each was checked against its own graph by asking whether the thing existed and under which spelling. 13 had an exact answer that Mapin should have given:

| Searched | Held as | Count |
|---|---|---|
| `backend.admin.products.edit`, `api/v1/cart` | a route node is named `GET /uri`; the route name lives in `meta.name`, and a URI has no method in front of it | 8 |
| `CartController::getCatalogSnapshot` | a method node's name is only `getCatalogSnapshot`; the class is in the key | 2 |
| `module.access` | 40 middleware nodes named `module.access:some_argument` | 1 |
| `Api\V1\AuthController` | a class node's name is the whole FQCN | 1 |
| `promotions:sync-status` | the `$signature` of a command class, which the graph did not record | 1 |

The tool description already promised "route name/URI", so this was a gap, not a design choice. The other misses were honest: names that do not exist, code on a branch not built into the graph, and column or concept searches (`minimum_stock`, `cost_price`), which are a different feature (see below).

**The fix.** `Mapin\Query\NameAliases` adds exact rules on top of the three `find` already had (key, full name, class short name): `class_method` (`Class::method`, `Class@method`, either with `()`, the class half being a FQCN or any run of whole trailing namespace segments), `fqcn` (a leading backslash), `namespace_suffix`, `route_name`, `route_uri`, `middleware_alias` (the part before the first colon) and `command_signature` (the first word of a declared `$signature`). Every row `find` returns now carries `matched_by` with the rule that matched it, `fuzzy` for a look-alike requested with `fuzzy: true`. A node two rules identify comes back once, labelled with the first. A name that fits two rules (a dotted name that is both a route name and a view name) returns both, labelled, instead of one picked for the caller. Confidence stays 1.0 for all of them, because each rule is an equality or a suffix aligned to whole segments, never a LIKE.

**Where the line is.** Exact means the term identifies the node by itself. Not exact, and still `found: false` with suggestions: a partial URI (`/admin` for `/admin/reports`), a namespace suffix cut in the middle of a segment (`ntrollers\BookController`), a middleware alias that is only a prefix (`module` for `module.access`), a command name that is only the start of one. A bare word with no slash is never read as a URI, because `dashboard` is far more likely a class or a method than the route `/dashboard`. Method names match with their declared casing. A name that fits no rule is recorded as a miss exactly as before.

`route` got the same treatment for one case: a bare URI with no method (`api/v1/cart`). One method serving it resolves; several return the `METHOD /uri` keys as suggestions, the way `model()` treats a short name shared by two classes, since choosing one would be a guess.

**Artisan commands.** `ClassMeta` records a literal `protected $signature = '...'` (single or multi-line string; anything built by concatenation is not read) in the class node's meta, only when declared. 114 of 114 commands in the Vendor ERP project declare it as a literal. `Schema::CURRENT_VERSION` was deliberately not bumped: opening a store whose version differs drops and recreates it, so a bump would empty the graph the first time an MCP client asked anything. The cost of leaving it is that a graph built before this change has no signatures until the files change or `mapin:build --full` runs once; the CHANGELOG says so.

**Verification.** `tests/Feature/FindAliasesTest.php`: 22 tests, 17 of which fail against the previous source (the other 5 are the negative cases: partial URI, mid-segment suffix, missing method, and so on). Full suite 167 tests, Pint and PHPStan clean. The 58 recorded queries were then replayed against a copy of the real graph: 12 of the 13 now resolve, each through the expected rule (the Artisan one needs the rebuild above, since that copy predates signature capture), and 3 more resolve by plain name because the graph was built after those misses were logged.

**Not done, on purpose.** `callers`, `impact` and `path` still take an exact key (`find` is how you get one). The scheduler's `$schedule->command('promotions:sync-status')` could now be resolved to its class with the recorded signatures, but extraction order makes that a separate change. Searching by column name is the largest remaining class of misses (about a sixth of the log) and needs its own index from migrations and model casts.

### 1.27 What `mapin:doctor`, the build and the MCP server said that Mapin did not know (found 2026-11-02, from real use)

Four things surfaced while reading the same query-miss and warning logs as section 1.26, and all four were Mapin reporting more confidence than it had.

**1. `graph_staleness` printed `✓ current` without comparing anything.** In the Vendor ERP container git refuses the bind-mounted checkout ("dubious ownership"), so `head_commit` is null in every response, and `mapin:doctor` still called the graph current. Two causes sat under it. `GitStatus` and `BuildRunner::currentCommit()` both required `.git` to be a directory, so every linked git worktree (where `.git` is a file) was "not a repository", and Brandon works almost only in worktrees. And `currentCommit()` read `.git/HEAD` and the loose ref by hand, which comes back null once the branch's ref is packed. The build now asks git first and keeps the file read as a fallback for a machine where PHP cannot run git; `.git` only has to exist.

Each doctor check now carries `status`: `pass`, `fail` or `unknown`. `graph_staleness` is `unknown` when either commit is missing, with the reason and, for the container case, the `safe.directory` command that fixes it. `unknown` does not fail the exit code, because not being able to compare is not the same as being stale, and the terminal shows it as `?`. `ok` keeps its meaning as the thing that decides the exit code, so a consumer reading only `ok` still works.

**2. `unresolved_ratio` is over the project's own files.** Section 1.14 chose to document that it fails on a fresh skeleton (0.58 against `< 0.5`) instead of changing it, and said project-only was the option if that kept surprising people. It was the last line of the README Quick start and exited 1 on a fresh app, which is the worst place for it. `SqliteStore::projectCounts()` counts edges from project files, plus edges with no file (routes and middleware read from the booted router), and unresolved references from project files. On the real application that is 0.144 for the project against 0.175 for the whole graph. The whole-graph figure stays in the output as `all_files`.

**3. A build warning never went away.** `ProcessPadronImportJob.php` in the Vendor ERP project compiles now and its row was still in `build_warnings`. After recording the warnings of a build, `pruneResolvedBuildWarnings()` deletes the rows whose file is no longer in the project or was parsed again in this build without producing the same warning. A file that is still broken is not parsed again by an incremental build, so its row stays. Anything that names no file (an LLM extraction failure) stays. A warning fixed before anyone ran `mapin:warnings` is deleted without being exported; telling those apart would take a column of its own, and the export is about problems that are still there.

**4. The MCP `serverInfo.version` was `0.0.1`,** laravel/mcp's default, whatever was installed. `MapinServer` now reports the version Composer installed (`Mapin\Support\PackageVersion`, a leading `v` stripped, a branch name left as it is).

**Verification.** 17 new tests in `DoctorHonestyTest`, `BuildWarningsTest` and `McpLegacyHandshakeTest`; 16 of those fail against the previous source and the one that passes is the still-broken-file case, which has to keep working. Full suite, Pint and PHPStan on PHP 8.2, 8.3 and 8.4.

### 1.28 `mapin:build --full` deleted the graph before it knew the build would finish (found 2026-11-02, in Vendor ERP)

A `--full` of the Vendor ERP checkout (5,197 files) with PHP's `memory_limit` at 1536M ran out of memory and exited 255. `BuildRunner::run()` had deleted `graph.sqlite` and its journal as its first step, so what was left was no graph at all: the 90 queries that found nothing, the 5 build warnings and the 764 builds recorded in it went with it, and those are the three things a rebuild cannot give back. A copy taken beforehand restored them.

The same loss was one schema bump away. `SqliteStore::open()` calls `Schema::reset()` when the stored schema version is not the current one, and that drops every table, those three included. Section 5 promised a rebuild on a schema change, and the rebuild is fine; the history is what it was not entitled to throw away.

**A full build is made next to the live graph and moved over it when it is done.** It builds `graph.sqlite.building`, reads the history of the live graph (`SqliteStore::HISTORY_TABLES`: `builds`, `query_misses`, `build_warnings`) just before recording itself, closes the new file and renames it over the live one. Until the rename the live graph keeps answering queries. If the build throws, the new file is deleted and the exception goes on. If PHP runs out of memory, which cannot be caught, a shutdown function deletes it, because shutdown functions still run after that fatal error. A process killed by the operating system (`SIGKILL`, the container's OOM killer) cannot clean up after itself, and the next full build discards what it left.

**What is carried over, and how.** Rows keep their ids, so `exported_at` still marks the same rows and a query miss exported before the rebuild is not exported again. The history goes in before this build records its own row, so `lastBuild()` is still the build that just ran. A column the new schema no longer has is dropped; a row that cannot be inserted (a NOT NULL column it never had, a duplicate warning) is skipped and does not fail the build. A warning that is true again after the rebuild keeps its `first_seen_at` and its `exported_at`. The schema reset in `open()` uses the same two functions, so a version bump keeps the history too (the column index planned for 0.3.0 will bump it).

**What it costs.** Twice the graph's size on disk while a full build runs. Two full builds at the same time were never safe and still are not: the second one discards the first one's file. A query miss recorded in the milliseconds between reading the history and the rename is lost.

**What it does not fix.** The full build of Vendor ERP still needed more than 1.5 GB. It now fails without destroying anything, which is a different thing from needing less. Where that memory went was found the next day and fixed (section 1.29).

**Verification.** `tests/Feature/FullBuildSafetyTest.php`, 7 tests; 5 fail against the previous source and the other 2 (the first build with nothing to carry over, the integrity of the swapped file) are regression guards. The incident itself was reproduced outside the test suite with a build that allocates until `memory_limit=64M` kills it: against the previous source the graph came out with 0 nodes, 0 builds, 0 misses; against this one it came out untouched (75 nodes, 1 build, 1 miss, 1 warning, `integrity_check` ok) with no `.building` file left. Full suite, Pint and PHPStan on PHP 8.2, 8.3 and 8.4.

### 1.29 A full build kept the AST of every file until the end, and a project of 5,000 files did not fit in 1.5 GB (found 2026-11-02, closed 2026-11-03, in Vendor ERP)

The `--full` of the Vendor ERP checkout (5,197 files: 3,793 PHP, 846 Blade, 558 Markdown and JS) ran out of memory at `memory_limit=1536M` (section 1.28). `PhpExtractor::extract()` stored the name-resolved AST of every file in `$parsedStmts`, `BladeExtractor::extract()` stored the compiled one, and the resolve pass read them after the whole symbol index was built. Nothing released them: `PhpExtractor::forget()` existed and no caller used it.

**Measured, not guessed.** On 800 PHP files sampled from Vendor ERP and from Illuminate, the ASTs kept in memory came to 48 times the size of their source (210 MB for 4.4 MB of source). With the AST dropped as soon as it is used, what stays is 2.2 times the source (9.5 MB): the fragments and the `ClassMeta` the index needs. The 3,793 PHP files of that project are 23.1 MB of source, so their ASTs alone are about 1.1 GB, before a single Blade template.

**Neither extractor keeps the AST now.** `PhpExtractor::statementsFor(SourceFile)` and `BladeExtractor::statementsFor(SourceFile, ExtractionContext)` parse (and, for Blade, compile) a file when the resolve pass asks for it, so one tree is in memory at a time. `parsedStatementsFor()` and `forget()` are gone. `BladeExtractor::extract()` still compiles and parses each template, only to report the same two warnings as before, and discards the tree.

**Why parse again instead of keeping the project's ASTs and dropping the vendor ones.** Vendor files produce edges too: 1,132 `calls`, 68 `instantiates` and 4,943 unresolved rows of the Vendor ERP graph come from vendor PHP. Dropping their trees would have changed the graph, and this change was meant to change only the memory. The visitors do not set attributes on the tree, and `DeclarationVisitor` returns null from `enterNode` and `leaveNode`, so a fresh parse followed by `NameResolver` is the same tree the resolve pass had before.

**What it costs.** Every PHP file is parsed twice and every Blade template compiled and parsed twice. Parsing and name-resolving 3,744 of those PHP files (all but the `config` folder) takes 6.6 seconds with a 27 MB peak, which is an upper bound for the second parse (it skips `DeclarationVisitor`). A file edited between its extraction and its resolution is resolved against the newer text; the stored hash is the one taken at discovery, so the next build sees the difference and redoes it.

**Verification.** Two builds over the real Vendor ERP code, one with the source before this change and one after, then both graphs dumped row by row with ids replaced by keys and compared:

| Profile | Files | Rows compared | Result | Peak memory before, after |
|---|---|---|---|---|
| PHP (`app`, `routes`, `config`, three Illuminate folders) | 1,548 | 130,563 | identical | 764 MB, 150 MB |
| Blade, with a real `BladeCompiler` (two view folders, `app/Models`) | 459 | 13,257, 356 of them unresolved rows that only exist because the template was compiled | identical | 106 MB, 28 MB |
| The complete project, default paths, Illuminate and Carbon | 5,197 | not comparable | finished | 236 MB (the previous source does not finish in 1.4 GB) |

Both build times were within 4% of each other. `tests/Unit/ExtractorMemoryTest.php` has 3 tests; the memory one keeps 3.1 MB on the generated files with this change and 55.6 MB without it, against a limit of 9 MB.

**What it does not cover.** The runs had no booted application: routes and container bindings were not extracted, and Blade went through a bare container holding a `BladeCompiler`. Both are small next to the ASTs. The 236 MB that remains is the fragments, the per-file edges held for the last pass and the symbol index, and it grows with the project; it was not worked on. The full build still takes minutes (about 400 seconds in the lab container), and parsing is a few seconds of that. Where the rest goes is open.

### 1.30 The functional layer, stage 1: first measurement on a real application (2026-12-16, in Vendor ERP)

**What was asked.** Of the GET routes of a large admin panel, how many become a `screen`, and for how many the layer knows a menu path, a module and a permission; whether the menu path and the module that come out are the real ones; and why the others did not become a screen.

**How it was measured.** A full build of the application (6,047 files, 951 GET routes under its admin prefix, a menu of 220 entries read by a project `MenuProvider` and a module map read by a project `AccessProvider`), then a count over the graph and two manual reviews of 30 screens drawn at random, plus the screens that exist only because of the menu. All numbers below are over the admin GET routes unless they say otherwise.

| Measure | Result |
|---|---|
| Admin GET routes | 951 |
| Became a `screen` | 506 (53%): 502 from a rendered view, 4 promoted from the menu alone |
| With a title | 387 of 506 (119 without; over every screen, admin or not: 448 of 583) |
| Inside the menu | 167 (the rest are create, edit and detail pages, which a menu does not list, and the report catalog, which this project builds outside the menu) |
| With a module | 348 |
| With a permission | 14 |
| Menu entries that open no known route | 0 (6 before the fixes below) |

**The 445 routes that are not a screen**, by reason. 61 have a handler that is not a method of the project (package controllers, or classes the graph does not hold). 384 have a project handler that renders no view; reading each method body, 248 answer JSON (selects, tables, status), 88 are exports, downloads or PDF, 25 redirect, 22 are empty resource stubs or helpers with no view, and 1 renders a view through a variable. None is a page, with one kind of exception: pages that reach their view through a helper with a variable view name, which the menu promotion recovered (the 4 promoted screens).

**The manual reviews.** First pass, 30 screens: the menu path was right in the 12 that had one and the module in the 18 that had one. Second pass (after the fixes), 30 other screens drawn with another seed: 6 with a menu path, each leaf label present in the menu source and the parents the real ones; 17 with a module, each equal to the module the access middleware or its path map names; the 13 without a module are routes that middleware does not enforce. The 4 promoted screens: each one is a real page whose handler calls a helper (`mostrar($request, 'name')`) that renders the view by a variable, the menu path is the real one, and the title is the menu label.

Fixes that came out of the reviews: a title with a PHP variable inside a quoted literal was kept as text; 6 menu entries had no target because a ternary on the current route evaluated to an empty string and hid the fixed route name beside it; a destructuring `foreach` in the menu source was not followed (4 entries and 4 screens recovered); a dash left behind by a removed value stayed in a title; a translation key used as a label was shown as a title.

**Limits that remain.** 119 screens have no title: the view builds it with a concatenation or a ternary (`'Edit ' . $x->name`) and the layer does not evaluate expressions. 14 permissions is low because the project authorizes through its module map and checks inside controllers, and the layer reads route middleware only; `authorize()`, policies, `Gate::define` and `@can` are not read yet. Only the pages of a catalog that the project builds outside the menu (its report list) have no menu path.

**What stage 1 does not do.** No fields, options, effects or messages (stage 2). No translation lookup: a label that is a translation key is dropped, not resolved. No React screens, no Livewire page components. A menu built by running application code (a package that contributes entries at boot) is read as far as the source shows and the rest is noted in the provider's `notes`.

---

### 1.31 The functional layer, stage 2: fields and actions on a real application (2026-12-16, in Vendor ERP)

First full measurement over a Laravel ERP (6,075 files, 583 screens). The numbers are what the
reader found, not what it was expected to find.

| Measure | Value |
|---|---|
| Screens with at least one field | 439 of 583 |
| Fields | 3,842; 2,006 with a label the page declares, 1,044 with only a nearby label (`label_candidate`), the rest with neither |
| Actions | 3,536; 1,657 lead to a known route |
| Full build, 6,075 files | 807 s on 2 GB; an incremental build, 34 s |

What the pilot of five screens showed, and where the fix belongs:

- **Mapin fixed, because the reader was wrong.** A `title` attribute was taken as the label of a
  select, and it was a sentence about permissions: now help, never the label. A ternary of two texts
  in a button (`{{ $edit ? 'Save' : 'Create' }}`) left it unnamed: both branches are kept, as for an
  `@if`. A field inside a modal had no section: the modal's title is now one. A screen that mounts a
  script (a `.jsx` entry point) reported no fields and no reason: it now says, in `limits`, which
  script draws it.
- **Not fixed in Mapin on purpose, because the page is badly built.** Labels that wrap nothing and
  point at nothing (`<label>` next to a `<select>` without `for`), toggles whose text sits in a
  `<div>`, controls without `name` or `id`, buttons whose behaviour is a handler attached from a
  script, forms whose `action` is a ternary between two routes. Each stays visible as a missing
  label, a `label_candidate`, an action without `route`, or an unresolved target. Reading them
  right would make a bad page look good and would hide the fix from whoever owns the page.
- **Known limits.** Both branches of an `@if` are read (a create screen shows a `PUT` method it never
  uses). A screen drawn by a script has no fields here. A modal included by a partial that is
  resolved by a variable is not followed.

### 1.32 JS calls whose URL the file builds (2026-12-16, in Vendor ERP)

Measured on the same Laravel ERP as 1.30 and 1.31 (6,277 files, 303 of them JS), a full build
before and after section 4.7.

| Measure | Before | After |
|---|---|---|
| Calls with a URL read (starting with `/`) | 77 | 212 |
| `requests` edges | 73 | 197 (none lost) |
| JS files with at least one edge | 21 | 41 |
| `requests` rows in `unresolved` | 0 | 1 (a test file) |
| Full build | 80.7 s | the same (69 to 81 s over two builds) |

Of the 212 calls, 115 are literal (38 of them on a client made with `axios.create()`, unread
before), 76 are template literals or `+` chains, and 21 a constant of the file. No edge was left
with an unknown verb. Every node, every other edge and every other unresolved row came out
identical to the build before. On Bagisto, whose `.js` files send no request (its pages do it from
Blade), the graph is identical too.

A screen drawn by one React component reached 2 of its 11 calls before and 11 of 11 now, the
create and update of its one save call included. The point-of-sale components went from 19 edges
to 69, and the request that records a sale went from one caller to the four components that send
it.

What the reading turned up, and where the fix belongs:

- **Mapin fixed, because the reader was wrong.** Two screens save with a POST that carries
  `_method: 'PUT'`. Read as a POST, one edit landed on another route of the same URL (one that
  toggles the record) and the other was left ambiguous. The body is read now (Laravel's method
  spoofing). A body field whose name
  only contains `_method` (`payment_method_id`) is not a spoofed verb.
- **Not fixed in Mapin on purpose, because the page is wrong.** Four calls go to a URL no route
  has: a toggle that adds a segment its route does not have, a list that asks for the user's
  own records under the wrong prefix and hides the 404 with a `catch`, a create call to a path
  that was never registered, and a call in a component no screen mounts. A URL that matches nothing is not an edge, and nothing guesses the route it meant.
- **Known limits.** 14 calls reach no route: those four, five in test files, two to a static file,
  a probe with a made-up id where the route has a parameter, and two that glue a parameter of
  their function to the end of a known path (`BASE + path`). A literal segment is not matched to
  a route parameter on purpose: a static file or a catch-all route would turn every unknown
  literal URL into an edge. Calls in test files are read like
  any other; a project that does not want them in `impact` can list them in `exclude`. URLs that
  arrive by props or `data-*` attributes (7 places) are state flow and stay out.

### 1.33 What happens when you save: first measurement (2026-12-16, in Vendor ERP and Bagisto)

Section 4.8 on the same Laravel ERP as 1.31 (6,277 files) and on Bagisto (5,437 files), comparing a
`--full` build of this version against one of the version before.

| Measure | ERP | Bagisto |
|---|---|---|
| Edges lost, nodes added or lost | 0 | 0 |
| New `links_route` edges (a redirect to a named route) | 645 | 179 |
| `calls` edges that kept more than one member of their line | 14,085 | 4,652 |
| `DB::table()` edges that now say the write they end in | 328 of 958 | 143 of 264 that are not a schema operation |
| Methods with messages or redirects in their meta | 1,266 | 170 |
| New unresolved | 3 (below) | 0 |
| Full build | 77.4 s to 78.9 s, 518 MB peak | 40.9 s to 44.5 s |
| Graph file | 66.6 MB to 72.3 MB | |

`mapin:effects` over every route that changes data, at the default depth of 3:

| Measure | ERP | Bagisto |
|---|---|---|
| Routes that change data, with a handler | 1,149 | 259 |
| With a write, event, job, mail or HTTP call | 1,027 (89%) | 50 (19%) |
| With anything, messages and redirects included | 1,127 (98%) | 139 (54%) |
| Effects per route after grouping, p50 / p90 | 5 / 14 | 1 / 4 |
| The same without messages and redirects, p90 | 8 | 1 |
| Time per route, p90 / slowest; every route | 1.8 ms / 21 ms; 1.1 s | 0.7 ms / 2.4 ms; 0.1 s |

Depth: at 2 the ERP shows writes on 1,016 routes, at 3 on 1,027, at 4 on 1,031, while the p90 of
effects without messages goes 6, 8, 12. Three is the default.

What it showed, and where the fix belongs:

- **Mapin fixed, because it read the code wrong.** A chain on one line (`X::where()->update()`) was
  stored as its last call written to the store, a `where`: the write was lost, on 14,085 edges of the
  ERP. `members` keeps the whole line. `DB::table()` was always a `query`. `redirect()->route()`
  was a call to the redirector and not a link to the route, so a save did not say where it leaves
  the user (645 places in the ERP).
- **The biggest flow.** The ERP's sale reaches 397 methods at depth 3 and writes 56 things after
  grouping, most of them under one or more conditions that depend on what is sold and how it is
  paid. Eight always run and go first. All 56 are real: the noise
  is not removed by hiding effects but by the order (always first, then fewer conditions, then
  closer to the handler) and, in a skeleton, by listing 8 of each kind with the total.
- **Not fixed in Mapin on purpose.** 858 of the ERP's 3,105 messages are a variable
  (`->with('error', $msg)`): they are listed by their source. Three redirects point at a route name
  the application does not have, in a controller no route reaches: they stay unresolved, and the
  dead controller is the application's to remove.
- **Known limits, Bagisto.** Most of its saves go through repositories whose `create()` and
  `update()` are inherited from a vendor base class, dispatch events named by strings, and build the
  product type from config. None of that is in the graph, so 19% of its routes show a write.
  Reading a repository's writes as writes on its `model()` would be a rule for one library
  (`prettus/l5-repository`), and is left as a proposal.

### 1.34 Controls that say where their script sends them (2026-12-16, in Vendor ERP and Bagisto)

The data-attribute convention of section 4.4, on the same ERP as 1.33 at a branch where 49 buttons
sent by a script were made to declare their route in a `data-url` (or a `data-url-*` for a second
request), and on Bagisto, comparing a `--full` build of this version against one of the version
before.

| Measure | ERP | Bagisto |
|---|---|---|
| Actions | 3,779 | 213 |
| With a route, before and after | 1,827 to 1,942 | 53 to 53 |
| Actions that gained a route; that changed it | 115; 0 | 0; 0 |
| Of them, the 49 the branch declared | 49 | |
| Going to more than one route | 16 | 0 |
| Declared and naming a route the application does not have | 0 | 0 |
| Routes that change data reached from a screen | 444 to 510 | 52 to 52 |
| Full build | 70.1 s to 69.1 s | 33.2 s to 31.8 s |

The other 66 actions that gained a route already had a `data-url`, a `data-action` or a named one
(`data-confirm-url`, `data-candidates-url`) before the branch. Bagisto has no data attribute built
with `route()` or `url()`, so nothing of it changes. Neither
application uses `action()` in a view, and neither concatenates inside `url()` (`url('/a/'.$id)`,
which the Blade reader does not follow, in a data attribute or anywhere else).

### 1.35 A Closure made out of a method stopped the whole build (found 2026-12-22, reported from real use)

A build stopped with an `AssertionError` from nikic/php-parser as soon as one project file used
first-class callable syntax, `$this->method(...)`. `MethodFactsVisitor` asked every call for its
arguments with `getArgs()`, which asserts that the call is not a first-class callable or a partial
application (`f(?, 1)`, PHP 8.6, which recent 5.x versions of the parser read): their argument
list holds a placeholder. Where assertions are off, the same call went on and failed one line later, reading
`->value` off the placeholder, which a booted Laravel turns into an exception. One file of that
shape left the whole project without a graph.

Reading every place that takes a call's arguments found the same problem in `AccessCheckDetector`
(`Gate::authorize(...)`, `$this->authorize(...)` and a configured call failed the same way, in pass
2) and a wrong reading in `ReferenceVisitor`, where these forms were read as calls: an effect that
does not happen yet (`$order->update(...)` would have been a write of the route). What is read now
is section 4.1 rule 13.

**What changed.** `Calls::makesClosure()` and `Calls::args()` are the one place that says whether a
node calls something and what it passes, using only `getRawArgs()` and `Node\Arg`, so they work with
any 5.x parser. `MethodFactsVisitor`, `AccessCheckDetector`, `ControlFlow` and `ReferenceVisitor`
read through them.

**A visitor that fails on one file no longer stops the build.** `GuardedVisitor` runs each visitor
of pass 1 and pass 2: the first error turns that visitor off for the rest of the file and becomes a
build warning (`path:line: Visitor stopped and the rest of the file was not read (Class: message)`,
kept by `mapin:warnings`, section 1.22). A failure of `DeclarationVisitor` drops the file the way a
parse error does, since half a class is worse than none; a failure of `MethodFactsVisitor` keeps the
declarations and drops the facts; a failure of `ReferenceVisitor` keeps the references read up to
there. This is a net for a construct no visitor knows yet, not a way to read one: such a warning is a
Mapin bug to fix.

**Verification.** `tests/Feature/FirstClassCallableTest.php`, against an invented shop
(`tests/Fixtures/callables/`) that makes Closures out of methods, static methods, functions, Laravel
helpers, facades, model writes and container bindings: the build ends with no warning; the
references are there and marked `callable`, and a real call beside them is not; no redirect,
message, check, observer, listener, table, dispatch or view is read from them, while the real check
and message of the same controller are; `effects` lists no write for a route whose handler only
makes Closures out of writes; and partial application is read the same way (skipped on a parser
that does not know it). All five fail on the code before this change. `tests/Unit/GuardedVisitorTest.php`
covers the guard: the failing visitor stops at the node that failed, the others read the whole file,
and the warning names the file, the line and the error.

**Limits.** A real call and a Closure to the same target on the same line are one edge, without
`callable`, and both members count, so `effects` could list a write the Closure does not make. The
type of the value a Closure call returns is not a Closure: `$f = $this->present(...)` gives `$f` no
type, as before.

### 1.36 Screens a React script draws: measured on a real application (2026-12-22, on the ERP of 1.30 to 1.34, and Bagisto)

Section 4.4.1 on the ERP of 1.30 to 1.34 at a fixed commit (6,307 files, 85 `.jsx` modules, no TypeScript or Vue), comparing a `--full` build of this version against one of the version before, and on Bagisto. Before the reader was written, three screens of the ERP were listed by hand, each field, button and route, as the truth to measure against: two whole screens (a list of numbering series with its modals, and a list of points of sale) and three flows of the point-of-sale screen (add an item, empty the cart, charge), whose main component is 15,000 lines of JSX.

| Measure | Before | After |
|---|---|---|
| Fields of the two whole screens found (of 38) | 0 | 38 |
| Buttons of the two whole screens found (of 57) | 0 | 47 |
| Fields and buttons found there that are not in the list | | 0 |
| Their buttons with a route in the list that get all of it (of 16) | 0 | 16 |
| Point of sale: fields of the three flows found (of 24) | 0 | 18 |
| Point of sale: buttons drawn in JSX found (of 54) | 0 | 54 |
| Point of sale: buttons with a route in the list, all / some / none of it (of 22) | 0 / 0 / 22 | 8 / 14 / 0 |
| Point of sale: actions drawn from JSX that are a clickable element | | 223 of 223 |
| Screens drawn by React | 0 | 18 |
| Of the 100 most used screens, those with 3 controls or fewer | 17 | 14 |
| Actions of the 100 most used screens; with a route | 950; 393 | 1,315; 539 (507 certain) |
| Skeletons of the 614 screens with no React control that changed | | 3 |
| Skeletons equal between two builds; graph equal node by node | | 632 of 632; yes |
| Full build | 99.4 s, 563 MB | 105 s, 629 MB |

The 10 buttons of the two whole screens not found are backdrops that close a modal (7) and close buttons of the chrome (2), both left out by rule, and a link of the layout, which is not the screen's. On the point of sale the list also has what a JSX reader cannot see, and is said as a limit instead: keyboard shortcuts bound with `addEventListener` (32), buttons and three fields of dialogs whose body is an HTML string (16 and 3), and three fields that are a `div` with a keyboard handler, not an input. The routes it misses are those a queue replays later from another place (14 of the 22 buttons lack one) and one a dialog's `didOpen` listener sends. The 31 certain routes it lists that the list does not are real: requests the handler makes on the way, two or three calls deeper than the list went.

The 3 skeletons of screens with no React control that changed only gained, in `reached_from`, the point-of-sale screen that now links to them. The 14 screens of the most used with 3 controls or fewer have no React: 6 are hubs or lists of plain links, which section 4.4 does not count as actions, 2 build their links from an array the controller passes, and 6 are small for real (a selector, a form with one button).

Mistakes the measurement caught before this was written up, each fixed with a fixture: a component written as an arrow function was drawn as an unknown tag (Peast's `ArrowFunctionExpression` is no `FunctionExpression`); in a function with several `try { const root = createRoot(el); root.render(...) }` every render read the first `root`; and a first rule that read a control drawn in two places once merged the close button of a modal component used in five modals. It now merges only places that cannot show together.

Two older bugs the screens showed, outside React. A screen's `connections` never had the plain links of its Blade views, because a link is stored from the view's file node and the skeleton looked for it from the view node: screens with at least one `links_to` went from 448 to 536, and links between screens from 761 to 1,187 (the hub of the mobile app from 0 to 11). And a script named only in a comment gave the limit "what that script draws is not read" (3 screens). After both, no screen of the ERP has a limit about a script.

Bagisto has no React. The graph of this version is the same as the one of the version before, node by node and edge by edge, once the random ids Blade compiles for `@once` are set aside; the build took 39.4 s against 40.0 s, 326 MB both.

A review of the reader asked for nine fixes and six smaller ones before it was merged; section 4.4.1 says what it reads now. Measured again the same way, against the reader as first written: 6 routes went from possible to certain (two point-of-sale buttons, in the three screens that serve its view: a function the walk first met through an effect is walked again when the handler calls it itself), and 86 routes were added, 31 certain (functions passed by name to `forEach` or `setTimeout`, and functions a first visit used to hide) and 55 possible, almost all through an effect. No route went from certain to possible and none was lost. No control appeared that the screen does not have: four were merged because their places never show together (one indicator drawn by each of the three point-of-sale variants, of which one mounts, and an offers button drawn in four places of the mobile one, which only a chain of conditions told apart), and four buttons of a settings card, given to a `let` in an `if` chain, are drawn now. 318 actions have a limit that says which calls the depth cap left out, one limit each where there were up to 14; one screen says why a component is not drawn (a component chosen by a function call). The 10 skeletons that changed are all of screens with React controls. Six builds of the reviewed code took 101 to 112 s, with tests of other work running on the same machine, and 626 to 629 MB: what is remembered of a node now goes with it.

## 2. Architecture

Pipeline, run by `mapin:build`:

```
discover  ->  extract (per file, parallel-safe)  ->  index symbols  ->  resolve references  ->  store  ->  report
```

1. **Discover**: list files under configured paths, respecting `.gitignore` and `exclude` globs. Compute content hash. Compare with stored hashes to select changed, added and deleted files (incremental) or everything (`--full`).
2. **Extract**: each file goes through every `Extractor` that supports it. An extractor returns a `Fragment`: declared nodes, references (not yet linked) and unresolved expressions. Extractors never see other files.
3. **Index**: build the `SymbolIndex` (FQCN, methods, functions, view names, route names, table names, doc sections) from stored fragments plus the new ones.
4. **Resolve**: turn references into edges using the index, the type resolver and, when booted, the container bindings and the router. Every edge gets a `resolution` kind and a `confidence`.
5. **Store**: write nodes and edges to SQLite in one transaction per build. Deleted files remove their nodes and edges.
6. **Report**: write a `builds` row with counts, warnings, duration, commit. A graph that shrinks is stored anyway and the shrink is reported as a warning. Mapin never refuses to overwrite.

Extractors that need the application booted (routes, container bindings, Blade compiler) are skipped with a warning when `--no-boot` is used.

---

## 3. Graph model

### 3.1 Node types and keys

Every node has a unique `key` built from its type and a stable identifier. Keys are the public handle for every query.

| Type | Key format | Notes |
|---|---|---|
| `file` | `file:app/Services/Billing.php` | path relative to project root; `lang` in meta: php, blade, md, js. A JS or TS module keeps `js` in meta (its format, exports, re-exports, classes and packages, section 4.9) and `test` when it is a test |
| `class` | `class:App\Services\Billing` | kind in meta: class, interface, trait, enum, anonymous; `category` derived (see 3.4); `constants` (project classes, only those built from strings, section 4.6) |
| `method` | `method:App\Services\Billing::charge` | `name` (as declared), `return`, `static`, `params` in meta; the node's `line` is where it is declared (its first attribute's line when it has one, as for a class) |
| `function` | `function:money` | global and namespaced functions, key in lowercase; `return` in meta; the node's `line` is where it is declared. A JS or TS function is `function:<path>#<name>` (section 4.9), a class `class:<path>#<Name>` and a method `method:<path>#<Class>::<name>`, with `lang: js`, `params`, `async`, `static` and `test` in meta |
| `route` | `route:GET /admin/orders/{id}` | name, action, middleware, domain in meta; searchable by name. An Express route (section 4.10) keeps its URI as Express writes it (`route:GET /api/staff/:id`) and adds `origin` (`express` or `declared`), `file`, `line`, `mounted` and `controls` |
| `view` | `view:admin.orders.show` | Blade views; file linked via `declares` |
| `component` | `component:alert` | Blade class or anonymous component |
| `middleware` | `middleware:auth` | alias; resolved class in meta |
| `table` | `table:orders` | from models, migrations and `DB::table` |
| `doc` | `doc:docs/billing.md` | Markdown file |
| `section` | `section:docs/billing.md#refunds` | heading anchor |
| `concept` | `concept:refund` | only from the optional LLM layer |
| `external` | `external:Illuminate\Support\Facades\DB` | referenced class not found in the project |
| `screen` | `screen:<route name>`, or `screen:GET /uri` for an unnamed route | the functional layer (section 4.3). `title`, `uri`, `route_name`, `view`, `views`, `layout`, `handler`, `source` (`view`, `route_view` or `menu`) in meta |
| `menu_item` | `menu:<slug path>`, e.g. `menu:sales/orders` | `label`, `path` (labels from the root), `order` (position among siblings), `icon` |
| `module` | `module:<slug>` | `label` when the provider knows one |
| `permission` | `permission:<name>` | `source`: `can`, `spatie` or `custom` |
| `role` | `role:<name>` | section 4.6. A role a route or a check asks for, as the code names it (`admin`, `role:admin` middleware, `hasRole('admin')`). Not an ability: kept apart from `permission` so a role is never reported as a missing permission |
| `field` | `field:<screen id>#<name>`, e.g. `field:orders.create#customer_id`; the screen id is the screen's key without `screen:`, the name falls back to the id and then to `unnamed-<n>`, and a repeat gets `~2`, `~3` | section 4.4. `type`, `name`, `label` (+ `label_i18n`), `label_source`, `label_candidate`, `required` (+ `required_source`), `placeholder`, `help` (+ `help_source`), `options`, `options_dynamic`, `multiple`, `section`, `form`, `order`, `view` and `line` (where it was written), `in_loop`, `via` (the tag or component), `js` |
| `action` | `action:<screen id>#<id or slugged label>`, or `form-<n>` for the implicit action of a form, or `<kind>-<n>` | section 4.4. `kind` (`submit`, `link`, `button`), `label`, `target_name` or `target_path`, `method`, `form`, `implicit`, `js`, `section`, `order`, `view`, `line` |

Anonymous classes (Laravel migrations) get a synthetic key `class:anonymous@database/migrations/2024_01_01_create_orders.php` so their methods hang from a class node, not from the file.

### 3.2 Edge types

| Type | From -> To | Meta |
|---|---|---|
| `declares` | file -> class, function, view, doc; class -> method | |
| `extends` | class -> class | also between JS classes (section 4.9) |
| `implements` | class -> class | |
| `uses_trait` | class -> class | to the trait's full name however the `use` is written: imported (also in a group), qualified or in the class's own namespace |
| `calls` | method -> method or external | `member`, `resolution`, `confidence`, `gate` (`strict` or `branch` when the call's result decides something), `scope`, `only`, `except` (a call inside a closure middleware), `callable` (the reference only makes a Closure, section 4.1 rule 13) |
| `instantiates` | method -> class | `resolution` |
| `injects` | class -> class (constructor); method -> class (method injection) | `param` |
| `binds` | class (abstract) -> class (concrete) | from container; `singleton` |
| `resolves` | method -> class | `app(X::class)`, `resolve()`, `App::make()` |
| `checks_permission` | method or view -> permission or module | an access check written in code (section 4.6). Meta: `mechanism` (`authorize`, `gate`, `can`, `spatie_permission`, `controller_middleware`, `custom:<call>`), `action`, `model`, `only`, `except`, `ui` (a Blade `@can`), `expr` (dynamic ability), `guard` (`strict`, `branch`, `value`), `answers` (a `branch` check inside a function that returns a value), `scope` (`controller`: controller middleware, or a check inside a closure middleware) |
| `checks_role` | method or view -> role | same, for role checks (`hasRole`, `@role`) |
| `requires_role` | route or screen -> role | what the route's middleware or handler asks for; one edge per target, with the ways in meta (`mechanisms`, `via`) |
| `defines_permission` | method -> permission | `Gate::define('name', ...)` |
| `routes_to` | route -> method or class (invokable), or JS function (section 4.10) | `via` (the wrapper a handler was handed to), `factory` (the function returns the handler) |
| `uses_middleware` | route -> middleware | for an Express route: `text`, `order`, `file`, `line`, `via` (the router or app that registered it) |
| `renders` | method -> view | `view()`, `View::make()`, `response()->view()` |
| `includes` | view -> view | `directive`: include, includeIf, each, extends |
| `uses_component` | view -> component | |
| `links_route` | view or method -> route | from `route('name')` and `to_route()` |
| `relates` | class -> class (models) | `relation`: hasMany, belongsTo, ...; `method` |
| `maps_table` | class -> table | from `$table` or naming convention; `source` |
| `touches_table` | class or method -> table | migrations (`op`: create, alter, drop) and `DB::table` |
| `dispatches` | method -> class (job or event), or class (model) -> class (event) | `via`: dispatch, event, Bus, Event facade. From a model, its `$dispatchesEvents`, with `events`: the model events that dispatch it |
| `listens` | class -> class (event) | from `$listen`, `Event::listen`, `#[ListensTo]`-style discovery |
| `observes` | class -> class (model) | `Model::observe()` and `#[ObservedBy]` |
| `hooks` | method -> class (model or trait) | A model hook: `static::created(...)` and the other model events (`EloquentWrites::EVENTS`) in a model's `boot()` or `booted()`, a trait's `boot{Trait}()`, or `Order::created(...)` anywhere. From the method it is written in, with `event` and, for a closure, `until` (its last line; the edge's line is its first): the hook is those lines, not the method. A callable (`[self::class, 'stamp']`, `self::stamp(...)`) gives the edge from that method, which runs whole. `forwards` when `static::`, `self::` or `parent::` registered it: it holds for the models that extend this one |
| `schedules` | method -> class (command) or method | from `Kernel::schedule` and `routes/console.php` |
| `documents` | section -> any node | from Markdown mentions; `match`: class, path, route, table |
| `links_doc` | doc -> doc | Markdown links |
| `mentions` | section -> concept | LLM layer only |
| `relates_concept` | concept -> concept | LLM layer only; `source: llm` |
| `requests` | file (js) -> route | phase 7; `verb`, `url` |
| `imports` | file (js) -> file (js) | a `require`, `import`, `import()` or re-export whose specifier names a module of the graph (section 4.9); `spec`, `kind` (`require`, `import`, `dynamic`, `reexport`) |
| `exports` | file (js) -> function or class | what the module exports, also a symbol of another module it passes on; `as` |
| `served_by` | screen -> route | the GET route behind a screen |
| `displays` | screen -> view | the main view: the first one the handler renders |
| `opens` | menu_item -> screen | by route name or by URL of the menu entry |
| `child_of` | menu_item -> menu_item | the menu tree |
| `belongs_to_module` | screen -> module | from an `AccessProvider`; several modules mean any one of them is enough |
| `requires_permission` | screen -> permission | from an `AccessProvider`; `source` in meta |
| `has_field` | screen -> field | every field of the screen's main view and of the views it includes |
| `has_action` | screen -> action | every button, button-like link and form of the screen |
| `submits_to` | action -> route | when the form's `action`, the button's `formaction` or the link's `href` resolves to a route: by route name, or by URI and HTTP verb (a `@method('PUT')` counts). A control with none of them goes to every route its URL data attributes name (`data-url`, `data-url-*`, `data-href`, `data-action` ...). `method`, `via` (`form`, `link` or `data`), `attr` (the data attribute, with `via: data`) and `resolved_by` (`route_name` or `uri`) in meta |

### 3.3 Resolution kinds and confidence

Every `calls`, `instantiates`, `resolves` and `renders` edge records how the target was determined.

| Resolution | Meaning | Confidence |
|---|---|---|
| `static` | `Foo::bar()` with `Foo` resolvable | 1.0 |
| `new` | `new Foo()` or `(new Foo)->bar()` | 1.0 |
| `self`, `parent`, `this` | `self::`, `parent::`, `$this->bar()` | 1.0 |
| `typed_property` | `$this->svc->bar()` with declared or promoted type | 1.0 |
| `param` | `$svc->bar()` where `$svc` is a typed parameter | 1.0 |
| `container` | `app(Foo::class)->bar()`, binding resolved from the booted container | 1.0 |
| `constructor_assignment` | untyped property assigned from a typed constructor parameter | 0.8 |
| `local_assign` | local variable assigned from `new`, static factory or typed source in the same method | 0.8 |
| `return_type` | one hop through a method with a declared return type | 0.8 |
| `auth_user` | the logged-in user (`auth()->user()`, `Auth::user()`, `$request->user()`) typed as the app's user model, below | 0.8 (0.6 without a boot) |
| `facade` | a facade's own `@method static` docblock names the return type | 0.8 |
| `cast` | an Eloquent `$casts`/`$dates` entry, or the default `created_at`/`updated_at`/`deleted_at` cast | 0.8 |
| `catch` | `catch (SomeException $e)` types `$e` for the block | 1.0 |
| `eloquent` | `Model::query()`, `Model::where(...)->first()` and similar chains, target is the model | 0.7 |
| `docblock` | `@var` or `@param` annotation | 0.7 |
| `interface` | call on an interface with a single implementation in the project, no binding found | 0.6 |
| `unique_member` | method name defined by exactly one class in the project (heuristic, off by default) | 0.4 |
| `unresolved` | none of the above; stored in `unresolved`, not as an edge | 0.0 |

A value carried through a local variable assignment (`local_assign`) or forwarded through a relation or facade keeps the resolution kind of its underlying source; confidence is the minimum of the source's confidence and the kind above, never higher than either alone. A query chain is typed call by call however long it is (`Order::where(...)->...->lockForUpdate()->get()` is `collection<Order>`), and the item of a `foreach` over it is the model. The type of a variable is the last one assigned to it in the method, whatever branch it was assigned in: an item reassigned inside an `if` from a method that declares no return type (`$order = $this->convert($order)`) is untyped from there on; from a method that declares one it keeps that type. `catch` is 1.0, not 0.8, because PHP requires every catch type to implement `Throwable`, which is a language guarantee rather than an inference.

**The logged-in user.** The framework returns it as the `Authenticatable` contract (a guard's
`user()`, the `Auth` facade) or untyped (`Request::user()`), and the app calls its own user model's
methods on it. A `user()` call that returns one of those is typed as the user model of the guard
it names (`auth('admin')`, `Auth::guard('admin')`, `$request->user('admin')`; none: the default
guard), read from the booted app's `auth` config: each guard's provider model, the default guard's
model, or `auth.providers.users.model`. Confidence 0.8, below a typed resolution: code can log a
user of another model in by hand. Without a boot it is `App\Models\User` when the project declares
it, at 0.6, and only for the default guard. A guard named by a variable, or one with no model, is
not typed. The model is read once per build, so a change to the `auth` config needs `--full`. The
first parameter of a closure given to `$this->middleware()`, when it has no type, is the request:
the framework calls it with one.

Query results report the minimum confidence along the path. Callers can filter with `min_confidence`.

### 3.4 Class categories

`category` is derived, never hardcoded to a directory: `controller` (extends a class named `Controller` or handles a route), `model` (extends `Illuminate\Database\Eloquent\Model`), `job` (implements `ShouldQueue` or uses `Dispatchable`), `event`, `listener` (appears as a listener), `middleware`, `command` (extends `Command`), `provider`, `migration`, `request` (extends `FormRequest`), `resource`, `policy`, `service` (fallback for classes under a namespace segment `Services`), `other`. The mapping is configurable in `config/mapin.php`.

---

## 4. Extractors

All extractors implement:

```php
interface Extractor
{
    public function supports(SourceFile $file): bool;
    public function requiresBoot(): bool;
    public function extract(SourceFile $file, ExtractionContext $ctx): Fragment;
}
```

| Extractor | Input | Produces | Boot |
|---|---|---|---|
| `PhpExtractor` | `*.php` under configured paths | classes, methods, functions, references (calls, new, static, injections, dispatch, relations, `view()`, `route()`, `DB::table`, `Schema::*`, `$listen`, `observe`) | no |
| `BladeExtractor` | `*.blade.php` | view node; compiles the template with the app's `BladeCompiler` and runs the PHP reference visitor on the output, so `@include`, `@extends`, components, `route()` and `view()` come from real PHP, not regex | yes (falls back to a regex directive scanner with `--no-boot`) |
| `RouteExtractor` | booted router | route nodes, `routes_to`, `uses_middleware` | yes |
| `BindingExtractor` | booted container | `binds` edges for abstract to concrete; feeds the type resolver | yes |
| `ScheduleExtractor` | `Console/Kernel.php`, `routes/console.php` | `schedules` | no |
| `MarkdownExtractor` | `*.md` | doc and section nodes, `links_doc`, `documents` (deterministic mentions) | no |
| `LlmConceptExtractor` | sections | `concept`, `mentions`, `relates_concept` | no, and only with `--with-llm` |
| `JsExtractor` | `*.js`, `*.jsx`, `*.ts`, `*.tsx` | `requests` edges from HTTP calls to routes, by URL and verb (section 4.7) | no (phase 7) |
| `FunctionalLayer` | the stored graph, plus the host's `MenuProvider` and `AccessProvider` classes, plus the Blade source of each screen's views and the host's language files | `screen`, `menu_item`, `module`, `permission`, `field`, `action` and their edges (sections 4.3 and 4.4) | no |

Extractors are registered through the service provider and can be added by the host app or by third-party packages (Livewire, Inertia, Filament adapters are explicitly out of the core and welcome as plugins).

### 4.1 Type resolution rules (PhpExtractor + Resolver)

Per class, the resolver builds a scope:

1. `$this`, `self`, `static`, `parent` from the class declaration.
2. Property types: declared types, promoted constructor parameters, untyped properties assigned in the constructor from typed parameters, `@var` docblocks.
3. Method scope: typed parameters, local variables assigned from `new`, static factories with declared return types, `app()`/`resolve()`, `$this->typedProperty`, and method calls with declared return types.
4. Interfaces: if the container has a binding, use it; otherwise, if the project has exactly one implementation, use it with `interface` resolution; otherwise unresolved with the candidates listed.
5. Eloquent chains: a static call on a model class returns a builder for that model; `first()`, `find()`, `create()`, `firstOrFail()`, `sole()` return the model; `get()` returns a collection (chain stops). Member calls on a builder are recorded as `calls` to the model with `eloquent` resolution when the model defines the method (scopes are matched as `scopeX`), otherwise as external Eloquent calls.
6. Facades are recorded as `external` targets and excluded from `impact` by default.
7. Docblock types are unwrapped before use, not read literally, because Illuminate and PHPStan-annotated userland code both rely on syntax a plain `@return Type` reader cannot parse:
   - **Conditional return types** (`@return ($key is null ? \Illuminate\Http\Request : mixed)`), used throughout the framework for helpers and methods whose result depends on whether an argument was passed (`request()`, `session()`, `Request::route()`, and dozens more). The resolver takes the `is null` true branch, because that is the no-argument case, which is overwhelmingly the case used for further chaining.
   - **Generic type parameters** (`@return \Illuminate\Database\Eloquent\Builder<static>`, `Collection<int, User>`), used across Eloquent's own source for `Model::on()`, `newQuery()`, and most builder-returning methods. The resolver strips the `<...>` suffix and resolves the base class; the type parameter itself is not modelled.
   - **Template names** (`@template TValue`, `@template-covariant`, `@template-contravariant`, and the `@phpstan-` and `@psalm-` forms) stand for a type given elsewhere, not for a class. A name the class declares holds in all its methods and properties, a name a method, function or closure declares only inside it; inside that scope it wins over a class imported with `use` under the same name, as in PHPStan. A docblock type made only of templates (`@return TValue|null` on `Collection::first()`) gives no type, so a call on the result stays unresolved instead of reaching a class that does not exist (`Illuminate\Support\TValue`). The template is not replaced by the type given for it (`Collection<int, User>`): that is not modelled either.
   - Both are Laravel and PHPStan-specific conventions, not general PHPDoc, and both must be handled for Eloquent chain resolution to work at all, since the framework's own base classes use them pervasively.
8. `catch (SomeException $e)` types the caught variable for the rest of the catch block at confidence 1.0. Any variable typed to a class, indexed or not, gets PHP's `Throwable` interface methods (`getMessage`, `getCode`, `getFile`, `getLine`, `getTraceAsString`, `__toString` as scalar-returning; `getPrevious` returning `Throwable` again, so a further `->getMessage()` still chains) resolved without needing the concrete exception class in the index, because every catchable type in PHP guarantees them by language contract, not by convention.
9. A small, explicit table of manager-to-contract forwarding is consulted when a direct method lookup fails on a manager or factory class: today this covers `Illuminate\Contracts\Auth\Factory` forwarding to `Illuminate\Contracts\Auth\Guard`, because Laravel's `AuthManager` implements `Factory` but answers `user()`, `id()`, `check()` and similar through `__call` delegation to the resolved guard. This is a named, documented quirk of a specific class, not a general fallback, and the table stays short by design; broadening it further belongs to phase 2 review, not an unlimited allowlist.
10. A bare class name with no matching `use` import and no project class of that name is checked against Laravel's own default facade aliases (`DB`, `Auth`, `Cache`, `Log`, `Str`, `Schema`, `Storage`, and the rest of the list Laravel registers via its `AliasLoader` from `config/app.php`) before being left unresolved. Code written as `\DB::table(...)` or, in an unnamespaced file, plain `DB::table(...)`, relies on that runtime `class_alias()` registration, which no import statement makes visible to static analysis; the table mirrors a fixed, documented list Laravel itself ships, not project-specific guessing.
11. Eloquent relation methods (`hasMany`, `belongsTo`, `hasOne`, `belongsToMany`, `morphMany`, `morphOne`, `morphToMany`, `hasManyThrough`, `hasOneThrough`) return a `Relation` subclass that forwards any method it does not itself declare to the query builder of the related model, via Laravel's `ForwardsCalls` trait. Reading the method body for `return $this->hasMany(Target::class)` (or the same call further chained, e.g. `->withDefault()`) gives the related model that a caller chaining `.where()`, `.get()`, `.count()` and similar actually reaches; a short, explicit list of relation-only mutators (`attach`, `sync`, `associate`, `save`, and similar) is excluded from that forwarding since they do not return a builder. The same relation information resolves the model accessed as a bare property (`$order->items`), which Eloquent's `__get` resolves to the related model or a collection of them depending on whether the relation is singular or plural, never to the `Relation` object itself.
12. A model's `$casts` and legacy `$dates` arrays are read for date-family cast types (`date`, `datetime`, `immutable_date`, `immutable_datetime`, and their `custom_datetime`/format-suffixed variants) and typed as `Carbon\Carbon` or `Carbon\CarbonImmutable`; these are attributes Eloquent's `__get` casts at runtime, never real PHP properties, so no other part of the source names their type. `created_at` and `updated_at` resolve to `Carbon\Carbon` on every model by the same default even with no explicit cast entry, and `deleted_at` does the same when the model uses `SoftDeletes`, because Eloquent applies these casts unconditionally, not by convention a project could deviate from silently.
13. A call that makes a Closure instead of calling (first-class callable syntax, `$this->present(...)`, `self::compare(...)`, `strlen(...)`, and partial application, `$this->pad(?, 2)`) resolves its target like the call would, and the `calls` edge carries `callable: true`: `callers` and `impact` follow it, because the Closure is usually called somewhere. Nothing the call itself would do is read where it is written: no redirect, message or abort, no access check, no table, event, dispatch, observer or listener, no container resolution, and no write or outbound call in `effects`. Its argument list holds a placeholder, not arguments, and every reader goes through `Calls::args()`, which gives none for it. Two references on one line merged into one edge keep `callable` only when both are.
14. Two more ways a method's body gives a type no signature declares. A method with no declared return type whose every return (not counting those of a closure inside it) is the same chain of calls on the object is that chain, read on the receiver call by call: `openItems()` returning `$this->items()->whereNull('closed_at')` gives the builder of the related model, so `foreach ($order->openItems()->get() as $item)` types `$item`; a helper of a helper (`return $this->openItems()->latest()`) is read the same way, an inherited method counts, and a method that may also return something else (`null`, another chain) is not typed. The method node keeps the chain as `return_via`. And a variable passed to a parameter taken by reference with a declared type (`?Request &$request`) is of that type after the call, however it started; the method node lists those parameters in `by_ref`.
15. Anything else becomes an `unresolved` row with the expression, receiver hint and member name, so it can be listed and improved later.

Heuristic resolution (`unique_member`) is disabled by default and enabled with `--heuristics`. It never silently upgrades to a confident edge.

### 4.2 Phase 0 measurements

Measured with a standalone script (`nikic/php-parser` plus the rules above, no package code) against `app/` of a real Laravel 11 application: 907 files, 911 project classes, indexed together with `Illuminate/*` and `nesbot/carbon` for return-type resolution. One file failed to parse (a `??` used in a position this php-parser version rejects) and was skipped and reported, matching the always-skip-and-report rule in section 13.

| Stage | Resolved at any confidence | Resolved at confidence >= 0.8 | Unresolved |
|---|---|---|---|
| Baseline (rules 1 to 6 only) | 49.7% | 26.9% | 13,684 calls |
| + rule 7 (conditional types, generics) and Carbon indexing | 76.7% | 46.9% | 6,346 calls |
| + rule 8 (catch typing) and rule 9 (auth forwarding) | 79.2% | 49.4% | 5,660 calls |
| + rules 10 to 12 (facade aliases, relation forwarding, casts) | 84.1% | 51.5% | 4,317 calls |

That is a 68% cut in unresolved calls (13,684 down to 4,317) across the two rounds of measurement, entirely from rules grounded in a documented Laravel or PHP behaviour confirmed against this application's real source before being coded, never from a guessed heuristic.

Restricted to member calls whose receiver resolves to a class declared in the project (the ones that actually feed `impact` and `callers`, 9,589 of the calls above): 100% resolve at confidence 0.7 or higher, 18.1% at confidence 0.8 or higher. The gap between 0.7 and 0.8 is not a resolver weakness: 60% of these calls are Eloquent chains, which section 3.3 caps at confidence 0.7 by design, because scope and macro resolution on a builder carries real uncertainty a typed property does not. This is why section 1.2 states the project-receiver criterion as two thresholds (0.7 and 0.8) instead of one, unlike the phase 0 gate's first draft, which asked for 80% of all calls at confidence 0.8 and was unreachable by the confidence model in section 3.3 itself, not by a shortfall in the extractor.

All three known failure cases from the previous tool resolved at confidence 1.0 throughout every stage above: a constructor-promoted-property injection (10 call sites), a service reached through both `app(X::class)->method()` and `new X()` in different controllers (13 call sites), and a facade-style class called statically from 20 different controllers (104 call sites).

Remaining unresolved calls (4,317) break down as: chains through a method whose return type is still unmodelled (1,984, the largest single bucket, mostly further Laravel/Illuminate return types and third-party packages such as a PDF generator, a spreadsheet writer and a server-side datatable library that a real installation would index alongside the app's own `vendor/`, but that this spike deliberately did not chase beyond Illuminate and Carbon), untyped parameters and untyped local variables (1,118 plus 764, a property of the code being analyzed, not of the resolver, and explicitly out of scope per section 1.3), static calls on an unindexed third-party class (106), and array element access (40, `$array['key']->method()`, out of scope per section 1.3). None of the remaining categories were found to be extractor defects; each was inspected against real source before being left unresolved.

### 4.3 The functional layer (stage 1)

The graph above describes code. A person using the application sees something else: screens, a menu, the module that is switched on or off for their business, the permission a button asks for. The functional layer derives that from the same graph, with no LLM and without running the application. Stage 1 covers screens, menu, modules and permissions; fields, settings, effects and messages are later stages.

It is not an `Extractor`: it reads what the build just stored, so it runs once at the end of every build (incremental ones too) and rebuilds the whole layer, the same way the route table is rebuilt. Its nodes and edges belong to no file. The model is neutral on purpose: nothing in the node types or the two extension points names Laravel, so another framework's extractors could produce the same layer; today only Laravel ones exist.

**Screens.** A GET route is a screen when its handler renders a view (a `renders` edge from the handler), or, when it renders none, when one method it calls at confidence 0.8 or higher does (one hop, `via: one_hop` in the screen's `views`), or when it is a `Route::view`. Routes with several views take the first one by line as the main view (`displays`) and list the rest in meta. A download, a JSON endpoint, a redirect or a POST is not a screen. The screen's `title` is read from the main view's Blade source: `@section('title', '...')` (also `page_title`, and the block form), a literal `<title>`, the first `<h1>`; echoes that are literal strings or `__()` keep their words, any other echo is dropped, and a title with no literal word left is no title. `layout` is the view the main view extends, which tells a full page from a partial.

**Menu.** Mapin guesses no menu. The host's `MenuProvider` returns the tree, or the host maps an array it already declares (below); each entry becomes a `menu_item` keyed by the slugs of its path, the same label under the same parent counts once, and an entry that points at a GET route gets an `opens` edge to its screen. A GET route that a menu entry opens and that was not a screen is promoted to one with `source: menu` and the menu label as its title, because the menu is what the user sees. This is a decision of this stage, taken to avoid reporting a page the user clicks every day as "not a screen" just because its controller reaches the view through code Mapin cannot follow. Entries that name a route which does not exist are counted (`menu_unresolved` in `mapin:stats`), never guessed.

**Modules and permissions.** Every `AccessProvider` in `config('mapin.functional.access_providers')` runs for every screen and the answers are merged. The default one reads the route's middleware: `can:ability[,Model]` and the class form `Authorize:`, `permission:a|b` of the Spatie package and its class form. Roles are ignored on purpose. A module comes only from a provider the host registers.

**Declared arrays.** A menu, an ACL, a module or role map that the application declares as an array is read through a mapping (`functional.declared_menus`, `functional.declared_access`), not a provider class; a mapping turns its reader on. The array is the booted config key when it holds one (that is where several packages merge theirs), else the files the mapping names, parsed and read as literals without running them: `__('key')` is its key, any other expression is null, never guessed. The hierarchy comes from nesting, a parent field or the longest dotted prefix that is another row's key. An access entry names its routes (`*` patterns allowed) and counts only on a route that runs the middleware that enforces it (`when_middleware`); that middleware is reported as handled on every route that runs it, so it is not left as unclassified. This is a decision: a permission listed in an array but checked nowhere on the route is not a requirement of that route. A declared permission keeps its `label` and `parent` in meta (`PermissionRef` takes both, as optional arguments at the end, so existing providers do not change) and is joined to its parent by `child_of` when both are in the graph.

**What a provider may do.** Read files and config; not run business logic or query the host database (section 13, "Never" 3). A menu or an access rule that depends on the logged-in user is returned in full, every possible entry, so the layer describes the application and not one session.

**Cost.** Building the layer is a few queries over the routes and renders edges plus reading one view file per screen to find its title; on a project with a thousand screens it is seconds, and it adds no memory beyond those rows.

### 4.4 Fields and actions (stage 2)

Stage 2 of the functional layer reads what a screen asks of its user: its fields and the buttons that act on them. Like the rest of the layer it runs at the end of every build and rewrites everything, because no field belongs to a file of its own.

**What is read.** For each screen, the Blade source of its main view (`displays`), with every `@include`, `@includeIf`, `@includeWhen`, `@includeUnless`, `@includeFirst` and `@each` followed in place, so a field keeps the tab or card its include sat in. The layout (`@extends`) is not read: its search box and its sign-out form are not part of the screen. The text of the host's own language files is read through the booted application's translator (so a package namespace like `admin::app.x` resolves), or straight from `lang/` when nothing is booted.

**Why not the compiled template.** The first design said "from the compiled view". The compiled PHP of `<x-input name="a" label="b">` is a block of component-resolution code with the attributes already folded into an array, and a translation call is wrapped in `e()` and its key is no longer a literal. The source keeps both. So the reader works on the Blade text, with nothing run or evaluated, in three steps (`src/Functional/Surface/`):

1. `BladeMasker` replaces what is Blade and keeps the markup. `{{ __('k') }}`, `@lang('k')` and string literals become text, with the translation key kept as a mark so it can be resolved in any language later. `{{ route('n') }}` and `{{ url('/p') }}` become marks saying where a link goes. Any other echo becomes a mark naming the variable it reads. `@include` is replaced by the masked text of the included view, binding the literals in its data array (`['name' => 'qty']`) to the variables that view echoes. Loops become markers (an option inside one is dynamic). Other directives are dropped and their body kept, so both branches of an `@if` are read. `@php`, `@error` and comments are removed. Newlines are kept wherever something is replaced, so a line number is the template's.
2. `HtmlParser` builds the tree: tags, components (`<x-...>`), attributes (a `>` inside a quoted value is fine), the view each node was written in and its line there. `<script>` and `<style>` are skipped whole: a field built by JavaScript is not read.
3. `SurfaceExtractor` finds fields and actions and ties each to its label, help and section.

**Fields.** `<input>` (hidden inputs are dropped, submit and button inputs are actions), `<select>`, `<textarea>`, and the Blade components whose name says what they are: the last segment of `x-form.select` or `x-admin::form.control-group.control` is matched against `select`, `textarea`, `checkbox`/`switch`, `radio`, `date`, `file`, `input`/`control`/`field`/`text` and so on; a `type` attribute on a generic control refines it (`type="select"`). A component with none of those is not a field and is counted in the report's `unknown_components`. The host adds its own in `config('mapin.functional.components')` (`'x-my-select' => 'select'`, or `'ignore'`). A component is only a field if it has a `name`, an `id` or a model binding.

- `label` comes only from what the page declares, in this order, and `label_source` says which: the component's `label` attribute (`attribute`), `<label for>` (`for`), a wrapping `<label>` (`wrapping`), `aria-label` or `aria-labelledby` (`aria`), a label component inside the group component that holds the field (`group`, only when the group holds one field), the `<legend> of a radio group's fieldset (`legend`). A trailing `*` is dropped from the label and read as required (`required_source: marker`); a trailing `:` is dropped.
- A `<label>` that is merely near the field and tied to it by none of those is never used as the label. It is reported as `label_candidate` (a container with exactly one field and a label that wraps nothing), so a reader can see it and a count can show how often a screen is written that way. This is deliberate: guessing would make a badly built page look well built, and the fix belongs in the page (`<label for>`), not in the reader.
- `required`: the `required` attribute, `aria-required`, a `rules` attribute with `required` in it (`attribute`, `rules`), a conditional (`@required(...)`, `{{ $x ? 'required' : '' }}`, `conditional`) or the `*` marker.
- `placeholder`, and for a `<select>` the text of its empty-valued option when it has no placeholder of its own (`placeholder_source: empty_option`).
- `help`: the attribute named in `config('mapin.functional.help_attributes')` (default `data-help` and `data-ayuda`, `help_source: data`), a component's `help`, `hint` or `description`, the element `aria-describedby` points at, or a `<small>` or `.form-text`/`.help-block`/`.hint` right after the field, or last the control's `title` (`help_source: title`). A `title` is a tooltip, often a whole sentence, so it is help and never the label.
- `options` of a `<select>`: its fixed `<option>`s (value and text), with `options_dynamic: true` when others come from a loop or a bound `:options`. Radio buttons, and checkboxes that share a name, are one field whose options are the buttons.
- `section`: the tab (a `tab-pane` whose id a tab trigger points at), `<fieldset><legend>`, `<details><summary>` or card/panel/box header the field sits in, nested ones joined by ` > `.
- A field name is normalized: `items[3][qty]` is `items[][qty]`, and a runtime part is `{name}`.

**The help convention.** A host that wants a field to carry its own explanation writes `data-help="..."` on the control (or `data-ayuda`, the same in Spanish; both are read by default and the list is `help_attributes`). The text may be a `{{ __('key') }}`, which stays translatable. This is the one place where the page can say what an option means that no reader could deduce.

**Translations.** A text that came from a translation key is stored twice: `label` in the build's language (`config('mapin.functional.locale')`, or the application's) and `label_i18n` with each key kept as `{{t:key}}`, which `mapin:skeleton --locale=` renders again in another language without a build. A key that looks like a key (`group.key`) and is not found is not shown as if it were a label: it is listed in the report under `missing_translation_keys`. A phrase used as its own key (`__('Save')`) that has no translation is simply the phrase.

**Actions.** `<button>` (submit inside a form unless `type="button"`), `<input type=submit|button|image>`, a link that looks like a button (`class="btn"`, `btn-*`, `role="button"`) and a button component. A button that only drives the page (closing a modal, switching a tab, opening a dropdown) is left out. A form with fields and no submit control gets an implicit `submit` action (`implicit: true`), because it still submits (Enter, or a script). `js: true` marks an element with `onclick`, `@click`, `wire:click` and the like: what it does is in a script Mapin does not read. A plain link is not an action; where the screen leads comes from the `links_route` edges of its views.

**Where an action goes (`submits_to`).** A form's `action`, a submit button's `formaction` or a link's `href` is resolved to a route: a `route('name')` by name, a path (a literal one or `url('/p')`) by URI and HTTP verb, with a `{param}` and a runtime part matching alike. The verb of a form is its `method`, or the one a `@method('PUT')` says. A button of `type="button"` goes nowhere on its own, unless it says where its script sends the request.

**The data-attribute convention.** A control with no `href`, `formaction` or form `action` of its own, whose script sends a request, can declare where in a data attribute whose name has `url`, `href`, `action`, `route` or `endpoint` as one of its dash-separated words: `data-url`, `data-url-prices`, `data-href`, `data-action`, `data-confirm-url`. Only a value built with `route()` or `url()` counts, so a `data-url` holding an image or a literal a script may never request is not a destination. The control goes to every route its attributes name, in the order they are written, and to both branches of a `$edit ? route('a') : route('b')`. The verb is the one `data-method` says, and unknown otherwise: a route name needs no verb, and a path matches only when one route has its shape. A control that has a destination of its own keeps it and its data attributes are not read. `action()` is not read (neither application measured uses it in a view). Each edge says `via: data` and the attribute in `attr`; the action's node keeps every attribute it read in `data_targets`, also the ones that name a route the application does not have.

**What is not read.** Vue single-file components and TSX; fields written by a script outside JSX (see 4.4.1 for JSX); a view whose name is computed at runtime or that belongs to a package Mapin has no file for (each is a `limit` of the screen, see 4.5); a controller that renders one of several views by a condition (only the first is read); the layout. A tag opened in both branches of an `@if` leaves the tree one level deeper than the page, so the card or label around a field can be off; the field itself is still found.

**Cost.** String work over each screen's view files: no compile, no PHP evaluated. A language file is an `include` of a plain PHP array, done by the host's own translator.

### 4.4.1 Screens a React script draws

A view often holds an empty `<div id="app">` and loads a script that draws the screen into it. Before 4.4.1 such a screen had no fields and the limit said why. Now the reader draws what the script would, statically, and reads it like the markup of the view (`src/Functional/Script/`).

**Why a parser and not patterns.** Two ways were measured on one application (85 JSX files, 0.9 MB) before choosing. A JavaScript parser with JSX (`mck89/peast`, already a dependency of 4.9) parsed every file, in 4.2 s and 55 MB in all. A tag pattern found 143 tags the parser did not, 46 of them inside strings (a SweetAlert body, a template literal): a tag pattern cannot tell markup from text that only looks like it, nor follow a component to its file. So the reader works on the tree.

**From the view to the component.** For each screen, the sources of its view, the views it includes and the layouts it extends are searched for script paths (`@vite`, `<script src>`, `mix()`, a plain path in a string). A path that is a file of the project is an entry. Each entry's module is parsed and its `createRoot(el).render(<X/>)`, `hydrateRoot(el, <X/>)` and `ReactDOM.render(<X/>, el)` calls are found (`ScriptMounts`), with the element they mount on when it is a `getElementById('id')` or `querySelector('#id')`, or a variable holding one. A mount whose element the screen's markup does not have is not this screen's. A mount whose component depends on a condition (`let Screen = A; if (window.x) Screen = B;`) draws each component under that condition.

**Drawing.** `JsxTree` turns the component's JSX into the same tree `HtmlParser` builds for a view, so the field and action reader does not change. It follows:

- a child component to its declaration: same file, a relative import (default, named, namespace, re-export, `React.lazy(() => import('./X'))`), with the props passed to it bound by name, so `<Field label="Name"/>` gives the child's `{label}` its literal value;
- a component wrapped in `memo`, `forwardRef`, `observer` or `withRouter`, the `render()` of a class, an arrow function with an expression body, a `const` that holds JSX, an immediately called function, JSX kept in `useMemo(() => <X/>)` or returned by a helper wrapped in `useCallback()`;
- a name given its JSX later (`let content; if (a) content = <A/>; else content = <B/>;`): each value it can hold where it is drawn, under the conditions that give it that value (the branch's test and the earlier tests negated); a value a branch replaces keeps the other branch's test and what that branch added to it (`if (x) { if (y) c = <B/>; } else c = <C/>;` leaves the first value under `x` and `!(y)`), and an assignment in a loop, a `switch` or a callback is one more value it may hold. A value both branches keep shows under no condition of its own, even when a nested `if` of one branch replaced it (without the `else` above, the first value is not shown under `x && y`): the conditions are a list that must all hold, and "not both" is not one of them;
- a spread of props (`<Box {...props}/>`): the properties of an object literal written there or held by a name never reassigned, the props of the component it sits in, or the rest of its destructured props (`{...rest}`). A spread the reader cannot read may give any prop, so the props it does not name are unknown, not absent;
- `cond && <X/>`, `cond ? <A/> : <B/>`, `list.map(i => <Row/>)`: each piece is drawn once, with the condition kept on it as source text (`shown_when`), and a mapped piece is repeated;
- attributes: `className` and `htmlFor` as `class` and `for`; `value` or `checked` with `onChange` makes a field named by what it binds; `style` that covers the screen marks a backdrop.

The same JSX drawn in two places that never show together (a panel in a phone sheet under `isMobile` and on the page under `!(isMobile)`) is one control, shown under what both places have in common and doing what either does. Two places that can show at once, like a modal component's close button in two modals, are two controls, as a Blade include used twice is. "Never together" is read from the conditions as written: one place needs a condition, or one of its `&&` parts, and the other its exact opposite. A place joins a control only when it can never show with any place already in it, so `a ? X : b ? X : X` is one control; a condition with `||` or `??` outside parentheses is not split into parts. The conditions are compared as text, without the component they belong to: a state `open` of one component and a state `open` of another are taken for one name, so two places of one control under `open` and `!(open)` of different components are taken for one control.

A component from a package (`<Select/>` of a select library) is drawn as `x-` plus its name in kebab case and read through `mapin.functional.components`, like a Blade component; one not declared there is counted with the screen's unknown components. A component of the project the reader cannot find is a limit that says why: imported from a file that is not there, from a file that does not export it, through an alias it does not follow (`@/`, `~/`), declared nowhere, or held by a value it does not follow to a component. The depth is capped (`functional.scripts.max_depth`, default 16) and a module is parsed once per build (an LRU keeps the memory bounded).

**What a button does.** An element with `onClick` (or `onSubmit`, `onMouseDown`, `onPointerDown`, `onDoubleClick`) is an action, also a clickable `<tr>`, `<div>` or `<span>` (`kind: clickable`, labelled by its own text, not by the controls inside it), unless it is a backdrop, a resize handle (`role="separator"`) or its handler only stops the event. Each handler is followed (`ScriptHandlers`) to the requests it sends:

- the handler may be inline, a `useCallback`, a function of the component or of its file, a prop the parent passed, a function imported from another module or a method of an object literal;
- the calls inside it are followed up to `functional.scripts.handler_depth` (default 4) calls deep, with literal arguments bound to the callee's parameters, so `savePlant('/garden', plant)` makes the callee's `` `${apiPrefix}/plants` `` the path `/garden/plants`. A name that holds one of several paths (`const apiPrefix = mobile ? '/m/api' : '/admin'`) is bound to each, only for a parameter the callee puts in front of a URL, and the routes are possible;
- a request is one 4.7 already matched in that line range, or one whose URL starts with a value the caller gives (`js.prefixed_requests` on the file node), resolved once the value is known;
- a function the handler passes by name is followed when the call is one that runs what it is given (`then`, `catch`, `finally`, `setTimeout`, `requestAnimationFrame`, `queueMicrotask`, `requestIdleCallback`, the array methods); given to any other call, what it reaches is possible (`how: callback`);
- a function reached twice is walked again when the second way is surer or shallower: a route first reached through an effect and then called by the handler itself is certain;
- a name in front of a URL that something reassigns (`let base = '/a'; if (x) base = '/b';`) is read as every value it is given, and the route is possible when they differ;
- functions defined inside the handler that run later (a listener, a timer, a returned cleanup) are not followed as if they ran now.

Each route reached is a `submits_to` edge with `via: script`, the chain of functions in `chain` and the line of the request in `at`. They are written certain first, then a route that changes data before the reads the handler makes on the way, otherwise in the order the handler sends them, so the action's `route` is the one it is for. A route that is only possible says `possible: true` and why in `how`: `effect` (the handler sets a state an effect watches, and the effect sends it), `hook` (through a custom hook), `value` (one of several values the URL may take, `CHANNELS[x] || CHANNELS.mail`), `call` (a function returned by a call). The skeleton lists those apart, as `possible_routes`, and an `on_save` entry reached only that way says `possible: true`. Where the handler sends the browser (`window.location.href = ...`, `location.assign`, `window.open`) is `navigates_to`.

**What is said as a limit, never guessed.** A TypeScript or Vue entry; a module that does not parse; a component of the project not found, and why; the component depth cap reached; on the action itself (`limits` in the skeleton), a handler the reader cannot find, a request whose URL starts with a value it never learns (its lead is also kept as `unbound`), and the functions met at the handler depth cap whose calls no shallower way reached (one limit per action, naming the first three and how many more). What is not followed and says nothing: what a handler reaches through markup built from an HTML string, through a listener added in code, or a request that a queue replays later. React state is never simulated: a condition is kept as written.

A request belongs to a handler when 4.7 found it in the lines of the handler's function. Two handlers written on one line (`onClick={() => save()} onBlur={() => check()}` with both bodies inline) both get every request on that line, each as certain: the line is what is matched, not the call.

**Cost.** One parse per JS module a screen reaches, cached for the build within `functional.scripts.memory_budget` (bytes of source kept parsed, default 3,000,000; the least used module is dropped first and parsed again when needed). What the reader remembers of a node (the names a function declares, its effects, whether it has JSX) is kept with the node itself, so a module that is dropped takes it along and a module parsed again is read anew. Measured in section 1.36.

### 4.5 The skeleton of a screen (stage 2)

`mapin:skeleton <screen>` (and the `skeleton` tool) answers, for one screen, everything the graph knows about it, in one document. It is what a person or a model writes the screen's sheet from, and what a sheet is checked against later. It calls no model.

```
schema_version, locale
screen        key, title, uri, route_name, view, layout, controller, method, source, menu_paths
access        modules, permissions
forms         index, id, method, route / route_name / path, fields (count)
fields        key, name, type, label, label_source, label_candidate, required, placeholder, help, options, section, form ...
actions       key, kind, label, route, routes (when it goes to more than one), route_name, path, method,
              form, section, implicit, by_script
connections   links_to, reached_from (screens, up to 50 each, and the totals)
on_save       per route that changes data and that an action goes to: route, actions, and what it
              does (writes, tables, events, jobs, observers, mails, notifications, http, redirects,
              messages), each with the branches it is on and the guards before it counted,
              without file, line or method; the hooks it runs (model and event) and the limits
              as counts (section 4.8)
limits        what could not be read: a view not found, an include with a computed name, a locale note
fingerprint   skeleton, sections {screen, access, fields, actions, connections, on_save}
```

**Deterministic.** The same graph gives the same bytes. Fields and actions are in page order, everything else is sorted by key, and the document holds no id, time, file path or line number. Where in the code a field was found (which partial, which line) is in the field's node, for whoever asks with `node`, and is not in the skeleton: moving a field into another partial must not make its sheet stale.

**Fingerprint.** `sha256`, first 16 hex digits, of the skeleton without the fingerprint block, with the keys of every object sorted (lists keep their order, because order is part of a screen). One hash for the whole and one per section, so a stale sheet can say which part changed: "the fields changed, the actions did not". The language is in the skeleton, so the same screen has a fingerprint per language.

**Neighbours.** `links_to` are the screens whose route a link in the screen's views points at (`links_route`, through every view it includes, the layout excluded) or one of its actions goes to. `reached_from` is the same read the other way. A menu entry is in `screen.menu_paths`.

**Locale.** `--locale=es` (or the tool's `locale`) renders every text written as a translation key in that language with the application's translator, without a build. Words written literally in a view stay as written, and the skeleton says so in `limits`.

**What a consumer must not do with it.** `label_candidate` and an absent `label` are information, not an invitation to guess. A field with `label_source: group` or `attribute` was declared by the page; a field with only a candidate was not.

---

### 4.6 Access controls (authorization)

What protects each route, read from the code without running it. The functional layer (4.3) already
gave a screen its module and permission from the middleware; this section adds every other way an
application decides who may do what, and does it for every route, not only for GET screens.

**What is read.** In controllers and in the Blade views a route renders:
`$this->authorize()` and `authorizeForUser`, the `Gate` facade (`allows`, `denies`, `check`,
`authorize`, `inspect`, `any`, `none`, and `Gate::define`), `->can()`, `->cannot()`, `->canany()`,
Spatie `hasPermissionTo`, `hasAnyPermission`, `hasAllPermissions`, `hasRole`, `hasAnyRole`,
`hasAllRoles`, `@can`, `@cannot`, `@canany`, `@role`, middleware `can:`, `role:`, `permission:` and
`role_or_permission:`, and `$this->middleware()` in a controller constructor with `only` and
`except`. A host declares its own helpers in `mapin.authorization.calls` (name, optional class, and
which argument is the module, the action, the permission or the role).

**Model.** An access check is an edge `checks_permission` or `checks_role` from the method (or the
view) where it appears. For each route, the analysis follows the handler and `handler_depth` hops of
`calls` edges (default 1, only confidence 0.8 or more), plus the controller's own middleware and
that of its ancestors, plus the checks of their constructors that run for the route (below), plus
the middleware of the route. The walk does not go into a declared check (a `mapin.authorization.calls`
entry, `can()`, Spatie's methods): it is read where it is called, and its body is how it answers,
not another check of the route. The result per route is stored in meta
(`access_report`) and written as edges `requires_permission`, `belongs_to_module` and
`requires_role` from the route (and mirrored on its screen), one per target.

**Guard.** A check in the handler is `strict` when it stops the request (a statement, `abort_if`,
`authorize`), `branch` when it decides an `if` or a ternary (also through an assignment in the
condition: `if ($denied = $this->rejection())`), `value` when its result is only returned or stored. A `value` check is reported as weak and does not count as protection, and so is a `when` check, an Express middleware registered under a top-level `if` (section 4.10). A helper's
`value` check takes the gate of the call that reached it: `strict` through `abort_if(! $this->may())`,
however the method that makes that call was reached (an abort stops the request from anywhere),
`branch` through an `if`, and nothing (weak) when the call's result is only returned or stored.
A helper's `branch` check counts the same way when the helper returns a value (a declared return
type other than `void` or `never`, or a `return` with a value): `if ($this->hasRole('admin')) {
return true; }` only decides what the helper answers, and the answer is what its caller acts on, or
not. Not when the `if` it decides aborts or throws in one of its bodies (`if (! $user->can('x')) {
abort(403); }`): that stops the request from inside the helper. Edge meta `answers: true` marks a
check read as an answer.

**Constructor.** The checks inside a closure given to `$this->middleware()` (and what the closure
calls) count for the methods its `only` and `except` leave in, `via: controller` (`controller_hop_N`
for what it calls). A check written in the constructor itself counts for every route of the
controller only when the constructor runs after the route's middleware, that is, when the user is
known: the router builds a controller before the middleware only to ask it for its own, which it does
when the controller has `getMiddleware()` (it extends `Illuminate\Routing\Controller`) and does not
implement `HasMiddleware`. Such a constructor runs with no user yet, and a check there is not
counted. Any other controller (the Laravel 11 skeleton's) is built when the route is dispatched. A
class of the chain missing from the graph makes it unknown, and unknown is not counted.

**Middleware.** Classified by config: `authentication_middleware` (only identifies the user),
`access_middleware` (decides access) and the providers' own `handledMiddleware`. Anything else is
reported as unclassified, never assumed to protect.

**Constants.** An ability written as a class constant or a backed enum case is read as the string
it holds: `self::EDIT`, `Roles::ADMIN` from another file, an inherited one (traits, parent,
interfaces, the way PHP looks it up), `Ability::Export->value` and the case alone (Laravel and Spatie
pass a backed enum as its value), and `array_merge()` or a concatenation of those. Every project
class keeps, in its node meta (`constants`), the constants and backed enum cases it builds from
strings, as PHP source with the names fully qualified, so the lookup works on an incremental build
that does not parse the declaring file. An access edge records the classes it read, so changing a
constant reads its callers again. A vendor class's constants are not kept (it would mean every
string constant of the framework in the graph) and a pure enum case has no value: both stay dynamic.

**Decisions.** Roles are a separate node type, so that a role check never looks like a permission
that does not exist. A dynamic ability (a variable, a concatenation of something unknown) points at the single node
`permission:(dynamic)` with the expression in the edge meta, and does not count as "has a
permission" in the stats. Checks in Blade are recorded with `ui: true` and are not route protection:
hiding a button does not protect the route behind it.

**Queries.** `mapin:access` (and the MCP tool `access`): one route, or the list of routes without
protection, writes only, by prefix, as table, JSON or CSV.

**Limits.** A check whose ability is computed, a role compared by a vendor constant, a helper that wraps a
boolean, a check deeper than `handler_depth`, and anything done in JavaScript are not read; they show
up as dynamic, weak or absent, and the first two are the diagnosis's list of what the host should
change to be readable.

### 4.7 HTTP calls in JavaScript

`JsExtractor` links a JS file to each route it calls (`requests` edges). It is not a JS parser:
it finds calls by name and reads their arguments with `JsReader`, which only knows where a string,
a template literal, a regex literal or a comment ends.

**Calls read.** `fetch(url, options)`; `axios.<verb>(url)`, `axios(url, config)`,
`axios({ url, method })` and `axios.request({...})`, and the same calls on a client made with
`axios.create()` (declared in the file, or imported by name from a project file that declares
and exports it, also through `export { x as y } from`); `$.ajax({ url, type })`,
`$.ajax(url, settings)`, `$.get`, `$.post` and `$.getJSON`. Only relative imports inside the
project are followed; a package or a bundler alias is not.

**URL.** Read when the file spells it out:

| Written as | Read as |
|---|---|
| `'/admin/books'` | `/admin/books` |
| `` `/admin/books/${id}/cover` `` | `/admin/books/{}/cover` |
| `'/admin/books/' + id` | `/admin/books/{}` |
| `` `${BASE}/books` `` with `const BASE = '/admin'` in the file | `/admin/books` |
| `LIST_URL`, a constant of the file holding any of the above | its value |
| `` id ? `/admin/books/${id}` : '/admin/books' `` | both URLs |
| `` `${base}/books` `` with `base` a parameter, a prop or a property | nothing |
| `` `${API}/books` `` with `const API = import.meta.env.VITE_API \|\| '/api'` | `/api/books`: an env var with a literal to fall back on reads as the literal (also `process.env.X ?? 'x'`) |

A constant is a name the file declares once with a value and never assigns again, and that is
never a parameter, a destructured name, a loop variable or an import anywhere in the file. Scope
is not tracked, so a name used both ways is not read. The query string and the fragment are left
out. A URL must start with `/` (not `//`); anything else is not this application's.

**Base URL.** A client made with `axios.create({ baseURL })` puts its `baseURL` in front of every
relative URL it calls, as axios does, when the base is a literal, a constant of the file or an env
var with a literal to fall back on: `api.get('/staff')` on `baseURL: '/api'` requests `/api/staff`,
also from a file that imports the client. A base the file cannot read (`window.location.origin`)
leaves the URL as written, and an absolute URL (`https://...`) is never this application's.

**Verb.** The call's own name (`axios.put`), else the `method` (or jQuery's `type`) of the options,
also when the options object is a constant of the file. No options, or options without that key,
mean GET, each library's default. Options the file does not spell out (a variable, a spread), or
a method that is not a literal or a constant, give an unknown verb. A POST whose body (`body`,
`data`, or axios's second argument) sets `_method: 'PUT'` takes that verb, as Laravel's method
spoofing does; a body that mentions `_method` without a literal value gives an unknown verb.

**Ternaries.** When the URL and the verb (or the `_method` of the body) are each a ternary on the
same condition, each branch keeps its own verb. Conditions compare after reading a constant of
the file and dropping `!!` and `Boolean()`, so `isUpdate` (`const isUpdate = !!current`) and
`current` are the same test. A ternary on one side only gives every combination; on different
conditions the verb is unknown.

**Matching.** A URL without runtime parts matches the route with that verb and URI, else the only
route with that URI whatever the verb. A URL with runtime parts matches by shape: every route
parameter and every runtime part are written `{}` (`RouteShape`), the verb first, then the only
route of that shape. A runtime part never stands for a literal segment, so
`` `/settings/${tab}` `` matches neither `/settings/general` nor `/settings/billing`.

A URL without runtime parts that no route has as it is can still be one a route takes as a
parameter: `axios.delete('/books/5')` is `DELETE /books/{book}`. Each parameter segment takes one
literal segment (an optional one, one or none) and the other segments are equal. The route at the
URL as it is always wins, so `/books/featured` stays that page when it is a route. Among several
routes, those of the call's verb come first, then the one with the most literal segments. A route
made only of parameters (`/{slug}`, `/{tenant}/{page}`) is left out, since it would take every URL
the application does not have. A last segment that ends like a file name (a dot, a letter and up to
seven letters or digits: `logo.png`, `list.json`) is not taken by a parameter, so
`/books/logo.png` does not match `/books/{book}`; a route that writes the extension
(`/exports/{name}.json`) does take it. A `where()` constraint on a parameter is not read, so
`/books/abc` matches `/books/{book}` even when the route only takes numbers.

More than one candidate is an `unresolved` row of kind `requests` with every candidate; no
candidate is nothing.
The edge meta keeps `verb` (when known), `url` as matched, and `source`, the argument as written,
when it was not a plain literal.

**Test files.** A call in a JS test file is a test's, not a request of the application, and gets
no `requests` edge (nor an `unresolved` row). The file is still read, and its nodes carry `test`
(section 4.9). Which files are tests is one list, `mapin.js.test_files`, read by both: an entry
that ends in `/` and has no wildcard is a folder of exactly that name at any depth (`test/` takes
`test/a.js` and `app/test/a.js`, not `latest/a.js` or `contest/a.js`; with more than one segment
the folders follow each other in that order); any other entry is an `fnmatch` pattern on the path
from the project root, where `*` also crosses folders. By default: `*.test.*`, `*.spec.*`,
`__tests__/`, `__mocks__/`, `test/`, `tests/`, `spec/` and `e2e/`. An empty list makes no file a
test. A change there needs `--full`.

**Limits.** A URL that arrives from outside the file (a prop, a `data-*` attribute, a function
parameter, a value from the server) is state flow and is not followed. A module re-exporting a
client is read when the importing file is; changing only the client's module needs `--full` for
the files that import it. `.vue` files and scripts inside Blade views are not read.

---

### 4.8 What happens when a route runs (effects)

`mapin:effects <route>` (and the `effects` tool) answers what a route does when it runs: what it
writes, what it wakes, what it sends outside, where it leaves the user and what it tells them. It is
what the "what happens when you save" part of a screen's sheet is written from, and the skeleton's
`on_save` (4.5) is the same answer for each route that changes data and that one of the screen's
actions goes to. It reads the graph, never the code, and calls no model.

**The walk.** From the route's handler, `depth` hops of `calls` edges into project methods (default
5, `mapin.effects.depth`; 5 reaches what the hooks of a write and the services they call write, at
about the same time per route as 3), at confidence 0.7 or more (`mapin.effects.min_confidence`), one step
below the access analysis's bar (4.6): it takes in a call on a model that a relation or a query
returns (`$entry->account->stampLastEntry()`, `eloquent`), or on a variable assigned from one
(`$account = Account::where(...)->first(); $account->close()`, `local_assign` at 0.7), and
one a docblock types. A model's hooks and most of the writes a handler starts go this way. A call
only an interface or a unique member name types is not followed. A sync
listener of an event it dispatches is followed too, one hop further, like a call, and so is what a
write that fires the model's events wakes: the observer methods, the model's hooks (only the lines
of the hook) and the sync listeners of the events its `$dispatchesEvents` maps. A queued listener
and a queued job are listed and not followed: they run later, somewhere else. Vendor methods are
not walked.

**Which writes fire the model's events.** Read from Laravel's code (`Eloquent\Model`, `Builder`,
`SoftDeletes`, `Relations\HasOneOrMany`), and kept in `EloquentWrites`:

| Write | Events |
|---|---|
| `save()`, `push()` on a model | saving, creating or updating, created or updated, saved |
| `update()`, `touch()` on a model | saving, updating, updated, saved |
| `increment()`, `decrement()`, `incrementEach()` on a model | updating and updated only |
| `delete()` on a model, `Model::destroy()` | deleting, deleted (`forceDelete()` adds forceDeleting and forceDeleted) |
| `restore()` on a model | restoring, the update events, restored |
| `create()`, `forceCreate()`, `firstOrCreate()`, `updateOrCreate()`, `createMany()`, from a model, the class, a query or a relation; a relation's `save()` and `saveMany()` | the create events (`updateOrCreate()` the save ones) |
| anything else through a query (`Order::where()->update()`, a builder variable, a relation's `update()` or `delete()`, `insert()`, `upsert()`), or on the class (`Order::increment()`) | none: `mass: true` |
| a `...Quietly()` write, or one inside `Model::withoutEvents()` | none: `quiet: true` |
| a pivot write, `associate()`, `dissociate()` | none |

The build records how each write's receiver was typed (`via`), so a relation's `update()` and
`Order::increment()` read as queries, and `Order::where()->first()->update()` as a write on one
model. In a graph built before `via`, a write after a query start on the same line is a mass write.

**What it lists.**

| Kind | What it is |
|---|---|
| `writes` | A call to a model (a class with a `maps_table` edge) with a method that writes: `create`, `save`, `update`, `delete`, `destroy`, `increment`, `upsert`, `sync`, `attach`, `touch` ... (`EloquentWrites::WRITES`). `mass: true` when the write goes through a query (`X::where()->update()`), `quiet: true` when it is quiet or inside `withoutEvents()`: neither fires a model event (the table above). `relation` names the relation a write goes through (`$order->items()->create()`); a pivot write (`sync`, `attach`, `detach`, `toggle`, `updateExistingPivot`) is on the owner, with `pivot: true`, `related` (the other model), `pivot_table` and `pivot_columns`. The pivot table is the relation's: the literal second argument of `belongsToMany()` (what follows a database name and a dot, when it has one, also when the database is made at run time and the table after it is literal: then `pivot_qualified`; a local variable assigned once in the relation method is read as what it holds), Laravel's convention when there is none (the two class names in snake case, sorted and joined by `_`), the table of a pivot model given as that argument (`pivot_model`), the third argument of `morphToMany()` or the plural of its second; one made at run time is `pivot_table_unknown`. `pivot_columns` are the keys of the attributes of `attach($id, [...])`, `updateExistingPivot($id, [...])` and `syncWithPivotValues($ids, [...])`, and those given per id (`sync([$id => [...]])`); ids or attributes in a variable, which may carry attributes per id, add `pivot_columns_unknown`. The owner's `columns` never has them. A relation method that builds the relation into a local variable and returns it is read as the relation. A graph built before the pivot was kept (section 5) gives none of these keys. `columns`, the columns it names: the keys of its literal array (`create([...])`, `update([...])`, the rows of `insert()`, both arrays of `updateOrCreate()`), the literal column of `increment('stock')` and the keys of its extra array, and for `save()` and `update()` the columns set on the same receiver before it in the method (`$order->status = ...`, `fill([...])`, `forceFill([...])`, `setAttribute('status', ...)`); a `fill([...])` chained right before a `save()` is that save's
only, and what a closure sets on its parameter stays inside the closure (a parameter starts clean
there); the columns of every place that reaches the write. A write named on a collection is no
write: `push()` adds an item to it, and an Eloquent collection has no write method |
| `tables` | `DB::table('x')` or `DB::connection('name')->table('x')` ending in a write (`op`: `insert`, `update`, `delete`, `upsert`, `increment` ...). One that only reads is no effect. `columns`: the keys of its literal arrays (the row or rows of `insert()`, `insertOrIgnore()` and `upsert()`, `update()`, both arrays of `updateOrInsert()`) and the literal column of `increment()`. An array that is not literal (`insert($rows)`), a spread or a key made at run time adds `columns_unknown: true` and keeps the columns it does name; none is guessed. `connection`: the name `DB::connection()` gives, absent on the default one (`DB::table()`, `DB::connection()` with no argument); a name made at run time is `connection_unknown: true`. A table on a named connection is another group than its namesake on the default one |
| `events` | A dispatched event with its listeners (`queued: true` for a `ShouldQueue` one) |
| `jobs` | A dispatched class with no listener that implements `ShouldQueue` (`queued: true`) or uses the bus `Dispatchable` |
| `observers` | The observer of a model whose write fires its events, with the methods the write wakes (`created`, `updated`, `saved`, `deleted` ...). One registered by name (`Order::observe(...)` in a provider) is that class's only: a parent's is not woken by a child's write. A limit: one a parent registers with `static::observe()` in its `boot()`, or with `#[ObservedBy]`, does reach its children in Laravel, and is not followed for a child here |
| `hooks` | A hook the write runs: `model`, `event`, `hook` (the method it is written in) and `hook_line`; `in` and `line` are where the write is. The model's own, its traits' and its parents' (those registered with `static::`, `self::` or `parent::`) |
| `limits` | What the walk did not follow: `cycle` (a hook, observer or listener reached again from inside itself, as when a hook creates another row of its own model: it runs again in the application, and is read once here; also when it closes through a method read before by another way, as when the hook calls back the service method that saved, if that method saves itself; one entry per place it closes, `in` and `line`), and `depth` (`not_followed`, the hooks, observers and listeners one hop past the last one, and `calls_not_followed`, how many calls into project methods) |
| `mails`, `notifications` | A class built with `new` whose parent chain reaches `Illuminate\Mail\Mailable` or `Illuminate\Notifications\Notification` |
| `http` | A call to the `Http` facade, its factory or pending request, or Guzzle: one per line, with the verb when the line names one |
| `redirects` | `redirect()->route()`, `Redirect::route()`, `to_route()`, `redirect(route())` and `->to(route())` (a route, and the screen it serves in the skeleton), `back()`, `redirect()->back()` and `redirect('/path')` |
| `messages` | What the user reads after it: `->with()` on a redirect with a `success`, `error`, `errors`, `warning`, `info`, `status`, `message`, `danger` or `alert` key, `->withErrors()`, `session()->flash()`, `Session::flash()`, `ValidationException::withMessages()`, the `message`/`error` of a `response()->json()` (an error when the status is 400 or more, when `success` or `ok` is false, or when the key is `error`; the status is kept), and `abort()` with a message |

A message keeps its literal text; a translation key (`__()`, `trans()`, `trans_choice()`, `@lang`)
is rendered with the application's translator in the language asked for (`--locale`, the
application's own by default); a computed part is `…`. A message with nothing literal keeps the code
that builds it as `source`.

Without `--json`, `mapin:effects` prints every list, the hooks included, one line each: a write with
its `(pivot)`, `(query)` or `(quiet)` and its columns, then its conditions (`always` when there are
none, `(+1 branch, +3 checks not shown)` when some were left out) and where it is written; and at the end the `limits`, so a
short list is not taken for the whole answer.

**Conditions.** Every effect has `when`: the conditions it runs under, outermost first, those of
each call on the way to it and those where it is written. `ControlFlow` reads them from the nodes
above the code in its method: `if` (the body of an `if` or `elseif`, the true side of a ternary,
the right side of `&&`, the right side of `??` as "left === null", a closure given to `->when()`),
`else` (an `else`, the false side of a ternary, the right side of `||`, a closure given to
`->unless()`), `case` (a `match` arm or a `switch` case), `catch` (the exception types) and `loop`
(a loop body, or a closure given to a method that calls it once per item: `each`, `map`, `filter`,
`chunk`, `array_map` ...). After an `if` that always leaves (its body ends in `return`, `throw`,
`exit`, `abort()`, `continue` or `break`), the rest of the block runs under `else` and that `if`'s
condition, or `if` and what a `!` negated (`if (! $order) return;` leaves `if $order`), whether or
not the `if` has an `else`; each `elseif` that leaves right after it adds its own (one after an
`elseif` that does not leave says nothing sure), and an `if` whose `else` leaves gives `if`. A call
that leaves on its first argument does the same: `abort_if($x, 403)` and `throw_if($x, ...)` give
`else $x`, `abort_unless($x, 403)` and `throw_unless($x, ...)` give `if $x`. A closure given to
`withoutEvents()` is `quiet`, kept whatever the number of conditions. A `try`, a `finally` and a
closure given to anything else (`DB::transaction()`, a lock) are transparent. At most 3 conditions
per edge and per method fact (`quiet` aside) and 4 per effect (the outermost), each printed on one
line and cut at 80 characters. What an earlier `if` or call that leaves says is marked
`guard: true` and is cut first, the outermost guard before the others: the branch, case, catch or
loop a write is on says more about when it runs than a check it passed on the way. A branch (a
condition that is no guard) is cut only when the branches alone are more than 4, on an edge too: an
edge with four branches keeps the four. What is cut is not lost, and is counted apart:
`when_more` is how many branches and `when_more_guards` how many guards were left out, on the edge
or fact, and an effect's pair adds those of every edge on the way to its own cut. So `when_more`
says the write may be on a branch not shown, and `when_more_guards` only that it passed more checks
on the way. No `when` and neither count
means it runs whenever the route does, as far as a static reading tells: an exception thrown before
it by a method it calls (`$this->authorize()`, a `findOrFail()`), an `if` that only leaves on some
of its paths, or a loop over nothing is not seen.

**In the skeleton.** `on_save` keeps in `when` only the branches, for every kind of effect, and
counts the guards in `when_more_guards`, those it took out and those a cut had left out already.
So an effect with no `when` and a `when_more_guards` runs after those checks, never always, and
only one with no `when`, no `when_more` and no `when_more_guards` runs always. The text outputs
say it the same way, from `RouteEffects::describeWhen()`: `always`, `after 2 checks`, or the
branches and what is not shown (`if $request->kind === 'fee' (+2 checks not shown)`).
`mapin:effects` keeps the guards in `when`, the full answer for one route; the skeleton keeps a
screen's sheet short, and a check every save passes (a permission, a validation that leaves) says
little about when a write runs. The summary of `mapin:skeleton` prints the writes, redirects and
messages of each save route with that text.

**Grouping and order.** One entry per model and write, table and write, event, job, observer, class,
client and verb, redirect target, and message. A write through a query (`mass`) and a quiet one are
groups of their own, apart from the same write on the model: they fire nothing and it fires its
events, so the place kept for one must not hide the other. Effects rank by three counts, fewer first: the
conditions that are no guard (the branches, cases, catches and loops it is on, those an edge cut
included), then how many calls away from the handler it is, then the guards (the checks it passed
on the way). `quiet` is no condition on whether it runs, and does not count. The one kept of a group
is the one that ranks first; `places` counts how many places reach it, and `in`, `line` and `depth`
say where the kept one is written and how many calls away from the handler. Each list goes in that
order: on a big flow the first lines are what happens on every save that gets past the checks, and
the rest is what happens in some cases. A write behind two checks goes before one inside an `if`,
whatever the checks. The skeleton
lists at most `mapin.effects.listed` (8) of each kind with a `<kind>_total`, and leaves out `in`,
`line`, `depth` and `places`, so moving code around does not make a sheet stale. Its `hooks` say
only which event of which model (`{model, event}`, once each, same cap), not where the hook is
written nor the conditions of the write that fires it; its `limits` say, only when the walk left
something out, `calls_not_followed: true` when there are calls past the depth (`mapin:effects` has
how many: the count moves with any new call down there, and the sheet would go stale with it),
and the counts `not_followed` (hooks, observers and listeners the depth left out) and `cycles`
(places where a hook, observer or listener came back into itself). The skeleton's `schema_version` is 2.

**What the build stores for it.** A `--full` build once to have it everywhere:

- `when` on `calls`, `instantiates`, `resolves`, `dispatches`, `touches_table` and `links_route`
  edges that run under a condition, and on the method facts (messages, redirects), with `when_more`
  (branches) and `when_more_guards` (guards) when some were cut.
- `members`, on a `calls` edge, every member called on one line from one place to one class, in
  order. The store keeps one edge per type, ends, file and line, so before only the last member
  written survived and `X::where()->update()` read as a `where`. `on` says the receiver was a query
  (`builder`), a collection, or a relation (`relation:hasMany` ...).
- The `op` of a `DB::table()` write, which was always `query`.
- `redirect()->route('x')`, `Redirect::route('x')` and `->to(route('x'))` on a redirector are
  `links_route` edges with `redirect: true`, like `to_route()`; `dispatch()` and `dispatch_sync()`
  are read as dispatches, like `event()`.
- On a project method's node, `messages` and `redirects` (back, a path), each with its line and
  conditions. They are not loaded into the symbol index the resolver uses.
- On a `calls` edge with a write on a model, `via` (how its receiver was typed: `instance`,
  `builder`, `static`, `relation` or `collection`) and `columns`, each keyed by the write.
- `hooks` edges for the model hooks, and a `dispatches` edge from a model for each event class of
  its `$dispatchesEvents`, with the model `events`. The first parameter of a hook's closure is the
  model, so what the hook calls on it resolves.

**Limits.** A write on a variable whose type the graph does not know is not seen (it is in
`unresolved`). A hook given as an invokable object or a string, the events of a custom pivot model
(`using()`), and `retrieved`, `replicating` and the other events that are not model writes are not
read. A column built at runtime (an array held in a variable, a computed key) is not listed, and
the columns set on a model are those of the same method only. A hook that writes its own model
again is read once (`limits`), whatever the number of times it runs. A write a vendor base class does for the project (a repository's `create()` that
calls `$this->model->create()` in a package), an event named by a string, a listener the graph does
not know, a class built from a config value, a model event fired by hand, and a call below 0.8 are
not effects here, and neither is a Closure made out of a write (`$order->update(...)`, a `callable` edge, section 4.1 rule 13), which writes nothing where it is made. A message held in a variable is listed by its source. Both sides of a condition
are listed, each with its condition; nothing says that two of them exclude each other.

### 4.9 JavaScript and TypeScript symbols

`JsExtractor` also parses each JS and TS file (Peast, ES2024 and JSX) and `JsSymbolReader` reads
what it declares at its top level and what it calls. It works like the PHP side, with keys that
carry the file because a JS name only means something inside its module:
`function:src/db.js#query`, `class:src/queue.ts#Queue`, `method:src/queue.ts#Queue::add`.

**What becomes a node.** A function declaration, a `const`/`let`/`var` holding a function, an
arrow or a class, a class and its methods (also a field holding an arrow, with `static` and
getters/setters marked), and a function or class an export defines in place
(`module.exports.run = function () {}`, `export default function () {}`, named after the export).
A value (a `Map`, an object, a client a package returned) is not a symbol: nothing is a node
because of its name alone.

**Modules.** Both systems are read: `require` (also destructured, inline or inside a function),
`module.exports = ...`, `module.exports.x =`, `exports.x =`, `import` (default, named, namespace),
`export` (declarations, lists, default, `export *` and `export { x } from`) and `import()` with a
literal specifier. A specifier is followed when it is relative and names a file of the graph:
without an extension it tries `.js`, `.jsx`, `.ts`, `.tsx`, `.mjs`, `.cjs`, `.mts`, `.cts` and the
same as `/index.*`; a `.js` that does not exist tries the `.ts` next to it, which is how
TypeScript writes its ES imports. A package, a `node:` module, a bundler alias (`@/x`) and an
asset (`.css`, `.json`, `.svg` ...) are not modules of the graph and say nothing (the packages a
module imports are listed in its file node). The default import of a CommonJS module is the module
itself, as Node does it.

**Calls.** A call belongs to the function or method whose body holds it, a callback inside it
included; code at the top of the module belongs to the file. Followed, with the resolution and
confidence of section 3.3:

| Call | Resolution |
|---|---|
| a function of the same module, or one imported by name, by default or through a barrel | `static` (1.0) |
| `mod.fn()` on a module that was required or imported whole | `static` (1.0) |
| `new Foo()` | `new` (1.0), an `instantiates` edge |
| `this.m()` in a class, also a method the class inherits from a class of the graph | `this` (1.0) |
| `super.m()` | `parent` (1.0) |
| `x.m()` where `x` holds a `new Foo()` of the same module or function | `local_assign` (0.8) |
| a name bound with `let` or `var` at the top of the module | `local_assign` (0.8) |

A name is only followed when the module binds it at its top or as a `require` inside the function:
a parameter or a local with the same name hides it, so `function run(query) { query() }` says
nothing. Block scopes are not told apart (a name bound anywhere in a function hides the outer one
in all of it), which can only leave a call out, never point it at the wrong symbol.

**Unresolved.** What should resolve and does not: a relative specifier with no file of the graph
behind it, a name a module of the graph does not export (reported once at the import, not again at
each use), a method missing from a class whose ancestors are all in the graph, and an `import()` or
`require()` whose specifier is only known at runtime. A class that extends something the graph
cannot name (a package's class, a global such as `HTMLElement`) may inherit the method, so a
missing one says nothing; so does a module that builds its exports at runtime or spreads them. A
member the class or an ancestor keeps in a field (`this.onTick = onTick` anywhere in its code, or a
class field that is no function) says nothing either: `this.onTick()` calls whatever the field
holds, often a function handed to the constructor. Found on a desktop client whose classes take
their callbacks that way: 38 calls had been reported as missing methods.

**Tests.** The files of `mapin.js.test_files` (section 4.7: `*.test.*`, `*.spec.*` and a file
under `test/`, `tests/`, `spec/`, `__tests__/`, `__mocks__/` or `e2e/` by default) are tests: their
nodes carry `test`, and `callers` and `impact` leave them out unless `include_tests` asks for them,
so a function called from twenty tests does not drown the two places the application calls it.

**TypeScript.** Node removes the types (`module.stripTypeScriptTypes` in strip mode, Node 22.13 or
newer, set with `mapin.node`/`MAPIN_NODE`): every TS file of a build goes to one Node process,
which runs only that function on the files' text, and the result keeps the original lines and
columns. The standalone host's image carries a pinned Node for this (section 9.1). Strip mode
cannot remove what has to become code (`enum`, `namespace`, parameter properties in a
constructor): such a file, or every TS file when there is no Node, is left out with a warning, and
its HTTP calls (section 4.7, which works on the text) are still read. A file that does not parse is
kept the same way, with a warning.

**Incremental builds.** A module is one symbol for `symbol_deps`, `jsmodule:<path>`. Every edge or
unresolved row that read another module depends on it, and a lookup that found no file depends on
each path it tried, so a change in a module, a new file and a deleted one re-resolve what reads it.

**The PHP side.** JS classes and functions share the node types but not the namespace: they are
kept out of the symbol index the PHP resolver uses, and out of the symbols a changed PHP file is
compared with.

**Measured** (2026-12-21, invented fixture in `tests/Fixtures/js-symbols`, and two real projects
read-only): a Node project of 163 JS and TS files, all parsed, gives 757 functions, 2,625 calls,
291 imports and no unresolved rows in a 3.4 s build at 31 MB; the 302 files of a Laravel app's
`resources/js`, all parsed, give 1,185 functions and 5,571 calls in 6.9 s at 80 MB (0.5 s and 12
MB before, when only URLs were read), with 4 unresolved rows, all real: three tests import files
outside the indexed paths and one `import()` takes a variable.

### 4.10 Express routes

A Node API written with Express has its routes in the JS code, not in a route file Laravel can
list, so they are put together from the code itself: `JsSymbolReader` (section 4.9) keeps, for
every module, the apps and routers it makes and what it registers on them, in source order, and
`ExpressRoutes` joins them across files once every module is in the graph (after pass 1, before
pass 2, so a call from the browser finds the route it requests). Like Laravel's, Express routes are
not tied to one file and are rebuilt in full on every build, incremental ones included.

**Apps and routers.** `express()` makes an app; `express.Router()`, and `Router()` imported or
required from `express`, make a router. Only a name the module binds at its top is followed. An app
no other app mounts is a root, and its routes are the project's: an app made in a test (section
4.9) is left out. `app.listen()`, `app.set()` and the rest are not registrations.

**Mounts.** `use(path?, x)` mounts `x` when `x` is an app or a router: a local of the module, an
export of a module of the graph (`module.exports = router`, `module.exports.router = router`,
`export default router`, a property of an exported object: `accounts.openRouter`), or a `require()`
written in place (`app.use('/hooks', require('./hooks').router)`). The path of a route is the paths
of its mounts joined the way Express joins them (`/api` and `/staff` make `/api/staff`; `/` under
`/api/reports` is `/api/reports`). `router.route('/notes').get(a).post(b)` registers both verbs on
one path; `all` is `ANY`.

**Middleware and order.** Every other `use()` argument is middleware, scoped to the path it was
registered under. Express runs the registrations of an app or router in the order the code makes
them, and so does this: middleware applies to every route registered after it under its path,
including the routes of a router mounted later, and not to the ones registered before. That is how
an open router mounted before `router.use(requireUser)` stays outside the login check while the
rest of the API is behind it. The arguments of a route before its handler are its own middleware. Arrays are flattened at any
depth, as Express does (`[requireUser, requireRight('see')]` is two middleware), and so is an
array a top-level `const` of the module holds, given as it is (`guard`) or spread (`...guard`),
except an array of strings given to `use()`, which is a list of paths. A spread of anything else
(`...rights.guards`) is an unresolved row of kind `uses_middleware`: its checks cannot be read. Each becomes a `uses_middleware` edge with the text as written (`requireUser`,
`requireRight("view_staff")`, `cors({...})`), the order, and the router or app that registered it.

**Conditions.** A registration under an `if` at the top of the module (`if (process.env.DEMO) {
app.get(...) }`) is read, and the route keeps the condition in `when` (`!(...)` for an `else`,
one entry per nested `if`). A router mounted under one passes the condition on to its routes, and a
middleware under one passes it on to the routes it applies to. A check that only runs when a
condition holds is listed as weak (`guard: when`) and does not count as protection: whether the
condition holds is only known when the module loads.

**What is not placed.** A registration that is not a statement at the top of the module, or of a
top-level `if`, is not made a route: inside a function (`function setup() { app.post(...) }`), in a
callback (`paths.forEach((p) => app.get(p, h))`), in a loop, or on a router a function makes and
returns (`function make() { const r = express.Router(); r.get(...); return r; }`). Express only
runs it when that code runs, which a reading of the code cannot tell. Each is an unresolved row of
kind `registers` with its line and the verb and path as written (two on one line, as in a
ternary, are two rows), so a route is never left out without a trace. A parameter or a local that only shares the name of the module's app is not
reported.

**Handlers.** The last argument of a route is its handler, and `routes_to` points at the function
the route runs:

| Written as | Handler |
|---|---|
| `(req, res) => {}` or `function () {}` in place | a function of its own, `function:<file>#router.get /staff`, whose calls are its, not the module's |
| `listNotes`, a function of the module or one imported | that function |
| `const h = ...`, a constant holding a function | the function |
| `wrap(updateStaff)`, a call given exactly one function | that function, with `via: wrap` |
| `wrap(async (req, res) => {})` | the function in place, with `via: wrap` |
| `lockFactory('lock')`, a call given no function | the function that builds the handler, `factory: true`, confidence 0.6 |

A handler from a package (`cors()`), or one this reading cannot name, says nothing.

**Checks.** A middleware that is a call to a function declared in `mapin.authorization.calls`
(section 4.6) is a check of the route, with the argument the entry names as its target:
`requireRight('manage_staff')` asks for the permission `manage_staff`. A constant that holds such a
call is read the same (`const requireBoss = requireRight('manage_staff')`, then
`router.post(..., requireBoss, ...)`). The match is by the function's own name, so
`rights.requireRight(...)` matches `requireRight`. The checks are kept in the route's `controls`
and the access analysis counts them as middleware checks (`mechanism: middleware:requireRight`).
A middleware named in `authentication_middleware` or `access_middleware` is classified by its last
dotted segment (`auth.requireUser` is `requireUser`); any other is listed as unclassified, as on the
Laravel side.

**Declared routes.** A route the code does not register with Express (a raw `http` server, a
framework Mapin does not read) can be declared in `mapin.routes`: `method`, `uri` and an optional
`handler` written `path#name` (a function of that module, or one it exports). It becomes a route
node with `origin: declared`. A declared handler that is not a function of the graph is a build
warning.

**Unresolved.** What should resolve and does not: a registration that is not placed (kind
`registers`, above), a spread of middleware only known at runtime (kind `uses_middleware`), a route whose path is only known at runtime (kind `route_path`), a `use()` argument taken from a module of the graph that is not there (kind
`mounts`: it may have been a router), and a handler that names something the graph should have and does not, such as an
export a module of the graph does not declare (kind `routes_to`). They carry `receiver_hint:
express`. A handler from a package or a global says nothing, as in section 4.9.

**Shape.** `RouteShape` (section 4.7) reads an Express parameter as a parameter: `:id`, `:id?` and
`:id(\d+)` are `{}`, so `` api.patch(`/staff/${id}`) `` matches `PATCH /api/staff/:id`.

**Measured** (2026-12-21, invented fixture in `tests/Fixtures/express-app`, and a real project
read-only): a Node project of 345 files (an Express API and a React panel) gives 107 routes from
one app and the ten routers it mounts, two levels deep, plus 6 declared ones, all with their handler but one (an
`OPTIONS` route handled by a package's middleware). 32 routes carry a permission read from a
middleware call, one of them through a constant. The 97 routes behind the login middleware have it
and the 4 registered before it do not. The panel's 78 HTTP calls are linked to their routes through
its client's `baseURL`; what is left out is a client handed in at runtime and a URL whose last
segment is only known at runtime. The full build takes 5.3 s and leaves no unresolved row of its
own.

**Limits.** A router or app passed around at runtime (a parameter, a value returned by a function)
is not followed: what a function registers on one is a `registers` row, not a route. An array of
middleware imported from another module is not expanded (a spread of it is a row). A `requests` edge of a JS file
that did not change is not re-resolved when only the routes change (an incremental build), as with
Laravel's routes: `--full` re-links every call.

### 4.11 A journey: from a click to where it is seen

`mapin:journey <start>` (and the `journey` tool) answers, for one click, the whole way: what it
sends, what it writes and under which condition, what that wakes, where the user lands and what
they read, and then which screens show what was saved. The start is a route (name, URL or
`METHOD /uri`), an action of a screen (`action:<screen>#<id>`, the requests it sends and the rest
from the first one that is no GET: the verb a form or a call says, when the route takes it, so a
form that posts to a route taking GET and POST is followed), or a screen (`screen:...`, which lists its actions that send
something, one journey each). It reads the graph, and the views and handlers of the screens it
finds only to tell whether they name a column; it calls no model.

**The first part is `effects` (4.8) in its trace mode.** Each write, hook, observer, event, job,
mail and notification carries what ran it (`by`: the handler's own calls, a `hook`, an `observer`
or a `listener`), the trigger it runs inside, and the methods on the way; what is woken from two
places is two effects, each with its conditions. Without the trace mode
(`mapin:effects`, the skeleton's `on_save`) the answer is the same as before, byte for byte.

| Key | What |
|---|---|
| `start` | `kind`, `key`, `label`, `screen`; from a route also `from`, the actions that send it |
| `requests` | `route`, `verb`, `via` (`form`, `script`, `link`, `data`), `certain`, `when`; `followed` is the one the rest is about |
| `outcomes` | one row per way out of the handler's own code: `when`, `redirect` (`back`, a `path`, or `route`, `name` and the `screen` it serves), `response` (a status), `messages`. A message on the line of a redirect goes with it; one flashed before goes with every redirect after it in the same method that is under its conditions (a flash with no condition, with all of them); the same way out under other conditions is a row of its own; a JSON answer is a row of its own, so a handler that answers JSON or redirects depending on `expectsJson()` lists both |
| `writes` | `model` or `table`, `op`, `columns`, `columns_unknown`, `connection`, `connection_unknown`, for a pivot write `pivot`, `related`, `pivot_table`, `pivot_model`, `pivot_qualified`, `pivot_table_unknown`, `pivot_columns`, `pivot_columns_unknown`, `when`, `when_per_way`, `at` (`Class::method:line`), `by`, `trigger`, `from`, `via`, `ways`, `places` |
| `triggers` | `kind` (`hook`, `observer`, `event`, `job`, `mail`, `notification`), `name`, `when`, `when_per_way`, `by`, `inside` (the trigger it runs in: a job an observer dispatches), `writes` (what it is the closest trigger of), `ways` |
| `seen_in` | one group per model or table written, in the order of `writes` (below) |
| `limits` | `effects`' limits |

**A service reached by two ways.** The walk reads each method once, and notes every call into it.
A write in a method the handler reaches by more than one way (`adjust()` and `refill()` both call
`Logbook::record()`, and `adjust()` is called twice) is one row per way from the handler, every
method more than one way reaches counted, not only the first: `from` lists the calls on that way
into such methods, `when` holds the conditions of that way down to the write and nothing from
another way, and `via` the methods on it. Past 20 ways for one write the rest is a limit `ways`.
What a hook, observer or listener writes is one row for each set of conditions inside it, however
many ways woke it: `ways` counts them, `when` keeps the conditions every way has (those inside the
hook, which are the same, and those before it the ways share), and `when_per_way` says some way has
more of its own that the row does not list, so a row never reads as if it happened with no
condition when each way has one. A trigger woken by more than one way is one row the same way.

**Where it is seen.** A screen sees a model when the GET route that serves it reaches a read of the
model in `read_depth` calls or fewer (default 3, `mapin.journey.read_depth`), or when one of the
views it is drawn from does (and what they include, not their layouts). A read is a query or a call
on the model that reads (not one that only writes, nor `observe()`, a hook registration or a
relation's declaration; a chain that ends in a write, `whereKey(...)->increment(...)`, picks the
rows it writes), a collection of it, a relation method that returns it, or a query on its table.
A screen also sees a model through a relation of another one its handler or views read themselves
(`Bin`, whose `moves` returns `Move`), when it names the relation off an object (`$bin->moves`) or to a call that
loads it (`with('moves')`, `with('moves.shelf')`, `load([...])`, `withCount('moves')`), in its views,
its handler or the method that reads the other model; its `path` ends in `relation Bin::moves`, and
at the same number of calls it goes after the screens that read the model themselves. A loading
call is read up to the parenthesis that closes it, at its own level: not the rest of the chain
(`with('shelf')->get()->sortBy('moves')` names only `shelf`), nor what a closure among its
arguments does. A `->with()` on a view or a redirect (`view(...)->with('moves', ...)`,
`redirect()->with('error', ...)`, `back()->with(...)`) names data for the view or a flash message,
not a relation. A
GET that is no screen (JSON, mostly) goes up to the screens that ask for it, a button that sends it
or a view that names its route, and that step stays in `path` (`asks GET /x`). A GET only a
JavaScript file requests, with no screen found for that file, is a limit `script_screen_unknown`
with the files.

Each group: `model` or `table`, `ops`, `by`, `columns` (the distinctive columns the journey
writes of it, those that tell a screen apart), `screens` (how many), `shown` (`screen`, `route`,
`why`, `hops`, `path`), `more` (up to 30 screens past the cap, by name), `left_out` (the rest,
counted by module: the module the screen belongs to, else its controller's folder), `not_screens`
(what reads the model without reaching a screen in `read_depth` calls, by what it reaches: a
`command`, a `job`, a `listener`, another `route`, or nothing, `service`), and `limits`
(`columns_without_fillable` for a model with no `$fillable`, `columns_from_graph` with `file`
`changed` or `missing` for one whose file changed since the build or is gone). The journey says
how the columns were counted in `distinctive`: the cut (`at_most`), how many `models`, and how many
of them had no `$fillable` (`without_fillable`) or were read from the graph alone (`from_graph`).

The order: the screen the journey leads to (`redirect`), then those that show more distinctive
columns the journey writes, then fewer calls between the handler and the read, a direct read before
one through a relation, then the start's module (the controller's folder, or the route name without
its last part), then the route name. The screen the journey leads to is always shown; the rest fill
up to 5 per model the journey writes (`mapin.journey.limit`) and 3 per model only a hook, observer
or listener writes (`mapin.journey.hook_limit`); past that, only those that show a distinctive
column, up to 20 screens per model in all (`mapin.journey.column_limit`). The next 30 are listed by
name (`mapin.journey.more_names`) and the rest counted. A screen shows a column when a view it is
drawn from, the handler of its route or the handler of the JSON it asks for reads it off an object
or an array (`$bin->check_date`, `$row['check_date']`, `data.check_date`) or names it to a call that
takes values out (`->sum('stock_level')`, `->get(['name', 'gross_weight'])`). The name of a form
field (`name="check_note"`, `old('check_note')`) is not showing it.

A column is distinctive when few models have one with that name, and how few comes from the
application: for each column name, how many of its models have it, ordered, and the cut is the name
at the 90th percentile. A name every model has (the timestamps, in a small application) is left out
of that count and is never distinctive. A model's columns are its `$fillable`, read from its file
when the journey runs, the casts and docblock properties the graph keeps, the keys of a `casts()`
method, `created_at` and `updated_at` unless `$timestamps = false`, and `deleted_at` with
SoftDeletes. A model with no `$fillable` (one with `$guarded`) has only its casts and docblock: a
column it writes that is in no list counts as one no other model has, so its screens do not fall
behind for it, and its group says so. A model whose file changed since the build or is gone is read
from what the graph keeps, and says so too. A column that names another row (`*_id`) shows that row
and does not count: that is the one rule by name.

No screen in a group means none found in `read_depth` calls, never that the model is not seen:
the text summary says "found no screen within 3 calls".

**A table and its models, on one connection.** A table written with `DB::table()` is seen where
its models are: the reads of every model that maps the table and uses the same connection count
for the table's group, with the queries on the table itself, and the group lists them in `models`
(two or more when they share the table, and the text summary says so). The other way, a model's
reads include the queries on its table on the connection the model uses. A model's connection is
the literal `$connection` it, a trait it uses or a parent declares, read in that order; none is the
default connection, the one `DB::table()` uses. A model that names the default connection by its
name is crossed only with `DB::connection('that name')`: the name of the default connection is in
the application's config, which is not read. What is not crossed is said in the group's `limits`:
`connection_unknown` for a model whose connection cannot be read (`why`: `method` when a class or
trait of the project decides it in `getConnectionName()`, `value` when the declared value is no
literal, `parent` when a parent class is not in the graph; `class` says which), and
`models_on_another_connection` for the models of the table on another connection, each with its
own. A write on a connection made at run time could be any table of that name: its group counts no
screen and says so (`write_connection_unknown`). A query on a connection made at run time reads no
table for this.

**The rows that join two models.** A pivot write has a group of its own next to the owner's (which
stays): `table` is the pivot table and `pivot` says the `relation`, its `owner` and the `related`
model. Its screens are those that load the relation from either model, the one written and every
relation declared on the same pivot table (its inverse among them): a screen that reads the model a
relation is declared on and names the relation, the way a screen sees a model through a relation
(the path ends in `relation Store::tags`); a screen that reaches a call to one of those relation
methods, also through a method of the model that wraps it (the path ends in `Store::tags()`),
whatever the connection, because it reads the rows through the relation; and the queries on the
pivot table and the models that map it (a pivot model), on the connection of its rows. Laravel reads and writes those rows on the
connection of the related model, which is the owner's when the related one names none: with two
models on different connections the group says so (`pivot_models_on_other_connections`, each model
with its connection) and only the screens that go through the relation count, and the same when a
model's connection cannot be read. A pivot table made at run time keeps the relation's screens and
says so (`pivot_table_unknown`); the group then has no `table`. A pivot table named with a database
before it is in a database a query on a connection does not reach: only the screens that go
through the relation count (`pivot_table_in_another_database`). Its `columns` are the pivot columns the journey writes.

Both crosses need a graph that keeps connections and pivots (section 5): on an older one the table
group counts the queries on the table, as before, a model's reads take every query on its table,
and there is no pivot group.

**Measured** on one write-heavy POST of a real application (a form whose handler and the
services it calls run to about 1,100 lines), against a journey written by hand from the code before this stage existed:
the 9 writes of the handler and the services, each place with its condition (the three calls of a
shared service apart), and one more the hand-written journey does not name that the code
has; a hook that writes from three places under three conditions, three rows; the hooks, observers
and the job an observer dispatches, and those a hook's own write wakes; and, for each model, the
screen the journey lands on, those that show what was written and the one that asks for a JSON
route. About 5 s for the whole answer on that graph, 6 MB more than `effects` for the same route,
the same answer twice. The first order and cap were set on that measurement.

The column rule, the order and the caps as they are now were set on three journeys of the same
application written by hand (78 screen and model pairs), choosing between rules on half of the
pairs and checking on the other half. Of the 70 pairs the rule before found, 69 are still found (57
shown, 12 by name) and one more is only counted by module; 3 the rule before missed are found. It
was checked afterwards on two more journeys, written by hand and sealed before it ran on them (63
pairs): 38 shown, 11 by name and 14 not found, against 42, 5 and 16 with the rule before; two pairs
it found are only counted by module now. On both sets, 121 pairs found against 117, 3 of them
lost, but 96 shown in full against 102: the rule trades detail for coverage. A list of the model
written (the index of what the journey creates) can fall to the names behind detail screens that
show more of its columns.
Reading the `$fillable` of the 383 models takes about 30 ms per journey once the files are in the
disk cache, about 400 ms when they are not; the graph alone, about 10 ms.

**Limits.** A relation is matched by its name, not by the type of what it is read off: a column or
another model's relation with the same name (`$line->details` when `details` is also a relation
of the model read) counts as reading it. One relation, not a chain (`$move->shelf` off a move read
through `$bin->moves`), and the other model read by the handler or the views, not further down. A relation called as
a method in a view (`$bin->moves()->count()`) is not matched. A message held in a variable is listed by its source,
as in `effects`. A JSON answer says no status unless the code gives one. A call past `depth` is
not walked, so what it writes is not in the journey (`limits`).

## 5. Storage

SQLite file at `storage/mapin/graph.sqlite` (path configurable). Schema version stored in `meta`; a schema change bumps the version and triggers a full rebuild. `builds`, `query_misses` and `build_warnings` are the history that rebuild carries across instead of dropping (section 1.28).

```sql
CREATE TABLE meta      (key TEXT PRIMARY KEY, value TEXT);
CREATE TABLE files     (id INTEGER PRIMARY KEY, path TEXT UNIQUE, lang TEXT, hash TEXT, size INTEGER, extracted_at TEXT);
CREATE TABLE nodes     (id INTEGER PRIMARY KEY, type TEXT, name TEXT, key TEXT UNIQUE, file_id INTEGER, line INTEGER, meta TEXT);
CREATE TABLE edges     (id INTEGER PRIMARY KEY, type TEXT, from_id INTEGER, to_id INTEGER, file_id INTEGER, line INTEGER,
                        resolution TEXT, confidence REAL, meta TEXT,
                        UNIQUE(type, from_id, to_id, file_id, line));
CREATE TABLE unresolved(id INTEGER PRIMARY KEY, file_id INTEGER, line INTEGER, kind TEXT, expression TEXT,
                        receiver_hint TEXT, member TEXT, candidates TEXT);
CREATE TABLE builds    (id INTEGER PRIMARY KEY, started_at TEXT, finished_at TEXT, commit_hash TEXT, mode TEXT,
                        files_seen INTEGER, files_changed INTEGER, files_affected INTEGER, nodes INTEGER, edges INTEGER,
                        unresolved INTEGER, warnings TEXT);
CREATE TABLE symbol_deps(file_id INTEGER, symbol TEXT, PRIMARY KEY (file_id, symbol));
CREATE TABLE query_misses(id INTEGER PRIMARY KEY, tool TEXT, args TEXT, suggestions TEXT, occurred_at TEXT, exported_at TEXT);
CREATE VIRTUAL TABLE nodes_fts USING fts5(name, key, content='nodes', content_rowid='id');
CREATE INDEX edges_from ON edges(from_id, type);
CREATE INDEX edges_to   ON edges(to_id, type);
CREATE INDEX nodes_type ON nodes(type, name);
CREATE INDEX symbol_deps_symbol ON symbol_deps(symbol);
```

A change to what the build writes that needs no new table keeps the schema version: an older
graph keeps answering the way it did, and every answer says what it goes without. Only a build that
read every file with the version (a `--full`, or the first build of an empty graph) writes the
list of what it keeps to `meta` (`full_build_features`, `BuildFeatures`); when the graph lacks an
entry, the `graph` block of every answer has `full_build` (`missing`, and `advice`: that a
`mapin:build --full` is missing and what the answer goes without until then), the text of
`mapin:effects` and `mapin:journey` prints it first, and `mapin:doctor` shows it as
`full_build_features` without failing. `table_writes` is the first entry: the columns of a
`DB::table()` write and the connection of a query and of a model (section 4.11); `pivots` the
second: the pivot table of a many-to-many and the columns of a pivot write.

The schema version is 5 since the functional layer (section 4.3): node and edge types are plain text, so no table changed, but a graph from an older version is rebuilt from scratch on first use (the history tables are kept), and `mapin:build --full` after upgrading does it in one controlled step. A schema version bump drops and recreates every table (`Schema::reset()`) before `install()` runs, rather than attempting to migrate an old table's columns in place - a stale schema is a full rebuild by construction, exactly as this section always said, not merely as a fallback if a column happens to be missing.

**Incremental builds and cross-file invalidation (built and measured, see 1.4).** A file whose hash is unchanged keeps its nodes and edges - unless it depended on something a changed file altered. Every class, interface, trait or function `SymbolIndex` is asked about while resolving one file's references is recorded into `symbol_deps` for that file (`SymbolIndex::startTracking()`/`stopTracking()`, wired into `ReferenceVisitor`'s four call sites and into `record()`'s own interface-substitution and target-key lookup, so a dependency is captured regardless of which internal path touched the symbol). Before a changed file's old nodes are overwritten, its previously stored declared symbols (each class's FQCN, its interfaces, each function's name) are read and unioned with what the fresh extraction now declares; that union is the exact set of symbols this build changed, added or removed. `symbol_deps` is then queried for every other file whose last resolution depended on any of them - those files are re-parsed and re-resolved too, even though their own content and hash never changed, and this is reported as `files_affected` in the build report, separate from `files_changed`. A `--full` build always re-resolves everything and needs none of this. Measured against the application from 4.2: touching a file with 58 dependents (a static-utility class called from throughout the app) took 1.46 seconds incremental, correctly re-resolving all 58 affected files, still comfortably under the 5 second target from 1.2.

Deleted files cascade (their nodes, edges, unresolved rows and `symbol_deps` entries are removed via `ON DELETE CASCADE` when the `files` row is deleted).

`mapin:export` writes `graph.json` (nodes, edges, meta) or DOT or Mermaid for other tools. The JSON is an export, never the source of truth.

**`query_misses` (built 2026-09-08, at Brandon's request).** `Query::envelope()` writes one row here every time it answers `found: false` - never for a query whose result is merely an empty list, which stays `found: true` (see section 6's own `found`/`notFound` split). Purely local, same as every other table; `mapin:misses` (section 9, section 13 point 7) is the only thing that ever reads it, and only when a human runs the command on purpose. `exported_at` (NULL until exported) is what makes repeated runs of that command idempotent - a row only leaves once.

---

## 6. Query layer and MCP

One `Query` service backs the CLI and the MCP server. Every response follows the same contract:

```json
{
  "found": true,
  "query": { "tool": "impact", "key": "method:App\\Services\\Billing::charge", "depth": 3 },
  "result": { "...": "tool specific" },
  "confidence": 0.8,
  "graph": { "built_commit": "3b1c2cc4", "head_commit": "3b1c2cc4", "files_changed_since_build": 0, "built_at": "2026-09-06T14:02:11Z" }
}
```

Not found:

```json
{ "found": false, "query": { "...": "..." }, "suggestions": [ { "key": "class:App\\Http\\Controllers\\CartController", "score": 0.92 } ], "graph": { "...": "..." } }
```

Suggestions are labelled as such and are never returned as the result. A caller who wants fuzzy matching asks for it with `fuzzy: true` on `find`.

### 6.1 Tools (CLI subcommands and MCP tools share names and arguments)

| Tool | Arguments | Returns |
|---|---|---|
| `find` | `name`, `type?`, `fuzzy?` | exact node(s) by key, FQCN, short class name, `Class::method`, route name or URI, middleware alias, trailing namespace segments, view name, table name, Artisan command name; each row carries `matched_by` (section 1.26) |
| `node` | `key` | node details, edge counts by type, file and line |
| `callers` | `key`, `depth=1`, `min_confidence=0`, `include_tests=false` | who calls, injects, instantiates or resolves this node; a caller in a test only with `include_tests` (section 4.9) |
| `callees` | `key`, `depth=1` | what this node calls, renders, dispatches |
| `impact` | `key`, `depth=3`, `types?`, `min_confidence=0`, `include_tests=false` | reverse reachability grouped by node type: methods, functions, classes, routes, views, jobs, commands, docs, JS files; each item with path length and min confidence. A JS module counts as what it declares, so its impact is who calls into it plus who imports it; what only a test reaches is left out without `include_tests` |
| `path` | `from`, `to`, `max_depth=6` | shortest edge path |
| `route` | `uri` or `name` | route, handler chain, middleware, views rendered, models touched; a bare URI with several methods returns the candidates as suggestions. `handler` is the first target of `routes_to`; an Express or declared route adds `origin`, `file`, `line`, `mounted` and `controls` (section 4.10) |
| `screen` | `screen` | the technical sheet of a screen found by route name, URL (parameters included), title, key or menu text (`A > B`): menu paths, modules, permissions, view, layout, controller, method and file. Ambiguity is `found: false` with the candidates as suggestions; each hit says `matched_by` |
| `skeleton` | `screen`, `locale?` | everything the graph knows about one screen in one deterministic document: title, menu paths, module, permissions, forms, fields (label, help, options, section), actions and the route each goes to, neighbouring screens, the limits of what was read, and a fingerprint (section 4.5). Same lookup and ambiguity rules as `screen` |
| `effects` | `route`, `depth?`, `locale?` | what happens when the route runs: the models and tables it writes, the events, jobs, listeners and observers it wakes, the mails, notifications and outbound HTTP calls, where it redirects and what it tells the user, each with the conditions it runs under and where it is written (section 4.8) |
| `journey` | `start`, `depth?`, `limit?`, `read_depth?`, `locale?` | one click from start to end: what it sends, writes (each place and condition, a shared service once per call) and wakes, where the user lands and what they read, and the screens that show what was saved, in order, with the way each reads it and what reads it without being a screen (section 4.11) |
| `access` | `route?`, `only?` (`unprotected`/`protected`), `writes?`, `prefix?`, `limit` | what protects each route: controls (kind, name, mechanism, guard, file:line, how it was reached), weak checks, unclassified middleware, and the summary of the last build |
| `view` | `name` | who renders it, what it includes, components, routes it links to |
| `model` | `name` | table, relations, migrations, observers, usages |
| `unresolved` | `file?`, `member?`, `limit` | unresolved references, for improving code or the resolver |
| `hubs` | `limit`, `types?` | highest degree nodes, facades excluded |
| `communities` | `resolution?` | community membership summary; requires `mapin:communities` to have run |
| `docs` | `key` | sections that document the node, and nodes documented by a section |
| `stats` | | counts, build history, staleness, and the functional layer with its coverage (GET routes, screens, screens in the menu, with a module, with a permission, with fields, fields with a label) |

The MCP server is exposed through `laravel/mcp` as a local (stdio) server: `php artisan mapin:mcp`. Tools are defined against Mapin's own `ToolSpec` interface and adapted to `laravel/mcp` in `src/Mcp/Adapters/`. Swapping the MCP library must not touch `src/Query` or `src/Mcp/Tools`.

A tool only runs with every required argument. A call that leaves one out, or sends it null or blank, is turned down before the tool runs, with a message that names each missing argument, says what it is, and shows how to send it: an MCP tool error with an example of the arguments (`{"route":"..."}`), or exit 1 on `mapin:query` with the `--arg=route=<value>` to add. Both surfaces go through `Mapin\Mcp\ToolArguments`, which also fills in the defaults, so they fill in and turn down the same calls.

---

## 7. Markdown module

Separate extractor, same graph. Two layers:

**Deterministic (always on):**
- `doc` node per file, `section` node per heading with anchor.
- `links_doc` for relative Markdown links.
- `documents` edges from mentions in the section text: backticked or plain FQCNs and short class names that exist in the index, file paths, route names, table names, view names, URIs matching a route. Match type recorded in meta. Short-name matches with more than one candidate produce an unresolved row, not a guess.

**Semantic (opt-in, `mapin:docs --with-llm`):**
- Sends section text (never PHP source) to the configured LLM driver to extract concepts and relations between concepts.
- Driver behind `Mapin\Extract\Markdown\Semantic\LlmClient`; a `NullClient` is the default. Provider drivers live in their own namespace and are configured in `config/mapin.php`. Implementation of any provider driver must follow that provider's current API reference at the time of coding.
- Results are stored with `source: llm` and a model identifier, and are dropped and regenerated per section when the section hash changes.

---

## 8. Analysis module

Runs on the stored graph, never during extraction.

- **Communities** (`mapin:communities`): Louvain implemented in PHP over the undirected projection of `calls`, `injects`, `instantiates`, `routes_to`, `renders`, `includes`, `relates`, `dispatches`, `listens`. External nodes and facades are excluded, hub nodes above a degree percentile are excluded and re-attached to the community of their strongest neighbour. Deterministic node ordering so two runs on the same graph give the same result. Membership stored in `nodes.meta.community`; a summary (size, top nodes, dominant namespaces) is written to `meta`.
- **Hubs**: degree and betweenness-lite (bridge count between communities).
- **Staleness**: `built_commit` versus `git rev-parse HEAD` and `git diff --name-only`, reported in every response.

---

## 9. Commands

```
php artisan mapin:build        [--full] [--no-boot] [--paths=app,routes,...] [--heuristics] [--json]
php artisan mapin:query        {tool} [--arg=value ...] [--json]        # any tool from section 6.1
php artisan mapin:find         {name} [--type=] [--fuzzy]               # convenience aliases for the most used tools
php artisan mapin:impact       {key} [--depth=3] [--min-confidence=0]
php artisan mapin:callers      {key} [--depth=1]
php artisan mapin:route        {uri-or-name}
php artisan mapin:screen       {route-name|url|title|key|menu text}
php artisan mapin:unresolved   [--file=] [--member=] [--limit=50]
php artisan mapin:stats
php artisan mapin:communities  [--resolution=1.0]
php artisan mapin:docs         [--with-llm]
php artisan mapin:export       [--format=json|dot|mermaid] [--out=]
php artisan mapin:mcp                                                   # stdio MCP server
php artisan mapin:doctor                                                # dependencies, boot, staleness, unresolved ratio
php artisan mapin:misses       [--output=docs/mapin-misses.jsonl]       # export found:false queries to a host-project JSONL file
php artisan mapin:install-hooks [--command="php artisan mapin:build"]   # install post-commit/post-merge hooks that rebuild in the background
php artisan mapin:clear
```

Every command supports `--json` for machine consumption. Exit code 1 on build errors, 2 on staleness warnings when `--strict` is passed (for CI).

`mapin:install-hooks` (section 1.16) installs `post-commit`/`post-merge` hooks that rebuild in the background - opt-in, not run automatically by anything else in this package. They go where git runs them (`git rev-parse --git-path hooks`): for a linked worktree that is the main checkout's hooks, and `core.hooksPath` moves them.

### 9.1 The standalone host

`host/` is a minimal Laravel 13 application that runs every command above on a project it does not boot (docs/HOST.md):

```
php host/bin/mapin [--project=<folder>] [--graph=<file>] <command> [arguments]
host/bin/mapin-docker [--project=<folder>] [--graph=<file>] <command> [arguments]   # the same, in the host/Dockerfile image
host/bin/mapin-docker install-hooks
```

The project is the application's base path, so paths in answers stay relative to it, but nothing of the project is loaded: the host builds its `Application` by hand rather than through `Application::configure()`, which would read the base path's `bootstrap/providers.php` and `app/Console/Commands`; its package manifest, provider manifest, config and storage are its own; and the environment that matters (`DB_*`, `CACHE_STORE`, ...) is set before Laravel reads anything. `tests/Fixtures/host-project` is a project whose `.env`, `config/`, `vendor/autoload.php`, `bootstrap/` and commands all throw or point nowhere when read, and a build over it must finish.

The host sets `config('mapin.boot')` to `false`: a build runs as with `--no-boot` (the router and container in the process are the host's, not the project's), Blade goes through `DirectiveScanner`, `mapin:doctor` reports the router as not read instead of failing, and the MCP server's instructions say the project is read from its files. What `config/mapin.php` holds in an app, `mapin.json` at the project root holds here (`paths`, `exclude`, `auto_paths`, `vendor_paths`, `memory_limit`); without it the whole project is read minus dot-folders and build output. An unknown key is a warning, a wrong shape stops the run.

`mapin-docker` runs one throwaway container per call: checkout read-only at `/project` (the git common dir of a linked worktree also read-only, at its own path), graph folder writable at `/graph`, no network, a memory cap, the caller's user. Builds on one graph are serialised with `flock`; a build's stdin is closed so it cannot take an MCP client's first message.

The image carries Node 22 (the official binary, pinned, nothing else from npm) only to remove TypeScript types before a TS file is parsed (section 4.9). It runs inside the same container, with the same lack of network.

---

## 10. Project structure

```
mapin/
├── composer.json                 # nexvia-solutions/mapin, PHP ^8.2, illuminate/* ^11.45|^12|^13, nikic/php-parser ^5.0, laravel/mcp
├── LICENSE                       # MIT
├── README.md  README.es.md  CHANGELOG.md  CONTRIBUTING.md  SPEC.md
├── config/mapin.php              # paths, exclude, storage path, boot, heuristics, categories, llm driver, communities
├── src/
│   ├── MapinServiceProvider.php
│   ├── Console/Commands/         # one class per command in section 9
│   ├── Graph/                    # Node, Edge, NodeType (enum), EdgeType (enum), Resolution (enum), Confidence, Key
│   ├── Store/                    # SqliteStore, Schema, SchemaMigrator, BuildReport
│   ├── Extract/
│   │   ├── Contracts/            # Extractor, Fragment, ExtractionContext, SourceFile
│   │   ├── Discovery/            # FileDiscovery (gitignore aware), Hasher
│   │   ├── SymbolIndex.php
│   │   ├── Php/                  # PhpExtractor, Visitors/DeclarationVisitor, Visitors/ReferenceVisitor, Scope, TypeResolver, LaravelHints
│   │   ├── Blade/                # BladeExtractor (compiler based), DirectiveScanner (no-boot fallback)
│   │   ├── Routes/               # RouteExtractor
│   │   ├── Container/            # BindingExtractor
│   │   ├── Schedule/             # ScheduleExtractor
│   │   ├── Markdown/             # MarkdownExtractor, Semantic/{LlmClient, NullClient, LlmConceptExtractor, LlmClientFactory, Drivers/OllamaClient}
│   │   └── Js/                   # JsExtractor (phase 7)
│   ├── Functional/               # FunctionalLayer, TitleResolver, Contracts/{MenuProvider, AccessProvider}, DefaultAccessProvider, value objects (section 4.3), Surface/ (fields and actions, 4.4), Translation/
│   ├── Resolve/                  # Resolver (second pass), Candidates
│   ├── Query/                    # Query, Finder, Traversal, Impact, Response
│   ├── Analysis/                 # Louvain, Hubs, Staleness
│   ├── Mcp/                      # Contracts/ToolSpec, Tools/*, Adapters/LaravelMcpAdapter
│   └── Support/
├── tests/
│   ├── Unit/                     # resolver rules, keys, Louvain, mentions
│   ├── Feature/                  # build, incremental, query contract, MCP tools, commands
│   ├── Fixtures/app/             # invented Laravel app (Orchestra Testbench) covering every pattern in 3.2 and 3.3
│   └── Golden/                   # expected nodes and edges for the fixture app
├── docs/                         # ARCHITECTURE.md, GRAPH_MODEL.md, MCP.md, BENCHMARKS.md, EXTENDING.md
└── .github/workflows/ci.yml
```

---

## 11. Code style

- PHP 8.2+, `declare(strict_types=1)` in every file, PSR-12 enforced with Laravel Pint (`laravel` preset).
- Classes `final` by default; value objects `readonly`; enums for node types, edge types and resolution kinds. No static mutable state.
- PHPStan level 8 from day one (baseline file allowed only for third-party typing gaps).
- One class per responsibility; extractors, visitors and tools stay under about 300 lines. Long switch statements over node types go into small strategy classes.
- No hardcoded directories, framework paths or class names beyond the Laravel base classes listed in 3.4. Everything else is discovered through the container, the router or configuration.
- Identifiers, comments, commit messages and docs in English. Conventional Commits (`feat:`, `fix:`, `docs:`, `test:`, `refactor:`, `chore:`).
- No em dash or en dash characters in any generated text (code comments, docs, commit messages, CLI output).
- Errors are values where possible: extraction failures become warnings in the build report, never uncaught exceptions that abort the whole build. A syntax error in one file skips that file and records it.

---

## 12. Testing strategy

- **Framework:** Pest on Orchestra Testbench. CI matrix: PHP 8.2, 8.3, 8.4 by Laravel 11, 12, 13. Pint `--test`, PHPStan and Pest must pass on every push.
- **Fixture app:** an invented domain (for example a library or a bike shop) with at least one instance of every pattern in 3.2 and 3.3: constructor injection typed and untyped, method injection, interface bound in a provider, interface with a single implementation and no binding, `new`, static factory, Eloquent chains, scopes, relations of every kind, `$table` override and convention, migrations with anonymous classes, routes with names, groups, resources and invokable controllers, middleware aliases, Blade layouts, includes, `@each`, class and anonymous components, `route()` inside Blade and PHP, jobs, events, listeners via `$listen` and via `Event::listen`, observers, scheduled commands, Markdown docs with backticked and plain mentions, links and ambiguous short names. Nothing in the fixture refers to any real product, company or tenant.
- **Golden tests:** `tests/Golden/expected.json` lists every node key and every edge (type, from, to, resolution) the fixture must produce. The build output is diffed against it. Any change to the golden file is reviewed in the PR.
- **Resolver unit tests:** table driven: a PHP snippet, the expected target and resolution kind. One row per rule in 4.1, plus negative rows that must produce `unresolved`.
- **Contract tests:** every tool returns the envelope in section 6; not-found returns `found: false` with suggestions; `fuzzy: false` never returns a non-exact node; every response includes `graph` staleness.
- **Incremental tests:** touch one fixture file, assert only that file is re-extracted; delete a file, assert its nodes and edges are gone; make the graph shrink, assert the build succeeds with a warning.
- **MCP tests:** tool list and schemas match `ToolSpec`; a request through the adapter returns the same payload as the CLI.
- **Benchmark (manual, not CI):** `bin/benchmark` runs a full and an incremental build on any real app and prints aggregate numbers (files, nodes, edges, resolution ratio per kind, duration). Results are copied into `docs/BENCHMARKS.md` as numbers only.
- **Coverage targets:** `Extract/Php` and `Resolve` at 90% or higher, overall 80% or higher.

---

## 13. Boundaries

### Always

- Return `found: false` explicitly. Suggestions are labelled and never substituted for the result.
- Attach `resolution` and `confidence` to every resolved edge and report the minimum confidence on every traversal.
- Run fully local by default. No network calls unless `--with-llm` is passed.
- Build incrementally by content hash. Store the result even when the graph shrinks, and report the shrink.
- Report staleness (`built_commit`, files changed since build) in every response.
- Keep extractors behind the `Extractor` interface so host apps and plugins can add their own.
- Derive categories and paths from the container, router and config. Never assume `app/Models` or any other directory layout.
- Skip and report a file that fails to parse; never abort the build for one file.
- Pass Pint, PHPStan and Pest before every commit. Use Conventional Commits.
- Keep fixtures, docs and examples invented and generic.

### Ask first

- Adding any runtime dependency to `composer.json`.
- Changing the SQLite schema (requires a schema version bump and a documented full rebuild).
- Adding an extractor that requires booting the host application in a new way.
- Renaming or changing the arguments of a query tool after the first tagged release.
- Tagging a release, publishing to Packagist, or changing CI secrets.
- Enabling any heuristic resolution by default.

### Never

1. **Never send code to an LLM without an explicit flag.** Extraction is local. Only the optional semantic Markdown layer calls a provider, only with `--with-llm`, and only with Markdown section text, never PHP source. Reason: the package runs inside third-party proprietary codebases; a silent upload is a security incident and destroys trust.
2. **Never write outside the configured storage directory** (default `storage/mapin/`). No files in the project root, no edits to `.gitignore`. Reason: a tool that pollutes the host working tree produces stale duplicate graphs and untracked noise, which is exactly what went wrong with the previous tool. **One deliberate exception:** `mapin:misses`, and only when a human runs it - see point 7.
3. **Never execute the host application's business logic.** Booting the kernel to read the router and the container is allowed. Dispatching requests, running jobs, running commands, or executing a single Eloquent query against the host database is not. `--no-boot` disables booting entirely. Reason: the tool may run against production-like databases.
4. **Never include data from any real project or tenant in the repository.** Fixtures are invented. Benchmarks are published as aggregate numbers. Reason: public repository; internal names and URLs are a leak and make the tool look bespoke.
5. **Never answer with an approximate match without saying so.** Reason: the previous tool returned look-alike nodes with full confidence and callers acted on them.
6. **Never leave a stale graph silently.** Every build writes a report, a shrinking graph is a warning not a refusal, and every response carries the build commit. Reason: silent refusals to overwrite left graphs several commits behind without anyone noticing.
7. **Never phone home, under any circumstance, for any installation.** `Query::envelope()` records every `found: false` answer to `query_misses`, a table in this project's own `graph.sqlite` - purely local, exactly like every other table. `mapin:misses` (the one exception to point 2) only ever reads that local table and writes a JSONL file inside the *host* project, never inside this package's own `vendor/` directory, and only when a human runs the command on purpose - never during `mapin:build`, never during any query. No part of this package makes a network call outside `--with-llm` (point 1). Reason: this package is published to anyone on Packagist; a third party's own private code names, routes or gaps must never reach us, on purpose or by a design mistake.

---

## 14. Phases and acceptance gates

| Phase | Deliverable | Gate to pass before the next phase |
|---|---|---|
| 0. Spike (done, see 4.2) | Standalone script using php-parser over a real `app/` directory, emitting `injects`, `instantiates`, `calls` with resolution kinds and an unresolved list. Run inside the host app container. | Met: 100% of project-receiver calls resolved at confidence 0.7+, 18.1% at 0.8+; 84.1% of all member calls resolved at any confidence, 51.5% at 0.8+ (up from a 49.7%/26.9% baseline, a 68% cut in unresolved calls). All three known failure cases from the previous tool resolved at confidence 1.0. Rules 7 to 12 in section 4.1 are carried forward into the real `PhpExtractor`/`Resolver` as requirements, not left behind in the spike script. |
| 1. Core (built, see 1.4) | Package skeleton, service provider, config, `FileDiscovery`, `PhpExtractor`, `SymbolIndex` (with dependency tracking), `Resolver`, `SqliteStore` (with `symbol_deps`), `BuildRunner` (with affected-file detection), `mapin:build` full and incremental, build report, `mapin:stats`, `mapin:find`, `mapin:callers`, `bin/benchmark.php`. Fixture app and unit/feature tests covering every rule in 4.1, plus a dedicated cross-file invalidation test. | Met against the real application from 4.2: full build of 3,596 files (project plus indexed vendor) in 33 to 43s; incremental with no changes in 0.14 to 0.87s; incremental touching a file with 58 dependents in 1.46s, correctly re-resolving all 58. All 14 tests green (one written to fail without the fix, confirmed to actually fail with it disabled), Pint and PHPStan level 6 clean. Cross-file incremental invalidation, the gap this phase originally shipped with, is closed - see 1.4. CI workflow written, not yet run on real GitHub infrastructure. |
| 2. Laravel (built, see 1.5) | `RouteExtractor`, `BindingExtractor`, `BladeExtractor` (regex based, not compiler based - see 1.5), relations, tables, migrations, dispatch, listeners, observers, schedule. `mapin:route`, `mapin:view`, `mapin:model`, `mapin:impact`. | Met: `impact` lists routes/views/jobs/commands/methods/classes in one call via a one-hop heuristic; 1,589 of 1,589 routes present against a real, booted application's router, exactly - not approximately (27 tests green, Pint and PHPStan clean; see 1.5). Golden-test apparatus built in the 1.8 hardening pass, after this phase closed - see 1.8, not still open as this row originally said. |
| 3. MCP (built, see 1.7 and 1.9) | `ToolSpec`, tools for every query, `laravel/mcp` adapter, `mapin:mcp`, `mapin:doctor`, `docs/MCP.md` with Claude Code and Cursor setup. | Met: not-found contract verified from a real `tools/call` round-trip against both the fixture (1.7) and a real application's graph (1.9); `mapin` is a real, working entry in that application's own `.mcp.json`, checked by running the exact configured command line with a real request, not just declared (see 1.9). Installed against a Laravel 13 upgrade branch, not that application's main working branch (still Laravel 10) - see 1.9's closing note. |
| 4. Markdown | Deterministic `MarkdownExtractor`, `documents` and `links_doc`, `mapin:docs`, `docs` tool. | Every section mentioning a known class or route is linked; ambiguous short names land in `unresolved`. |
| 5. Analysis | Louvain in PHP, hubs, `mapin:communities`, `communities` and `hubs` tools, deterministic output. | Same graph, same result across runs; communities align with known modules of the benchmark app in a manual review. |
| 6. Semantic docs | `LlmClient` contract, `NullClient`, one provider driver, `--with-llm`, per-section caching by hash. | Concepts regenerate only for changed sections; zero network calls without the flag (asserted by test). |
| 7. JS | `JsExtractor` matching literal URLs in `fetch`/`axios` calls to route URIs; `requests` edges included in `impact`. | Routes called from JS appear in `impact` for their handlers. |
| 8. Release | README, README.es.md, CONTRIBUTING, CHANGELOG, `docs/EXTENDING.md`, GitHub repo public, Packagist, v0.1.0 tag. | Fresh install on a clean Laravel 11 and 13 app works from the README alone. |

---

## 15. Risks and mitigations

| Risk | Mitigation |
|---|---|
| `laravel/mcp` changes its API | Stable since 1.0.0 (2026-09-14) and constrained to `^1.0`. Tools are defined against `ToolSpec`; only the adapter depends on the library, and the handshake tests fail if a release drops the classic-client support Mapin relies on. `php-mcp/laravel` is the documented fallback. |
| False positives in type resolution (interfaces, chains) | Confidence on every edge; heuristics off by default; `unresolved` is a first-class output, not a silent drop. |
| Blade compilation requires the app's view compiler | `--no-boot` falls back to a directive scanner with lower confidence; documented. |
| Performance on large apps | Single pass per file, fragments cached by hash, resolve pass in memory, SQLite in one transaction. Benchmark script from phase 1. |
| Scope creep toward a full static analyser | Non-goals in 1.3 are explicit. Anything requiring data flow across methods is out. |
| Maintenance burden after publishing | Small core, plugin interface for framework add-ons, golden tests that make regressions visible, CI matrix. |

---

## 16. Open questions

- Default depth for `impact` (3 proposed) and whether facades should be included on request.
- Whether `mapin:build` should install the recommended git hook on demand (`--install-hook`) or stay documentation only.
- Storage of an optional JSON export on every build for tools that cannot read SQLite (proposed: no, export on demand).
- Community detection resolution default (1.0 proposed) and the hub exclusion percentile (top 1% proposed).
