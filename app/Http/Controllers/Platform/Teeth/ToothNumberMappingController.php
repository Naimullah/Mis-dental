<?php

namespace App\Http\Controllers\Platform\Teeth;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListToothMappingsRequest;
use App\Models\Teeth\Tooth;
use App\Models\Teeth\ToothNumberingSystem;
use App\Models\Teeth\ToothNumberMapping;
use App\Services\Teeth\ToothMappingQuery;
use App\Services\Teeth\ToothNumbering;
use Inertia\Inertia;
use Inertia\Response;

/** S03.04 tooth number mappings: a read-only chart of every tooth in each fully mapped system. */
class ToothNumberMappingController extends Controller
{
    public function index(ListToothMappingsRequest $request, ToothMappingQuery $query, ToothNumbering $numbering): Response
    {
        $filters = [
            'q' => $request->validated('q') ?? '',
            'dentition' => $request->validated('dentition') ?? '',
            'sort' => $request->validated('sort') ?? 'tooth_code',
            'direction' => $request->validated('direction') ?? 'asc',
            'per_page' => (int) ($request->validated('per_page') ?? 25),
        ];

        // Only systems that map every tooth get a column; FDI always comes first.
        $systems = ToothNumberingSystem::query()
            ->whereIn('code', $numbering->completeSystemCodes())
            ->get(['code', 'name', 'is_active'])
            ->sortBy(fn (ToothNumberingSystem $system): string => ($system->code === ToothNumbering::DEFAULT ? '0' : '1').$system->code)
            ->values();

        $teeth = $query->paginate($filters);
        $codes = ToothNumberMapping::query()
            ->whereIn('tooth_id', $teeth->getCollection()->modelKeys())
            ->get(['tooth_id', 'numbering_system_code', 'display_code'])
            ->groupBy('tooth_id');

        return Inertia::render('platform/master-data/tooth-number-mappings/index', [
            'mappings' => $teeth->through(fn (Tooth $tooth): array => [
                'id' => $tooth->id,
                'tooth_code' => $tooth->tooth_code,
                'tooth_name' => $tooth->tooth_name,
                'dentition_type' => $tooth->dentition_type,
                'codes' => ($codes->get($tooth->id) ?? collect())
                    ->pluck('display_code', 'numbering_system_code')->all(),
            ]),
            'filters' => $filters,
            'systems' => $systems->map(fn (ToothNumberingSystem $system): array => [
                'code' => $system->code,
                'name' => $system->name,
                'is_active' => $system->is_active,
            ]),
        ]);
    }
}
