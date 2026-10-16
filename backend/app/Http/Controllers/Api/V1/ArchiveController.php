<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ArchiveBatch;
use App\Services\Archiver;
use App\Services\Mailer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * Delete anything into the Archive (admin only, with a reason), see every deletion, and restore it.
 * Finance records, clean-ups and finance resets also need "DELETE" typed and a one-time code emailed to the admin.
 */
class ArchiveController extends Controller
{
    /** type => [table, label column, finance (needs typed DELETE + emailed code)] */
    public const TYPES = [
        'deal' => ['deals', 'property_title', false], 'lead' => ['leads', 'name', false], 'listing' => ['listings', 'title', false], 'rental' => ['rentals', 'reference', false],
        'client' => ['clients', 'name', false], 'staff' => ['users', 'name', false], 'user' => ['users', 'name', false], 'task' => ['tasks', 'title', false],
        'appointment' => ['appointments', 'title', false], 'inspection' => ['inspections', 'reference', false], 'document' => ['documents', 'name', false],
        'template' => ['document_templates', 'name', false], 'contract' => ['contracts', 'type', false], 'campaign' => ['campaigns', 'subject', false],
        'course' => ['courses', 'title', false], 'certificate' => ['staff_certificates', 'title', false], 'upload_link' => ['client_upload_links', 'id', false],
        'invoice' => ['invoices', 'number', true], 'bill' => ['bills', 'number', true], 'payment' => ['payments', 'reference', true],
        'journal' => ['journal_entries', 'number', true], 'payroll_run' => ['payroll_runs', 'period', true], 'payslip' => ['payslips', 'id', true],
        'commission_payslip' => ['commission_payslips', 'number', true], 'bank_transaction' => ['bank_transactions', 'description', true],
        'contact' => ['contacts', 'name', true], 'budget' => ['budgets', 'id', true], 'recurring' => ['recurring_documents', 'id', true],
    ];

    /** Data clean-up (e.g. clearing demo data) — every row of these. */
    public const CLEANUP = [
        'listings' => 'Listings / properties', 'deals' => 'Deals (with their commission, stage dates, notes, documents, tasks and commission invoices)',
        'leads' => 'Leads', 'clients' => 'Client database', 'documents' => 'Documents (Records Hub and all linked documents)', 'inspections' => 'Inspections',
        'tasks' => 'Tasks', 'appointments' => 'Appointments / calendar', 'campaigns' => 'Mailings', 'client_upload_links' => 'Client upload links',
    ];

    /** Finance reset — transactions only; the chart of accounts, tax rates, tax tables and settings stay. */
    public const FINANCE = [
        'invoices' => 'Invoices (and their journals and receipts allocations)', 'bills' => 'Bills (and their journals)', 'payments' => 'Payments, receipts & expenses',
        'journal_entries' => 'All journal entries (every posting — the trial balance starts from zero)', 'bank_transactions' => 'Bank statement lines',
        'bank_reconciliations' => 'Bank reconciliations', 'payroll_runs' => 'Payroll runs and salary payslips', 'commission_payslips' => 'Commission payouts / payslips',
        'recurring_documents' => 'Recurring invoices & bills', 'budgets' => 'Budgets', 'contacts' => 'Customers & suppliers',
    ];

    private function ids(string $type, array $ids): array
    {
        if ($type === 'staff') { // a staff member is deleted with their login (the user)
            return DB::table('staff')->whereIn('id', $ids)->pluck('user_id')->all();
        }

        return $ids;
    }

    private function input(Request $request): array
    {
        $d = $request->validate(['type' => ['required', Rule::in(array_keys(self::TYPES))], 'ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer']]);
        [$table, $labelCol, $finance] = self::TYPES[$d['type']];
        $ids = $this->ids($d['type'], $d['ids']);
        abort_if(in_array($request->user()->id, in_array($d['type'], ['staff', 'user'], true) ? array_map('intval', $ids) : [], true), 422, 'You can\'t delete your own login.');
        $names = DB::table($table)->whereIn('id', $ids)->pluck($labelCol)->filter()->map(fn ($v) => (string) $v)->values();
        abort_if(DB::table($table)->whereIn('id', $ids)->count() === 0, 404, 'Nothing found to delete — it may already be deleted.');

        return [$d['type'], $table, $ids, $finance, $names];
    }

    /** POST /archive/preview {type, ids} — everything that would be deleted, before anyone confirms. */
    public function preview(Request $request)
    {
        [$type, $table, $ids, $finance, $names] = $this->input($request);
        $p = Archiver::make()->preview($table, $ids);

        return $p + ['type' => $type, 'names' => $names->take(20), 'secure' => $finance, 'warnings' => $this->warnings($type, $ids)];
    }

    /** POST /archive/delete {type, ids, reason, confirm?, code?} */
    public function delete(Request $request)
    {
        [$type, $table, $ids, $finance, $names] = $this->input($request);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']])['reason'];
        if ($finance) {
            $this->verify($request, 'delete:'.$type);
        }
        $label = ($finance && \App\Support\Book::current() !== 'sales' ? \App\Support\Book::label().' — ' : '').ucfirst(str_replace('_', ' ', $type)).': '.$names->take(3)->implode(', ').($names->count() > 3 ? ' +'.($names->count() - 3).' more' : '');
        $batch = Archiver::make()->delete($table, $ids, $label, $reason, $request->user(), 'record', $type);

        return $this->row($batch);
    }

    /** POST /archive/bulk-preview {kind: cleanup|finance_reset, targets[]} */
    public function bulkPreview(Request $request)
    {
        [$kind, $targets] = $this->bulkInput($request);

        return Archiver::make()->previewTables($targets) + ['kind' => $kind];
    }

    /** POST /archive/bulk {kind, targets[], reason, confirm, code} — always needs DELETE + emailed code. */
    public function bulk(Request $request)
    {
        [$kind, $targets] = $this->bulkInput($request);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']])['reason'];
        $this->verify($request, $kind);
        $labels = collect($targets)->map(fn ($t) => strtok((self::CLEANUP + self::FINANCE)[$t], ' ('));
        $batch = Archiver::make()->deleteTables($targets, ($kind === 'finance_reset' ? 'Finance reset ('.\App\Support\Book::label().'): ' :'Data clean-up: ').$labels->implode(', '), $reason, $request->user(), $kind);

        return $this->row($batch);
    }

    private function bulkInput(Request $request): array
    {
        $d = $request->validate(['kind' => ['required', Rule::in(['cleanup', 'finance_reset'])], 'targets' => ['required', 'array', 'min:1'], 'targets.*' => ['string']]);
        $allowed = $d['kind'] === 'cleanup' ? self::CLEANUP : self::FINANCE;
        abort_if(array_diff($d['targets'], array_keys($allowed)), 422, 'Unknown item to clear.');

        return [$d['kind'], array_values($d['targets'])];
    }

    /** POST /archive/code {purpose} — email a 6-digit code (10 minutes) to the signed-in admin. */
    public function sendCode(Request $request, Mailer $mailer)
    {
        $purpose = $request->validate(['purpose' => ['required', 'string', 'max:120']])['purpose'];
        $user = $request->user();
        $recent = DB::table('deletion_codes')->where('user_id', $user->id)->where('created_at', '>', now()->subMinute())->count();
        abort_if($recent >= 3, 429, 'Please wait a minute before asking for another code.');
        $code = (string) random_int(100000, 999999);
        DB::table('deletion_codes')->insert(['user_id' => $user->id, 'purpose' => $purpose, 'code_hash' => Hash::make($code), 'expires_at' => now()->addMinutes(10), 'created_at' => now()]);
        $log = $mailer->send($user->email, 'Your deletion code: '.$code,
            "Someone signed in as you asked to delete records in the CRM.\n\nYour one-time code is: ".$code."\n\nIt expires in 10 minutes. If this wasn't you, don't share the code and change your password.",
            null, null, null, ['heading' => 'Confirm deletion']);
        abort_if($log->status === 'failed', 502, 'The code could not be emailed: '.$log->error);

        return ['sent_to' => preg_replace('/(?<=.).(?=[^@]*@)/', '•', $user->email), 'expires_in_minutes' => 10];
    }

    /** Typed DELETE + a valid, unused code for this purpose. */
    private function verify(Request $request, string $purpose): void
    {
        $d = $request->validate(['confirm' => ['required', 'string'], 'code' => ['required', 'string', 'size:6']]);
        if ($d['confirm'] !== 'DELETE') {
            throw \Illuminate\Validation\ValidationException::withMessages(['confirm' => 'Type DELETE in capitals to confirm.']);
        }
        $row = DB::table('deletion_codes')->where('user_id', $request->user()->id)->where('purpose', $purpose)->whereNull('used_at')
            ->where('expires_at', '>', now())->latest('id')->first();
        if (! $row || $row->attempts >= 5) {
            throw \Illuminate\Validation\ValidationException::withMessages(['code' => 'The code has expired or was not requested — send a new one.']);
        }
        if (! Hash::check($d['code'], $row->code_hash)) {
            DB::table('deletion_codes')->where('id', $row->id)->increment('attempts');
            throw \Illuminate\Validation\ValidationException::withMessages(['code' => 'That code is not right.']);
        }
        DB::table('deletion_codes')->where('id', $row->id)->update(['used_at' => now()]);
    }

    private function warnings(string $type, array $ids): array
    {
        $w = [];
        if ($type === 'deal') {
            $closed = DB::table('deals')->whereIn('id', $ids)->where('status', 'closed')->count();
            $paid = DB::table('commission_payslips')->whereIn('deal_id', $ids)->count();
            if ($closed) {
                $w[] = $closed.' of these deals '.($closed === 1 ? 'is' : 'are').' closed (registered).';
            }
            if ($paid) {
                $w[] = 'Commission has been paid on '.($paid === 1 ? 'one payment' : $paid.' payments').' — the commission payslips and their journals are deleted too, so the books change.';
            }
        }
        if (in_array($type, ['invoice', 'bill', 'payment', 'journal', 'payroll_run'], true)) {
            $w[] = 'Posted amounts leave the books: the trial balance, P&L and balance sheet will no longer include them. Prefer Void / Reverse if this was a real transaction.';
        }

        return $w;
    }

    // ---- the Archive list ----------------------------------------------------------------------

    public function index(Request $request)
    {
        $q = ArchiveBatch::query()->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->input('kind')))
            ->when($request->input('status') === 'active', fn ($q) => $q->whereNull('restored_at'))
            ->when($request->input('status') === 'restored', fn ($q) => $q->whereNotNull('restored_at'))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('label', 'like', '%'.$request->input('search').'%')->orWhere('reason', 'like', '%'.$request->input('search').'%')))
            ->latest('deleted_at')->latest('id');

        return ['data' => $q->limit(300)->get()->map(fn ($b) => $this->row($b))];
    }

    public function show(ArchiveBatch $batch)
    {
        $first = $batch->items()->where('kind', 'row')->orderBy('position')->first();

        return $this->row($batch) + ['sample' => $batch->items()->where('kind', 'row')->where('table', $first?->table)->limit(50)->get()->map(fn ($i) => $i->data)];
    }

    public function restore(Request $request, ArchiveBatch $batch, Archiver $archiver)
    {
        return $this->row($archiver->restore($batch, $request->user()));
    }

    private function row(ArchiveBatch $b): array
    {
        return ['id' => $b->id, 'label' => $b->label, 'kind' => $b->kind, 'type' => $b->type, 'reason' => $b->reason, 'summary' => $b->summary ?? [],
            'item_count' => $b->item_count, 'deleted_by' => $b->deleted_by_name, 'deleted_at' => $b->deleted_at?->toIso8601String(), 'ip' => $b->ip,
            'restored_at' => $b->restored_at?->toIso8601String(), 'restored_by' => $b->restored_by_name];
    }
}
