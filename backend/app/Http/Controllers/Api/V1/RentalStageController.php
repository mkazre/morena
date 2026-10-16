<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\RentalStage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The rentals pipeline template: add, rename, recolour, reorder and remove stages, with their required documents. */
class RentalStageController extends Controller
{
    public function index()
    {
        return ['data' => RentalStage::ordered()->with('documentTemplates')->withCount('rentals')->get()->map(fn ($s) => $this->present($s))];
    }

    public function store(Request $request)
    {
        $d = $this->validated($request);
        $stage = RentalStage::create(['name' => $d['name'], 'color_hex' => $d['color_hex'] ?? '#2f6f4f', 'effect' => $d['effect'] ?? 'none',
            'position' => (RentalStage::max('position') ?? -1) + 1]);
        $stage->documentTemplates()->sync(RentalStage::templateIds($d['documents'] ?? []));

        return $this->present($stage->load('documentTemplates'));
    }

    public function update(Request $request, RentalStage $stage)
    {
        $d = $this->validated($request, true);
        $stage->update(collect($d)->only(['name', 'color_hex', 'effect'])->all());
        if (array_key_exists('documents', $d)) {
            $stage->documentTemplates()->sync(RentalStage::templateIds($d['documents'] ?? []));
        }

        return $this->present($stage->load('documentTemplates'));
    }

    public function destroy(RentalStage $stage)
    {
        abort_if($stage->rentals()->exists(), 422, 'Move the rentals in this stage to another stage before deleting it.');
        abort_if(RentalStage::count() <= 1, 422, 'The rentals pipeline needs at least one stage.');
        $stage->delete();

        return response()->noContent();
    }

    public function reorder(Request $request)
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer', 'exists:rental_stages,id']])['ids'];
        DB::transaction(fn () => collect(array_values($ids))->each(fn ($id, $pos) => RentalStage::whereKey($id)->update(['position' => $pos])));

        return $this->index();
    }

    /** Adds back any missing default stages (existing stages and rentals are kept). */
    public function reset()
    {
        RentalStage::seedDefaults();

        return $this->index();
    }

    private function validated(Request $request, bool $partial = false): array
    {
        return $request->validate([
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:100'],
            'color_hex' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'effect' => ['sometimes', Rule::in(['none', 'active', 'ended'])],
            'documents' => ['sometimes', 'array'], 'documents.*' => ['string', 'max:100'],
        ]);
    }

    private function present(RentalStage $s): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'position' => $s->position, 'color_hex' => $s->color_hex, 'effect' => $s->effect,
            'documents' => $s->documentTemplates->pluck('name')->values(), 'rentals_count' => $s->rentals_count ?? null];
    }
}
