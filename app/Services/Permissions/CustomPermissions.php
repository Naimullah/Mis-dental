<?php

namespace App\Services\Permissions;

use App\Enums\PermissionSensitivity;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CustomPermissions
{
    /*
    |--------------------------------------------------------------------------
    | Protected permission definitions
    |--------------------------------------------------------------------------
    */

    public function canEdit(Permission $permission): bool
    {
        return str_starts_with($permission->code, 'custom.')
            && ! $this->isProtectedCode($permission->code);
    }

    private function isProtectedCode(string $code): bool
    {
        if (in_array(
            $code,
            array_column(config('permissions.definitions', []), 'code'),
            true
        )) {
            return true;
        }

        return Schema::hasTable('protected_permission_codes')
            && DB::table('protected_permission_codes')
                ->where('code', $code)
                ->exists();
    }

    /*
    |--------------------------------------------------------------------------
    | Controlled creation and modification
    |--------------------------------------------------------------------------
    */

    /** @param array<string, mixed> $input */
    public function save(
        User $actor,
        Permission $permission,
        array $input
    ): void {
        $this->write(
            $actor,
            $permission,
            fn () => $this->saveDefinition(
                $actor,
                $permission,
                $input
            )
        );
    }

    /** @param array<string, mixed> $input */
    private function saveDefinition(
        User $actor,
        Permission $permission,
        array $input
    ): void {
        Gate::forUser($actor)
            ->authorize(Permission::MANAGE_DEFINITIONS);

        $creating = ! $permission->exists;

        if (! $creating) {
            abort_unless(
                $this->canEdit($permission),
                403
            );
        }

        if (is_string($input['code'] ?? null)) {
            $input['code'] = Str::lower(
                trim($input['code'])
            );
        }

        if (is_string($input['description'] ?? null)) {
            $input['description'] = SafeText::normalize(
                $input['description']
            );
        }

        $attributes = Validator::make($input, [
            'id' => ['missing'],

            'code' => $creating
                ? [
                    'bail',
                    'required',
                    'string',
                    'max:120',
                    'regex:/\Acustom\.[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*\z/',

                    function (
                        string $attribute,
                        mixed $value,
                        Closure $fail
                    ): void {
                        if (
                            is_string($value)
                            && $this->isProtectedCode($value)
                        ) {
                            $fail(__('The :attribute has already been taken.', [
                                'attribute' => __('Code'),
                            ]));
                        }
                    },

                    Rule::unique('permissions')->withoutTrashed(),
                ]
                : ['missing'],

            'description' => [
                'bail',
                'required',
                'string',
                'max:255',
                SafeText::rule(),
            ],

            'sensitivity' => [
                'required',
                'string',
                Rule::enum(PermissionSensitivity::class),
            ],
        ], $this->messages(), [
            'code' => __('Code'),
            'description' => __('Description'),
            'sensitivity' => __('Sensitivity'),
        ])->validate();

        try {
            DB::transaction(function () use (
                $actor,
                $permission,
                $attributes,
                $creating
            ): void {
                $actor = $this->lockMaintainer($actor);

                $record = $creating
                    ? $permission
                    : $this->lockEditable($permission);

                if ($creating) {
                    /*
                     * Recheck protected codes inside the transaction.
                     * Never trust pre-populated model attributes.
                     */
                    if ($this->isProtectedCode($attributes['code'])) {
                        throw $this->duplicateCodeException();
                    }

                    // A removed permission with this code is brought back: its row still holds the code.
                    $removed = Permission::onlyTrashed()->where('code', $attributes['code'])->lockForUpdate()->first();
                    if ($removed === null) {
                        $record->setRawAttributes([]);
                    } else {
                        $record = $removed;
                        $record->deleted_at = null;
                    }
                }

                $before = $creating ? [] : $this->definition($record);

                $record->forceFill($attributes);

                if ($creating || $record->isDirty()) {
                    $record->saveOrFail();

                    $this->audit(
                        $actor,
                        $record,
                        $creating ? 'created' : 'updated',
                        $before,
                        $this->definition($record)
                    );
                }
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! $creating || ! $this->isDuplicateCodeViolation($exception)) {
                throw $exception;
            }

            throw $this->duplicateCodeException();
        } catch (QueryException $exception) {
            /*
             * SQLite trigger exceptions may not always be classified
             * as native UniqueConstraintViolationException instances.
             */
            if ($creating && $this->isDuplicateCodeViolation($exception)) {
                throw $this->duplicateCodeException();
            }

            throw $exception;
        }
    }

    /**
     * The application has no translated validation files, so the permission form states its
     * own messages. The validator fills in :attribute and :max.
     *
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'required' => __('The :attribute field is required.'),
            'string' => __('The :attribute field must be text.'),
            'max' => __('The :attribute field must not be longer than :max characters.'),
            'id.missing' => __('The permission ID cannot be changed.'),
            'code.missing' => __('Permission identifiers are immutable.'),
            'code.regex' => __('Use a code that starts with "custom." and has only lower-case letters, digits, underscores and dots.'),
            'code.unique' => __('The :attribute has already been taken.'),
            'sensitivity.'.Enum::class => __('Choose a valid sensitivity.'),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Controlled permission removal
    |--------------------------------------------------------------------------
    */

    public function remove(
        User $actor,
        Permission $permission
    ): void {
        $this->write(
            $actor,
            $permission,
            fn () => $this->removeDefinition(
                $actor,
                $permission
            )
        );
    }

    private function removeDefinition(
        User $actor,
        Permission $permission
    ): void {
        Gate::forUser($actor)
            ->authorize(Permission::MANAGE_DEFINITIONS);

        DB::transaction(function () use (
            $actor,
            $permission
        ): void {
            $actor = $this->lockMaintainer($actor);

            $record = $this->lockEditable($permission);

            if ($record->translations()->exists()) {
                throw ValidationException::withMessages([
                    'permission' => __(
                        'Remove the translations before deleting this permission.'
                    ),
                ]);
            }

            if ($this->unreferencedIds([$record->id]) === []) {
                throw ValidationException::withMessages([
                    'permission' => __(
                        'This permission is in use and cannot be deleted.'
                    ),
                ]);
            }

            $before = $this->definition($record);

            $record->deleteOrFail();

            $this->audit(
                $actor,
                $record,
                'deleted',
                $before,
                []
            );
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Permission dependency inspection
    |--------------------------------------------------------------------------
    */

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function unreferencedIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $query = Permission::query()->whereKey($ids);

        $dependencies = [
            'permission_translations',
            'role_permissions',
            'role_permission_change_requests',
            'role_permission_change_audits',
        ];

        foreach ($dependencies as $table) {
            $query->whereNotExists(
                fn ($dependency) => $dependency
                    ->selectRaw('1')
                    ->from($table)
                    ->whereColumn(
                        $table.'.permission_id',
                        'permissions.id'
                    )
                    // Removed translations do not hold a permission back.
                    ->when($table === 'permission_translations', fn ($query) => $query->whereNull($table.'.deleted_at'))
            );
        }

        return $query->pluck('id')->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Controlled database exception handling
    |--------------------------------------------------------------------------
    */

    private function duplicateCodeException(): ValidationException
    {
        return ValidationException::withMessages([
            'code' => __('The :attribute has already been taken.', [
                'attribute' => __('Code'),
            ]),
        ]);
    }

    private function isDuplicateCodeViolation(
        QueryException $exception
    ): bool {
        $message = $exception->getPrevious()?->getMessage()
            ?? '';

        return str_contains(
            $message,
            'UNIQUE constraint failed: permissions.code'
        );
    }

    private function isForeignKeyViolation(
        QueryException $exception
    ): bool {
        $message = $exception->getPrevious()?->getMessage()
            ?? '';

        return ($exception->errorInfo[0] ?? null) === '23503'
            || in_array(
                $exception->errorInfo[1] ?? null,
                [1451, 787],
                true
            )
            || str_contains(
                $message,
                'FOREIGN KEY constraint failed'
            );
    }

    private function write(
        User $actor,
        Permission $permission,
        Closure $operation
    ): void {
        $id = $permission->exists
            ? (int) $permission->getKey()
            : null;

        try {
            $operation();
        } catch (AuthorizationException $exception) {
            $this->refused(
                $actor,
                $id,
                'unauthorized'
            );

            throw $exception;
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 403) {
                $this->refused(
                    $actor,
                    $id,
                    'definition_write_denied'
                );
            }

            throw $exception;
        } catch (ValidationException $exception) {
            $fields = array_keys($exception->errors());

            $reason = match (true) {
                in_array('permission', $fields, true) => 'referenced_definition',

                $permission->exists
                    && array_intersect(
                        ['id', 'code'],
                        $fields
                    ) !== [] => 'immutable_identifier',

                default => 'invalid_definition',
            };

            $this->refused(
                $actor,
                $id,
                $reason
            );

            throw $exception;
        } catch (QueryException $exception) {
            $message = $exception->getPrevious()?->getMessage()
                ?? '';

            if (
                str_contains(
                    $message,
                    'Protected permission cannot be deleted'
                )
            ) {
                $this->refused(
                    $actor,
                    $id,
                    'definition_write_denied'
                );

                abort(403);
            }

            if (
                str_contains(
                    $message,
                    'Permission identifiers are immutable'
                )
            ) {
                $this->refused(
                    $actor,
                    $id,
                    'immutable_identifier'
                );

                throw ValidationException::withMessages([
                    'code' => __(
                        'Permission identifiers are immutable.'
                    ),
                ]);
            }

            if (! $this->isForeignKeyViolation($exception)) {
                throw $exception;
            }

            $this->refused(
                $actor,
                $id,
                'referenced_definition'
            );

            throw ValidationException::withMessages([
                'permission' => __(
                    'This permission is in use and cannot be deleted.'
                ),
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Refusal audit events
    |--------------------------------------------------------------------------
    */

    public function refused(
        User $actor,
        ?int $permissionId,
        string $reason
    ): void {
        DB::transaction(function () use (
            $actor,
            $permissionId,
            $reason
        ): void {
            $trail = app(AuditTrail::class);

            $id = $trail->record(
                'permission.definition_write_refused',
                'permission',
                $permissionId,
                $actor,
                'failure'
            );

            if (Schema::hasTable('audit_log_changes')) {
                $trail->recordChanges($id, [
                    'reason' => [null, $reason],
                ]);
            }
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Transaction-level authorization
    |--------------------------------------------------------------------------
    */

    private function lockMaintainer(User $actor): User
    {
        $maintainer = User::query()
            ->lockForUpdate()
            ->find($actor->id);

        abort_unless(
            $maintainer instanceof User,
            403
        );

        app(PlatformAccess::class)->forget($maintainer);

        Gate::forUser($maintainer)
            ->authorize(Permission::MANAGE_DEFINITIONS);

        return $maintainer;
    }

    private function lockEditable(
        Permission $permission
    ): Permission {
        $record = Permission::query()
            ->whereKey($permission->id)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            $this->canEdit($record),
            403
        );

        return $record;
    }

    /*
    |--------------------------------------------------------------------------
    | Permission audit snapshots
    |--------------------------------------------------------------------------
    */

    private function definition(Permission $permission): array
    {
        return [
            'code' => $permission->code,
            'description' => $permission->description,
            'sensitivity' => $permission->sensitivity?->value,
        ];
    }

    private function audit(
        User $actor,
        Permission $permission,
        string $action,
        array $before,
        array $after
    ): void {
        $trail = app(AuditTrail::class);

        $id = $trail->record(
            'permission.'.$action,
            'permission',
            $permission->id,
            $actor
        );

        if (Schema::hasTable('audit_log_changes')) {
            $changes = [];

            foreach (
                ['code', 'description', 'sensitivity'] as $field
            ) {
                $changes[$field] = [
                    $before[$field] ?? null,
                    $after[$field] ?? null,
                ];
            }

            $trail->recordChanges(
                $id,
                $changes
            );
        }
    }
}
