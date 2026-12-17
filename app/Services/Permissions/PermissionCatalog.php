<?php

namespace App\Services\Permissions;

use App\Enums\PermissionSensitivity;
use App\Models\Permissions\Permission;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PermissionCatalog
{
    /** @return array{add: list<string>, update: list<string>, unlisted: list<string>} */
    public function sync(bool $apply = false): array
    {
        $validated = Validator::make(
            ['catalog' => config('permissions.definitions')],
            [
                'catalog' => ['required', 'array', 'list'],

                'catalog.*' => [
                    'required',
                    'array:code,description,sensitivity',
                ],

                'catalog.*.code' => [
                    'bail',
                    'required',
                    'string',
                    'max:120',
                    'distinct:strict',
                    'regex:/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/',
                ],

                'catalog.*.description' => [
                    'bail',
                    'required',
                    'string',
                    'max:255',
                    SafeText::rule(),
                ],

                'catalog.*.sensitivity' => [
                    'required',
                    'string',
                    Rule::enum(PermissionSensitivity::class),
                ],
            ]
        )->validate();

        return DB::transaction(function () use ($validated, $apply): array {
            if ($apply && Schema::hasTable('protected_permission_codes')) {
                $reservedCustomCodes = array_values(array_filter(
                    array_column($validated['catalog'], 'code'),
                    static fn (string $code): bool => str_starts_with(
                        $code,
                        'custom.'
                    )
                ));

                if ($reservedCustomCodes !== []) {
                    $registeredCodes = DB::table('protected_permission_codes')
                        ->whereIn('code', $reservedCustomCodes)
                        ->pluck('code')
                        ->all();

                    $missingCodes = array_values(array_diff(
                        $reservedCustomCodes,
                        $registeredCodes
                    ));

                    if ($missingCodes !== []) {
                        throw ValidationException::withMessages([
                            'catalog' => [
                                'Protected custom permission codes require an approved '
                                .'registry migration: '.implode(', ', $missingCodes),
                            ],
                        ]);
                    }
                }
            }
            $existing = Permission::query()
                ->orderBy('code')
                ->get()
                ->keyBy('code');

            $add = [];
            $update = [];
            $changes = [];
            $previous = [];

            /*
             * Identify new and modified permission definitions.
             * Unchanged and unlisted definitions remain untouched.
             */
            foreach ($validated['catalog'] as $definition) {
                $code = $definition['code'];
                $current = $existing->pull($code);

                if ($current === null) {
                    $add[] = $code;
                } elseif (
                    $current->description !== $definition['description']
                    || $current->sensitivity->value !== $definition['sensitivity']
                ) {
                    $update[] = $code;
                } else {
                    continue;
                }

                $changes[] = $definition;
                $previous[$code] = $current;
            }

            /*
             * Apply only explicitly requested catalog changes.
             * Preview mode does not modify the database.
             */
            if ($apply && $changes !== []) {

                /*
                 * Separate INSERT and UPDATE operations preserve
                 * compatibility with database identity protection.
                 *
                 * Existing permission IDs and codes are immutable.
                 */
                foreach ($changes as $definition) {
                    $code = $definition['code'];
                    $current = $previous[$code];

                    if ($current === null) {
                        DB::table('permissions')->insert($definition);

                        continue;
                    }

                    $affected = DB::table('permissions')
                        ->where('id', $current->id)
                        ->where('code', $code)
                        ->where('description', $current->description)
                        ->where('sensitivity', $current->sensitivity->value)
                        ->update([
                            'description' => $definition['description'],
                            'sensitivity' => $definition['sensitivity'],
                        ]);

                    if ($affected !== 1) {
                        throw new RuntimeException(
                            'Permission catalog changed during synchronization.'
                        );
                    }
                }

                /*
                 * Record signed audit events and field-level changes.
                 * Audit failures roll back the catalog transaction.
                 */
                $trail = app(AuditTrail::class);
                $recordDetails = Schema::hasTable('audit_log_changes');

                $permissions = Permission::query()
                    ->whereIn('code', array_column($changes, 'code'))
                    ->orderBy('code')
                    ->get();

                foreach ($permissions as $permission) {
                    $id = $trail->record(
                        'permission.catalog_synced',
                        'permission',
                        $permission->id,
                        source: 'console'
                    );

                    if ($recordDetails) {
                        $before = $previous[$permission->code];

                        $trail->recordChanges($id, [
                            'code' => [
                                $before?->code,
                                $permission->code,
                            ],
                            'description' => [
                                $before?->description,
                                $permission->description,
                            ],
                            'sensitivity' => [
                                $before?->sensitivity?->value,
                                $permission->sensitivity->value,
                            ],
                        ]);
                    }
                }
            }

            /*
             * Retain definitions that are not present in the
             * source-controlled catalog.
             */
            $unlisted = [];

            foreach ($existing as $permission) {
                $unlisted[] = $permission->code;
            }

            return [
                'add' => $add,
                'update' => $update,
                'unlisted' => $unlisted,
            ];
        });
    }
}
