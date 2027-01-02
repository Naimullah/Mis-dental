<?php

namespace App\Models\Announcements;

use App\Enums\AnnouncementStatus;
use Database\Factories\Announcements\AnnouncementPostFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Carbon\CarbonImmutable;

/**
 * P05.04 an internal notice of one clinic, for the whole clinic or one branch. Not a public
 * website post. Changed only through the Announcements service; never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int|null $branch_id
 * @property string $title
 * @property string $body
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $expires_at
 * @property int $created_by
 * @property AnnouncementStatus $status
 */
class AnnouncementPost extends Model
{
    /** @use HasFactory<AnnouncementPostFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['status' => AnnouncementStatus::class, 'published_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime'];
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
