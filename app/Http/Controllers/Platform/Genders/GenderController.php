<?php

namespace App\Http\Controllers\Platform\Genders;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGenderRequest;
use App\Http\Requests\UpdateGenderRequest;
use App\Models\Genders\Gender;
use App\Models\Permissions\Permission;
use App\Services\Genders\GenderCatalog;
use App\Services\Genders\GenderQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class GenderController extends Controller
{
    public function index(Request $request, GenderQuery $query): Response
    {
        return $this->page($request, $query);
    }

    public function show(Request $request, GenderQuery $query, Gender $gender): Response
    {
        return $this->page($request, $query, $gender);
    }

    public function store(StoreGenderRequest $request, GenderCatalog $catalog): RedirectResponse
    {
        $catalog->save($request->user(), null, $request->validated());

        return back();
    }

    public function update(UpdateGenderRequest $request, Gender $gender, GenderCatalog $catalog): RedirectResponse
    {
        $catalog->save($request->user(), $gender, $request->validated());

        return back();
    }

    public function status(Request $request, Gender $gender, GenderCatalog $catalog): RedirectResponse
    {
        $catalog->save($request->user(), $gender, $request->validate(
            ['is_active' => ['required', 'boolean']],
            ['is_active.boolean' => __('Choose a valid status.'), 'is_active.required' => __('Choose a valid status.')],
        ));

        return back();
    }

    private function page(Request $request, GenderQuery $query, ?Gender $gender = null): Response
    {
        $filters = $query->filters($request);
        $branch = $request->route('branch');
        $base = $branch === null ? '/platform/master-data/genders' : '/clinics/'.$request->route('clinic').'/branches/'.$branch.'/genders';

        return Inertia::render('platform/master-data/genders/index', [
            'genders' => $query->paginate($filters),
            'selected' => $gender,
            'filters' => $filters,
            'base' => $base,
            'canManage' => $branch === null && $request->user()->can(Permission::MANAGE_GENDERS),
        ]);
    }
}
