<?php

namespace App\Models\Concerns;

use App\Models\Application;
use App\Models\ClientProfile;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Mackenzie Bonds: a user who signs in to the client portal (individual, estate agent, company, trust, …). */
trait PortalClient
{
    public function clientProfile(): HasOne
    {
        return $this->hasOne(ClientProfile::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function isPortalClient(): bool
    {
        return $this->hasRole('client');
    }
}
