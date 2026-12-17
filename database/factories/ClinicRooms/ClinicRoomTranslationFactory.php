<?php

namespace Database\Factories\ClinicRooms;

use App\Models\ClinicRooms\ClinicRoom;
use Illuminate\Database\Eloquent\Factories\Factory;

final class ClinicRoomTranslationFactory extends Factory
{
    public function definition(): array
    {
        return ['display_name' => 'Synthetic room '.fake()->numerify('###')];
    }

    public function forRoom(ClinicRoom $room, string $locale): static
    {
        return $this->state(['clinic_id' => $room->clinic_id, 'room_id' => $room->id, 'locale_code' => $locale]);
    }
}
