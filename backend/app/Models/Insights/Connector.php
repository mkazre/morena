<?php

namespace App\Models\Insights;

/** A data source's settings (keys encrypted) and status. */
class Connector extends InsightModel
{
    protected $table = 'ins_connectors';

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'credentials' => 'encrypted:array', 'last_sync_at' => 'datetime'];
    }

    public static function for(string $key): self
    {
        return static::firstOrCreate(['key' => $key], ['enabled' => (config('insights.connectors.'.$key.'.tier') === 'free')]);
    }

    /** A credential value (pasted key, or the connector default). */
    public function cred(string $field): ?string
    {
        return ($this->credentials[$field] ?? null) ?: (config('insights.connectors.'.$this->key.'.defaults.'.$field) ?: null);
    }

    /** Free connectors work when enabled; paid ones also need every key filled in. */
    public function ready(): bool
    {
        if (! $this->enabled) {
            return false;
        }
        // Some sources need only a few of their fields (e.g. LOOM: one sign-in method of several).
        $fields = config('insights.connectors.'.$this->key.'.required') ?? array_keys(config('insights.connectors.'.$this->key.'.fields', []));
        if ($this->key === 'loom' && collect($fields)->every(fn ($f) => filled($this->cred($f)))) {
            return \App\Services\Insights\Loom::configured($this);
        }

        return collect($fields)->every(fn ($f) => filled($this->cred($f)));
    }

    public function mark(string $status, ?string $message = null, ?int $records = null): void
    {
        $this->forceFill(['last_sync_at' => now(), 'last_status' => $status, 'last_message' => $message ? mb_substr($message, 0, 500) : null]
            + ($records !== null ? ['records' => $records] : []))->save();
    }
}
