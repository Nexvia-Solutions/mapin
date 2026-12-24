<?php

declare(strict_types=1);

namespace Mapin\Console\Commands;

use Illuminate\Console\Command;
use Mapin\Query\GitStatus;
use Mapin\Query\Query;
use Mapin\Store\SqliteStore;

final class DoctorCommand extends Command
{
    /** @var string */
    protected $signature = 'mapin:doctor {--json}';

    /** @var string */
    protected $description = 'Check dependencies, boot capability, graph staleness and the unresolved ratio';

    public function handle(): int
    {
        // `status` is pass, fail or unknown. `ok` is what decides the exit code, and an unknown
        // check does not fail it: not being able to compare is not the same as being out of date.
        $checks = [
            'php_version' => $this->check(version_compare(PHP_VERSION, '8.2.0', '>='), PHP_VERSION),
            'ext_pdo_sqlite' => $this->check(extension_loaded('pdo_sqlite'), extension_loaded('pdo_sqlite') ? 'loaded' : 'missing'),
            'router_resolves' => config('mapin.boot') === false
                ? $this->check(true, 'not read: the project is not booted (standalone host)')
                : $this->check($this->laravel->bound('router'), $this->laravel->bound('router') ? 'bound' : 'not bound'),
        ];

        $storagePath = (string) config('mapin.storage');
        $checks['graph_exists'] = $this->check(file_exists($storagePath), $storagePath);

        if (file_exists($storagePath)) {
            $store = new SqliteStore($storagePath);
            $query = new Query($store, base_path(), new GitStatus);
            $result = $query->stats();
            /** @var array{counts: array{files: int, nodes: int, edges: int, unresolved: int}, last_build: array<string,mixed>|null} $stats */
            $stats = $result->result;
            $counts = $stats['counts'];
            $lastBuild = $stats['last_build'];
            // The ratio is over the project's own files. Counting vendor/ too makes a young app fail
            // it, because nearly every call a fresh skeleton makes lands in the framework; the
            // whole-graph figure stays in the output as `all_files`.
            $project = $store->projectCounts();
            $unresolvedRatio = self::ratio($project['unresolved'], $project['edges']);
            $checks['unresolved_ratio'] = [
                ...$this->check($unresolvedRatio < 0.5, $unresolvedRatio),
                'all_files' => self::ratio($counts['unresolved'], $counts['edges']),
            ];

            $envelope = $query->envelope('stats', [], $result);
            $graph = $envelope['graph'];
            // built_commit is a 12-char prefix (BuildRunner::currentCommit()); head_commit is the
            // full 40-char SHA (GitStatus::headCommit(), a real `git rev-parse HEAD`). A plain !==
            // between the two can never be equal even for the exact same commit, which made this
            // check report stale on every single graph, right after a fresh build with zero files
            // changed - found 2026-09-08 from real use. A short hash is always a strict prefix of
            // its own full hash, so str_starts_with is the correct comparison regardless of which
            // length built_commit happens to be.
            // Without both commits there is nothing to compare, and saying "current" would be a
            // guess dressed as a result. That happens when the project is not a git repository, and
            // when git refuses to read it (a container whose user does not own the bind-mounted
            // checkout gets "dubious ownership").
            if ($graph['head_commit'] === null) {
                $checks['graph_staleness'] = $this->unknown('cannot compare: git returned no HEAD commit for '.base_path().' (not a git repository, or git refuses to read it as unsafe; inside a container, `git config --global --add safe.directory '.base_path().'` usually fixes that)');
            } elseif ($graph['built_commit'] === null) {
                $checks['graph_staleness'] = $this->unknown('cannot compare: the graph was built without a commit (outside a git repository); run mapin:build again');
            } else {
                $stale = ! str_starts_with($graph['head_commit'], $graph['built_commit']);
                $checks['graph_staleness'] = $this->check(
                    ! $stale,
                    $stale
                        ? "built at {$graph['built_commit']}, HEAD is {$graph['head_commit']} ({$graph['files_changed_since_build']} files changed)"
                        : 'current',
                );
            }
            $checks['last_build'] = $this->check($lastBuild !== null, $lastBuild['mode'] ?? 'never built');
            // Not a failure: the graph still answers, without what a full build of this version adds.
            if (isset($graph['full_build'])) {
                $checks['full_build_features'] = ['ok' => true, 'status' => 'warn', 'detail' => $graph['full_build']['advice']];
            }
        }

        $allOk = ! in_array(false, array_column($checks, 'ok'), true);

        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => $allOk, 'checks' => $checks], JSON_PRETTY_PRINT));

            return $allOk ? 0 : 1;
        }

        foreach ($checks as $name => $check) {
            $icon = match ($check['status']) {
                'pass' => '<info>✓</info>',
                'unknown' => '<comment>?</comment>',
                'warn' => '<comment>!</comment>',
                default => '<error>✗</error>',
            };
            $this->line("{$icon} {$name}: {$check['detail']}");
        }

        return $allOk ? 0 : 1;
    }

    /** @return array{ok: bool, status: string, detail: mixed} */
    private function check(bool $ok, mixed $detail): array
    {
        return ['ok' => $ok, 'status' => $ok ? 'pass' : 'fail', 'detail' => $detail];
    }

    /** @return array{ok: bool, status: string, detail: string} */
    private function unknown(string $detail): array
    {
        return ['ok' => true, 'status' => 'unknown', 'detail' => $detail];
    }

    private static function ratio(int $unresolved, int $edges): float
    {
        $total = $edges + $unresolved;

        return $total > 0 ? round($unresolved / $total, 3) : 0.0;
    }
}
