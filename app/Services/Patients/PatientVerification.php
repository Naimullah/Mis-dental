<?php

namespace App\Services\Patients;

use App\Models\Patients\PatientCommunicationMethod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class PatientVerification
{
    private function key(PatientCommunicationMethod $method): array
    {
        return ['clinic_id' => $method->clinic_id, 'patient_id' => $method->patient_id, 'method_id' => $method->id];
    }

    private function digest(PatientCommunicationMethod $method, string $code): string
    {
        return hash_hmac('sha256', json_encode(['patient-contact', $this->key($method), $method->method_type->value, $method->normalized_value, $code], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function invalidate(PatientCommunicationMethod $method): void
    {
        $method->verified_at = null;
        DB::table('patient_contact_challenges')->where($this->key($method))->update(['digest' => null]);
    }

    public function issue(PatientCommunicationMethod $method, string $code): void
    {
        $now = now()->utc();
        $key = $this->key($method);
        $last = DB::table('patient_contact_challenges')->where($key)->lockForUpdate()->first();
        if ($method->verified_at || ($last && Carbon::parse($last->sent_at, 'UTC')->gt($now->copy()->subMinute()))) {
            throw ValidationException::withMessages(['verification_code' => __('Please wait before requesting another code.')]);
        }
        DB::table('patient_contact_challenges')->updateOrInsert($key, [
            'digest' => $this->digest($method, $code), 'sent_at' => $now, 'expires_at' => $now->copy()->addMinutes(10), 'attempts' => 0,
        ]);
    }

    public function deliver(PatientCommunicationMethod $method, string $code): void
    {
        $url = config('patient-registry.delivery_url');
        $token = config('patient-registry.delivery_token');
        $sent = false;
        if (is_string($url) && str_starts_with($url, 'https://') && $token) {
            try {
                $sent = Http::withToken($token)->withoutRedirecting()->timeout(8)->post($url, [
                    'channel' => $method->method_type->value, 'destination' => $method->normalized_value, 'code' => $code,
                ])->successful();
            } catch (\Throwable) {
                // Transport exceptions can include the destination.
            }
        }
        if (! $sent) {
            DB::table('patient_contact_challenges')->where($this->key($method))
                ->where('digest', $this->digest($method, $code))->update(['digest' => null]);
            throw ValidationException::withMessages(['verification_code' => __('Verification delivery is unavailable.')]);
        }
    }

    public function consume(PatientCommunicationMethod $method, string $code): bool
    {
        $query = DB::table('patient_contact_challenges')->where($this->key($method));
        $challenge = (clone $query)->lockForUpdate()->first();
        if (! $challenge || ! $challenge->digest || $challenge->attempts >= 5 || $method->verified_at ||
            Carbon::parse($challenge->expires_at, 'UTC')->lte(now())) {
            return false;
        }
        $verified = hash_equals($challenge->digest, $this->digest($method, $code));
        $query->update(['attempts' => $challenge->attempts + 1, 'digest' => $verified || $challenge->attempts >= 4 ? null : $challenge->digest]);

        return $verified;
    }
}
