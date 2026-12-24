<?php

namespace App\Services\Patients;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/**
 * Read a trusted, operator-maintained directory outside public storage.
 * Never derive a patient identity from a staff role or request parameters.
 */
final class VerifiedPatientPortalIdentity implements PatientPortalIdentity
{
    private function binding(User $actor, int $clinicId, int $patientId): ?array
    {
        $path = config('patient-portal.directory');
        if (! $actor->is_active || ! $actor->email_verified_at || ! is_string($path) || $path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $entries = json_decode((string) file_get_contents($path), true);
        if (! is_array($entries) || ! array_is_list($entries)) {
            return null;
        }
        $matches = array_filter($entries, fn ($entry) => is_array($entry)
            && ($entry['user_id'] ?? null) === $actor->id && ($entry['clinic_id'] ?? null) === $clinicId
            && ($entry['patient_id'] ?? null) === $patientId);
        if (count($matches) !== 1) {
            return null;
        }
        $entry = reset($matches);
        if (! is_int($entry['verified_at'] ?? null) || $entry['verified_at'] <= 0 || $entry['verified_at'] > now()->timestamp
            || ! is_int($entry['expires_at'] ?? null) || $entry['expires_at'] <= now()->timestamp
            || ($entry['revoked'] ?? true) !== false || ! is_bool($entry['guardian'] ?? null)
            || ! is_string($entry['relationship'] ?? null) || trim($entry['relationship']) === ''
            || ($entry['relationship'] === 'self') === $entry['guardian']
            || ! is_array($entry['permissions'] ?? null) || ! array_is_list($entry['permissions'])) {
            return null;
        }

        return $entry;
    }

    public function permissions(User $actor, int $clinicId, int $patientId): array
    {
        $grants = $this->binding($actor, $clinicId, $patientId)['permissions'] ?? [];

        return array_values(array_filter([Permission::VIEW_PATIENT_CONSENTS, Permission::CREATE_PATIENT_CONSENTS,
            Permission::UPDATE_PATIENT_CONSENTS, Permission::VOID_PATIENT_CONSENTS], fn ($code) => in_array($code, $grants, true)));
    }

    public function canSignAs(User $actor, int $clinicId, int $patientId, string $relationship, bool $guardian): bool
    {
        $entry = $this->binding($actor, $clinicId, $patientId);

        return $entry !== null && $entry['guardian'] === $guardian && $entry['relationship'] === $relationship
            && in_array(Permission::VIEW_PATIENT_CONSENTS, $entry['permissions'], true);
    }
}
