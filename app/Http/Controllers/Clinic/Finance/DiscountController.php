<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\DiscountRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Finance\DiscountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DiscountController extends Controller
{
    public function __construct(private readonly DiscountService $discounts) {}

    /** The discounts of one invoice, reason included: the route needs the discount view permission. */
    public function index(Request $request, string $clinic, ClinicBranch $branch, int $invoice): JsonResponse
    {
        abort_if($request->query() !== [], 422);
        $rows = $this->discounts->visible($request->user(), $branch, $invoice)->orderByDesc('id')->get()->makeVisible('reason');

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function store(DiscountRequest $request, string $clinic, ClinicBranch $branch, int $invoice): RedirectResponse
    {
        $this->discounts->create($request->user(), $branch, $invoice, $request->validated());

        return back(303);
    }

    public function update(DiscountRequest $request, string $clinic, ClinicBranch $branch, int $invoice, int $discount): RedirectResponse
    {
        $this->discounts->update($request->user(), $branch, $invoice, $discount, $request->validated());

        return back(303);
    }

    public function approve(DiscountRequest $request, string $clinic, ClinicBranch $branch, int $invoice, int $discount): RedirectResponse
    {
        $this->discounts->approve($request->user(), $branch, $invoice, $discount);

        return back(303);
    }

    public function reject(DiscountRequest $request, string $clinic, ClinicBranch $branch, int $invoice, int $discount): RedirectResponse
    {
        $this->discounts->reject($request->user(), $branch, $invoice, $discount);

        return back(303);
    }

    public function revoke(DiscountRequest $request, string $clinic, ClinicBranch $branch, int $invoice, int $discount): RedirectResponse
    {
        $this->discounts->revoke($request->user(), $branch, $invoice, $discount);

        return back(303);
    }

    public function archive(DiscountRequest $request, string $clinic, ClinicBranch $branch, int $invoice, int $discount): RedirectResponse
    {
        $this->discounts->archive($request->user(), $branch, $invoice, $discount);

        return back(303);
    }

    public function restore(DiscountRequest $request, string $clinic, ClinicBranch $branch, int $invoice, int $discount): RedirectResponse
    {
        $this->discounts->restore($request->user(), $branch, $invoice, $discount);

        return back(303);
    }
}
