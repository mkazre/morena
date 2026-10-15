<?php

namespace App\Console\Commands;

use App\Services\ClientBook;
use Illuminate\Console\Command;

/** Sends queued group mailings in small batches (every minute) so shared hosting never times out or trips mail limits. */
class SendMailings extends Command
{
    protected $signature = 'morena:send-mailings {--limit=40}';

    protected $description = 'Send the next batch of queued client mailings';

    public function handle(ClientBook $book): int
    {
        $n = $book->sendBatch((int) $this->option('limit'));
        if ($n) {
            $this->info("Sent $n");
        }

        return self::SUCCESS;
    }
}
