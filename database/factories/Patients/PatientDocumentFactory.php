<?php

namespace Database\Factories\Patients;

use App\Models\Patients\PatientDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientDocument> */
final class PatientDocumentFactory extends Factory
{
    public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    public function definition(): array
    {
        $bytes = base64_decode(self::PNG);
        $time = now()->utc()->toDateTimeString();

        return [
            'document_type' => 'other', 'storage_key' => bin2hex(random_bytes(32)), 'original_name' => 'synthetic.png',
            'mime_type' => 'image/png', 'size_bytes' => strlen($bytes), 'sha256_hex' => hash('sha256', $bytes),
            'captured_at' => $time, 'created_at' => $time, 'status' => 'active',
        ];
    }

    public function forPatient(int $clinic, int $branch, int $patient, int $user): static
    {
        return $this->state(['clinic_id' => $clinic, 'branch_id' => $branch, 'patient_id' => $patient, 'uploaded_by' => $user]);
    }
}
