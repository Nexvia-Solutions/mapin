<?php

namespace TableWritesFixture\Models;

/** Both ends on `central`, from their parent. */
class Club extends CentralModel
{
    public function perks()
    {
        return $this->belongsToMany(Perk::class, 'club_perk');
    }
}
