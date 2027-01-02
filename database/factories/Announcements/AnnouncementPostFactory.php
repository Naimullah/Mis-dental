<?php

namespace Database\Factories\Announcements;

use App\Models\Announcements\AnnouncementPost;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AnnouncementPost> */
final class AnnouncementPostFactory extends Factory
{
    /** Supply the existing clinic with for($clinic). */
    public function definition(): array
    {
        return [
            'branch_id' => null, 'created_by' => User::factory(),
            'title' => 'Internal notice', 'body' => 'Team meeting this week.',
            'status' => 'draft',
        ];
    }
}
