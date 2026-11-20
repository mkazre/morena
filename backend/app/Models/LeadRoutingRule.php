<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadRoutingRule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sources' => 'array', 'areas' => 'array', 'agent_ids' => 'array', 'active' => 'boolean'];
    }

    public function matches(Lead $lead): bool
    {
        if ($this->sources && ! in_array($lead->source, $this->sources, true)) {
            return false;
        }
        if ($this->areas) {
            $text = mb_strtolower(implode(' ', array_filter([$lead->interest_description, $lead->suburb ?? null])));
            if (! collect($this->areas)->contains(fn ($a) => $a !== '' && str_contains($text, mb_strtolower(trim($a))))) {
                return false;
            }
        }

        return true;
    }
}
