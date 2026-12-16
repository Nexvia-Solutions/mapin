<?php

declare(strict_types=1);

namespace Mapin\Functional\Translation;

use Illuminate\Contracts\Translation\Translator;

/**
 * The booted application's own translator: it already knows package namespaces (`admin::app.x`),
 * JSON files and the fallback locale, and it only ever reads language files.
 */
final class ContainerTranslations implements Translations
{
    public function __construct(private readonly Translator $translator, private readonly string $locale) {}

    public function locale(): string
    {
        return $this->locale;
    }

    public function get(string $key, ?string $locale = null): ?string
    {
        try {
            $value = $this->translator->get($key, [], $locale ?? $this->locale);
        } catch (\Throwable) {
            return null;
        }

        return is_string($value) && $value !== $key ? $value : null;
    }
}
