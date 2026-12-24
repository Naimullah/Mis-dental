<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicContactType;
use App\Enums\ClinicStatus;
use App\Models\Branches\BranchContact;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicContact;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicContactService
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @param  array<string, mixed>  $data */
    public function save(User $actor, Clinic $clinic, ?int $id, array $data, ?ClinicBranch $branch = null): void
    {
        $this->authorize($actor, $branch);
        $type = ClinicContactType::from($data['contact_type']);
        $normalized = $this->normalize($type, $data['contact_value']);

        try {
            DB::transaction(function () use ($actor, $clinic, $branch, $id, $data, $type, $normalized): void {
                $owner = $this->lockOwner($clinic, $branch);
                /** @var ClinicContact $contact */
                $contact = $id === null ? $owner->contacts()->make() : $owner->contacts()->lockForUpdate()->findOrFail($id);
                if (! $contact->exists) {
                    $contact->clinic_id = $clinic->id;
                }
                $contact->contact_type = $type;
                $contact->contact_value = $data['contact_value'];
                $contact->normalized_value = $normalized;
                $contact->is_primary = (bool) ($data['is_primary'] ?? $contact->is_primary);
                $contact->is_public = (bool) ($data['is_public'] ?? $contact->is_public);

                if ($contact->exists && ! $contact->isDirty()) {
                    return;
                }
                if ($contact->is_primary) {
                    /** @var ClinicContact|null $previous */
                    $previous = $owner->contacts()->where('contact_type', $type->value)->where('is_primary', true)
                        ->when($contact->exists, fn ($query) => $query->whereKeyNot($contact->id))
                        ->lockForUpdate()->first();
                    if ($previous !== null) {
                        $previous->is_primary = false;
                        $this->persist($previous);
                        $this->record($actor, $previous, 'primary_changed');
                    }
                }

                $detailsChanged = $contact->isDirty(['contact_type', 'contact_value', 'normalized_value']);
                $primaryChanged = $contact->isDirty('is_primary');
                $visibilityChanged = $contact->isDirty('is_public');
                $this->persist($contact);

                if ($id === null || $detailsChanged) {
                    $this->record($actor, $contact, $id === null ? 'created' : 'updated');
                }
                if ($primaryChanged) {
                    $this->record($actor, $contact, 'primary_changed');
                }
                if ($visibilityChanged) {
                    $this->record($actor, $contact, 'visibility_changed');
                }
            });
        } catch (UniqueConstraintViolationException $exception) {
            $duplicates = ($branch ?? $clinic)->contacts()->where('contact_type', $type->value)->where('normalized_value', $normalized)
                ->when($id !== null, fn ($query) => $query->whereKeyNot($id))->exists();
            if (! $duplicates) {
                throw $exception;
            }

            throw ValidationException::withMessages(['contact_value' => $branch === null
                ? __('This clinic already has that contact.')
                : __('This branch already has that contact.')]);
        }
    }

    public function remove(User $actor, Clinic $clinic, int $id, ?ClinicBranch $branch = null): void
    {
        $this->authorize($actor, $branch);

        DB::transaction(function () use ($actor, $clinic, $branch, $id): void {
            /** @var ClinicContact $contact */
            $contact = $this->lockOwner($clinic, $branch)->contacts()->lockForUpdate()->findOrFail($id);
            if (! $contact->delete()) {
                throw new RuntimeException('The clinic contact removal was cancelled.');
            }
            $this->record($actor, $contact, 'removed');
        });
    }

    private function normalize(ClinicContactType $type, string $value): string
    {
        $normalized = match ($type) {
            ClinicContactType::Phone => $this->phone($value),
            ClinicContactType::Email => $this->email($value),
            ClinicContactType::Website => $this->website($value),
        };

        if ($normalized === null) {
            $message = match ($type) {
                ClinicContactType::Phone => __('Enter an international phone number starting with + and a country code.'),
                ClinicContactType::Email => __('Enter a valid email address.'),
                ClinicContactType::Website => __('Enter an HTTP or HTTPS website address without sign-in credentials.'),
            };
            throw ValidationException::withMessages(['contact_value' => $message]);
        }

        return $normalized;
    }

    private function email(string $value): ?string
    {
        if (! filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $at = strrpos($value, '@');
        if ($at === false) {
            return null;
        }

        return substr($value, 0, $at + 1).strtolower(substr($value, $at + 1));
    }

    private function phone(string $value): ?string
    {
        $number = str_replace([' ', '(', ')', '.', '-'], '', $value);

        return preg_match('/\A\+[1-9][0-9]{1,14}\z/', $number) ? $number : null;
    }

    private function website(string $value): ?string
    {
        $parts = parse_url($value);
        if (! filter_var($value, FILTER_VALIDATE_URL) || ! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        // Keep the port, path, query and fragment exactly as entered.
        $prefixLength = strlen($parts['scheme']) + 3 + strlen($parts['host']);

        return strtolower(substr($value, 0, $prefixLength)).substr($value, $prefixLength);
    }

    private function authorize(User $actor, ?ClinicBranch $branch): void
    {
        Gate::forUser($actor)->authorize($branch === null ? Permission::MANAGE_CLINIC_CONTACTS : Permission::MANAGE_BRANCH_CONTACTS);
    }

    private function lockOwner(Clinic $clinic, ?ClinicBranch $branch): Clinic|ClinicBranch
    {
        /** @var Clinic $clinic */
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }

        if ($branch === null) {
            return $clinic;
        }

        /** @var ClinicBranch $branch */
        $branch = $clinic->branches()->lockForUpdate()->findOrFail($branch->id);
        if ($branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed branch cannot be changed.')]);
        }

        return $branch;
    }

    private function persist(ClinicContact $contact): void
    {
        if (! $contact->save()) {
            throw new RuntimeException('The clinic contact write was cancelled.');
        }
    }

    private function record(User $actor, ClinicContact $contact, string $action): void
    {
        $scope = $contact instanceof BranchContact ? 'branch' : 'clinic';
        $this->audit->record($scope.'.contact_'.$action, $scope.'_contact', $contact->id, $actor, clinicId: $contact->clinic_id);
    }
}
