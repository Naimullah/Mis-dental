<?php

namespace App\Http\Controllers\Platform\ExchangeRates;

use App\Http\Controllers\Controller;
use App\Http\Requests\ExchangeRateRequest;
use App\Models\Clinics\Clinic;
use App\Models\ExchangeRates\ExchangeRate;
use App\Policies\ExchangeRatePolicy;
use App\Services\ExchangeRates\ExchangeRates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ExchangeRateController extends Controller
{
    public function __construct(private readonly ExchangeRates $rates, private readonly ExchangeRatePolicy $policy) {}

    public function index(Request $request): Response
    {
        $this->policy->authorize($request->user(), 'view');

        return $this->listing($request);
    }

    public function clinicIndex(Request $request, Clinic $clinic): Response
    {
        abort_unless($this->policy->canViewClinic($request->user(), $clinic), 403);

        return $this->listing($request, $clinic);
    }

    private function listing(Request $request, ?Clinic $clinic = null): Response
    {
        $text = function (string $key, string $pattern) use ($request): string {
            $value = $request->query($key);

            return is_string($value) && preg_match($pattern, $value) ? $value : '';
        };
        $q = $request->query('q');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'base' => $text('base', '/\A[A-Z]{3}\z/'), 'quote' => $text('quote', '/\A[A-Z]{3}\z/'),
            'from' => $text('from', '/\A\d{4}-\d{2}-\d{2}\z/'), 'to' => $text('to', '/\A\d{4}-\d{2}-\d{2}\z/'),
            'state' => $clinic === null && in_array($request->query('state'), ['archived', 'all'], true) ? $request->query('state') : 'live',
            'sort' => in_array($request->query('sort'), ['exchange_rate', 'source_name'], true) ? $request->query('sort') : 'rate_date',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $query = match ($filters['state']) {
            'archived' => ExchangeRate::onlyTrashed(),
            'all' => ExchangeRate::withTrashed(),
            default => ExchangeRate::query(),
        };
        foreach (['base' => 'base_currency_code', 'quote' => 'quote_currency_code'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }
        if ($filters['from'] !== '') {
            $query->where('rate_date', '>=', $filters['from']);
        }
        if ($filters['to'] !== '') {
            $query->where('rate_date', '<=', $filters['to']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($search) => $search->whereRaw("lower(source_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(base_currency_code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(quote_currency_code) LIKE ? ESCAPE '!'", [$term]));
        }

        return Inertia::render('platform/master-data/exchange-rates/index', [
            'clinicId' => $clinic?->id,
            'filters' => $filters,
            'rates' => $query->orderBy($filters['sort'], $filters['dir'])->orderByDesc('id')->paginate(20)->withQueryString()
                ->through(fn (ExchangeRate $rate): array => [
                    ...$rate->only(['id', 'base_currency_code', 'quote_currency_code', 'exchange_rate', 'rate_date', 'source_name']),
                    'archived' => $rate->trashed(),
                ]),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('code')->pluck('code'),
            'latestDate' => ExchangeRates::latestDate(),
            'abilities' => $this->policy->abilities($request->user()),
        ]);
    }

    public function store(ExchangeRateRequest $request): RedirectResponse
    {
        $this->rates->create($request->user(), $request->validated());

        return back();
    }

    public function update(ExchangeRateRequest $request, int $rate): RedirectResponse
    {
        $this->rates->update($request->user(), $rate, $request->validated());

        return back();
    }

    public function archive(Request $request, int $rate): RedirectResponse
    {
        $this->rates->archive($request->user(), $rate);

        return back();
    }

    public function restore(Request $request, int $rate): RedirectResponse
    {
        $this->rates->restore($request->user(), $rate);

        return back();
    }
}
