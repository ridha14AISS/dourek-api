<?php

namespace App\Services;

use App\Enums\DocumentKind;
use App\Enums\DocumentType;
use App\Enums\RequestReason;

class DocumentRequirements
{
    /** @return DocumentKind[] */
    public static function for(DocumentType $type, RequestReason $reason, bool $student = false): array
    {
        // مطلوبتان في كل الطلبات
        $kinds = [DocumentKind::BirthCertificate, DocumentKind::ResidenceCertificate];

        if ($reason === RequestReason::Renewal) {
            $kinds[] = DocumentKind::OldDocument;
        }

        if ($reason === RequestReason::Loss) {
            $kinds[] = DocumentKind::LossDeclaration;
        }

        if ($type === DocumentType::DrivingLicense) {
            $kinds[] = DocumentKind::MedicalCertificate;
        }

        if ($type === DocumentType::Passport) {
            $kinds[] = DocumentKind::IdentityCardCopy;
        }

        if ($student && self::studentEligible($type, $reason)) {
            $kinds[] = DocumentKind::SchoolCertificate;
        }

        return $kinds;
    }

    /** الأولوية خاصة ببطاقة التعريف لأول مرة فقط */
    public static function studentEligible(DocumentType $type, RequestReason $reason): bool
    {
        return $type === DocumentType::IdentityCard && $reason === RequestReason::FirstTime;
    }
}