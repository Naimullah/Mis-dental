<?php

return [
    // Consent template types that can back a treatment plan (the patient's decision about treatment). Anaesthesia,
    // radiography and photography consents do not. Changing this list is a clinical and legal decision.
    'consent_types' => ['GENERAL', 'SURGICAL', 'ENDODONTIC', 'IMPLANT', 'ORTHODONTIC'],
];
