<?php

declare(strict_types=1);

namespace Mapin\Graph;

/**
 * Builds the stable, public node keys described in SPEC.md section 3.1. Keys are the handle
 * every query is addressed by, so the format here must not change without a schema version bump.
 */
final class Key
{
    public static function file(string $relativePath): string
    {
        return 'file:'.$relativePath;
    }

    public static function classLike(string $fqcn): string
    {
        return 'class:'.ltrim($fqcn, '\\');
    }

    public static function anonymousClass(string $relativePath, int $line): string
    {
        return 'class:anonymous@'.$relativePath.':'.$line;
    }

    public static function method(string $fqcn, string $method): string
    {
        return 'method:'.ltrim($fqcn, '\\').'::'.$method;
    }

    public static function function_(string $name): string
    {
        return 'function:'.$name;
    }

    public static function external(string $fqcn): string
    {
        return 'external:'.ltrim($fqcn, '\\');
    }

    public static function route(string $method, string $uri): string
    {
        return 'route:'.strtoupper($method).' /'.ltrim($uri, '/');
    }

    public static function view(string $name): string
    {
        return 'view:'.$name;
    }

    public static function component(string $name): string
    {
        return 'component:'.$name;
    }

    public static function middleware(string $alias): string
    {
        return 'middleware:'.$alias;
    }

    public static function table(string $name): string
    {
        return 'table:'.$name;
    }

    public static function doc(string $relativePath): string
    {
        return 'doc:'.$relativePath;
    }

    /**
     * SPEC.md section 3.1's own key-format table shows this as `doc:path#anchor`, reusing the
     * `doc` prefix - a copy-paste artifact from the row above it, inconsistent with every other
     * type's own prefix convention and fixed here rather than carried forward as a real decision.
     */
    public static function section(string $relativePath, string $anchor): string
    {
        return 'section:'.$relativePath.'#'.$anchor;
    }

    /** Only ever created by the optional LLM layer (SPEC.md section 3.1) - $slug is GitHub-style slugified, same algorithm as a section's own anchor. */
    public static function concept(string $slug): string
    {
        return 'concept:'.$slug;
    }

    /** `$name` is the route's name, or `GET /uri` for an unnamed route (SPEC.md section 3.1). */
    public static function screen(string $name): string
    {
        return 'screen:'.$name;
    }

    /** `$slugPath` is the item's own slug and its ancestors', joined by `/`. */
    public static function menuItem(string $slugPath): string
    {
        return 'menu:'.$slugPath;
    }

    public static function module(string $slug): string
    {
        return 'module:'.$slug;
    }

    public static function permission(string $name): string
    {
        return 'permission:'.$name;
    }

    public static function role(string $name): string
    {
        return 'role:'.$name;
    }

    /** The node a check points at when its ability is computed at runtime and no literal can be read. */
    public const DYNAMIC_PERMISSION = 'permission:(dynamic)';

    /** `$screen` is the screen's own id (its key without the `screen:` prefix); `$ident` the field's name, or its id. */
    public static function field(string $screen, string $ident): string
    {
        return 'field:'.$screen.'#'.$ident;
    }

    /** `$ident` is the action's id, or its label slugged, or its kind and position. */
    public static function action(string $screen, string $ident): string
    {
        return 'action:'.$screen.'#'.$ident;
    }
}
