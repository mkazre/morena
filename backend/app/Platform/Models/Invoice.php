<?php

namespace App\Platform\Models;

use Illuminate\Database\Eloquent\Model;

/** Our tax invoice to an agency (amounts in cents, incl. VAT). */
class Invoice extends Model
{
    protected $connection = 'central';

    protected $table = 'platform_invoices';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'period_start' => 'date', 'period_end' => 'date', 'due_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public static function nextNumber(): string
    {
        $last = (int) preg_replace('/\D/', '', (string) static::max('number'));

        return 'INV-'.str_pad((string) ($last + 1), 6, '0', STR_PAD_LEFT);
    }

    public function amount(): string
    {
        return number_format($this->total_cents / 100, 2, '.', '');
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'number' => $this->number, 'description' => $this->description, 'status' => $this->status,
            'total' => $this->total_cents / 100, 'vat' => $this->vat_cents / 100, 'lines' => $this->lines,
            'period_start' => $this->period_start?->toDateString(), 'period_end' => $this->period_end?->toDateString(),
            'due_at' => $this->due_at?->toIso8601String(), 'paid_at' => $this->paid_at?->toIso8601String(), 'created_at' => $this->created_at->toIso8601String()];
    }
}
