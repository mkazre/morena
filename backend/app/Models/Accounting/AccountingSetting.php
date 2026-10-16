<?php

namespace App\Models\Accounting;

use App\Casts\DateOnly;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class AccountingSetting extends Model
{
    use \App\Models\Concerns\InBook;
    use \App\Models\Concerns\Audited;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['lock_date' => DateOnly::class, 'auto_invoice_on_deal_close' => 'boolean'];
    }

    public static function current(): self
    {
        // One row per set of books (the global scope picks the current book).
        $book = \App\Support\Book::current();
        $s = static::query()->firstOrCreate([], $book === 'sales' ? [] : ['invoice_prefix' => \App\Support\Book::prefix('INV-'), 'auto_invoice_on_deal_close' => false]);

        // A just-created row has no DB defaults loaded yet.
        return $s->wasRecentlyCreated ? $s->fresh() : $s;
    }

    /** First day of the financial year containing $date (SA default: 1 March). */
    public function yearStart(DateTimeInterface $date): CarbonImmutable
    {
        $d = CarbonImmutable::instance($date)->startOfDay();
        $start = $d->setDate($d->year, $this->financial_year_start_month, 1);

        return $start->greaterThan($d) ? $start->subYear() : $start;
    }
}
