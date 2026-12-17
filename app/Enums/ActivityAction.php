<?php

namespace App\Enums;

/** القائمة الثابتة للعمليات التي تُكتب في سجل النشاط */
enum ActivityAction: string
{
    // مراجعة الملفات ومعالجتها
    // (المراجعة عن بعد وطلبات التصحيح أُلغيت مع رفع الوثائق؛ تبقى حالاتها لقراءة السجل القديم)
    case ReviewApproved       = 'review_approved';
    case CorrectionRequested  = 'correction_requested';
    case CorrectionNoteEdited = 'correction_note_edited';
    case ProcessingStarted    = 'processing_started';
    case DossierReady         = 'dossier_ready';
    case DossierRejected      = 'dossier_rejected';
    case CheckedIn            = 'checked_in';
    case DocumentDelivered    = 'document_delivered';
    case AbsenceReverted      = 'absence_reverted';
    case BirthDateCorrected   = 'birth_date_corrected';

    // حسابات الأعوان
    case AgentCreated       = 'agent_created';
    case AgentSuspended     = 'agent_suspended';
    case AgentReactivated   = 'agent_reactivated';
    case AgentPasswordReset = 'agent_password_reset';
    case AgentDeleted       = 'agent_deleted';

    // الأيام والفترات
    case DayClosed      = 'day_closed';
    case DayReopened    = 'day_reopened';
    case SlotsGenerated = 'slots_generated';
    case SlotUpdated    = 'slot_updated';
    case SlotDeleted    = 'slot_deleted';

    // إدارة
    case DocumentsPurged = 'documents_purged';
    case LogExported     = 'log_exported';

    // النظام الآلي
    case MarkedAbsent = 'marked_absent';
    case ReminderSent = 'reminder_sent';

    public function label(): string
    {
        return match ($this) {
            self::ReviewApproved       => 'مراجعة الملف وقبوله',
            self::CorrectionRequested  => 'طلب تصحيح',
            self::CorrectionNoteEdited => 'تعديل ملاحظة التصحيح',
            self::ProcessingStarted    => 'بدء المعالجة',
            self::DossierReady         => 'جاهز للاستلام',
            self::DossierRejected      => 'رفض نهائي',
            self::CheckedIn            => 'تسجيل الحضور',
            self::DocumentDelivered    => 'تسليم الوثيقة',
            self::AbsenceReverted      => 'إلغاء الغياب',
            self::BirthDateCorrected   => 'تصحيح تاريخ الميلاد',
            self::AgentCreated         => 'إنشاء حساب عون',
            self::AgentSuspended       => 'إيقاف حساب عون',
            self::AgentReactivated     => 'إعادة تفعيل حساب عون',
            self::AgentPasswordReset   => 'تعيين كلمة مرور جديدة لعون',
            self::AgentDeleted         => 'حذف حساب عون',
            self::DayClosed            => 'إغلاق يوم',
            self::DayReopened          => 'إعادة فتح يوم',
            self::SlotsGenerated       => 'توليد فترات',
            self::SlotUpdated          => 'تعديل أماكن فترة',
            self::SlotDeleted          => 'حذف فترة',
            self::DocumentsPurged      => 'تنظيف البيانات القديمة',
            self::LogExported          => 'تصدير السجل',
            self::MarkedAbsent         => 'تسجيل غياب (آلي)',
            self::ReminderSent         => 'إرسال تذكير (آلي)',
        };
    }

    /** @return array<int, array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(fn (self $a) => ['value' => $a->value, 'label' => $a->label()], self::cases());
    }
}
