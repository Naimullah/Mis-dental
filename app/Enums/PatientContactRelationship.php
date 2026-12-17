<?php

namespace App\Enums;

enum PatientContactRelationship: string
{
    case Parent = 'parent';
    case Spouse = 'spouse';
    case Child = 'child';
    case Sibling = 'sibling';
    case Grandparent = 'grandparent';
    case Grandchild = 'grandchild';
    case OtherRelative = 'other_relative';
    case LegalGuardian = 'legal_guardian';
    case Friend = 'friend';
    case Other = 'other';
}
