<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

/**
 * Turns TypeScript into JavaScript by removing its types, so the same parser reads both (SPEC.md
 * section 4.9). Node does the removal (`module.stripTypeScriptTypes`, Node 22.13 or newer): every
 * file of a build goes to one Node process, and what comes back keeps the lines and columns of
 * the original, since the types are replaced by blanks rather than cut out.
 *
 * Node is only a tool here: nothing is run but that one function, on the files' text. Without
 * Node, or with one too old, TypeScript files are left out with a warning, and everything else is
 * read as usual. Strip mode cannot remove what has to become code (`enum`, `namespace`,
 * parameter properties in a constructor): such a file comes back as an error and is left out on
 * its own.
 */
final class TypeStripper
{
    /** Read by Node from stdin: {path: source}; written to stdout: {path: {code} | {error}}. */
    private const SCRIPT = <<<'JS'
        const { stripTypeScriptTypes } = require('node:module');
        let input = '';
        process.stdin.setEncoding('utf8');
        process.stdin.on('data', (chunk) => { input += chunk; });
        process.stdin.on('end', () => {
            const out = {};
            for (const [path, source] of Object.entries(JSON.parse(input))) {
                try {
                    out[path] = { code: stripTypeScriptTypes(source, { mode: 'strip' }) };
                } catch (e) {
                    out[path] = { error: String(e && e.message ? e.message : e).split('\n')[0] };
                }
            }
            process.stdout.write(JSON.stringify(out));
        });
        JS;

    private ?bool $available = null;

    private ?string $unavailableReason = null;

    public function __construct(
        private readonly string $node = 'node',
        private readonly int $timeoutSeconds = 120,
    ) {}

    public static function handles(string $relativePath): bool
    {
        return (bool) preg_match('/\.(ts|mts|cts)$/i', $relativePath);
    }

    public function available(): bool
    {
        if ($this->available !== null) {
            return $this->available;
        }
        $probe = $this->run('process.stdout.write(typeof require("node:module").stripTypeScriptTypes)', '');
        $this->available = $probe !== null && $probe['code'] === 0 && $probe['stdout'] === 'function';
        if (! $this->available) {
            $this->unavailableReason = $probe === null
                ? "could not run `{$this->node}`"
                : "`{$this->node}` has no module.stripTypeScriptTypes (Node 22.13 or newer has it)";
        }

        return $this->available;
    }

    /** Why available() is false, worded to follow "TypeScript files were not read: ". */
    public function unavailableReason(): ?string
    {
        return $this->unavailableReason;
    }

    /**
     * @param  array<string,string>  $sources  relative path => TypeScript source
     * @return array<string, array{code?: string, error?: string}> the same paths, each with its JavaScript or why it has none
     */
    public function strip(array $sources): array
    {
        if ($sources === []) {
            return [];
        }
        if (! $this->available()) {
            return array_map(fn (): array => ['error' => (string) $this->unavailableReason], $sources);
        }
        $result = $this->run(self::SCRIPT, (string) json_encode($sources, JSON_INVALID_UTF8_SUBSTITUTE));
        $decoded = $result !== null && $result['code'] === 0 ? json_decode($result['stdout'], true) : null;
        if (! is_array($decoded)) {
            $why = $result === null ? "could not run `{$this->node}`" : 'Node did not answer ('.trim(substr($result['stderr'], 0, 200)).')';

            return array_map(static fn (): array => ['error' => $why], $sources);
        }
        $out = [];
        foreach (array_keys($sources) as $path) {
            $entry = $decoded[$path] ?? null;
            $out[$path] = is_array($entry) && is_string($entry['code'] ?? null)
                ? ['code' => $entry['code']]
                : ['error' => is_array($entry) && is_string($entry['error'] ?? null) ? $entry['error'] : 'Node returned nothing for it'];
        }

        return $out;
    }

    /** @return array{code: int, stdout: string, stderr: string}|null */
    private function run(string $script, string $stdin): ?array
    {
        $process = @proc_open(
            [$this->node, '--no-warnings', '-e', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (! is_resource($process)) {
            return null;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $written = 0;
        $length = strlen($stdin);
        $deadline = microtime(true) + $this->timeoutSeconds;
        if ($length === 0) {
            fclose($pipes[0]);
        } else {
            stream_set_blocking($pipes[0], false);
        }
        while (true) {
            if ($written < $length) {
                $n = @fwrite($pipes[0], substr($stdin, $written, 65536));
                $written += $n === false ? 0 : $n;
                if ($written >= $length) {
                    fclose($pipes[0]);
                }
            }
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (! $status['running']) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);

                return null;
            }
            usleep(5000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        // proc_close() returns -1 once proc_get_status() has already seen the exit.
        $code = $exit === -1 ? (int) $status['exitcode'] : $exit;

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
