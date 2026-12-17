<?php

namespace App\Services\Clinics;

use App\Models\Clinics\Clinic;
use App\Models\CrossBorderAccess\CrossBorderAccessApproval;
use App\Models\Users\UserBranchMembership;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

/** Server-side list of one clinic's cross-border approvals: search, sort, filters and pagination. */
class CrossBorderApprovalQuery
{
    public const SORTS = ['created_at', 'valid_from', 'valid_to', 'approval_status'];

    public const VALIDITIES = ['upcoming', 'current', 'expired'];

    public const PAGE_SIZES = [10, 20, 50, 100];

    public function filters(Request $request): array
    {
        $text = fn (string $key): string => is_string($request->query($key)) ? trim($request->query($key)) : '';
        $pick = fn (string $key, array $allowed, string $default): string => in_array($text($key), $allowed, true) ? $text($key) : $default;
        $country = fn (string $key): string => preg_match('/\A[A-Z]{2}\z/', $text($key)) ? $text($key) : '';
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => mb_substr($text('q'), 0, 120),
            'status' => $pick('status', CrossBorderAccessApproval::STATUSES, ''),
            'validity' => $pick('validity', self::VALIDITIES, ''),
            'source' => $country('source'),
            'destination' => $country('destination'),
            'sort' => $pick('sort', self::SORTS, 'created_at'),
            'dir' => $text('dir') === 'asc' ? 'asc' : 'desc',
            'per_page' => in_array($size, self::PAGE_SIZES, true) ? $size : 20,
        ];
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function paginate(Clinic $clinic, array $filters, int $viewerId): LengthAwarePaginator
    {
        $now = UserBranchMembership::stamp(now());
        $query = CrossBorderAccessApproval::query()
            ->where('clinic_id', $clinic->id)
            ->select('cross_border_access_approvals.*')
            ->selectRaw('(SELECT name FROM users WHERE users.id = cross_border_access_approvals.requested_by) AS requester_name')
            ->selectRaw('(SELECT name FROM users WHERE users.id = cross_border_access_approvals.approved_by) AS approver_name');

        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(LOWER(purpose) LIKE ? ESCAPE '!' OR LOWER(legal_basis_ref) LIKE ? ESCAPE '!')", [$term, $term]);
        }
        foreach (['status' => 'approval_status', 'source' => 'source_country_code', 'destination' => 'destination_country_code'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }
        match ($filters['validity']) {
            'upcoming' => $query->where('valid_from', '>', $now),
            'current' => $query->where('valid_from', '<=', $now)->where('valid_to', '>', $now),
            'expired' => $query->where('valid_to', '<=', $now),
            default => null,
        };

        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id', $filters['dir'])
            ->paginate($filters['per_page'])->appends($filters)
            ->through(fn (CrossBorderAccessApproval $row): array => [
                ...$row->only(['id', 'source_country_code', 'destination_country_code', 'purpose', 'legal_basis_ref',
                    'approval_status', 'requester_name', 'approver_name']),
                'valid_from' => $row->valid_from->utc()->format('Y-m-d H:i'),
                'valid_to' => $row->valid_to->utc()->format('Y-m-d H:i'),
                'is_expired' => ! $row->valid_to->greaterThan(now()),
                'is_own' => (int) $row->requested_by === $viewerId,
                'created_at' => $row->created_at->utc()->format('Y-m-d H:i'),
            ]);
    }
}
