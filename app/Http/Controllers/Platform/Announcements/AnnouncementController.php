<?php

namespace App\Http\Controllers\Platform\Announcements;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Models\Announcements\AnnouncementPost;
use App\Enums\AnnouncementStatus;
use App\Http\Requests\AnnouncementPostRequest;
use App\Http\Requests\AnnouncementTranslationRequest;
use App\Policies\AnnouncementTranslationPolicy;
use App\Policies\AnnouncementPostPolicy;
use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Services\Announcements\Announcements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** P05.04/P05.05 platform management of one clinic's announcements. There is no delete. */
class AnnouncementController extends Controller
{
    public function __construct(private readonly Announcements $announcements, private readonly AnnouncementPostPolicy $policy,
        private readonly AnnouncementTranslationPolicy $translations) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $scope = $this->policy->authorize($request->user(), $clinic);
        $filters = $this->announcements->filters($request);
        $page = $this->announcements->paginate($request->user(), $clinic, $filters);
        $ids = array_values($page->getCollection()->map(fn (AnnouncementPost $post): int => $post->id)->all());

        return Inertia::render('platform/tenants/clinics/announcements/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'url' => route('platform.tenants.clinics.announcements.index', $clinic, false),
            'filters' => $filters,
            'translationEditor' => $this->editor($request, $clinic, $ids),
            'announcements' => $page->through(fn (AnnouncementPost $post): array => [
                'id' => $post->id,
                'branch_id' => $post->branch_id,
                'branch' => $post->branch?->name,
                'title' => $post->title,
                'body' => $post->body,
                'status' => $post->status->value,
                'published_at' => $post->published_at?->toIso8601String(),
                'expires_at' => $post->expires_at?->toIso8601String(),
                'created_by' => $post->creator?->name,
                'translation_count' => (int) $post->getAttribute('translation_count'),
            ]),
            'branches' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)->whereIn('id', $scope['branches'])
                ->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::UPDATE_ANNOUNCEMENT_POSTS),
            'canCreate' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::CREATE_ANNOUNCEMENT_POSTS),
            'canPostClinicWide' => $scope['wide'],
        ]);
    }

    public function store(AnnouncementPostRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->announcements->save($request->user(), $clinic, null, $request->validated());

        return back();
    }

    public function update(AnnouncementPostRequest $request, Clinic $clinic, int $announcement): RedirectResponse
    {
        $this->announcements->save($request->user(), $clinic, $announcement, $request->validated());

        return back();
    }

    public function publish(AnnouncementPostRequest $request, Clinic $clinic, int $announcement): RedirectResponse
    {
        $this->announcements->publish($request->user(), $clinic, $announcement, $request->validated());

        return back();
    }

    public function archive(AnnouncementPostRequest $request, Clinic $clinic, int $announcement): RedirectResponse
    {
        $this->announcements->archive($request->user(), $clinic, $announcement);

        return back();
    }

    public function translations(Request $request, Clinic $clinic, int $announcement): Response
    {
        $post = $this->translations->post($request->user(), $clinic, $announcement, 'view');
        $base = route('platform.tenants.clinics.announcements.index', $clinic, false);
        $editor = $this->editor($request, $clinic, [$post->id]);

        return Inertia::render('platform/tenants/clinics/announcements/translations', [
            'clinic' => $clinic->only(['id', 'name']),
            'backUrl' => $base,
            'url' => "{$base}/{$post->id}/translations",
            'original' => $post->only(['title', 'body']),
            'rows' => $editor['byPost']->get($post->id, []),
            'languageOptions' => $editor['languageOptions'],
            'abilities' => $editor['abilities'],
            'readOnly' => $editor['readOnly'] || $post->status === AnnouncementStatus::Archived,
        ]);
    }

    /** @param list<int> $visibleIds
     * @return array<string,mixed>
     */
    private function editor(Request $request, Clinic $clinic, array $visibleIds): array
    {
        $abilities = $this->translations->abilities($request->user(), $clinic);
        $rows = DB::table('announcement_translations')->where('clinic_id', $clinic->id)
            ->whereIn('announcement_id', $visibleIds)->orderBy('locale_code')
            ->select(['announcement_id', 'locale_code'])
            ->selectRaw('CASE WHEN deleted_at IS NULL THEN title END AS title, CASE WHEN deleted_at IS NULL THEN body END AS body')
            ->get()->groupBy('announcement_id');

        return [
            'byPost' => $rows,
            'languageOptions' => Locale::query()->orderBy('code')->get(['code', 'english_name', 'text_direction', 'is_active'])
                ->map(fn (Locale $locale): array => [
                    'code' => $locale->code, 'english_name' => $locale->english_name,
                    'text_direction' => $locale->text_direction, 'available' => $locale->is_active,
                ]),
            'abilities' => $abilities,
            'readOnly' => $clinic->status === ClinicStatus::Closed,
        ];
    }

    public function changeTranslation(AnnouncementTranslationRequest $request, Clinic $clinic, int $announcement, string $locale): RedirectResponse
    {
        $this->announcements->changeTranslation($request->user(), $clinic, $announcement, $locale, $request->action(), $request->validated());

        return back();
    }
}
