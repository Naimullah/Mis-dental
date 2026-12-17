<?php

namespace App\Services\Teeth;

use App\Models\Clinics\ClinicSetting;
use App\Models\Teeth\ToothNumberingSystem;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * S03.03 tooth numbering systems: rename a system and switch it on or off. Systems are not
 * created or deleted here; activation requires a complete mapping. FDI is the default
 * and stays active. Every change is audited in the same transaction.
 */
class ToothNumberingSystemService
{
    public function __construct(
        private readonly AuditTrail $audit,
        private readonly ToothNumbering $numbering,
    ) {}

    public function rename(User $actor, string $code, mixed $name): ToothNumberingSystem
    {
        $this->assertPlatformActor($actor);

        return DB::transaction(function () use ($actor, $code, $name): ToothNumberingSystem {
            $system = $this->lock($code);
            $data = Validator::make(
                ['name' => is_string($name) ? SafeText::normalize($name) : $name],
                ['name' => ['bail', 'required', 'string', 'max:120', SafeText::rule()]],
            )->validate();

            if ($system->name !== $data['name']) {
                ToothNumberingSystem::query()->where('code', $code)->update(['name' => $data['name']]);
                $this->audit->record('tooth_numbering_system.updated', 'tooth_numbering_system', $code, $actor);
                $system->name = $data['name'];
            }

            return $system;
        });
    }

    public function setActive(User $actor, string $code, mixed $active): ToothNumberingSystem
    {
        $this->assertPlatformActor($actor);
        $active = filter_var($active, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($active === null) {
            throw ValidationException::withMessages(['is_active' => __('validation.boolean', ['attribute' => 'is active'])]);
        }

        return DB::transaction(function () use ($actor, $code, $active): ToothNumberingSystem {
            $system = $this->lock($code);

            if ($system->is_active === $active) {
                return $system;
            }

            if (! $active && $code === ToothNumbering::DEFAULT) {
                throw ValidationException::withMessages(['is_active' => __('FDI is the default system and cannot be turned off.')]);
            }

            if (! $active && ClinicSetting::query()->where('default_dental_numbering_code', $code)->exists()) {
                throw ValidationException::withMessages(['is_active' => __('Change the default numbering system for clinics using it before turning it off.')]);
            }

            if ($active && ! in_array($code, $this->numbering->completeSystemCodes(), true)) {
                throw ValidationException::withMessages(['is_active' => __('Map every tooth before turning on this numbering system.')]);
            }

            ToothNumberingSystem::query()->where('code', $code)->update(['is_active' => $active]);
            $this->audit->record('tooth_numbering_system.'.($active ? 'activated' : 'deactivated'), 'tooth_numbering_system', $code, $actor);
            $system->is_active = $active;

            return $system;
        });
    }

    private function lock(string $code): ToothNumberingSystem
    {
        return ToothNumberingSystem::query()->lockForUpdate()->findOrFail($code);
    }

    private function assertPlatformActor(User $actor): void
    {
        abort_unless($actor->is_active && $actor->scope === 'platform', 403);
    }
}
