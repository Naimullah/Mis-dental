<?php

namespace App\Services\Specialties;

use App\Concerns\SpecialtyValidationRules;
use App\Models\Specialties\Specialty;
use App\Services\Audit\MasterDataAudit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Table 109 writes: create, rename, activate and deactivate. Each change and its audit record share a
 * transaction; a duplicate code or an attempt to change a code is recorded as refused.
 */
class SpecialtyService
{
    use SpecialtyValidationRules;

    public function __construct(private readonly MasterDataAudit $audit) {}

    /** @param array<string, mixed> $input */
    public function create(array $input): Specialty
    {
        /** @var array{code: string, name: string} $data */
        $data = Validator::make($this->normalizeSpecialtyInput($input), $this->specialtyRules(true))->validate();

        $taken = Specialty::query()->where('code', $data['code'])->value('id');
        if ($taken !== null) {
            $this->refuse((int) $taken, 'code', __('Specialty code already exists.'));
        }

        try {
            return DB::transaction(function () use ($data): Specialty {
                $specialty = new Specialty($data);
                $this->audit->save($specialty, 'specialty', changes: ['code' => [null, $specialty->code], 'name' => [null, $specialty->name]]);

                return $specialty;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('Specialty code already exists.')]);
        }
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): Specialty
    {
        $data = Validator::make($this->normalizeSpecialtyInput($input), $this->specialtyRules(false))->validate();
        $specialty = Specialty::query()->findOrFail($id);
        if (isset($data['code']) && $data['code'] !== $specialty->code) {
            $this->refuse($id, 'code', __('A specialty code cannot be changed.'));
        }

        return DB::transaction(function () use ($id, $data): Specialty {
            $specialty = Specialty::query()->lockForUpdate()->findOrFail($id);
            $old = $specialty->name;
            $specialty->name = $data['name'];
            $this->audit->save($specialty, 'specialty', changes: ['name' => [$old, $specialty->name]]);

            return $specialty;
        });
    }

    public function setActive(int $id, bool $active): Specialty
    {
        return DB::transaction(function () use ($id, $active): Specialty {
            $specialty = Specialty::query()->lockForUpdate()->findOrFail($id);
            $old = $specialty->is_active;
            $specialty->is_active = $active;
            $this->audit->save($specialty, 'specialty', changes: ['is_active' => [$old ? '1' : '0', $active ? '1' : '0']]);

            return $specialty;
        });
    }

    private function refuse(int $id, string $field, string $message): never
    {
        $this->audit->refused('specialty', $id);

        throw ValidationException::withMessages([$field => $message]);
    }
}
