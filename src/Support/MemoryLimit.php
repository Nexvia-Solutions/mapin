<?php

declare(strict_types=1);

namespace Mapin\Support;

/**
 * Raises PHP's memory_limit for the current process when it is lower than what a build needs.
 *
 * A fresh Laravel app peaks around 490 MB during its first `mapin:build` (the framework under
 * vendor/ is indexed too), and PHP's stock CLI limit is 128M - php.ini-development, Homebrew and
 * the official Docker images all ship it - so the very first command a new user runs died with a
 * fatal error. Composer solves the same problem the same way: ask for more, never ask for less.
 *
 * It never lowers a limit and never touches an unlimited one. When the process runs inside a
 * container with a hard memory limit it also stays under half of it: the rest is shared with
 * whatever else lives in that container, and asking PHP for more than the container can give
 * turns a clean "memory exhausted" error into the kernel killing the whole container.
 */
final class MemoryLimit
{
    private const CONTAINER_SHARE = 0.5;

    /** cgroup v1 reports "no limit" as a number close to PHP_INT_MAX rather than a word. */
    private const UNLIMITED_ABOVE = 1 << 50;

    public function __construct(
        private readonly string $cgroupV2File = '/sys/fs/cgroup/memory.max',
        private readonly string $cgroupV1File = '/sys/fs/cgroup/memory/memory.limit_in_bytes',
    ) {}

    /** @return array{from: string, to: string}|null null when nothing changed */
    public function raiseTo(?string $target): ?array
    {
        if ($target === null) {
            return null;
        }

        $from = (string) ini_get('memory_limit');
        $wanted = self::bytes($target);
        $current = self::bytes($from);
        if ($wanted === null || $current === null) {
            return null;
        }

        $new = self::decide($current, $wanted, $this->containerLimit());
        if ($new === null || @ini_set('memory_limit', (string) $new) === false) {
            return null;
        }

        return ['from' => $from, 'to' => $new === -1 ? '-1' : intdiv($new, 1024 ** 2).'M'];
    }

    /** @return int|null the bytes to set, or null to leave the current limit alone */
    public static function decide(int $current, int $wanted, ?int $containerLimit): ?int
    {
        if ($current === -1) {
            return null;
        }

        $target = $wanted;
        if ($containerLimit !== null) {
            $cap = (int) floor($containerLimit * self::CONTAINER_SHARE);
            if ($target === -1 || $target > $cap) {
                $target = $cap;
            }
        }

        return $target === -1 || $target > $current ? $target : null;
    }

    /** PHP shorthand ("128M", "1G", "1024k", "512", "-1") to bytes; null when it is not one. */
    public static function bytes(string $value): ?int
    {
        if (preg_match('/^\s*(-?\d+)\s*([kmg])?\s*$/i', $value, $m) !== 1) {
            return null;
        }

        $number = (int) $m[1];
        if ($number < 0) {
            return -1;
        }

        return $number * match (strtolower($m[2] ?? '')) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };
    }

    /** The container's hard memory limit in bytes, or null when there is none to read. */
    public function containerLimit(): ?int
    {
        foreach ([$this->cgroupV2File, $this->cgroupV1File] as $file) {
            $raw = is_readable($file) ? @file_get_contents($file) : false;
            if ($raw === false || ! ctype_digit(trim($raw))) {
                continue;
            }

            $limit = (int) trim($raw);

            return $limit > 0 && $limit < self::UNLIMITED_ABOVE ? $limit : null;
        }

        return null;
    }
}
