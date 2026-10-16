<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A stage of the rentals pipeline (separate from the sales pipeline). Admins add, rename, reorder and remove stages. */
class RentalStage extends Model
{
    use Concerns\Audited;

    protected $guarded = ['id'];

    /**
     * Default rentals pipeline (South African letting & management practice: mandate, marketing, application,
     * vetting, lease, deposit, ingoing inspection, occupation, notice, outgoing inspection and deposit refund).
     * [name, colour, effect, required documents]
     */
    public const DEFAULTS = [
        ['Mandate & Listing', '#b9dcc8', 'none', ['Rental mandate', 'Landlord FICA (ID & proof of address)', 'Landlord banking details']],
        ['Viewings', '#9fcfb4', 'none', []],
        ['Application Received', '#7fbf9c', 'none', ['Rental application form', 'Tenant ID copy', 'Tenant payslips (3 months)', 'Tenant bank statements (3 months)']],
        ['Screening & Vetting', '#5fae84', 'none', ['Credit & TPN check report']],
        ['Approved', '#3f9a6c', 'none', ['Landlord approval of tenant']],
        ['Lease Signed', '#2f855a', 'none', ['Signed lease agreement']],
        ['Deposit & First Rent Paid', '#276f4b', 'none', ['Proof of deposit & first rent']],
        ['Ingoing Inspection', '#1f5c3d', 'none', ['Ingoing inspection report']],
        ['Lease Active (Occupation)', '#174a31', 'active', []],
        ['Notice / Renewal', '#a36b1f', 'none', ['Notice or renewal letter']],
        ['Moved Out & Deposit Refunded', '#5a5550', 'ended', ['Outgoing inspection report', 'Deposit refund statement']],
    ];

    protected function casts(): array
    {
        return [];
    }

    public function rentals(): HasMany
    {
        return $this->hasMany(Rental::class);
    }

    public function documentTemplates(): BelongsToMany
    {
        return $this->belongsToMany(DocumentTemplate::class, 'rental_stage_documents');
    }

    public static function ordered()
    {
        return static::query()->orderBy('position');
    }

    /** Creates the default stages (and their rental document templates) where missing. */
    public static function seedDefaults(): void
    {
        foreach (self::DEFAULTS as $pos => [$name, $color, $effect, $docs]) {
            $stage = static::firstOrCreate(['name' => $name], ['position' => $pos, 'color_hex' => $color, 'effect' => $effect]);
            $stage->documentTemplates()->syncWithoutDetaching(self::templateIds($docs));
        }
    }

    public static function templateIds(array $names): array
    {
        return collect($names)->filter()->map(fn ($n) => DocumentTemplate::firstOrCreate(['name' => trim($n)], ['used_for' => 'Rentals', 'group' => 'rentals'])->id)->all();
    }

    public function auditLabel(): string
    {
        return 'Rentals pipeline stage '.$this->name;
    }
}
