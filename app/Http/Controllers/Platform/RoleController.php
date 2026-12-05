<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRoleRequest;
use App\Http\Requests\UpdateRoleRequest;
use App\Models\Clinic;
use App\Models\Locale;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RoleTranslation;
use App\Models\User;
use App\Services\Roles\RoleQuery;
use App\Services\Roles\RoleService;
use App\Services\Roles\RoleTranslations;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** P03.04 roles (platform administration). */
class RoleController extends Controller
{
    public function __construct(
        private readonly RoleService $roles,
        private readonly RoleQuery $query,
    ) {}

    public function index(Request $request, RoleTranslations $translations): Response
    {
        $filters = $this->query->filters($request);
        $languages = Locale::query()->orderBy('code')->get(['code', 'english_name', 'native_name', 'text_direction', 'is_active']);
        $activeCodes = array_values($languages->where('is_active', true)->map(fn (Locale $language): string => $language->code)->all());
        $requested = $request->query('locale');
        $locale = is_string($requested) && in_array($requested, $activeCodes, true) ? $requested : '';
        $roles = $this->query->build($filters, $locale, $activeCodes)
            ->with(['translations' => fn (HasMany $rows) => $rows->orderBy('locale_code')])
            ->paginate($filters['per_page'])->withQueryString();
        $roleTranslations = [];
        foreach ($roles->items() as $role) {
            $preferred = $translations->preferred($role, $locale === '' ? app()->getLocale() : $locale, $activeCodes);
            $roleTranslations[$role->id] = [
                'display_name' => $preferred->display_name ?? $role->name,
                'description' => $preferred?->description,
                'translations' => $role->translations->map(fn (RoleTranslation $row) => $row->only(['locale_code', 'display_name', 'description'])),
            ];
        }

        $clinicNames = Clinic::query()->orderBy('name')->orderBy('id')->pluck('name', 'id');

        $actor = $this->actor($request);

        return Inertia::render('platform/security/roles/index', [
            'abilities' => [
                'create' => $actor->can('create', Role::class),
                'update' => $actor->can(Permission::UPDATE_ROLES),
                'translate' => $actor->can(Permission::MANAGE_ROLES),
            ],
            'clinicOptions' => Clinic::query()->where('status', '<>', 'closed')->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'roleClinics' => (object) collect($roles->items())->whereNotNull('clinic_id')
                ->mapWithKeys(fn (Role $role) => [$role->id => $clinicNames[$role->clinic_id] ?? null])->all(),
            // Roles of a closed clinic can no longer be renamed, so no Edit is offered for them.
            'closedClinicRoles' => collect($roles->items())->whereNotNull('clinic_id')
                ->whereIn('clinic_id', Clinic::query()->where('status', 'closed')->pluck('id'))->pluck('id')->values(),
            'roles' => $roles->through(fn (Role $role): array => [
                'id' => $role->id,
                'code' => $role->code,
                'name' => $role->name,
                'scope' => $role->scope,
                'is_system' => $role->is_system,
            ]),
            'filters' => $filters,
            'languageOptions' => $languages,
            'translationLocale' => $locale,
            'roleTranslations' => $roleTranslations,
        ]);
    }

    public function updateTranslation(Request $request, Role $role, Locale $locale, RoleTranslations $translations): RedirectResponse
    {
        $translations->save($this->actor($request), $role, $locale, $request->only(['display_name', 'description']));

        return $this->done(__('Translations for :name saved.', ['name' => $role->code]));
    }

    public function destroyTranslation(Request $request, Role $role, Locale $locale, RoleTranslations $translations): RedirectResponse
    {
        $translations->remove($this->actor($request), $role, $locale);

        return $this->done(__('Translation removed.'));
    }

    public function store(StoreRoleRequest $request): RedirectResponse
    {
        $role = $this->roles->create($this->actor($request), $request->only(['code', 'name', 'scope', 'clinic_id', 'is_system']));

        return $this->done(__('Role :code created.', ['code' => $role->code]));
    }

    public function update(UpdateRoleRequest $request, Role $role): RedirectResponse
    {
        $this->roles->rename($this->actor($request), $role->id, $request->only(['code', 'name', 'scope', 'clinic_id', 'is_system']));

        return $this->done(__('Role :code updated.', ['code' => $role->code]));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
