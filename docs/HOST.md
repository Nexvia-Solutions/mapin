# The standalone host

Mapin normally runs inside the Laravel application it reads: `php artisan mapin:build` boots the
app and takes its routes, container bindings and Blade compiler from it. The standalone host runs
Mapin on a project **without booting it**. That covers a project that is not a Laravel application
at all, and one whose own app you would rather not start just to index it.

The host is a small Laravel 13 application of its own (`host/`). It treats the project folder as
its base path, so every path Mapin reports is relative to the project. It reads nothing else from
the project: not its `.env`, not its `config/`, not its installed packages, not its
`bootstrap/providers.php` and not its commands. The only thing it writes is the graph.

## What the graph holds

Without a booted app, a build reads files:

- PHP files: classes, methods, functions and the calls between them, as in a `--no-boot` build.
- Markdown: sections, links between documents, and mentions of the project's files.
- Blade templates: the directive scan, not the compiler.
- JavaScript and TypeScript (`.js`, `.jsx`, `.mjs`, `.cjs`, `.ts`, `.tsx`, `.mts`, `.cts`): the
  functions, classes and methods of each module, its imports and exports (CommonJS and ES), and the
  calls between them across files (SPEC.md section 4.9). Tests are marked and left out of `callers`
  and `impact` unless `--include-tests` (`include_tests` over MCP) asks for them. The image
  carries Node 22 to remove TypeScript types before parsing; it runs inside the same container,
  with no network. A file Node cannot strip (an `enum`, a `namespace`) or that does not parse is
  kept as a file node with a warning.

Routes, container bindings and anything else that needs the running application are not there,
and `mapin:doctor` says so (`router_resolves: not read`) instead of failing.

## Run it with Docker

The image holds PHP, the host and git, and nothing of the project:

```bash
docker build -f host/Dockerfile -t mapin-host:latest .
```

`host/bin/mapin-docker` runs that image on a checkout, one throwaway container per call:

```bash
host/bin/mapin-docker build                     # the checkout around the current folder
host/bin/mapin-docker find src/routes.js
host/bin/mapin-docker --project=../other-app doctor
host/bin/mapin-docker mcp                       # stdio MCP server, for an MCP client
```

Each call mounts the checkout read-only at `/project` and the graph's folder writable at
`/graph`. The container runs with no network, a 1 GB memory cap and the caller's own user. The
graph goes to `<project>/.mapin/graph.sqlite` unless `--graph=<file>` puts it somewhere else
(add `.mapin/` to the project's `.gitignore`). In a linked worktree, the main checkout's `.git` is
mounted read-only too, at its own path, so git in the container can still compare the graph
against HEAD.

Only one build runs at a time per graph: two builds, from a hook and by hand, wait for each other.
A query or an MCP session that finds no graph builds it first. That build's output goes to stderr,
so an MCP client only ever reads JSON-RPC on stdout.

| Variable | Default | What it changes |
|---|---|---|
| `MAPIN_IMAGE` | `mapin-host:latest` | the image to run |
| `MAPIN_DOCKER` | `docker` | the docker command, e.g. `sudo docker` |
| `MAPIN_DOCKER_MEMORY` | `1g` | the container's memory cap |
| `MAPIN_DOCKER_USER` | the caller's `uid:gid` | the user the container runs as |
| `MAPIN_DOCKER_GROUP` | none | an extra group for the container, by name or gid (`--user` carries only the primary group) |
| `MAPIN_UMASK` | PHP's own | e.g. `0002`, for a graph that a group shares |

A graph that several people update, from a hook in a shared checkout for instance, wants a
folder owned by their group with the setgid bit (`chmod 2775`), `MAPIN_DOCKER_GROUP` set to that
group and `MAPIN_UMASK=0002`: every file SQLite creates there, the `-wal` and `-shm` included, is
then the group's and writable by it.

For an MCP client, point it at the script:

```json
{
  "mcpServers": {
    "mapin": { "command": "/path/to/mapin/host/bin/mapin-docker", "args": ["mcp"] }
  }
}
```

## Keep it up to date

```bash
host/bin/mapin-docker install-hooks
```

This installs `post-commit` and `post-merge` hooks that rebuild in the background. They use the
same block as `mapin:install-hooks`, so a later run of either replaces it instead of adding a
second one. The hooks go where git runs them (`git rev-parse --git-path hooks`). For a linked
worktree that is the main checkout's hooks, so one install covers every worktree. Each worktree
keeps its own graph, and the hook only rebuilds a graph that already exists, so a worktree nobody
has queried gets no `.mapin/`. With `--graph=<file>` (a graph kept outside the checkout, a shared
one for instance), the hooks rebuild that graph on every commit and merge in the checkout they were
installed from, and only there: a commit in another worktree of the same repository leaves it
alone.

## Run it without Docker

```bash
composer install -d host
php host/bin/mapin --project=/path/to/project build
php host/bin/mapin --project=/path/to/project --graph=/tmp/graph.sqlite find src/routes.js
```

`--project` defaults to `MAPIN_PROJECT`, then the current folder; `--graph` to `MAPIN_STORAGE`,
then `<project>/.mapin/graph.sqlite`. Commands take their usual name with or without the
`mapin:` prefix.

## mapin.json

A project can keep a `mapin.json` at its root. It plays the part of `config/mapin.php` in the
host, which has no `config/` of the project to read:

```json
{
  "paths": ["src", "panel/src", "docs"],
  "exclude": ["src/legacy/*", "*.test.js"]
}
```

| Key | Default | Meaning |
|---|---|---|
| `paths` | `[""]` (the whole project) | folders or files to read, relative to the project |
| `exclude` | dot-folders, `dist/`, `build/`, `coverage/`, `*.min.js` | `fnmatch` globs against the relative path |
| `auto_paths` | `false` | add the folders `composer.json` autoloads |
| `vendor_paths` | `[]` | folders under `vendor/` to read for type resolution |
| `memory_limit` | `1G` | PHP's limit for a build, or `null` to leave it alone |
| `authorization` | none | the project's own access checks and middleware, as in `config/mapin.php`: `calls`, `authentication_middleware`, `access_middleware`, `handler_depth` (SPEC.md sections 4.6 and 4.10) |
| `routes` | `[]` | routes the code does not register with Express, each `{"method", "uri", "handler"}` with the handler as `path#name` (SPEC.md section 4.10) |

A key the file sets replaces the default entirely: an `exclude` written in the file is the whole
exclude list. A key this version does not read is reported on `build` and `doctor` and otherwise
ignored, so a file written for a newer Mapin still works. A key it reads with a value of the wrong
shape stops the run with what it expected. Keys starting with `$` (`$schema`, `$comment`) are
notes and are skipped.

`vendor/`, `node_modules/`, `storage/` and `.git/` are always left out, as in any build.

### Express routes and their checks

The routes of an Express app are read from the code (SPEC.md section 4.10): the apps and routers
it makes, what it mounts and in what order, the middleware in front of each route and the function
that handles it. Two keys tell Mapin what the code cannot: which middleware checks what, and the
routes that are not Express's. An example, for an API whose permission check is
`requireRight('manage_staff')`, whose login check is `requireUser`, and whose webhook is served by
a raw `http` server:

```json
{
  "authorization": {
    "calls": [{ "name": "requireRight", "checks": [{ "kind": "permission", "arg": 0 }] }],
    "authentication_middleware": ["requireUser"]
  },
  "routes": [
    { "method": "POST", "uri": "/webhook", "handler": "src/webhook.js#receive" }
  ]
}
```

With it, `mapin access` lists the permission of every route behind `requireRight(...)`, also
through a constant that holds the call, counts `requireUser` as authentication, and lists the
rest of the middleware as unclassified. `mapin route "POST /webhook"` finds the declared route and
its handler.
