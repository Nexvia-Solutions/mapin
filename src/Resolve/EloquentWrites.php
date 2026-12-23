<?php

declare(strict_types=1);

namespace Mapin\Resolve;

/**
 * What a write does to Eloquent's model events (SPEC.md section 4.8), read from Laravel's own code
 * (`Illuminate\Database\Eloquent\Model`, `Builder`, `SoftDeletes`, `Relations\HasOneOrMany`):
 *
 * - On one model (`$order->save()`, `$order->increment()`), the write fires the model's events:
 *   `save()` and `update()` fire saving, creating or updating, created or updated, and saved;
 *   `increment()` and `decrement()` fire only updating and updated (`incrementOrDecrement()`);
 *   `delete()` fires deleting and deleted, `forceDelete()` adds forceDeleting and forceDeleted,
 *   `restore()` fires restoring, the save events and restored.
 * - Through a query (`Order::where()->update()`, a builder variable, a relation's `update()` or
 *   `delete()`, which a relation hands to its query), `Builder` writes the rows and fires nothing.
 * - On the model class (`Order::increment()`, `Order::insert()`), Eloquent makes an empty model and
 *   hands the call to a query: nothing fires, except `destroy()`, which loads each model and deletes
 *   it, and the `create()` family.
 * - The `create()` family makes a model and saves it, from wherever it is called: a model, the class,
 *   a query or a relation.
 * - A `...Quietly()` write, and anything inside `Model::withoutEvents()`, fires nothing.
 *
 * A pivot write, `associate()` and `dissociate()` fire no event of either model. A collection has no
 * write of its own: `push()` on one adds an item (Laravel's `Collection::push()`), and no other write
 * method exists on an Eloquent collection, so a write named on one is no write.
 */
final class EloquentWrites
{
    /** Eloquent and query-builder methods that write, lowercase. */
    public const WRITES = [
        'create', 'createmany', 'createquietly', 'createmanyquietly', 'forcecreate', 'forcecreatequietly', 'forcecreatemany', 'createorfirst',
        'save', 'savequietly', 'saveorfail', 'savemany', 'savemanyquietly', 'push', 'pushquietly',
        'update', 'updatequietly', 'updateorfail', 'updateorcreate', 'firstorcreate', 'upsert', 'insert', 'insertgetid', 'insertorignore',
        'delete', 'deletequietly', 'deleteorfail', 'destroy', 'forcedelete', 'forcedeletequietly', 'forcedestroy', 'restore', 'restorequietly',
        'increment', 'decrement', 'incrementquietly', 'decrementquietly', 'incrementeach', 'decrementeach', 'incrementeachquietly', 'decrementeachquietly', 'touch', 'touchquietly', 'truncate',
        'attach', 'detach', 'sync', 'syncwithoutdetaching', 'syncwithpivotvalues', 'toggle', 'updateexistingpivot',
        'associate', 'dissociate',
    ];

    /** Writes on the rows that join two models, not on either of them. */
    public const PIVOT = ['attach', 'detach', 'sync', 'syncwithoutdetaching', 'syncwithpivotvalues', 'toggle', 'updateexistingpivot'];

    /** The model events a hook or an observer method can be registered for, as Laravel names them. */
    public const EVENTS = ['creating', 'created', 'updating', 'updated', 'saving', 'saved', 'deleting', 'deleted', 'restoring', 'restored', 'forceDeleting', 'forceDeleted'];

    /** Writes that make a model and save it, wherever they are called from. */
    private const CREATES = ['create', 'createmany', 'forcecreate', 'forcecreatemany', 'createorfirst', 'firstorcreate', 'updateorcreate'];

    /** Writes a relation does on a model it makes or is given, firing its events. */
    private const RELATION_SAVES = ['save', 'savemany'];

    private const SAVE = ['saving', 'creating', 'created', 'updating', 'updated', 'saved'];

    private const UPDATE = ['saving', 'updating', 'updated', 'saved'];

    private const CREATE = ['saving', 'creating', 'created', 'saved'];

    private const DELETE = ['deleting', 'deleted'];

    /** How the receiver of a call was typed, for a write: one model, a query, the class, a relation or a collection (no write). */
    public const VIA_INSTANCE = 'instance';

    public const VIA_BUILDER = 'builder';

    public const VIA_STATIC = 'static';

    public const VIA_RELATION = 'relation';

    public const VIA_COLLECTION = 'collection';

    public static function isWrite(string $member): bool
    {
        return in_array(strtolower($member), self::WRITES, true);
    }

    public static function isPivot(string $member): bool
    {
        return in_array(strtolower($member), self::PIVOT, true);
    }

    /** The event a static call registers a hook for (`static::created(...)`), or null when the method is no model event. */
    public static function hookEvent(string $method): ?string
    {
        foreach (self::EVENTS as $event) {
            if (strcasecmp($event, $method) === 0) {
                return $event;
            }
        }

        return null;
    }

    /** Whether a write called this way writes through a query, where Eloquent fires no model event. */
    public static function throughQuery(string $write, string $via): bool
    {
        $write = strtolower($write);
        if (in_array($write, self::CREATES, true) || in_array($write, self::PIVOT, true) || in_array($write, ['associate', 'dissociate'], true)) {
            return false;
        }

        return match ($via) {
            self::VIA_BUILDER, self::VIA_COLLECTION => true,
            self::VIA_RELATION => ! in_array($write, self::RELATION_SAVES, true) && ! str_ends_with($write, 'quietly'),
            self::VIA_STATIC => ! in_array($write, ['destroy', 'forcedestroy'], true) && ! str_ends_with($write, 'quietly'),
            default => false,
        };
    }

    /**
     * The model events a write fires when it does not go through a query, in the order Laravel fires
     * them; none for a quiet write, a pivot write or `associate()`.
     *
     * @return string[]
     */
    public static function events(string $write): array
    {
        $write = strtolower($write);

        return match (true) {
            str_ends_with($write, 'quietly') => [],
            in_array($write, self::CREATES, true) => $write === 'updateorcreate' ? self::SAVE : self::CREATE,
            in_array($write, ['save', 'saveorfail', 'savemany', 'push'], true) => self::SAVE,
            in_array($write, ['update', 'updateorfail', 'touch'], true) => self::UPDATE,
            in_array($write, ['increment', 'decrement', 'incrementeach', 'decrementeach'], true) => ['updating', 'updated'],
            in_array($write, ['delete', 'deleteorfail', 'destroy'], true) => self::DELETE,
            in_array($write, ['forcedelete', 'forcedestroy'], true) => ['forceDeleting', ...self::DELETE, 'forceDeleted'],
            $write === 'restore' => ['restoring', ...self::UPDATE, 'restored'],
            default => [],
        };
    }
}
