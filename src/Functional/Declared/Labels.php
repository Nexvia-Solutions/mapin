<?php

declare(strict_types=1);

namespace Mapin\Functional\Declared;

use Illuminate\Contracts\Translation\Translator;
use Mapin\Functional\Translation\ContainerTranslations;
use Mapin\Functional\Translation\FileTranslations;
use Mapin\Functional\Translation\Translations;

/**
 * A declared label is often a translation key (`admin::app.menu.sales`). It is shown translated
 * in the build language (`functional.locale`, or the application's own) when the language files
 * have it, and as written when they do not.
 */
final class Labels
{
    public function __construct(private readonly Translations $translations) {}

    public static function make(?Translator $translator, string $root, ?string $locale): self
    {
        if ($translator !== null) {
            return new self(new ContainerTranslations($translator, $locale ?? $translator->getLocale()));
        }

        return new self(new FileTranslations($root, $locale ?? 'en', 'en'));
    }

    public function of(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        return $this->translations->get($raw) ?? $raw;
    }
}
