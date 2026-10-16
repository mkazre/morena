<?php

namespace App\Services;

use App\Models\ArchiveBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Deletes rows "into the archive": the record plus everything that depends on it (found from the database's foreign keys
 * and the app's polymorphic links), stored as exact copies so the whole set can be restored with the same IDs and links.
 * Rows that merely pointed at a deleted record (set null on delete) are recorded too, so restoring puts the link back.
 * Files on disk are never removed, so restored documents still open.
 */
class Archiver
{
    /** Polymorphic children: [table, type column, id column]. */
    private const MORPHS = [
        ['documents', 'linked_model_type', 'linked_model_id'],
        ['journal_entries', 'source_type', 'source_id'],
        ['payment_allocations', 'document_type', 'document_id'],
        ['tasks', 'related_type', 'related_id'],
        ['email_log', 'related_type', 'related_id'],
        ['personal_access_tokens', 'tokenable_type', 'tokenable_id'],
        ['model_has_roles', 'model_type', 'model_id'],
        ['model_has_permissions', 'model_type', 'model_id'],
    ];

    /**
     * Links that are "set null" in the database but where the dependent belongs to the record and goes with it
     * (deleting a deal deletes its commission invoice; deleting a property deletes its deals and inspections).
     */
    private const OWNED = [
        'deals' => ['invoices.deal_id', 'client_properties.deal_id'],
        'listings' => ['deals.listing_id', 'inspections.listing_id'],
        'commissions' => [],
    ];

    /** Never archived or followed: framework tables and the trails that must survive a delete. */
    private const SKIP = ['migrations', 'archive_batches', 'archive_items', 'deletion_codes', 'cache', 'cache_locks', 'jobs', 'job_batches',
        'failed_jobs', 'sessions', 'password_reset_tokens', 'audit_logs', 'login_events'];

    /** Friendly names for the "this will delete…" explanation. */
    public const LABELS = [
        'deals' => 'deals', 'commissions' => 'commission records', 'commission_payslips' => 'commission payslips', 'deal_stage_history' => 'pipeline stage dates',
        'deal_activity_log' => 'activity entries', 'deal_comments' => 'team notes', 'deal_commission_rules' => 'custom commission rules', 'documents' => 'documents',
        'document_versions' => 'document versions', 'document_access_log' => 'document access log entries', 'tasks' => 'tasks', 'task_updates' => 'task updates',
        'appointments' => 'appointments', 'invoices' => 'invoices', 'invoice_lines' => 'invoice lines', 'bills' => 'bills', 'bill_lines' => 'bill lines',
        'payments' => 'payments / receipts', 'payment_allocations' => 'payment allocations', 'journal_entries' => 'journal entries', 'journal_lines' => 'journal lines',
        'leads' => 'leads', 'listings' => 'listings / properties', 'clients' => 'clients', 'client_properties' => 'client property links', 'email_log' => 'emails sent',
        'inspections' => 'inspections', 'inspection_media' => 'inspection photos / videos', 'users' => 'user logins', 'staff' => 'staff records', 'contracts' => 'contracts',
        'leave_requests' => 'leave requests', 'leave_balances' => 'leave balances', 'payroll_runs' => 'payroll runs', 'payslips' => 'salary payslips',
        'payroll_profiles' => 'payroll profiles', 'bank_transactions' => 'bank statement lines', 'bank_reconciliations' => 'bank reconciliations',
        'contacts' => 'customers / suppliers', 'campaigns' => 'mailings', 'campaign_recipients' => 'mailing recipients', 'staff_certificates' => 'certificates',
        'certifications' => 'FFC / CPD records', 'course_completions' => 'course progress', 'lesson_completions' => 'lesson progress',
        'client_upload_links' => 'client upload links', 'client_upload_link_items' => 'upload link items', 'recurring_documents' => 'recurring invoices / bills',
        'budgets' => 'budget lines', 'personal_access_tokens' => 'app sign-ins', 'model_has_roles' => 'role assignments', 'app_notifications' => 'notifications',
        'onboarding_checklists' => 'onboarding checklists', 'onboarding_tasks' => 'onboarding steps', 'deal_documents' => 'deal documents',
    ];

    private ?array $children = null;

    private ?array $classes = null;

    /** @var array<int, array{table:string, id:?int, kind:string, data:array}> */
    private array $items = [];

    private array $seen = [];

    // ---- public API ----------------------------------------------------------------------------

    /** What deleting these rows would remove: [{table, label, count}] + total. Nothing is changed. */
    public function preview(string $table, array $ids): array
    {
        $this->collectFrom($table, $ids);

        return $this->summary();
    }

    /** Preview several whole tables (clean-up / reset). */
    public function previewTables(array $tables): array
    {
        foreach ($tables as $t) {
            $this->collectFrom($t, DB::table($t)->when(Schema::hasColumn($t, 'book'), fn ($q) => $q->where('book', \App\Support\Book::current()))->pluck('id')->all());
        }

        return $this->summary();
    }

    public function delete(string $table, array $ids, string $label, string $reason, ?User $by, string $kind = 'record', ?string $type = null): ArchiveBatch
    {
        $this->collectFrom($table, $ids);

        return $this->commit($label, $reason, $by, $kind, $type);
    }

    public function deleteTables(array $tables, string $label, string $reason, ?User $by, string $kind): ArchiveBatch
    {
        foreach ($tables as $t) {
            $this->collectFrom($t, DB::table($t)->when(Schema::hasColumn($t, 'book'), fn ($q) => $q->where('book', \App\Support\Book::current()))->pluck('id')->all());
        }

        return $this->commit($label, $reason, $by, $kind, null);
    }

    /** Put a whole batch back exactly as it was. */
    public function restore(ArchiveBatch $batch, ?User $by): ArchiveBatch
    {
        if ($batch->restored_at) {
            abort(422, 'This was already restored on '.$batch->restored_at->format('j M Y H:i').'.');
        }
        $items = $batch->items()->orderBy('position')->get();
        $clash = $items->where('kind', 'row')->whereNotNull('record_id')->first(fn ($i) => Schema::hasColumn($i->table, 'id') && DB::table($i->table)->where('id', $i->record_id)->exists());
        if ($clash) {
            abort(409, 'Can\'t restore: '.(self::LABELS[$clash->table] ?? $clash->table).' #'.$clash->record_id.' already exists again (it was re-created after this delete).');
        }

        DB::transaction(function () use ($items, $batch, $by) {
            foreach ($items->where('kind', 'row') as $item) {
                DB::table($item->table)->insert($item->data);
            }
            foreach ($items->where('kind', 'link') as $item) {
                DB::table($item->table)->where('id', $item->record_id)->whereNull($item->data['column'])->update([$item->data['column'] => $item->data['value']]);
            }
            $batch->update(['restored_at' => now(), 'restored_by' => $by?->id, 'restored_by_name' => $by?->name]);
        });

        return $batch->fresh();
    }

    // ---- collecting ----------------------------------------------------------------------------

    private function collectFrom(string $table, array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (! $ids || in_array($table, self::SKIP, true)) {
            return;
        }
        $ids = array_values(array_filter($ids, fn ($id) => ! isset($this->seen[$table][$id])));
        if (! $ids) {
            return;
        }
        foreach ($ids as $id) {
            $this->seen[$table][$id] = true;
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table($table)->whereIn('id', $chunk)->get() as $row) {
                $this->items[] = ['table' => $table, 'id' => (int) $row->id, 'kind' => 'row', 'data' => (array) $row];
            }
            $this->collectChildren($table, $chunk);
        }
    }

    private function collectChildren(string $table, array $ids): void
    {
        foreach ($this->children()[$table] ?? [] as [$child, $column, $onDelete]) {
            $owned = in_array($child.'.'.$column, self::OWNED[$table] ?? [], true);
            $this->collectDependents($child, fn ($q) => $q->whereIn($column, $ids), $onDelete === 'set null' && ! $owned ? $column : null);
        }
        $class = $this->classForTable($table);
        if ($class) {
            foreach (self::MORPHS as [$child, $typeCol, $idCol]) {
                if (Schema::hasTable($child)) {
                    $this->collectDependents($child, fn ($q) => $q->where($typeCol, $class)->whereIn($idCol, $ids), null);
                }
            }
        }
    }

    /** Rows in $child that depend on the rows being deleted: archive them too, or (set-null FKs) remember the link. */
    private function collectDependents(string $child, \Closure $where, ?string $setNullColumn): void
    {
        if (in_array($child, self::SKIP, true)) {
            return;
        }
        $hasId = Schema::hasColumn($child, 'id');
        if ($setNullColumn) {
            if ($hasId) {
                foreach ($where(DB::table($child))->get(['id', $setNullColumn]) as $r) {
                    if (! isset($this->seen[$child][$r->id])) {
                        $this->items[] = ['table' => $child, 'id' => (int) $r->id, 'kind' => 'link', 'data' => ['column' => $setNullColumn, 'value' => $r->{$setNullColumn}]];
                    }
                }
            }

            return;
        }
        if ($hasId) {
            $this->collectFrom($child, $where(DB::table($child))->pluck('id')->all());

            return;
        }
        foreach ($where(DB::table($child))->get() as $row) { // pivot rows without an id (e.g. role assignments)
            $this->items[] = ['table' => $child, 'id' => null, 'kind' => 'row', 'data' => (array) $row];
        }
    }

    private function commit(string $label, string $reason, ?User $by, string $kind, ?string $type): ArchiveBatch
    {
        abort_if(! collect($this->items)->where('kind', 'row')->count(), 422, 'Nothing to delete.');
        // A row that is itself being deleted doesn't need its link restored separately.
        $items = collect($this->items)->reject(fn ($i) => $i['kind'] === 'link' && isset($this->seen[$i['table']][$i['id']]));
        // Parents before children (by foreign keys between the tables involved), so restore inserts in this order
        // and delete runs it backwards. Within a table, the order found is kept (self-references come parent-first).
        $rank = $this->tableOrder($items->pluck('table')->unique()->values()->all());
        $items = $items->map(fn ($i, $pos) => $i + ['pos' => $pos])
            ->sortBy(fn ($i) => [$i['kind'] === 'link' ? 1 : 0, $rank[$i['table']] ?? 999, $i['pos']])->values();
        $summary = $this->summary();

        return DB::transaction(function () use ($items, $label, $reason, $by, $kind, $type, $summary) {
            $batch = ArchiveBatch::create(['label' => Str::limit($label, 250), 'kind' => $kind, 'type' => $type, 'reason' => $reason,
                'summary' => $summary['tables'], 'item_count' => $summary['total'], 'deleted_by' => $by?->id, 'deleted_by_name' => $by?->name,
                'ip' => request()?->ip(), 'deleted_at' => now()]);
            foreach ($items->chunk(200) as $chunk) {
                DB::table('archive_items')->insert($chunk->map(fn ($i, $pos) => ['archive_batch_id' => $batch->id, 'position' => $pos, 'table' => $i['table'],
                    'record_id' => $i['id'], 'kind' => $i['kind'], 'data' => json_encode($i['data'])])->values()->all());
            }
            // Children first (reverse of the order they were found), so foreign keys never block.
            foreach ($items->reverse() as $i) {
                if ($i['kind'] !== 'row') {
                    continue;
                }
                if ($i['id'] !== null) {
                    DB::table($i['table'])->where('id', $i['id'])->delete();
                } else {
                    $q = DB::table($i['table']);
                    foreach ($i['data'] as $col => $val) {
                        $val === null ? $q->whereNull($col) : $q->where($col, $val);
                    }
                    $q->delete();
                }
            }

            return $batch;
        });
    }

    private function summary(): array
    {
        $rows = collect($this->items)->where('kind', 'row')->groupBy('table')->map(fn ($g, $t) => ['table' => $t, 'label' => self::LABELS[$t] ?? str_replace('_', ' ', $t), 'count' => $g->count()]);
        $first = $this->items[0]['table'] ?? null;

        return ['tables' => $rows->sortBy(fn ($r) => $r['table'] === $first ? '' : $r['label'])->values()->all(), 'total' => $rows->sum('count'),
            'links' => collect($this->items)->where('kind', 'link')->count()];
    }

    // ---- schema maps ---------------------------------------------------------------------------

    /** parent table => [[child table, column, on delete]] from the database's foreign keys. */
    private function children(): array
    {
        if ($this->children !== null) {
            return $this->children;
        }
        $map = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $t) {
            if (in_array($t, self::SKIP, true)) {
                continue;
            }
            foreach (Schema::getForeignKeys($t) as $fk) {
                if (count($fk['columns']) === 1 && ($fk['foreign_columns'][0] ?? 'id') === 'id') {
                    $map[$fk['foreign_table']][] = [$t, $fk['columns'][0], strtolower((string) $fk['on_delete'])];
                }
            }
        }

        return $this->children = $map;
    }

    /** Topological order of tables: a table comes after every table it has a foreign key to. */
    private function tableOrder(array $tables): array
    {
        $in = array_fill_keys($tables, 0);
        $edges = [];
        foreach ($tables as $parent) {
            foreach ($this->children()[$parent] ?? [] as [$child]) {
                if ($child !== $parent && isset($in[$child]) && ! isset($edges[$parent][$child])) {
                    $edges[$parent][$child] = true;
                    $in[$child]++;
                }
            }
        }
        $queue = array_keys(array_filter($in, fn ($n) => $n === 0));
        $order = [];
        while ($queue) {
            $t = array_shift($queue);
            $order[$t] = count($order);
            foreach (array_keys($edges[$t] ?? []) as $c) {
                if (--$in[$c] === 0) {
                    $queue[] = $c;
                }
            }
        }
        foreach ($tables as $t) { // cycles: keep the order found
            $order[$t] ??= count($order);
        }

        return $order;
    }

    private function classForTable(string $table): ?string
    {
        if ($this->classes === null) {
            $this->classes = [];
            foreach (File::allFiles(app_path('Models')) as $file) {
                $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
                if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                    $this->classes[(new $class)->getTable()] ??= $class;
                }
            }
        }

        return $this->classes[$table] ?? null;
    }

    public static function make(): self
    {
        return new self;
    }

    /** For the older per-record DELETE endpoints (used by the mobile app): admin only, archived, reason optional. */
    public static function deleteOne(\Illuminate\Http\Request $request, string $type, string $table, int $id, string $label): ArchiveBatch
    {
        abort_unless($request->user()->hasRole('admin'), 403, 'Only an administrator can delete — it goes to the Archive and can be restored.');
        $reason = trim((string) $request->input('reason')) ?: 'Deleted by '.$request->user()->name.($request->bearerToken() ? ' in the mobile app' : '');

        return self::make()->delete($table, [$id], ucfirst($type).': '.$label, $reason, $request->user(), 'record', $type);
    }

    public function items(): Collection
    {
        return collect($this->items);
    }
}
