<?php

declare(strict_types=1);

namespace Mapin\Functional;

use Illuminate\Support\Str;

/** One way to turn a menu label or a module name into the lowercase, ASCII, hyphenated piece of a key. */
final class Slug
{
    public static function of(string $label): string
    {
        $slug = Str::slug(Str::ascii(trim($label)));

        return $slug !== '' ? $slug : 'item';
    }

    /** Lowercase, accent-free, whitespace-collapsed: what two spellings of the same label have in common. */
    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower(Str::ascii($text))));
    }
}
