<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PipelineStage extends Model
{
    use \App\Models\Concerns\Audited;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_default_seed' => 'boolean', 'client_visible' => 'boolean', 'notify_client' => 'boolean', 'sla_days' => 'integer'];
    }

    /** Mackenzie Bonds' bond process (the CRM process flow). [name, colour, required template names] */
    public const DEFAULTS = [
        ['New application', '#eddcb0', []],
        ['Intake captured', '#e2cb8c', []],
        ['FICA documents requested', '#d9bd6e', ['Certified copy of ID', 'Proof of residence']],
        ['FICA verified', '#c9a13b', []],
        ['Submitted to banks', '#a88420', []],
        ['Bank decision', '#9c7a1a', []],
        ['Loan amount approved', '#86660f', ['Bank grant / approval letter']],
        ['Grant accepted', '#6e520c', ['Signed grant acceptance']],
        ['Attorneys instructed', '#5c440a', []],
        ['Lodged at the Deeds Office', '#4a3708', []],
        ['Registered', '#3a2d08', ['Registration confirmation']],
    ];

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    public function documentTemplates(): BelongsToMany
    {
        return $this->belongsToMany(DocumentTemplate::class, 'pipeline_stage_documents');
    }

    public static function ordered()
    {
        return static::query()->orderBy('position');
    }

    public static function finalStage(): ?self
    {
        return static::ordered()->get()->last();
    }

    public function auditLabel(): string
    {
        return 'Pipeline stage '.$this->name;
    }
}
