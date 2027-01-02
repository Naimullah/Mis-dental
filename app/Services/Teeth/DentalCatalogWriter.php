<?php

namespace App\Services\Teeth;

use App\Models\Permissions\Permission as P;
use App\Models\Teeth\Tooth;
use App\Models\Teeth\ToothNumberingSystem;
use App\Models\Teeth\ToothSurface;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DentalCatalogWriter
{
    public function __construct(private AuditTrail $audit) {}

    private function write(User $actor, string $permission, string $field, callable $work): void
    {
        try {
            DB::transaction(function () use ($actor, $permission, $work): void {
                $current = User::lockForUpdate()->findOrFail($actor->id);
                app(PlatformAccess::class)->forget($current);
                Gate::forUser($current)->authorize($permission);
                $work();
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([$field => __('This code is already in use.')]);
        }
    }

    /** @param array<string,mixed> $input */
    public function surface(User $actor, array $input, ?ToothSurface $surface): void
    {
        $permission = $surface ? P::UPDATE_TOOTH_SURFACES : P::CREATE_TOOTH_SURFACES;
        $this->write($actor, $permission, 'code', function () use ($actor, $input, $surface): void {
            $data = Validator::make($input, [
                'code' => $surface ? ['missing'] : ['bail', 'required', 'string', 'regex:/\A[A-Z][A-Z0-9_]{0,39}\z/', 'unique:tooth_surfaces,code'],
                'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            ])->validate();
            $row = $surface ? ToothSurface::lockForUpdate()->findOrFail($surface->id) : new ToothSurface;
            $row->forceFill($data);
            if ($row->isDirty()) {
                $row->saveOrFail();
                $this->audit->record($surface ? 'tooth_surface.updated' : 'tooth_surface.created', 'tooth_surface', $row->id, $actor);
            }
        });
    }

    /** @param array<string,mixed> $input */
    public function system(User $actor, array $input): void
    {
        $this->write($actor, P::MANAGE_TOOTH_NUMBERING, 'code', function () use ($actor, $input): void {
            $data = Validator::make($input, [
                'code' => ['bail', 'required', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/', 'unique:tooth_numbering_systems,code'],
                'name' => ['bail', 'required', 'string', 'max:120', SafeText::rule()],
                'is_active' => ['missing'],
            ])->validate();
            DB::table('tooth_numbering_systems')->insert($data + ['is_active' => false]);
            $this->audit->record('tooth_numbering_system.created', 'tooth_numbering_system', $data['code'], $actor);
        });
    }

    /** @param array<string,mixed> $input */
    public function rename(User $actor, Tooth $tooth, array $input): void
    {
        $this->write($actor, P::MANAGE_TEETH, 'name', function () use ($actor, $tooth, $input): void {
            $data = Validator::make($input, [
                'name' => ['bail', 'required', 'string', 'max:120', SafeText::rule()],
                'tooth_code' => ['missing'], 'dentition_type' => ['missing'],
            ])->validate();
            $row = DB::table('teeth')->where('id', $tooth->getKey())->lockForUpdate();
            if ($row->firstOrFail()->tooth_name !== $data['name']) {
                $row->update(['tooth_name' => $data['name']]);
                $this->audit->record('tooth.renamed', 'tooth', $tooth->getKey(), $actor);
            }
        });
    }

    /** @return array<string,string> */
    private function standardCodes(string $code): array
    {
        $q = (int) $code[0] - 1;
        $p = (int) $code[1] - 1;
        $universal = ['8 7 6 5 4 3 2 1', '9 10 11 12 13 14 15 16', '24 23 22 21 20 19 18 17', '25 26 27 28 29 30 31 32',
            'E D C B A', 'F G H I J', 'O N M L K', 'P Q R S T'];

        return [
            'fdi' => $code,
            'universal' => explode(' ', $universal[$q])[$p],
            'palmer' => sprintf(['%s┘', '└%s', '┌%s', '%s┐'][$q % 4], $q < 4 ? $p + 1 : 'ABCDE'[$p]),
        ];
    }

    /** Only a missing, valid FDI identity can be inserted. Never expand the 52-code domain.
     * @param  array<string,mixed>  $input
     */
    public function complete(User $actor, array $input): void
    {
        $this->write($actor, P::MANAGE_TEETH, 'tooth_code', function () use ($actor, $input): void {
            $data = Validator::make($input, [
                'tooth_code' => ['bail', 'required', 'string', 'regex:/\A(?:[1-4][1-8]|[5-8][1-5])\z/', 'unique:teeth,tooth_code'],
                'name' => ['bail', 'required', 'string', 'max:120', SafeText::rule()],
            ])->validate();
            $code = $data['tooth_code'];
            $labels = $this->standardCodes($code);
            $systems = DB::table('tooth_numbering_systems')->orderBy('code')->lockForUpdate()->get();
            foreach ($systems as $system) {
                if ($system->is_active && ! isset($labels[$system->code])) {
                    throw ValidationException::withMessages(['tooth_code' => __('Disable custom numbering before restoring teeth.')]);
                }
            }
            $id = DB::table('teeth')->insertGetId(['tooth_code' => $code, 'tooth_name' => $data['name'],
                'dentition_type' => (int) $code[0] <= 4 ? 'permanent' : 'primary']);
            $this->audit->record('tooth.created', 'tooth', $id, $actor);
            foreach ($systems as $system) {
                if (isset($labels[$system->code])) {
                    $this->insertMapping($actor, $id, $system->code, $labels[$system->code]);
                }
            }
        });
    }

    /** @param array<string,mixed> $input */
    public function map(User $actor, ToothNumberingSystem $system, array $input): void
    {
        $this->write($actor, P::CREATE_TOOTH_MAPPINGS, 'display_code', function () use ($actor, $system, $input): void {
            $data = Validator::make($input, [
                'tooth_id' => ['required', 'integer', 'exists:teeth,id'],
                'display_code' => ['bail', 'required', 'string', 'max:16', SafeText::rule()],
            ])->validate();
            $code = $system->getKey();
            ToothNumberingSystem::lockForUpdate()->findOrFail($code);
            $tooth = Tooth::lockForUpdate()->findOrFail((int) $data['tooth_id']);
            $standard = $this->standardCodes($tooth->getAttribute('tooth_code'))[$code] ?? null;
            if ($standard !== null && $data['display_code'] !== $standard) {
                throw ValidationException::withMessages(['display_code' => __('Use the standard tooth code.')]);
            }
            $this->insertMapping($actor, $tooth->getKey(), $code, $data['display_code']);
        });
    }

    private function insertMapping(User $actor, int $id, string $system, string $display): void
    {
        DB::table('tooth_number_mappings')->insert(['tooth_id' => $id, 'numbering_system_code' => $system, 'display_code' => $display]);
        $this->audit->record('tooth_number_mapping.created', 'tooth_number_mapping', $id.':'.$system, $actor);
    }
}
