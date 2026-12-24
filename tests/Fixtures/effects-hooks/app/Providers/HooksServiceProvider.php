<?php

namespace HooksFixture\Providers;

use HooksFixture\Events\EntryRemoved;
use HooksFixture\Listeners\NotifyRemoval;
use HooksFixture\Models\Account;
use HooksFixture\Models\AuditTrail;
use HooksFixture\Models\BaseRecord;
use HooksFixture\Models\Entry;
use HooksFixture\Observers\EntryObserver;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;

class HooksServiceProvider extends EventServiceProvider
{
    protected $listen = [
        EntryRemoved::class => [NotifyRemoval::class],
    ];

    public function boot(): void
    {
        Entry::observe(EntryObserver::class);
        // By name: for Account only.
        Account::created(function ($account) {
            AuditTrail::create(['what' => 'account.created']);
        });
        // By name on the parent: for BaseRecord itself, not for Entry.
        BaseRecord::updated(function ($record) {
            AuditTrail::create(['what' => 'base.updated']);
        });
    }
}
