<?php

declare(strict_types=1);

namespace Mapin\Functional\Surface;

/**
 * Text that was written as Blade, carried between the masker and the extractor with its dynamic
 * parts marked instead of evaluated. A mark is `\x02kind:payload\x03`, two control characters no
 * template contains: `t` a translation key, `v` a runtime value (payload: the variable's name),
 * `route` and `url` the target of a link or form.
 */
final class Text
{
    public const OPEN = "\x02";

    public const CLOSE = "\x03";

    public static function translation(string $key): string
    {
        return self::OPEN.'t:'.$key.self::CLOSE;
    }

    public static function variable(string $name): string
    {
        return self::OPEN.'v:'.$name.self::CLOSE;
    }

    public static function route(string $name): string
    {
        return self::OPEN.'route:'.$name.self::CLOSE;
    }

    public static function url(string $path): string
    {
        return self::OPEN.'url:'.$path.self::CLOSE;
    }

    /** True when the key reads like `group.key` or `ns::group.key`, as opposed to a phrase used as its own key. */
    public static function looksLikeKey(string $key): bool
    {
        return preg_match('/^[\w-]+(?:::[\w-]+)?(?:\.[\w-]+)+$/', $key) === 1;
    }

    /**
     * Turns marked text into what a person reads.
     *
     * `text` has every translation key looked up with `$translate` (a key it cannot find stays as
     * the key) and every runtime value written `{name}`. `i18n` is the same text with each key kept
     * as `{{t:key}}`, so it can be rendered again in another language; it is null when the text
     * holds no key. `keys` lists the keys met and `missing` the ones that look like keys and were
     * not found.
     *
     * @param  ?\Closure(string):?string  $translate
     * @return array{text: string, i18n: ?string, keys: string[], missing: string[]}
     */
    public static function render(string $raw, ?\Closure $translate): array
    {
        $keys = [];
        $missing = [];
        $text = (string) preg_replace_callback('/\x02(t|v|route|url):(.*?)\x03/s', static function (array $m) use ($translate, &$keys, &$missing): string {
            switch ($m[1]) {
                case 't':
                    $keys[] = $m[2];
                    $found = $translate !== null ? $translate($m[2]) : null;
                    if ($found === null && self::looksLikeKey($m[2])) {
                        $missing[] = $m[2];
                    }

                    return $found ?? $m[2];
                case 'v':
                    return '{'.$m[2].'}';
                default:
                    return '';
            }
        }, $raw);

        $i18n = null;
        if ($keys !== []) {
            $i18n = self::clean((string) preg_replace_callback('/\x02(t|v|route|url):(.*?)\x03/s', static fn (array $m): string => match ($m[1]) {
                't' => '{{t:'.$m[2].'}}',
                'v' => '{'.$m[2].'}',
                default => '',
            }, $raw));
        }

        return ['text' => self::clean($text), 'i18n' => $i18n, 'keys' => $keys, 'missing' => $missing];
    }

    /** Re-renders an `i18n` template in another language. A key the translator cannot find stays as written. */
    public static function renderTemplate(string $template, \Closure $translate): string
    {
        return self::clean((string) preg_replace_callback('/\{\{t:(.*?)\}\}/s', static fn (array $m): string => $translate($m[1]) ?? $m[1], $template));
    }

    public static function clean(string $text): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** True when the marked text has no content of its own at all (only marks, blanks or nothing). */
    public static function isBlank(string $raw): bool
    {
        return trim((string) preg_replace('/\x02.*?\x03/s', '', $raw)) === '' && ! str_contains($raw, self::OPEN.'t:');
    }
}
