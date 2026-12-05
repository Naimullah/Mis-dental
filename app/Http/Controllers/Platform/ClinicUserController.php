<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveUserAccountRequest;
use App\Http\Requests\UserAccountStatusRequest;
use App\Models\Locale;
use App\Models\Permission;
use App\Models\User;
use App\Services\Users\ClinicAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Clinic user accounts. Which clinic a user belongs to follows from their branch memberships. */
class ClinicUserController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'sort' => ['sometimes', Rule::in(['name', 'username', 'email', 'is_active'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'status' => null, 'sort' => 'name', 'direction' => 'asc'];

        $query = User::query()->where('scope', 'clinic')
            ->select(['id', 'username', 'name', 'email', 'locale_code', 'is_active'])
            ->selectSub(DB::table('user_branch_memberships')
                ->join('clinics', 'clinics.id', '=', 'user_branch_memberships.clinic_id')
                ->whereColumn('user_branch_memberships.user_id', 'users.id')
                ->select('clinics.name')->limit(1), 'clinic_name');
        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(username) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(email) LIKE LOWER(?) ESCAPE '!'", [$term]));
        }
        if ($filters['status'] !== null) {
            $query->where('is_active', $filters['status'] === 'active');
        }

        $accounts = $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id')->paginate(20)->withQueryString();
        $locked = ClinicAccounts::emailLockedIds($request->user(), $accounts->getCollection()->modelKeys());
        $accounts->getCollection()->each(fn (User $user) => $user->setAttribute('email_locked', in_array($user->id, $locked, true)));

        return Inertia::render('platform/tenants/clinic-users/index', [
            'filters' => $filters,
            'accounts' => $accounts,
            'languageOptions' => Locale::query()->where('is_active', true)->orderBy('code')->get(['code', 'native_name', 'english_name']),
            'canManage' => $request->user()->can(Permission::MANAGE_CLINIC_USERS),
        ]);
    }

    public function store(SaveUserAccountRequest $request, ClinicAccounts $accounts): RedirectResponse
    {
        $accounts->save($request->user(), new User, [...$request->all(), 'scope' => $request->input('scope', 'clinic')]);

        return back();
    }

    public function update(SaveUserAccountRequest $request, User $account, ClinicAccounts $accounts): RedirectResponse
    {
        $accounts->save($request->user(), $account, [...$request->all(), 'scope' => $request->input('scope', 'clinic')]);

        return back();
    }

    public function status(UserAccountStatusRequest $request, User $account, ClinicAccounts $accounts): RedirectResponse
    {
        $accounts->setActive($request->user(), $account, $request->boolean('is_active'));

        return back();
    }
}
