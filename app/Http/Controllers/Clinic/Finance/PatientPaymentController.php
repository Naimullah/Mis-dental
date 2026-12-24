<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Requests\Finance\PatientPaymentRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\PaymentMethod;
use App\Policies\PatientPaymentPolicy;
use App\Services\Finance\PatientPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PatientPaymentController
{
    public function __construct(private PatientPaymentService $service, private PatientPaymentPolicy $policy) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate(['q' => 'nullable|string|max:80', 'status' => 'nullable|in:pending,posted,reversed', 'sort' => 'in:paid_at,amount,receipt_no', 'dir' => 'in:asc,desc', 'page' => 'integer|min:1', 'patient_q' => 'nullable|string|max:80']);
        $query = $this->service->visible($request->user(), $branch);
        $can = $this->policy->abilities($request->user(), $branch);
        if ($status = $filters['status'] ?? null) {
            $query->where('status', $status);
        }
        if (($filters['q'] ?? '') !== '') {
            $like = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($q) => $q->whereRaw("receipt_no LIKE ? ESCAPE '!'", [$like])->orWhereRaw("external_reference LIKE ? ESCAPE '!'", [$like])->orWhere('patient_id', $filters['q']));
        }
        $columns = ['id', 'receipt_no', 'patient_id', 'amount', 'currency_code', 'payment_method', 'external_reference', 'paid_at', 'status', 'financial_account_id'];
        if ($can['reason']) {
            $columns[] = 'reversal_reason';
        }
        $payments = $query->orderBy($filters['sort'] ?? 'paid_at', $filters['dir'] ?? 'desc')->orderByDesc('id')->paginate(20, $columns)->appends($filters);
        if ($can['reason']) {
            $payments->getCollection()->each->makeVisible('reversal_reason');
        }
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($payments);
        }
        $term = '%'.strtr($filters['patient_q'] ?? '', ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return Inertia::render('clinic/patient-payments/index', [
            'minorUnits' => DB::table('currencies')->pluck('minor_units', 'code'),
            'payments' => $payments, 'filters' => $filters, 'can' => $can, 'url' => $request->url(), 'branchName' => $branch->name,
            'accounts' => $can['create'] ? $this->service->accounts($request->user(), $branch)->get(['id', 'account_name', 'currency_code']) : [],
            'methods' => $can['create'] ? PaymentMethod::active()->get(['code', 'english_name']) : [],
            'patients' => $can['create'] ? $this->service->patients($request->user(), $branch)->where(fn ($q) => $q->whereRaw("patients.patient_no LIKE ? ESCAPE '!'", [$term])->orWhereRaw("patients.first_name LIKE ? ESCAPE '!'", [$term])->orWhereRaw("patients.last_name LIKE ? ESCAPE '!'", [$term]))->limit(50)->get(['patients.id', 'patients.patient_no', 'patients.first_name', 'patients.last_name']) : [],
        ]);
    }

    public function store(PatientPaymentRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->service->change($request->user(), $branch, 'create', $request->validated());

        return back(303);
    }

    public function update(PatientPaymentRequest $request, string $clinic, ClinicBranch $branch, int $payment): RedirectResponse
    {
        $this->service->change($request->user(), $branch, 'update', $request->validated(), $payment);

        return back(303);
    }

    public function post(PatientPaymentRequest $request, string $clinic, ClinicBranch $branch, int $payment): RedirectResponse
    {
        $this->service->change($request->user(), $branch, 'post', [], $payment);

        return back(303);
    }

    public function reverse(PatientPaymentRequest $request, string $clinic, ClinicBranch $branch, int $payment): RedirectResponse
    {
        $this->service->change($request->user(), $branch, 'reverse', $request->validated(), $payment);

        return back(303);
    }
}
