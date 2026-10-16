<?php

namespace App\Models\Concerns;

use App\Support\Book;
use Illuminate\Database\Eloquent\Builder;

/** The record belongs to one set of books (see App\Support\Book) and is invisible from the others. */
trait InBook
{
    public static function bootInBook(): void
    {
        static::addGlobalScope('book', fn (Builder $q) => $q->where($q->getModel()->qualifyColumn('book'), Book::current()));
        static::creating(function ($m) {
            $m->book ??= Book::current();
        });
    }
}
