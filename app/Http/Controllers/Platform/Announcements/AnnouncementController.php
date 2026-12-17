<?php

namespace App\Http\Controllers\Platform\Announcements;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Models\Announcements\AnnouncementPost;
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
    public function __construct(private readonly Announcements $announcements) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $filters = $this->announcements->filters($request);

        return Inertia::render('platform/tenants/clinics/announcements/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'url' => route('platform.tenants.clinics.announcements.index', $clinic, false),
            'filters' => $filters,
            'announcements' => $this->announcements->paginate($clinic, $filters)->through(fn (AnnouncementPost $post): array => [
                'id' => $post->id,
                'branch_id' => $post->branch_id,
                'branch' => $post->branch?->name,
                'title' => $post->title,
                'body' => $post->body,
                'status' => $post->status,
                'published_at' => $post->published_at?->toIso8601String(),
                'expires_at' => $post->expires_at?->toIso8601String(),
                'created_by' => $post->creator?->name,
                'translation_count' => (int) $post->getAttribute('translation_count'),
            ]),
            'branches' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)->where('status', '<>', 'closed')
                ->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'canManage' => $this->canManage($request, $clinic),
        ]);
    }

    public function store(Request $request, Clinic $clinic): RedirectResponse
    {
        $this->announcements->save($request->user(), $clinic, null, $request->all());

        return back();
    }

    public function update(Request $request, Clinic $clinic, int $announcement): RedirectResponse
    {
        $this->announcements->save($request->user(), $clinic, $announcement, $request->all());

        return back();
    }

    public function publish(Request $request, Clinic $clinic, int $announcement): RedirectResponse
    {
        $this->announcements->publish($request->user(), $clinic, $announcement, $request->only('published_at'));

        return back();
    }

    public function archive(Request $request, Clinic $clinic, int $announcement): RedirectResponse
    {
        $this->announcements->archive($request->user(), $clinic, $announcement);

        return back();
    }

    public function translations(Request $request, Clinic $clinic, int $announcement): Response
    {
        $post = AnnouncementPost::query()->where('clinic_id', $clinic->id)->findOrFail($announcement);
        $base = route('platform.tenants.clinics.announcements.index', $clinic, false);

        return Inertia::render('platform/tenants/clinics/announcements/translations', [
            'clinic' => $clinic->only(['id', 'name']),
            'backUrl' => $base,
            'url' => "{$base}/{$post->id}/translations",
            'original' => $post->only(['title', 'body']),
            // Not named "translations" or "locales": those shared props feed the interface language.
            'rows' => DB::table('announcement_translations')->where('announcement_id', $post->id)->whereNull('deleted_at')
                ->orderBy('locale_code')->get(['locale_code', 'title', 'body']),
            'languageOptions' => Locale::query()->orderBy('code')->get(['code', 'english_name', 'text_direction', 'is_active'])
                ->map(fn (Locale $locale): array => [
                    'code' => $locale->code,
                    'english_name' => $locale->english_name,
                    'text_direction' => $locale->text_direction,
                    'available' => $locale->is_active,
                ]),
            'canManage' => $post->status !== 'archived' && $this->canManage($request, $clinic),
        ]);
    }

    public function saveTranslation(Request $request, Clinic $clinic, int $announcement, string $locale): RedirectResponse
    {
        $this->announcements->saveTranslation($request->user(), $clinic, $announcement, $locale, $request->all());

        return back();
    }

    public function removeTranslation(Request $request, Clinic $clinic, int $announcement, string $locale): RedirectResponse
    {
        $this->announcements->removeTranslation($request->user(), $clinic, $announcement, $locale);

        return back();
    }

    private function canManage(Request $request, Clinic $clinic): bool
    {
        return $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_ANNOUNCEMENTS);
    }
}
