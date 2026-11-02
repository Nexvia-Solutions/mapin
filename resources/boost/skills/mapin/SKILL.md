---
name: mapin
description: "Use before editing, renaming, moving or deleting a PHP class, method, route, Blade view or Eloquent model in a Laravel app, to see who depends on it and what breaks. Trigger when the user asks what uses something, what breaks if it changes, where a route or view is handled or rendered, which jobs or listeners reach a class, or how a model is wired. Answers come from the Mapin code graph through its MCP tools (find, impact, callers, callees, route, view, model) or `php artisan mapin:query`."
license: MIT
metadata:
  author: nexvia-solutions
---

# Mapin

Mapin keeps a graph of the app: container bindings, injection, routes, views, Eloquent relations,
jobs, listeners, scheduled commands and JavaScript calls to routes. Use it to find out what depends
on a symbol before you change it. For what the app has (versions, schema, logs, config), use Boost's
own tools instead.

## When to reach for it

- Before editing, renaming or deleting a class, method, route, view or model: run `impact` on it.
- When asked "what uses X" or "what breaks if I change X": `callers` for direct users, `impact` for
  everything reachable, including routes, views, jobs and commands.
- When asked where something lives or is wired: `find` for a class, method, route, view or table,
  `route` for a route's handler and middleware, `view` for what renders a Blade view, `model` for a
  model's table, relations, observers and call sites.
- When asked how A reaches B: `path`.

Skip it for a change inside one method body that does not touch its signature, and for questions
the file in front of you already answers.

## How to call it

If the `mapin` MCP server is connected, call the tools directly. Otherwise use the CLI, which runs
the same code:

```bash
php artisan mapin:find BookController
php artisan mapin:impact 'method:App\Services\Billing::charge'
php artisan mapin:query callers --arg=key='class:App\Models\Book' --json
```

`find` is exact by default and takes a key, a class name, a route name or URI, a view name or a
table name. Pass `fuzzy: true` only to browse candidates. `impact` and `callers` accept the key
that `find` returned, or any name `find` resolves exactly.

## Reading the answer

- `found: false` means nothing matched exactly. `suggestions` are candidates to check, never the
  answer. Do not run the real query on a suggestion without telling the user you substituted it.
- An empty `impact` or `callers` on a node that does exist means no resolved edge reaches it, not
  that nothing uses it. Dynamic calls, container resolution by string and JavaScript with a
  computed URL are invisible. Check `unresolved` for the same name before saying a symbol is safe
  to remove, and grep when the stakes are high.
- Every answer has a `graph` block with the commit it was built from and how many files changed
  since. If that number is not zero, the answer may miss recent edits.

## Keeping it current

```bash
php artisan mapin:build           # incremental, a few seconds
php artisan mapin:build --full    # first time, or after a large rebase
```

If a query says there is no graph, build one first. `php artisan mapin:doctor` reports whether the
graph is present and how stale it is.
