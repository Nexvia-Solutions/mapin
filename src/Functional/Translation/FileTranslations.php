<?php

declare(strict_types=1);

namespace Mapin\Functional\Translation;

use Illuminate\Support\Arr;

/**
 * Reads `lang/<locale>/<group>.php` and `lang/<locale>.json` straight from disk, for a build with
 * no booted application. It knows no package namespace: a key like `admin::app.x` is never found.
 */
final class FileTranslations implements Translations
{
    /** @var array<string, array<string,mixed>> */
    private array $cache = [];

    public function __construct(private readonly string $root, private readonly string $locale, private readonly ?string $fallback = null) {}

    public function locale(): string
    {
        return $this->locale;
    }

    public function get(string $key, ?string $locale = null): ?string
    {
        foreach (array_unique(array_filter([$locale ?? $this->locale, $this->fallback])) as $candidate) {
            $found = $this->lookup($key, $candidate);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function lookup(string $key, string $locale): ?string
    {
        $json = $this->json($locale);
        if (isset($json[$key]) && is_string($json[$key])) {
            return $json[$key];
        }
        if (str_contains($key, '::') || ! str_contains($key, '.')) {
            return null;
        }
        [$group, $item] = explode('.', $key, 2);
        $value = Arr::get($this->group($locale, $group), $item);

        return is_string($value) ? $value : null;
    }

    /** @return array<string,mixed> */
    private function json(string $locale): array
    {
        return $this->cache["json:{$locale}"] ??= $this->readJson($locale);
    }

    /** @return array<string,mixed> */
    private function readJson(string $locale): array
    {
        foreach (['lang', 'resources/lang'] as $dir) {
            $path = "{$this->root}/{$dir}/{$locale}.json";
            if (is_file($path)) {
                $data = json_decode((string) file_get_contents($path), true);

                return is_array($data) ? $data : [];
            }
        }

        return [];
    }

    /** @return array<string,mixed> */
    private function group(string $locale, string $group): array
    {
        return $this->cache["{$locale}/{$group}"] ??= $this->readGroup($locale, $group);
    }

    /** @return array<string,mixed> */
    private function readGroup(string $locale, string $group): array
    {
        foreach (['lang', 'resources/lang'] as $dir) {
            $path = "{$this->root}/{$dir}/{$locale}/{$group}.php";
            if (is_file($path)) {
                $data = (static fn () => include $path)();

                return is_array($data) ? $data : [];
            }
        }

        return [];
    }
}
