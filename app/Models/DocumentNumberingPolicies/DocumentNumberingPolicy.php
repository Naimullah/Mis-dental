<?php

namespace App\Models\DocumentNumberingPolicies;

use App\Enums\DocumentType;
use App\Enums\NumberResetPeriod;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use Database\Factories\DocumentNumberingPolicies\DocumentNumberingPolicyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * How one kind of finance document is numbered in a clinic (no branch) or in one branch. Clinic, branch and document
 * type are set once; the format fields are editable; the active flag changes only through the service's named actions.
 * Rows are archived, never deleted. Editing a policy never renumbers documents already issued.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int|null $branch_id
 * @property DocumentType $document_type
 * @property string $prefix
 * @property bool $include_year
 * @property int $number_width
 * @property NumberResetPeriod $reset_period
 * @property bool $is_active
 */
#[Fillable(['prefix', 'include_year', 'number_width', 'reset_period'])]
class DocumentNumberingPolicy extends Model
{
    /** @use HasFactory<DocumentNumberingPolicyFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = ['is_active' => false];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'include_year' => 'boolean',
            'number_width' => 'integer',
            'is_active' => 'boolean',
            'document_type' => DocumentType::class,
            'reset_period' => NumberResetPeriod::class,
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'branch_id');
    }

    /**
     * Policies that apply at a branch: its own and the clinic-wide ones.
     *
     * @param  Builder<DocumentNumberingPolicy>  $query
     * @return Builder<DocumentNumberingPolicy>
     */
    public function scopeVisibleAt(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('document_numbering_policies.clinic_id', $clinicId)
            ->where(fn (Builder $scope) => $scope->whereNull('document_numbering_policies.branch_id')->orWhere('document_numbering_policies.branch_id', $branchId));
    }

    /** The number this policy prints for a counter value, for example INV-2026-000001. */
    public function format(int $sequence, ?int $year = null): string
    {
        $parts = [$this->prefix];
        if ($this->include_year) {
            $parts[] = (string) ($year ?? now()->year);
        }
        $parts[] = str_pad((string) $sequence, $this->number_width, '0', STR_PAD_LEFT);

        return implode('-', $parts);
    }
}
