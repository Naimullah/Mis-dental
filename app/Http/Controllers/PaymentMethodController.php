<?php

namespace App\Http\Controllers;

use App\Http\Requests\Finance\PaymentMethodRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\PaymentMethod;
use App\Policies\PaymentMethodPolicy;
use App\Services\Finance\PaymentMethodService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class PaymentMethodController extends Controller
{
    public function __construct(private readonly PaymentMethodService $methods, private readonly PaymentMethodPolicy $policy) {}

    public function index(Request $request): JsonResponse|Response
    {
        return $this->listing($request, $this->methods->visible($request->user()), false);
    }

    /** @param Builder<PaymentMethod> $query */
    private function listing(Request $request, Builder $query, bool $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:160'],
            'status' => ['sometimes', 'in:active,inactive,archived,all'],
            'sort' => ['sometimes', 'in:code,english_name,is_active'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        if ($branch) {
            $filters['status'] = 'active';
        }
        match ($filters['status'] ?? 'all') {
            'active' => $query->where('is_active', true),
            'inactive' => $query->where('is_active', false),
            'archived' => $query->onlyTrashed(),
            default => $query->withTrashed(),
        };
        if (($filters['q'] ?? '') !== '') {
            $query->whereRaw('(instr(lower(code), lower(?)) > 0 OR instr(lower(english_name), lower(?)) > 0)', [$filters['q'], $filters['q']]);
        }
        $sort = $filters['sort'] ?? 'code';
        $query->orderBy($sort, $filters['direction'] ?? 'asc');
        if ($sort !== 'code') {
            $query->orderBy('code');
        }

        $methods = $query->paginate(20)->withQueryString();
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($methods);
        }

        $abilities = [];
        foreach (['store', 'update', 'archive', 'restore'] as $action) {
            $abilities[$action] = ! $branch && $this->policy->allows($request->user(), $action);
        }

        return Inertia::render('payment-methods/index', [
            'methods' => $methods,
            'filters' => $filters + ['q' => '', 'status' => 'all', 'sort' => 'code', 'direction' => 'asc'],
            'abilities' => $abilities,
            'catalogOnly' => $branch,
            'base' => $request->getPathInfo(),
            'protectedMethods' => PaymentMethod::PROTECTED_METHODS,
        ]);
    }

    public function catalog(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($this->methods->catalog($request->user(), $branch));
        }

        $this->policy->authorizeCatalog($request->user(), $branch);

        return $this->listing($request, PaymentMethod::active(), true);
    }

    public function store(PaymentMethodRequest $request): JsonResponse|RedirectResponse
    {
        return $this->result($request, $this->methods->create($request->user(), $request->validated()), 201);
    }

    public function update(PaymentMethodRequest $request, string $code): JsonResponse|RedirectResponse
    {
        return $this->result($request, $this->methods->update($request->user(), $code, $request->validated()));
    }

    public function archive(PaymentMethodRequest $request, string $code): JsonResponse|RedirectResponse
    {
        return $this->result($request, $this->methods->archive($request->user(), $code));
    }

    public function restore(PaymentMethodRequest $request, string $code): JsonResponse|RedirectResponse
    {
        return $this->result($request, $this->methods->restore($request->user(), $code));
    }

    private function result(Request $request, PaymentMethod $method, int $status = 200): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json($method, $status) : back();
    }
}
