<?php

/*
| Allowed room types. The database only checks that a type is an uppercase identifier, so a type can be
| added here without a migration. Never remove a type that rooms already use.
*/
return [
    'room_types' => ['CONSULTATION', 'TREATMENT', 'SURGERY', 'RADIOLOGY', 'STERILIZATION', 'OTHER'],
];
