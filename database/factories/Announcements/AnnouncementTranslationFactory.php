<?php

namespace Database\Factories\Announcements;

use App\Models\Announcements\AnnouncementPost;
use App\Models\Announcements\AnnouncementTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AnnouncementTranslation> */
final class AnnouncementTranslationFactory extends Factory
{
    public function forPost(AnnouncementPost $post, string $locale = 'en'): static
    {
        return $this->state(['clinic_id' => $post->clinic_id, 'announcement_id' => $post->id, 'locale_code' => $locale]);
    }

    public function definition(): array
    {
        return ['title' => 'Staff meeting', 'body' => 'Please meet at reception.'];
    }
}
