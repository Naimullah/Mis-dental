<?php

namespace App\Http\Controllers\Platform\Permissions;

use App\Services\RolePermissions\AdministratorBaseline;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AdministratorBaselineController
{
    public function show(Request $request, AdministratorBaseline $baseline): View
    {
        $batch = $request->query('batch');
        $preview = $baseline->preview();

        return view('administrator-baseline', [
            ...$preview,
            'batch' => is_string($batch) && Str::isUuid($batch) ? $batch : $preview['active_batch'],
            'local_password_only' => $baseline->localPasswordApprovalEnabled(),
        ]);
    }

    public function store(AdministratorBaseline $baseline): RedirectResponse
    {
        try {
            $batch = $baseline->request();
        } catch (ValidationException $error) {
            return back()->withErrors($error->errors());
        }

        return to_route('platform.security.administrator-baseline.show', ['batch' => $batch])
            ->with('status', $batch === null ? 'The baseline is already applied.' : 'Baseline requested.');
    }

    public function approve(Request $request, string $batch, AdministratorBaseline $baseline): RedirectResponse
    {
        try {
            $passwordOnly = $baseline->localPasswordApprovalEnabled();
            if ($passwordOnly) {
                abort_unless(in_array($request->ip(), ['127.0.0.1', '::1'], true), 403);
            }
            $rules = $passwordOnly
                ? ['password' => ['required', 'string', 'max:1024']]
                : [
                    'password' => ['required', 'string', 'max:1024'],
                    'authenticator_code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
                ];
            $input = Validator::make($request->only(array_keys($rules)), $rules)->validate();
            if ($passwordOnly) {
                $baseline->approveWithLocalPassword($batch, $input['password']);
            } else {
                $baseline->approve($batch, $input['password'], (string) $input['authenticator_code']);
            }
        } catch (ValidationException $error) {
            return back()->withErrors($error->errors());
        }

        return to_route('platform.security.administrator-baseline.show', ['batch' => $batch])->with('status', 'Baseline approved.');
    }

    public function execute(string $batch, AdministratorBaseline $baseline): RedirectResponse
    {
        try {
            if ($baseline->localPasswordApprovalEnabled()) {
                abort_unless(request()->ip() === '127.0.0.1' || request()->ip() === '::1', 403);
            }
            $baseline->execute($batch);
        } catch (ValidationException $error) {
            return back()->withErrors($error->errors());
        }

        return to_route('platform.security.administrator-baseline.show')->with('status', 'Baseline applied.');
    }
}
