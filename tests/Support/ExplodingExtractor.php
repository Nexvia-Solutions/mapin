<?php

declare(strict_types=1);

namespace Mapin\Tests\Support;

use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Extract\Contracts\Extractor;
use Mapin\Extract\Contracts\Fragment;
use Mapin\Extract\Contracts\SourceFile;

/**
 * An extractor that dies on the first PHP file it is given, to stand in for a build that fails
 * part of the way through (the real ones are an exception from a plugin extractor, or PHP running
 * out of memory). Registered only through config('mapin.extractors') in a test's own environment.
 */
final class ExplodingExtractor implements Extractor
{
    public function supports(SourceFile $file): bool
    {
        return $file->lang === 'php';
    }

    public function requiresBoot(): bool
    {
        return false;
    }

    public function extract(SourceFile $file, ExtractionContext $ctx): Fragment
    {
        throw new \RuntimeException('exploded on '.$file->relativePath);
    }
}
