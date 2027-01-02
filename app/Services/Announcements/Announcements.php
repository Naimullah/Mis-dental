<?php

namespace App\Services\Announcements;

use App\Enums\ClinicStatus;
use App\Models\Announcements\AnnouncementPost;
use App\Models\Announcements\AnnouncementTranslation;
use App\Policies\AnnouncementTranslationPolicy;
use App\Models\Clinics\Clinic;
use App\Enums\AnnouncementStatus;
use App\Policies\AnnouncementPostPolicy;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Closure;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * P05.04/P05.05 management of a clinic's internal announcements and their translations.
 * Lifecycle: draft → published → archived (final). A future publication time schedules the
 * notice; expiry is derived from the time. Text is plain text and is never rendered as HTML.
 */
class Announcements
{
    private const BODY_MAX = 10000;

    public function __construct(private readonly AuditTrail $audit, private readonly AnnouncementPostPolicy $policy,
        private readonly AnnouncementTranslationPolicy $translations) {}

    /** @return array{q:?string,status:?string,branch_id:?int,sort:string,direction:'asc'|'desc'} */
    public function filters(Request $request): array
    {
        $values = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_column(AnnouncementStatus::cases(), 'value'))],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'sort' => ['sometimes', Rule::in(['id', 'title', 'status', 'published_at'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]);

        return [
            'q' => isset($values['q']) ? (string) $values['q'] : null,
            'status' => isset($values['status']) ? (string) $values['status'] : null,
            'branch_id' => isset($values['branch_id']) ? (int) $values['branch_id'] : null,
            'sort' => (string) ($values['sort'] ?? 'id'),
            'direction' => ($values['direction'] ?? null) === 'asc' ? 'asc' : 'desc',
        ];
    }

    /**
     * @param array{q:?string,status:?string,branch_id:?int,sort:string,direction:'asc'|'desc'} $filters
     * @return LengthAwarePaginator<int,AnnouncementPost>
     */
    public function paginate(User $actor, Clinic $clinic, array $filters): LengthAwarePaginator
    {
        $query = $this->policy->visible($actor, $clinic)
            ->select('announcement_posts.*')
            ->selectSub(DB::table('announcement_translations')->selectRaw('count(*)')
                ->whereColumn('announcement_translations.clinic_id', 'announcement_posts.clinic_id')
                    ->whereColumn('announcement_id', 'announcement_posts.id')->whereNull('deleted_at'), 'translation_count')
            ->with('branch:id,name', 'creator:id,name');

        if (filled($filters['q'])) {
            self::search($query, $filters['q']);
        }
        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }
        if ($filters['branch_id'] !== null) {
            $this->policy->audience($actor, $clinic, (int) $filters['branch_id']);
            $query->where('branch_id', (int) $filters['branch_id']);
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderByDesc('id')->paginate(20)->withQueryString();
    }

    /**
     * Matches the original or any translation, with LIKE wildcards taken literally.
     * @param Builder<AnnouncementPost> $query
     */
    public static function search(Builder $query, string $search): void
    {
        $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $matches = fn ($where, string $table) => $where
            ->whereRaw("LOWER({$table}.title) LIKE ? ESCAPE '!'", [$term])
            ->orWhereRaw("LOWER({$table}.body) LIKE ? ESCAPE '!'", [$term]);

        $query->where(fn ($outer) => $matches($outer, 'announcement_posts')
            ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('announcement_translations')
                ->whereColumn('announcement_translations.clinic_id', 'announcement_posts.clinic_id')
                ->whereColumn('announcement_translations.announcement_id', 'announcement_posts.id')
                ->whereNull('announcement_translations.deleted_at')
                ->where(fn ($inner) => $matches($inner, 'announcement_translations'))));
    }

    /** @param array<string, mixed> $input */
    public function save(User $actor, Clinic $clinic, ?int $id, array $input): AnnouncementPost
    {
        return $this->write($actor, $clinic, $id === null ? 'create' : 'update', function (Clinic $clinic) use ($actor, $id, $input): AnnouncementPost {
            $post = $id === null ? new AnnouncementPost : $this->locked($actor, $clinic, $id);
            $this->assertEditable($post);

            $data = Validator::make($this->normalize($input), [
                ...$this->textRules(180),
                'branch_id' => ['present', 'nullable', 'integer', Rule::exists('clinic_branches', 'id')
                    ->where(fn ($branch) => $branch->where('clinic_id', $clinic->id)->where('status', '<>', 'closed'))],
                'expires_at' => ['nullable', 'date'],
                'clinic_id' => ['missing'],
                'created_by' => ['missing'],
                'status' => ['missing'],
                'published_at' => ['missing'],
            ])->validate();

            $branch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
            $this->policy->audience($actor, $clinic, $branch);
            $expires = isset($data['expires_at']) ? Date::parse($data['expires_at'])->utc()->startOfSecond() : null;
            if ($post->status === AnnouncementStatus::Published) {
                if ($post->branch_id !== $branch) {
                    throw ValidationException::withMessages(['branch_id' => __('The branch of a published announcement cannot be changed.')]);
                }
                $this->assertExpiryAfter($expires, $post->published_at);
            }

            $created = ! $post->exists;
            if ($created) {
                $post->clinic_id = $clinic->id;
                $post->created_by = $actor->id;
            }
            $unchanged = ! $created && $post->title === $data['title'] && $post->body === $data['body']
                && $post->branch_id === $branch && $post->expires_at?->getTimestamp() === $expires?->getTimestamp();
            if ($unchanged) {
                return $post;
            }

            $post->title = $data['title'];
            $post->body = $data['body'];
            $post->branch_id = $branch;
            $post->expires_at = $expires;
            $post->saveOrFail();
            $this->record($created ? 'created' : 'updated', $actor, $post);

            return $post;
        });
    }

    /** @param array<string, mixed> $input an optional future publication time */
    public function publish(User $actor, Clinic $clinic, int $id, array $input): void
    {
        $this->write($actor, $clinic, 'update', function (Clinic $clinic) use ($actor, $id, $input): AnnouncementPost {
            $post = $this->locked($actor, $clinic, $id);
            if (! $post->status->permits(AnnouncementStatus::Published)) {
                throw ValidationException::withMessages(['status' => __('Only a draft can be published.')]);
            }

            $data = Validator::make($input, ['published_at' => ['nullable', 'date']])->validate();
            $now = Date::now()->utc()->startOfSecond();
            $published = isset($data['published_at'])
                ? Date::parse($data['published_at'])->utc()->startOfSecond()
                : $now;
            if ($published < $now) {
                throw ValidationException::withMessages(['published_at' => __('Choose now or a future publication time.')]);
            }
            $this->assertExpiryAfter($post->expires_at, $published);

            $post->published_at = $published;
            $post->status = AnnouncementStatus::Published;
            $post->saveOrFail();
            $this->record('published', $actor, $post);

            return $post;
        });
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->write($actor, $clinic, 'update', function (Clinic $clinic) use ($actor, $id): AnnouncementPost {
            $post = $this->locked($actor, $clinic, $id);
            if (! $post->status->permits(AnnouncementStatus::Archived)) {
                throw ValidationException::withMessages(['status' => __('An archived announcement cannot be changed.')]);
            }
            $post->status = AnnouncementStatus::Archived;
            $post->saveOrFail();
            $this->record('archived', $actor, $post);

            return $post;
        });
    }

    /** @param array<string, mixed> $input */
    public function changeTranslation(User $actor, Clinic $clinic, int $id, string $locale, string $action, array $input): void
    {
        abort_unless(in_array($action, ['create', 'update', 'remove', 'restore'], true), 403);
        $this->write($actor, $clinic, 'view', function (Clinic $clinic) use ($actor, $id, $locale, $action, $input): AnnouncementPost {
            $post = $this->translations->post($actor, $clinic, $id, $action, true);
            $this->assertEditable($post);
            $key = ['clinic_id' => $clinic->id, 'announcement_id' => $id, 'locale_code' => $locale];
            $row = AnnouncementTranslation::query()->where($key)->lockForUpdate()->first();
            if ($action === 'create' && $row) {
                throw ValidationException::withMessages(['locale_code' => __('This language already has a current or removed translation.')]);
            }
            if ($action !== 'create' && (! $row || ($row->deleted_at !== null) !== ($action === 'restore'))) {
                throw ValidationException::withMessages(['locale_code' => __('The translation has changed. Refresh and try again.')]);
            }
            $query = AnnouncementTranslation::forPost($post, $action === 'restore')->where('locale_code', $locale);
            if ($action === 'remove') {
                $changed = $query->update(['deleted_at' => now('UTC')]);
                $event = 'removed';
            } else {
                // Restoration validates the retained text without accepting replacement content.
                $source = $action === 'restore' ? ['title' => $row->title, 'body' => $row->body] : $this->normalize($input);
                $data = Validator::make([...$source, 'locale_code' => $locale], [
                    ...$this->textRules(),
                    'locale_code' => ['bail', 'required', 'string', 'max:20', Rule::exists('locales', 'code')
                        ->where(fn ($query) => $query->where('is_active', true))],
                ], ['locale_code.exists' => __('Choose an active language.')])->validate();
                $text = ['title' => $data['title'], 'body' => $data['body']];
                if ($action === 'restore') {
                    $changed = $query->update(['deleted_at' => null]);
                    $event = 'restored';
                } elseif ($action === 'create') {
                    $changed = (int) DB::table('announcement_translations')->insert($key + $text);
                    $event = 'created';
                } else {
                    if ($row->title === $text['title'] && $row->body === $text['body']) {
                        return $post;
                    }
                    $changed = $query->update($text);
                    $event = 'updated';
                }
            }
            if ($changed !== 1) {
                throw ValidationException::withMessages(['locale_code' => __('The translation has changed. Refresh and try again.')]);
            }
            $this->recordTranslation($event, $actor, $post, $locale);

            return $post;
        });
    }

    /** @param Closure(Clinic): AnnouncementPost $operation */
    private function write(User $actor, Clinic $clinic, string $action, Closure $operation): AnnouncementPost
    {
        return DB::transaction(function () use ($actor, $clinic, $action, $operation): AnnouncementPost {
            $this->policy->authorize($actor, $clinic, $action);
            $locked = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($locked->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
            }

            return $operation($locked);
        });
    }

    /** Another clinic's announcement does not exist as far as this clinic is concerned. */
    private function locked(User $actor, Clinic $clinic, int $id): AnnouncementPost
    {
        return $this->policy->visible($actor, $clinic)->lockForUpdate()->findOrFail($id);
    }

    private function assertEditable(AnnouncementPost $post): void
    {
        if ($post->status === AnnouncementStatus::Archived) {
            throw ValidationException::withMessages(['status' => __('An archived announcement cannot be changed.')]);
        }
    }

    private function assertExpiryAfter(?\DateTimeInterface $expires, ?\DateTimeInterface $published): void
    {
        if ($expires !== null && $published !== null && $expires <= $published) {
            throw ValidationException::withMessages(['expires_at' => __('The expiry time must be after the publication time.')]);
        }
    }

    /** @return array<string, list<mixed>> */
    private function textRules(int $limit = 200): array
    {
        return [
            'title' => ['bail', 'required', 'string', 'max:'.$limit, SafeText::rule()],
            'body' => ['bail', 'required', 'string', 'max:'.self::BODY_MAX, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($problem = SafeText::problem(str_replace("\n", '', $value))) !== null) {
                    $fail($problem);
                }
            }],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalize(array $input): array
    {
        if (is_string($input['title'] ?? null)) {
            $input['title'] = SafeText::normalize($input['title']);
        }
        if (is_string($input['body'] ?? null)) {
            $input['body'] = SafeText::normalize(str_replace(["\r\n", "\r"], "\n", $input['body']));
        }

        return $input;
    }

    private function record(string $event, User $actor, AnnouncementPost $post): void
    {
        $this->audit->record("announcement.{$event}", 'announcement', $post->id.$this->branchSuffix($post), $actor, clinicId: $post->clinic_id);
    }

    private function recordTranslation(string $event, User $actor, AnnouncementPost $post, string $locale): void
    {
        $this->audit->record("announcement_translation.{$event}", 'announcement_translation', "{$post->id}:{$locale}".$this->branchSuffix($post), $actor, clinicId: $post->clinic_id);
    }

    private function branchSuffix(AnnouncementPost $post): string
    {
        return $post->branch_id === null ? '' : ":branch:{$post->branch_id}";
    }
}
