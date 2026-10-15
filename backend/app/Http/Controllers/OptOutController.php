<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Setting;
use App\Services\ClientBook;
use Illuminate\Http\Request;

/** Public page behind the "Unsubscribe / opt out" link in marketing emails (POPIA s69). */
class OptOutController extends Controller
{
    public function show(string $token)
    {
        $client = Client::where('optout_token', $token)->first();

        return view('optout', ['client' => $client, 'done' => (bool) $client?->opted_out_at, 'test' => $token === 'test', 'company' => Setting::current()->company_name ?: 'Morena Properties']);
    }

    public function store(Request $request, string $token, ClientBook $book)
    {
        $client = Client::where('optout_token', $token)->first();
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
        if ($client) {
            $book->optOut($client, $reason);
        }

        return view('optout', ['client' => $client, 'done' => true, 'test' => $token === 'test', 'company' => Setting::current()->company_name ?: 'Morena Properties']);
    }
}
