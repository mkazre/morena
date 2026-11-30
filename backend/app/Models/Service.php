<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Something a client can apply for (pre-approval, bond application, credit check, …) with its form and documents. */
class Service extends Model
{
    use \App\Models\Concerns\Audited;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['client_types' => 'array', 'needs_credit_consent' => 'boolean', 'goes_to_banks' => 'boolean', 'active' => 'boolean', 'public' => 'boolean'];
    }

    public function fields(): HasMany
    {
        return $this->hasMany(ServiceField::class)->orderBy('position')->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ServiceDocument::class)->orderBy('position')->orderBy('id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public static function ordered()
    {
        return static::query()->orderBy('position')->orderBy('id');
    }

    /** Open to this kind of client? (no list = everyone) */
    public function allows(?string $clientType): bool
    {
        return ! $this->client_types || ! $clientType || in_array($clientType, $this->client_types, true);
    }

    public function auditLabel(): string
    {
        return 'Service '.$this->name;
    }
}
