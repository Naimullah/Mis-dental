<?php

namespace App\Models\Announcements;

use Database\Factories\Announcements\AnnouncementTranslationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Composite identity. Service mutations always bind the parent and language together.
 * @property int $clinic_id
 * @property int $announcement_id
 * @property string $locale_code
 * @property string $title
 * @property string $body
 * @property string|null $deleted_at
 */
final class AnnouncementTranslation extends Model
{
    /** @use HasFactory<AnnouncementTranslationFactory> */
    use HasFactory;

    public $timestamps = false;
    public $incrementing = false;
    protected $primaryKey = null;
    protected $guarded = ['*'];

    /** @return Builder<self> */
    public static function forPost(AnnouncementPost $post, bool $removed = false): Builder
    {
        $query = self::query()->where('clinic_id', $post->clinic_id)->where('announcement_id', $post->id);

        return $removed ? $query->whereNotNull('deleted_at') : $query->whereNull('deleted_at');
    }

    protected function setKeysForSelectQuery($query)
    {
        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'))
            ->where('announcement_id', $this->getRawOriginal('announcement_id'))
            ->where('locale_code', $this->getRawOriginal('locale_code'));
    }

    protected function setKeysForSaveQuery($query)
    {
        return $this->setKeysForSelectQuery($query);
    }
}
