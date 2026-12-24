<?php

namespace Database\Seeders\Reference;

use App\Models\Specialties\Specialty;
use App\Services\Audit\MasterDataAudit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Table 109 starter list, English names only (translations are table 113). Local and testing only. Existing codes
 * are left as they are; each insert is audited.
 */
class SpecialtySeeder extends Seeder
{
    public const SPECIALTIES = [
        'GENERAL_DENTISTRY' => 'General dentistry',
        'RESTORATIVE_DENTISTRY' => 'Restorative dentistry',
        'ORTHODONTICS' => 'Orthodontics',
        'ENDODONTICS' => 'Endodontics',
        'PERIODONTICS' => 'Periodontics',
        'PROSTHODONTICS' => 'Prosthodontics',
        'PEDIATRIC_DENTISTRY' => 'Pediatric dentistry',
        'ORAL_SURGERY' => 'Oral surgery',
        'ORAL_MEDICINE' => 'Oral medicine',
        'ORAL_PATHOLOGY' => 'Oral pathology',
        'ORAL_RADIOLOGY' => 'Oral radiology',
        'DENTAL_PUBLIC_HEALTH' => 'Dental public health',
    ];

    public function run(MasterDataAudit $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Specialties are seeded only in local and testing environments.');

            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (self::SPECIALTIES as $code => $name) {
                if (! Specialty::query()->where('code', $code)->exists()) {
                    $audit->save(new Specialty(['code' => $code, 'name' => $name]), 'specialty');
                }
            }
        });
    }
}
