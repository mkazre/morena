<?php

namespace App\Support;

use Closure;

/**
 * Which set of books the accounting engine is working in. Every accounting record (chart, journals, invoices, bills,
 * payments, bank, budgets, settings) belongs to exactly one book and is only ever seen from that book:
 *  - sales:   Morena Properties (sales) — the main company books
 *  - rentals: the rentals agency's own books (letting & management fees, its own VAT, bank and expenses)
 *  - trust:   the rentals trust account (Property Practitioners Act s.54) — tenants' rent and deposits held for landlords
 * The page sends X-Book; anything else (deal automation, jobs, console) runs in the sales book unless it switches.
 */
class Book
{
    public const BOOKS = ['sales' => 'Sales books', 'rentals' => 'Rentals agency books', 'trust' => 'Rental trust account'];

    /** Number prefixes so documents from different books never look alike. */
    private const PREFIX = ['sales' => '', 'rentals' => 'R', 'trust' => 'T'];

    private static string $current = 'sales';

    public static function current(): string
    {
        return self::$current;
    }

    private static bool $ensuring = false;

    public static function set(string $book): void
    {
        abort_unless(isset(self::BOOKS[$book]), 422, 'Unknown set of books.');
        self::$current = $book;
        // A new set of books gets its chart of accounts and settings the first time it is used.
        if ($book !== 'sales' && ! self::$ensuring) {
            self::$ensuring = true;
            try {
                \Database\Seeders\ChartOfAccountsSeeder::ensureBook($book);
            } finally {
                self::$ensuring = false;
            }
        }
    }

    /** Run $fn in $book, then switch back. */
    public static function run(string $book, Closure $fn): mixed
    {
        $was = self::$current;
        self::set($book);
        try {
            return $fn();
        } finally {
            self::$current = $was;
        }
    }

    /** e.g. prefix('JE-') → "JE-" in sales, "RJE-" in rentals, "TJE-" in trust. */
    public static function prefix(string $base): string
    {
        return self::PREFIX[self::$current].$base;
    }

    public static function label(?string $book = null): string
    {
        return self::BOOKS[$book ?? self::$current];
    }
}
