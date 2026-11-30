<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A portal client's details (the kind of client, phone, organisation). */
class ClientProfile extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['email_updates' => 'boolean', 'marketing_consent' => 'boolean', 'popia_consent_at' => 'datetime'];
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function type(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ClientType::class, 'client_type', 'key');
    }
}
