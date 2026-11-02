<?php

namespace App\Enums;

enum DocumentKind: string
{
    case BirthCertificate     = 'birth_certificate';
    case ResidenceCertificate = 'residence_certificate';
    case OldDocument          = 'old_document';
    case LossDeclaration      = 'loss_declaration';
    case MedicalCertificate   = 'medical_certificate';
    case IdentityCardCopy     = 'identity_card_copy';
    case SchoolCertificate    = 'school_certificate';

    public function label(): string
    {
        return match ($this) {
            self::BirthCertificate     => 'شهادة الميلاد (S12)',
            self::ResidenceCertificate => 'شهادة الإقامة',
            self::OldDocument          => 'نسخة من الوثيقة القديمة',
            self::LossDeclaration      => 'تصريح بالضياع',
            self::MedicalCertificate   => 'شهادة طبية',
            self::IdentityCardCopy     => 'نسخة من بطاقة التعريف',
            self::SchoolCertificate    => 'الشهادة المدرسية (شهادة التمدرس)',
        };
    }
}