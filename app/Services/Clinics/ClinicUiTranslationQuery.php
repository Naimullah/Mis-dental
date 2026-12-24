<?php

namespace App\Services\Clinics;

use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicUiTranslationOverride;
use App\Models\Users\User;
use App\Policies\ClinicUiTranslationOverridePolicy;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClinicUiTranslationQuery
{
    public function __construct(private readonly ClinicUiTranslationOverridePolicy $policy) {}

    /** @return array<string, mixed> */
    public function filters(Request $request): array
    {
        return $request->validate([
            'archived' => ['sometimes', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
            'locale' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'sort' => ['sometimes', Rule::in(['updated_at', 'translation_key'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['archived' => 0, 'q' => null, 'locale' => null, 'status' => null, 'sort' => 'updated_at', 'direction' => 'desc'];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, covariant array<string, mixed>>
     */
    public function paginate(User $actor, Clinic $clinic, array $filters): LengthAwarePaginator
    {
        $this->policy->authorize($actor, $clinic, 'view');
        $query = $clinic->uiTranslationOverrides()->getQuery();
        if ($filters['archived']) {
            $query->onlyTrashed();
        }
        if (filled($filters['q'])) {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(LOWER(translation_key) LIKE ? ESCAPE '!' OR LOWER(message_text) LIKE ? ESCAPE '!')", [$term, $term]);
        }
        if ($filters['locale'] !== null) {
            $query->where('locale_code', $filters['locale']);
        }
        if ($filters['status'] !== null) {
            $query->where('review_status', $filters['status']);
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id', $filters['direction'])->paginate(20)
            ->withQueryString()->through(fn (ClinicUiTranslationOverride $row): array => [
                ...$row->only(['id', 'locale_code', 'translation_key', 'message_text', 'review_status', 'updated_at']),
                'version' => $row->reviewVersion(),
            ]);
    }
}
