<?php

namespace App\Enums;

enum AnnouncementStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';

    public function permits(self $next): bool
    {
        return match ($this) {
            self::Draft => $next === self::Published || $next === self::Archived,
            self::Published => $next === self::Archived,
            self::Archived => false,
        };
    }
}
