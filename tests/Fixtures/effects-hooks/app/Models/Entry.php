<?php

namespace HooksFixture\Models;

use HooksFixture\Concerns\Stamps;
use HooksFixture\Events\EntryRemoved;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Entry extends BaseRecord
{
    use Stamps;

    protected $fillable = ['account_id', 'amount', 'kind', 'note'];

    protected $dispatchesEvents = [
        'deleted' => EntryRemoved::class,
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($entry) {
            if ($entry->kind !== null) {
                return;
            }
            $entry->kind = 'manual';
        });

        static::created(function ($entry) {
            if ($entry->kind === 'fee') {
                return;
            }
            Account::whereKey($entry->account_id)->increment('balance', $entry->amount);
            // Through the relation: a call typed by the related model.
            $entry->account->stampLastEntry();
            // A sale pays a fee: another entry, whose own created hook is this one.
            if ($entry->kind === 'sale') {
                Entry::create(['account_id' => $entry->account_id, 'amount' => -1, 'kind' => 'fee']);
            }
        });

        static::deleting([self::class, 'beforeDelete']);
    }

    protected static function booted(): void
    {
        static::updated(function ($entry) {
            AuditTrail::create(['what' => 'entry.updated']);
        });
    }

    public static function beforeDelete(Entry $entry): void
    {
        AuditTrail::create(['what' => 'entry.deleting']);
    }
}
