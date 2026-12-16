<?php

declare(strict_types=1);

namespace Mapin\Functional;

/**
 * Deduces a screen's title from the Blade source of its main view, in the order a person would
 * look: a `@section('title', '...')` (or the block form), a literal `<title>`, the first `<h1>`.
 * It reads the template text, not the compiled PHP: every one of those is written literally in the
 * source, and the compiled form would only add the cost of compiling a second time. A title with
 * dynamic parts (`{{ $order->number }}`) keeps its literal words and loses the dynamic ones; a
 * title with no literal words left is no title.
 */
final class TitleResolver
{
    /** @var string[] */
    private const SECTIONS = ['title', 'page_title', 'page-title', 'pageTitle'];

    public function resolve(string $blade): ?string
    {
        $sections = implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), self::SECTIONS));
        $candidates = [];

        // The inline form: the second argument is a string literal, possibly inside __() or trans().
        if (preg_match('/@section\(\s*([\'"])(?:'.$sections.')\1\s*,\s*(?:(?:__|trans)\(\s*)?([\'"])(.*?)(?<!\\\\)\2\s*\)?\s*\)/s', $blade, $m) === 1) {
            $candidates[] = $m[3];
        }
        if (preg_match('/@section\(\s*([\'"])(?:'.$sections.')\1\s*\)(.*?)@(?:endsection|stop|show|overwrite)/s', $blade, $m) === 1) {
            $candidates[] = $m[2];
        }
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $blade, $m) === 1) {
            $candidates[] = $m[1];
        }
        if (preg_match('/<h1[^>]*>(.*?)<\/h1>/is', $blade, $m) === 1) {
            $candidates[] = $m[1];
        }

        foreach ($candidates as $candidate) {
            $clean = $this->clean($candidate);
            // A PHP variable left inside a quoted literal ("Order #$order->number") is a runtime value.
            if ($clean !== null && ! str_contains($clean, '$') && ! $this->isTranslationKey($clean)) {
                return $clean;
            }
        }

        return null;
    }

    /**
     * `admin::app.catalog.create.title` is a translation key, not words a person reads. Resolving it against
     * the language files is a later step; until then it is no title, and the next candidate gets a turn.
     */
    private function isTranslationKey(string $text): bool
    {
        return preg_match('/^[\w-]+(?:::[\w-]+)?(?:\.[\w-]+)+$/', $text) === 1;
    }

    private function clean(string $text): ?string
    {
        // `{{ 'Literal' }}` and `{{ __('Literal') }}` are literal words written in code; anything else
        // inside an echo is a value that only exists at runtime.
        $text = (string) preg_replace_callback(
            '/\{\{\{?\s*(?:__\(\s*|trans\(\s*)?([\'"])(.*?)(?<!\\\\)\1\s*\)?\s*\}?\}\}/s',
            static fn (array $m): string => $m[2],
            $text,
        );
        $text = (string) preg_replace('/\{!!.*?!!\}|\{\{.*?\}\}|@[a-zA-Z]+(\([^)]*\))?/s', ' ', $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        // Punctuation left behind by a removed value ("Order # -") is not a title.
        $text = trim($text, " \t-:|#·\u{2013}\u{2014}");

        return preg_match('/\p{L}/u', $text) === 1 ? $text : null;
    }
}
