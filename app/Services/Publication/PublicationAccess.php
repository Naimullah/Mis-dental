<?php

namespace App\Services\Publication;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\DB;

/** Internal checks only. These methods do not authenticate a caller or expose content. */
final class PublicationAccess
{
    public function __construct(private BranchMembershipAccess $access) {}

    public function visible(int $clinic, int $website, string $locale, string $kind, int $id): bool
    {
        if (! in_array($kind, ['page', 'post', 'media'], true)) {
            return false;
        }
        $table = $kind === 'media' ? 'website_media' : "website_{$kind}s";
        $state = $kind === 'media' ? 'publication_status' : 'status';
        $now = now('UTC');

        return DB::table('clinic_websites as w')
            ->join('clinics as c', 'c.id', 'w.clinic_id')
            ->join('website_supported_locales as l', 'l.website_id', 'w.id')
            ->join('locales as lang', 'lang.code', 'l.locale_code')
            ->join("$table as d", 'd.website_id', 'w.id')
            ->join("website_{$kind}_translations as t", fn ($j) => $j->on("t.{$kind}_id", 'd.id')->on('t.locale_code', 'l.locale_code'))
            ->where(['c.id' => $clinic, 'c.status' => 'active', 'w.id' => $website, 'w.status' => 'published',
                'l.locale_code' => $locale, 'l.is_published' => true, 'lang.is_active' => true, 'd.id' => $id, "d.$state" => 'published'])
            ->where('w.published_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('w.branch_id')->orWhereExists(fn ($q) => $q->from('clinic_branches as b')
                ->whereColumn('b.clinic_id', 'w.clinic_id')->whereColumn('b.id', 'w.branch_id')->where('b.status', 'active')))
            ->when($kind === 'post', fn ($query) => $query->where('d.published_at', '<=', $now))->exists();
    }

    /** The identity must come from the authenticated portal session. */
    public function patientLinked(int $identity, int $clinic, int $patient): bool
    {
        return DB::table('patient_portal_accounts as a')
            ->join('portal_identities as i', 'i.id', 'a.portal_identity_id')
            ->join('clinics as c', 'c.id', 'a.clinic_id')
            ->join('patients as p', fn ($j) => $j->on('p.clinic_id', 'a.clinic_id')->on('p.id', 'a.patient_id'))
            ->where(['a.clinic_id' => $clinic, 'a.patient_id' => $patient, 'a.portal_identity_id' => $identity,
                'a.status' => 'active', 'i.status' => 'active', 'p.status' => 'active', 'c.status' => 'active'])->exists();
    }

    /** Recheck both the report grant and the source grant at download time. Unknown reports remain inaccessible. */
    public function appointmentExport(User $actor, ClinicBranch $branch, int $job): bool
    {
        $required = [Permission::VIEW_CLINIC_REPORTS, Permission::EXPORT_CLINIC_REPORTS, Permission::VIEW_APPOINTMENTS];
        if (array_diff($required, $this->access->permissions($actor, $branch))) {
            return false;
        }

        return DB::table('report_export_jobs')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id,
            'id' => $job, 'user_id' => $actor->id, 'status' => 'ready', 'report_code' => 'appointments'])
            ->where('expires_at', '>', now('UTC'))->whereNotNull('storage_key')->exists();
    }

    /** Consume inside the booking transaction so a failed booking rolls the claim back. */
    public function claimBooking(int $clinic, int $branch, int $appointment, string $purpose, string $token): bool
    {
        if (DB::transactionLevel() < 1 || $token === '' || $purpose === '') {
            return false;
        }
        $now = now('UTC');

        return DB::table('online_booking_public_tokens')->where(['clinic_id' => $clinic, 'branch_id' => $branch,
            'appointment_id' => $appointment, 'purpose' => $purpose, 'token_hash' => hash('sha256', $token)])
            ->whereNull('used_at')->where('expires_at', '>', $now)->update(['used_at' => $now]) === 1;
    }
}
