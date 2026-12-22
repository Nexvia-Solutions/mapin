<?php

declare(strict_types=1);

namespace Mapin\Host;

/**
 * Reads `mapin.json`, the configuration a project keeps at its root when Mapin runs on it through
 * the standalone host (SPEC.md section 9.1) instead of from inside a Laravel application, where
 * `config/mapin.php` plays this part. The host has no `config/` of the project to read, and a
 * project that is not Laravel has none at all.
 *
 * Without the file, the whole project is indexed, minus the usual build output. A key the file
 * leaves out keeps its default; a key it sets replaces the default entirely, so `exclude` written
 * in the file is the whole exclude list. A key this version does not read is reported and
 * ignored, so a file written for a newer Mapin still works; a key it reads with a value of the
 * wrong shape stops the run, with what it expected.
 */
final class ProjectConfig
{
    public const FILE = 'mapin.json';

    /**
     * What a project gets for every key its mapin.json does not set (or with no mapin.json).
     * Folders whose name starts with a dot are left out: they hold tool state (.mapin, .git, an
     * editor's or an agent's own folder, which can hold whole copies of the project), not the
     * project. So is build output: dist/, build/, coverage/ and minified files.
     */
    public const DEFAULTS = [
        'paths' => [''],
        'exclude' => [
            '.*/*', '*/.*/*', 'dist/*', '*/dist/*', 'build/*', '*/build/*', 'coverage/*', '*/coverage/*', '*.min.js',
        ],
        'auto_paths' => false,
        'vendor_paths' => [],
    ];

    /** The keys mapin.json can set, and the shape each one takes. */
    private const KEYS = [
        'paths' => 'list',
        'exclude' => 'list',
        'auto_paths' => 'bool',
        'vendor_paths' => 'list',
        'memory_limit' => 'limit',
        'authorization' => 'authorization',
        'routes' => 'routes',
    ];

    /** What `authorization` can hold, as in config/mapin.php. */
    private const AUTHORIZATION_KEYS = ['calls' => 'objects', 'authentication_middleware' => 'list', 'access_middleware' => 'list', 'handler_depth' => 'int'];

    /**
     * @param  array<string,mixed>  $config  the values for config('mapin'), defaults filled in
     * @param  list<string>  $warnings  one per key the file sets that this version does not read
     */
    private function __construct(
        public readonly array $config,
        public readonly ?string $file,
        public readonly array $warnings,
    ) {}

    /** @throws InvalidProjectConfig when the file is there but cannot be used as it is */
    public static function load(string $root): self
    {
        $file = rtrim($root, '/').'/'.self::FILE;
        if (! is_file($file)) {
            return new self(self::DEFAULTS, null, []);
        }

        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new InvalidProjectConfig("Mapin: could not read {$file}. Check that the user running Mapin can read it, or delete it to index the whole project with the defaults.");
        }

        try {
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidProjectConfig("Mapin: {$file} is not valid JSON ({$e->getMessage()}). Fix it, or delete it to index the whole project with the defaults.");
        }
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new InvalidProjectConfig("Mapin: {$file} must be a JSON object, like {\"paths\": [\"src\", \"docs\"]}.");
        }

        $config = self::DEFAULTS;
        $warnings = [];
        foreach ($data as $key => $value) {
            $key = (string) $key;
            // "$schema", "$comment" and the like: notes for whoever reads the file, not settings.
            if (str_starts_with($key, '$')) {
                continue;
            }
            if (! isset(self::KEYS[$key])) {
                $warnings[] = 'mapin.json: "'.$key.'" is not read by this version of Mapin and is ignored. The keys it reads are: '.implode(', ', array_keys(self::KEYS)).'.';

                continue;
            }
            $config[$key] = self::value($file, $key, self::KEYS[$key], $value);
        }

        return new self($config, $file, $warnings);
    }

    private static function value(string $file, string $key, string $shape, mixed $value): mixed
    {
        switch ($shape) {
            case 'list':
                if (! is_array($value) || ! array_is_list($value) || array_filter($value, 'is_string') !== $value) {
                    throw new InvalidProjectConfig("Mapin: \"{$key}\" in {$file} must be a list of strings, like [\"src\", \"docs\"].");
                }

                return $key === 'paths' ? array_values(array_map(self::path(...), $value)) : $value;
            case 'bool':
                if (! is_bool($value)) {
                    throw new InvalidProjectConfig("Mapin: \"{$key}\" in {$file} must be true or false.");
                }

                return $value;
            case 'authorization':
                if (! is_array($value) || ($value !== [] && array_is_list($value))) {
                    throw new InvalidProjectConfig("Mapin: \"authorization\" in {$file} must be an object, like {\"calls\": [{\"name\": \"requireRight\", \"checks\": [{\"kind\": \"permission\", \"arg\": 0}]}]}.");
                }
                foreach ($value as $inner => $setting) {
                    $expected = self::AUTHORIZATION_KEYS[$inner] ?? null;
                    $valid = match ($expected) {
                        'objects' => is_array($setting) && array_is_list($setting) && array_filter($setting, static fn ($c): bool => is_array($c) && is_string($c['name'] ?? null)) === $setting,
                        'list' => is_array($setting) && array_is_list($setting) && array_filter($setting, 'is_string') === $setting,
                        'int' => is_int($setting) && $setting >= 0,
                        default => false,
                    };
                    if (! $valid) {
                        throw new InvalidProjectConfig($expected === null
                            ? "Mapin: \"authorization.{$inner}\" in {$file} is not a setting Mapin reads. The ones it reads are: ".implode(', ', array_keys(self::AUTHORIZATION_KEYS)).'.'
                            : "Mapin: \"authorization.{$inner}\" in {$file} must be ".match ($expected) {
                                'objects' => 'a list of objects with a "name", like [{"name": "requireRight", "checks": [{"kind": "permission", "arg": 0}]}]',
                                'list' => 'a list of strings',
                                default => 'a whole number, 0 or more',
                            }.'.');
                    }
                }

                return $value;
            case 'routes':
                if (! is_array($value) || ! array_is_list($value)) {
                    throw new InvalidProjectConfig("Mapin: \"routes\" in {$file} must be a list, like [{\"method\": \"POST\", \"uri\": \"/webhook\", \"handler\": \"src/webhook.js#handleEvent\"}].");
                }
                foreach ($value as $i => $route) {
                    if (! is_array($route) || ! is_string($route['method'] ?? null) || ! is_string($route['uri'] ?? null)) {
                        throw new InvalidProjectConfig("Mapin: entry {$i} of \"routes\" in {$file} needs a \"method\" and a \"uri\", like {\"method\": \"POST\", \"uri\": \"/webhook\", \"handler\": \"src/webhook.js#handleEvent\"}.");
                    }
                }

                return $value;
            default:
                if ($value !== null && ! is_string($value)) {
                    throw new InvalidProjectConfig("Mapin: \"{$key}\" in {$file} must be a PHP memory size like \"1G\" or \"512M\", or null to leave PHP's limit alone.");
                }

                return $value;
        }
    }

    /** "." and "./src" name the same folders as "" and "src", which is how paths are read. */
    private static function path(string $path): string
    {
        $path = trim($path);
        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        return $path === '.' ? '' : rtrim($path, '/');
    }
}
