<?php

namespace ReachFixture;

use ReachFixture\Concerns\ChecksLedgers;
use ReachFixture\Support\LedgerAccess;

class LedgerController
{
    use ChecksLedgers;

    public function index(): string
    {
        $this->authorizeLedgers();

        return 'ledgers';
    }

    public function export(): string
    {
        LedgerAccess::ensureExport();

        return 'export';
    }

    public function archive(): string
    {
        abort_unless($this->member()->hasLedgerAccess('ledgers'), 403);

        return 'archive';
    }

    public function audit(): string
    {
        $canAudit = $this->member()->mayAudit();

        return $canAudit ? 'full' : 'summary';
    }

    public function close(): string
    {
        if (! $this->member()->mayAudit()) {
            abort(403);
        }

        return 'closed';
    }

    public function reopen(): string
    {
        if ($denied = $this->reopenDenial()) {
            return $denied;
        }

        return 'reopened';
    }

    private function reopenDenial(): ?string
    {
        if (! $this->member()->hasRole('controller')) {
            return 'Ask a controller to reopen it.';
        }

        return null;
    }

    public function seal(): string
    {
        $member = $this->auditor();

        return 'sealed by '.$member->id;
    }

    private function auditor(): Member
    {
        if (! $this->member()->hasRole('auditor')) {
            abort(403);
        }

        return $this->member();
    }

    public function lock(): string
    {
        $this->ensureLocker();

        return 'locked';
    }

    private function ensureLocker(): void
    {
        if (! auth()->user()->can('ledgers.lock')) {
            abort(403);
        }
    }

    private function member(): Member
    {
        return auth()->user();
    }
}
