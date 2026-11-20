<?php

namespace App\Platform\Models;

use Illuminate\Database\Eloquent\Model;

/** One PayFast payment attempt: a checkout (customer pays on PayFast) or a charge on the saved card. */
class Payment extends Model
{
    protected $connection = 'central';

    protected $table = 'platform_payments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['raw' => 'array'];
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }
}
