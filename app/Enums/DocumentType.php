<?php

namespace App\Enums;

enum DocumentType: string
{
    case IdentityCard   = 'identity_card';
    case Passport       = 'passport';
    case DrivingLicense = 'driving_license';

    public function label(): string
    {
        return match ($this) {
            self::IdentityCard   => 'بطاقة التعريف الوطنية',
            self::Passport       => 'جواز السفر',
            self::DrivingLicense => 'رخصة السياقة',
        };
    }
}