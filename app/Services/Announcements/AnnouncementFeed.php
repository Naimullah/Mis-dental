<?php

namespace App\Services\Announcements;

use App\Models\Announcements\AnnouncementPost;
use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What one clinic user may read now: published, started and unexpired notices of their
 * clinic, clinic-wide or for a branch where their membership is currently effective.
 * Language: the reader's, then its base language, then the original text.
 */
class AnnouncementFeed
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @return LengthAwarePaginator<int,array{id:int,title:string,body:string,locale_code:?string,direction:string,branch:?string,published_at:?string}> */
    public function paginate(User $user, string $locale, ?string $search): LengthAwarePaginator
    {
        $branches = $this->effectiveBranches($user);
        abort_unless(count($branches) === 1, 403);
        $now = Date::now()->utc()->format('Y-m-d H:i:s');

        $query = AnnouncementPost::query()
            ->where('status', 'published')
            ->where('published_at', '<=', $now)
            ->where(fn ($expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->where(function ($visible) use ($branches): void {
                $visible->whereRaw('1 = 0');
                foreach ($branches as $clinic => $ids) {
                    $visible->orWhere(fn ($own) => $own->where('clinic_id', $clinic)
                        ->where(fn ($where) => $where->whereNull('branch_id')->orWhereIn('branch_id', $ids)));
                }
            })
            ->with('branch:id,name');

        if (filled($search)) {
            Announcements::search($query, $search);
        }

        $page = $query->orderByDesc('published_at')->orderByDesc('id')->paginate(20)->withQueryString();

        $clinicId = array_key_first($branches);
        $default = (string) DB::table('clinics')->where('id', $clinicId)->value('default_locale_code');
        $chain = array_values(array_unique([$locale, Str::before($locale, '-'), $default, Str::before($default, '-')]));
        $translations = DB::table('announcement_translations as t')
            ->join('locales as l', 'l.code', '=', 't.locale_code')
            ->where('l.is_active', true)
            ->where('t.clinic_id', $clinicId)
            ->whereNull('t.deleted_at')
            ->whereIn('t.announcement_id', $page->getCollection()->modelKeys())
            ->whereIn('t.locale_code', $chain)
            ->get(['t.announcement_id', 't.locale_code', 't.title', 't.body', 'l.text_direction'])
            ->groupBy('announcement_id');

        return $page->through(function (AnnouncementPost $post) use ($chain, $translations): array {
            $options = collect($translations->get($post->id, []))->keyBy('locale_code');
            $chosen = collect($chain)->map(fn (string $code) => $options->get($code))->first(fn ($row) => $row !== null);

            return [
                'id' => $post->id,
                'title' => (string) ($chosen->title ?? $post->title),
                'body' => (string) ($chosen->body ?? $post->body),
                'locale_code' => isset($chosen->locale_code) ? (string) $chosen->locale_code : null,
                'direction' => $chosen === null ? 'auto' : strtolower($chosen->text_direction),
                'branch' => $post->branch?->name,
                'published_at' => $post->published_at?->toIso8601String(),
            ];
        });
    }

    /** @return array<int, list<int>> clinic id => branches with a currently effective membership */
    private function effectiveBranches(User $user): array
    {
        if (! $user->is_active || $user->scope !== 'clinic') {
            return [];
        }

        $result = [];
        $ids = UserBranchMembership::query()->where('user_id', $user->id)->pluck('branch_id');
        foreach (ClinicBranch::query()->whereIn('id', $ids)->get() as $branch) {
            if ($this->access->allows($user, $branch)) {
                $result[(int) $branch->clinic_id][] = (int) $branch->id;
            }
        }

        return $result;
    }
}
