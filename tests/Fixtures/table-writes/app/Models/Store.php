<?php

namespace TableWritesFixture\Models;

use Illuminate\Database\Eloquent\Model;

/** On the default connection, with five many-to-many relations. */
class Store extends Model
{
    /** The pivot by convention: `store_tag`. */
    public function tags()
    {
        return $this->belongsToMany(Tag::class);
    }

    /** Member is on `central`: the rows of this pivot are not on this model's connection. */
    public function members()
    {
        return $this->belongsToMany(Member::class, 'store_member');
    }

    /** Built into a variable, on a table only known when it runs. */
    public function labels()
    {
        $relation = $this->belongsToMany(Label::class, $this->labelTable());

        return $relation;
    }

    /** A pivot model: its table is the pivot. */
    public function groups()
    {
        return $this->belongsToMany(Group::class, StoreGroup::class);
    }

    /** On a table of a database chosen when it runs, named in a local variable. */
    public function stickers()
    {
        $table = config('shop.database').'.store_sticker';

        return $this->belongsToMany(Label::class, $table);
    }

    /** Reads the tags through the relation, for screens that never name it. */
    public function tagIds(): array
    {
        return $this->tags()->pluck('tags.id')->all();
    }

    private function labelTable(): string
    {
        return (string) config('shop.labels', 'label_store');
    }
}
