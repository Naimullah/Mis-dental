<?php

namespace App\Models\Announcements;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * P05.04 an internal notice of one clinic, for the whole clinic or one branch. Not a public
 * website post. Changed only through the Announcements service; never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int|null $branch_id
 * @property string $title
 * @property string $body
 * @property Carbon|null $published_at
 * @property Carbon|null $expires_at
 * @property int $created_by
 * @property 'draft'|'published'|'archived' $status
 */
class AnnouncementPost extends Model
{
    public const STATUSES = ['draft', 'published', 'archived'];

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'branch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
