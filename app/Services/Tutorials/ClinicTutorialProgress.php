<?php

namespace App\Services\Tutorials;

use App\Models\Tutorials\TutorialProgress;
use App\Models\Tutorials\TutorialStep;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Policies\TutorialProgressPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ClinicTutorialProgress
{
    public function __construct(private TutorialProgressPolicy $policy, private AuditTrail $audit) {}

    /** @return Builder<TutorialProgress> */
    public function listing(User $actor, bool $archived): Builder
    {
        $query = TutorialProgress::query()->where('clinic_id', $this->policy->authorize($actor, 'view'));

        return $archived ? $query->onlyTrashed() : $query;
    }

    /** Only current memberships in this tenant can qualify a target or supply a role. */
    private function members(int $clinic): Query
    {
        $now = UserBranchMembership::stamp(now());

        return DB::table('user_branch_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('clinic_branches as b', 'b.id', '=', 'm.branch_id')
            ->where('m.clinic_id', $clinic)->where('b.clinic_id', $clinic)
            ->where('u.scope', 'clinic')->where('u.is_active', true)
            ->whereNotIn('b.status', ['closed', 'suspended'])
            ->where('m.status', 'active')->where('m.starts_at', '<=', $now)
            ->where(fn (Query $q) => $q->whereNull('m.ends_at')->orWhere('m.ends_at', '>', $now));
    }

    /** @return array<string,mixed> */
    public function choices(User $actor): array
    {
        $clinic = $this->policy->authorize($actor, 'create');

        return [
            'members' => $this->members($clinic)->distinct()->orderBy('u.name')->orderBy('u.id')->get(['u.id', 'u.name']),
            'codes' => $this->steps()->orderBy('sort_order')->orderBy('step_code')->pluck('step_code'),
        ];
    }

    /** @return Builder<TutorialStep> */
    private function steps(): Builder
    {
        return TutorialStep::query()->where('is_active', true)->whereHas('translations', fn (Builder $q) =>
            $q->whereIn('locale_code', DB::table('locales')->where('is_active', true)->select('code')));
    }

    private function eligible(int $clinic, int $user, string $code): void
    {
        $members = $this->members($clinic)->where('m.user_id', $user);
        if (! (clone $members)->lockForUpdate()->first(['m.id'])) {
            throw ValidationException::withMessages(['user_id' => __('Choose a current clinic member.')]);
        }
        $step = $this->steps()->where('step_code', $code)->lockForUpdate()->first();
        if (! $step || ($step->applies_to_role !== '*' && ! $members
            ->join('user_branch_roles as r', 'r.membership_id', '=', 'm.id')
            ->join('roles', 'roles.id', '=', 'r.role_id')
            ->where('roles.scope', 'clinic')->where('roles.code', $step->applies_to_role)
            ->where(fn (Query $q) => $q->whereNull('roles.clinic_id')->orWhere('roles.clinic_id', $clinic))->exists())) {
            throw ValidationException::withMessages(['step_code' => __('Choose an active step for this member.')]);
        }
    }

    public function create(User $actor, int $user, string $code, bool $done): void
    {
        DB::transaction(function () use ($actor, $user, $code, $done): void {
            $clinic = $this->policy->authorize($actor, 'create');
            $this->eligible($clinic, $user, $code);
            $key = ['clinic_id' => $clinic, 'user_id' => $user, 'step_code' => $code];
            if (TutorialProgress::withTrashed()->where($key)->exists()) {
                throw ValidationException::withMessages(['step_code' => __('Progress already exists for this member and step.')]);
            }
            $row = TutorialProgress::create($key + ['completed_at' => $done ? now('UTC') : null]);
            $this->audit->record('tutorial_progress.created', 'tutorial_progress', $row->id, $actor, clinicId: $clinic);
        }, 3);
    }

    public function update(User $actor, int $id, bool $done): void
    {
        $this->change($actor, $id, 'update', $done);
    }

    public function archive(User $actor, int $id): void
    {
        $this->change($actor, $id, 'archive');
    }

    public function restore(User $actor, int $id): void
    {
        $this->change($actor, $id, 'restore');
    }

    private function change(User $actor, int $id, string $action, bool $done = false): void
    {
        DB::transaction(function () use ($actor, $id, $action, $done): void {
            $clinic = $this->policy->authorize($actor, $action);
            $row = $this->listing($actor, $action === 'restore')->lockForUpdate()->findOrFail($id);
            $this->eligible($clinic, $row->user_id, $row->step_code);
            if ($action === 'update') {
                if (($row->completed_at !== null) === $done) {
                    return;
                }
                $row->completed_at = $done ? now('UTC') : null;
                $row->saveOrFail();
                $event = $done ? 'completed' : 'cleared';
            } else {
                if (in_array($row->step_code, TutorialStep::PROTECTED_CODES, true)
                    || ($action === 'restore' && $this->listing($actor, false)
                        ->where('user_id', $row->user_id)->where('step_code', $row->step_code)->exists())) {
                    throw ValidationException::withMessages(['progress' => __('This progress record is protected or conflicts with another record.')]);
                }
                if ($action === 'archive') {
                    $row->deleteOrFail();
                    $event = 'archived';
                } else {
                    if (! $row->restore()) {
                        throw new \RuntimeException('Progress restore failed.');
                    }
                    $event = 'restored';
                }
            }
            $this->audit->record('tutorial_progress.'.$event, 'tutorial_progress', $id, $actor, clinicId: $clinic);
        }, 3);
    }
}
