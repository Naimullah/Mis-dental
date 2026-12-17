<?php

namespace App\Services\Announcements;

use App\Enums\ClinicStatus;
use App\Models\Announcements\AnnouncementPost;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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

    public function __construct(private readonly AuditTrail $audit) {}

    /** @return array{q: string|null, status: string|null, branch_id: int|string|null, sort: string, direction: string} */
    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(AnnouncementPost::STATUSES)],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'sort' => ['sometimes', Rule::in(['id', 'title', 'status', 'published_at'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'status' => null, 'branch_id' => null, 'sort' => 'id', 'direction' => 'desc'];
    }

    public function paginate(Clinic $clinic, array $filters): LengthAwarePaginator
    {
        $query = AnnouncementPost::query()->where('clinic_id', $clinic->id)
            ->select('announcement_posts.*')
            ->selectSub(DB::table('announcement_translations')->selectRaw('count(*)')
                ->whereColumn('announcement_id', 'announcement_posts.id')->whereNull('deleted_at'), 'translation_count')
            ->with('branch:id,name', 'creator:id,name');

        if (filled($filters['q'])) {
            self::search($query, $filters['q']);
        }
        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }
        if ($filters['branch_id'] !== null) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderByDesc('id')->paginate(20)->withQueryString();
    }

    /** Matches the original or any translation, with LIKE wildcards taken literally. */
    public static function search(Builder $query, string $search): void
    {
        $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $matches = fn ($where, string $table) => $where
            ->whereRaw("LOWER({$table}.title) LIKE ? ESCAPE '!'", [$term])
            ->orWhereRaw("LOWER({$table}.body) LIKE ? ESCAPE '!'", [$term]);

        $query->where(fn ($outer) => $matches($outer, 'announcement_posts')
            ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('announcement_translations')
                ->whereColumn('announcement_translations.announcement_id', 'announcement_posts.id')
                ->whereNull('announcement_translations.deleted_at')
                ->where(fn ($inner) => $matches($inner, 'announcement_translations'))));
    }

    /** @param array<string, mixed> $input */
    public function save(User $actor, Clinic $clinic, ?int $id, array $input): AnnouncementPost
    {
        return $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $id, $input): AnnouncementPost {
            $post = $id === null ? new AnnouncementPost : $this->locked($clinic, $id);
            $this->assertEditable($post);

            $data = Validator::make($this->normalize($input), [
                ...$this->textRules(),
                'branch_id' => ['present', 'nullable', 'integer', Rule::exists('clinic_branches', 'id')
                    ->where(fn ($branch) => $branch->where('clinic_id', $clinic->id)->where('status', '<>', 'closed'))],
                'expires_at' => ['nullable', 'date'],
                'clinic_id' => ['missing'],
                'created_by' => ['missing'],
                'status' => ['missing'],
                'published_at' => ['missing'],
            ])->validate();

            $branch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
            $expires = isset($data['expires_at']) ? Date::parse($data['expires_at'])->utc()->startOfSecond() : null;
            if ($post->status === 'published') {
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
        $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $id, $input): AnnouncementPost {
            $post = $this->locked($clinic, $id);
            if ($post->status !== 'draft') {
                throw ValidationException::withMessages(['status' => __('Only a draft can be published.')]);
            }

            $data = Validator::make($input, ['published_at' => ['nullable', 'date']])->validate();
            $published = isset($data['published_at'])
                ? Date::parse($data['published_at'])->utc()->startOfSecond()
                : Date::now()->utc()->startOfSecond();
            $this->assertExpiryAfter($post->expires_at, $published);

            $post->published_at = $published;
            $post->status = 'published';
            $post->saveOrFail();
            $this->record('published', $actor, $post);

            return $post;
        });
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $id): AnnouncementPost {
            $post = $this->locked($clinic, $id);
            if ($post->status !== 'archived') {
                $post->status = 'archived';
                $post->saveOrFail();
                $this->record('archived', $actor, $post);
            }

            return $post;
        });
    }

    /** @param array<string, mixed> $input */
    public function saveTranslation(User $actor, Clinic $clinic, int $id, string $locale, array $input): void
    {
        $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $id, $locale, $input): AnnouncementPost {
            $post = $this->locked($clinic, $id);
            $this->assertEditable($post);

            $data = Validator::make([...$this->normalize($input), 'locale_code' => $locale], [
                ...$this->textRules(),
                'locale_code' => ['bail', 'required', 'string', 'max:20', Rule::exists('locales', 'code')
                    ->where(fn ($query) => $query->where('is_active', true))],
                'clinic_id' => ['missing'],
                'announcement_id' => ['missing'],
            ], ['locale_code.exists' => __('Choose an active language.')])->validate();

            $where = ['clinic_id' => $clinic->id, 'announcement_id' => $post->id, 'locale_code' => $locale];
            $current = DB::table('announcement_translations')->where($where)->whereNull('deleted_at')->first(['title', 'body']);
            if ($current !== null && $current->title === $data['title'] && $current->body === $data['body']) {
                return $post;
            }

            DB::table('announcement_translations')->updateOrInsert($where, ['title' => $data['title'], 'body' => $data['body'], 'deleted_at' => null]);
            $this->recordTranslation($current === null ? 'created' : 'updated', $actor, $post, $locale);

            return $post;
        });
    }

    public function removeTranslation(User $actor, Clinic $clinic, int $id, string $locale): void
    {
        $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $id, $locale): AnnouncementPost {
            $post = $this->locked($clinic, $id);
            $this->assertEditable($post);

            if (DB::table('announcement_translations')->where(['announcement_id' => $post->id, 'locale_code' => $locale])->whereNull('deleted_at')->update(['deleted_at' => now()]) > 0) {
                $this->recordTranslation('removed', $actor, $post, $locale);
            }

            return $post;
        });
    }

    /** @param Closure(Clinic): AnnouncementPost $operation */
    private function write(User $actor, Clinic $clinic, Closure $operation): AnnouncementPost
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_ANNOUNCEMENTS);

        return DB::transaction(function () use ($clinic, $operation): AnnouncementPost {
            $locked = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($locked->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
            }

            return $operation($locked);
        });
    }

    /** Another clinic's announcement does not exist as far as this clinic is concerned. */
    private function locked(Clinic $clinic, int $id): AnnouncementPost
    {
        return AnnouncementPost::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
    }

    private function assertEditable(AnnouncementPost $post): void
    {
        if ($post->status === 'archived') {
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
    private function textRules(): array
    {
        return [
            'title' => ['bail', 'required', 'string', 'max:200', SafeText::rule()],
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
