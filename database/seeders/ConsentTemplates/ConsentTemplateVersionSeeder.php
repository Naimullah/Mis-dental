<?php

namespace Database\Seeders\ConsentTemplates;

use App\Models\Clinics\Clinic;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Opt-in demo data for one selected clinic: for each existing template one version `V1` per active locale, effective
 * 1 January 2026. The text is a SYNTHETIC PLACEHOLDER, never legal wording, and needs legal review before real use.
 * It is written to the private disk under its storage key and stored with its real SHA-256. Local/testing only;
 * idempotent; a signed console audit per insert without text or key; the batch rolls back (and written files are
 * removed) if the database, audit or storage fails. Does nothing when the clinic has no templates.
 * From a Laravel seeder use $this->callWith(ConsentTemplateVersionSeeder::class, ['clinicId' => $id]).
 */
class ConsentTemplateVersionSeeder extends Seeder
{
    public const VERSION = 'V1';

    public const EFFECTIVE_FROM = '2026-01-01';

    public function run(AuditTrail $audit, int $clinicId): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo consent template versions may only be seeded in local or testing environments.');
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo consent template versions were skipped.');

            return;
        }

        $disk = Storage::disk('local');
        $written = [];
        try {
            DB::transaction(function () use ($audit, $clinicId, $actor, $disk, &$written): void {
                Clinic::query()->lockForUpdate()->findOrFail($clinicId);
                $locales = DB::table('locales')->where('is_active', 1)->orderBy('code')->pluck('code');
                $templates = ConsentTemplate::forClinic($clinicId)->orderBy('id')->get();

                foreach ($templates as $template) {
                    foreach ($locales as $locale) {
                        if (ConsentTemplateVersion::forClinic($clinicId)->where([
                            'template_id' => $template->getKey(), 'locale_code' => $locale, 'version_code' => self::VERSION,
                        ])->exists()) {
                            continue;
                        }

                        $key = ConsentTemplateVersion::storageKey($clinicId, (int) $template->getKey(), $locale, self::VERSION);
                        $text = "SYNTHETIC PLACEHOLDER - NOT LEGAL WORDING\n{$template->consent_code} / {$locale} / ".self::VERSION."\n";
                        if (! $disk->put($key, $text)) {
                            throw new RuntimeException('Consent template version text could not be stored.');
                        }
                        $written[] = $key;

                        $version = new ConsentTemplateVersion;
                        $version->forceFill([
                            'clinic_id' => $clinicId, 'template_id' => $template->getKey(), 'locale_code' => $locale,
                            'version_code' => self::VERSION, 'text_hash' => hash('sha256', $text), 'content_storage_key' => $key,
                            'effective_from' => self::EFFECTIVE_FROM, 'created_by' => $actor,
                        ]);
                        if (! $version->save()) {
                            throw new RuntimeException('Consent template version seed failed.');
                        }
                        $audit->record('consent_template_version.created', 'consent_template_version', $version->getKey(),
                            source: 'console', clinicId: $clinicId, scope: 'clinic');
                    }
                }
            });
        } catch (Throwable $failure) {
            foreach ($written as $key) {
                $disk->delete($key);
            }
            throw $failure;
        }
    }
}
