<?php

namespace App\Http\Middleware;

use App\Support\Book;
use Closure;
use Illuminate\Http\Request;

/** Sets the set of books for this request from the X-Book header (default: sales), and gives a new book its chart. */
class UseBook
{
    public function handle(Request $request, Closure $next)
    {
        $book = (string) ($request->header('X-Book') ?: $request->query('book', 'sales'));
        Book::set(isset(Book::BOOKS[$book]) ? $book : 'sales');

        try {
            return $next($request);
        } finally {
            Book::set('sales');
        }
    }
}
