<?php

namespace App\Http\Controllers\Clinic\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ClinicDashboardController extends Controller
{
    public function clinic(Request $request, Clinic $clinic): Response
    {
        return Inertia::render('dashboard', [
            'clinicContext' => $clinic->only(['id', 'code', 'name']),
            'branchContext' => null,
        ]);
    }

    public function branch(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        return Inertia::render('dashboard', [
            'clinicContext' => $clinic->only(['id', 'code', 'name']),
            'branchContext' => $branch->only(['id', 'code', 'name']),
        ]);
    }
}
