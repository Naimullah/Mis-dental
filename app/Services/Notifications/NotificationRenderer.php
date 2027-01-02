<?php

namespace App\Services\Notifications;

use App\Models\Clinics\Clinic;
use App\Models\Notifications\NotificationTemplate;
use App\Models\Patients\Patient;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Shared plain-text resolution for authorized template and delivery workflows. */
final class NotificationRenderer
{
    public function locales(Clinic $clinic): Builder
    {
        return DB::table('clinic_supported_locales as c')->join('locales as l', 'l.code', '=', 'c.locale_code')
            ->where('c.clinic_id', $clinic->id)->where('c.is_enabled', true)->where('l.is_active', true);
    }

    /**
     * @param array<string,string> $values
     * @return array{template_id:int,locale_code:string,subject:string,body:string}|null
     */
    public function render(Clinic $clinic, Patient $patient, string $event, string $channel, array $values): ?array
    {
        abort_unless((int) $patient->getAttribute('clinic_id') === $clinic->id, 403);
        $locale = $patient->preferred_locale_code ?? $clinic->default_locale_code;
        if (! $this->locales($clinic)->where('l.code', $locale)->exists()
            || ! in_array($event, config()->array('notification-templates.events'), true)
            || ! in_array($channel, config()->array('notification-templates.channels'), true)) {
            return null;
        }
        $row = NotificationTemplate::where('clinic_id', $clinic->id)->where('is_active', true)
            ->where('event_code', $event)->where('channel', $channel)->where('locale_code', $locale)->first();
        if (! $row) {
            return null;
        }
        $values['clinic_name'] = $clinic->name;

        return [
            'template_id' => $row->id,
            'locale_code' => $locale,
            'subject' => NotificationText::render($row->subject, 'subject', $values),
            'body' => NotificationText::render($row->body_template, 'body_template', $values),
        ];
    }
}
