<?php

namespace App\Notifications;

use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Models\Dossier;
use Illuminate\Notifications\Notification;

class DossierStatusChanged extends Notification
{
    public function __construct(
        private Dossier $dossier,
        private DossierStatus $from,
        private DossierStatus $to,
        private ?string $note = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $type = $this->dossier->document_type;
        $type = $type instanceof DocumentType ? $type : DocumentType::from($type);
        $docLabel = $type->label();

        $appointment = $this->dossier->appointment;

        if ($this->to === DossierStatus::Rejected) {
            $reason = $this->note ? " السبب: {$this->note}." : '';
            return [
                'type'           => 'dossier_rejected',
                'title'          => 'تم رفض ملفك لعدم استيفاء الشروط',
                'message'        => "تعذّر قبول ملفك لطلب {$docLabel} بعد فحص الوثائق.{$reason} يمكنك تجهيز الوثائق المطلوبة وحجز موعد جديد.",
                'dossier_id'     => $this->dossier->id,
                'appointment_id' => $appointment?->id,
                'receipt_number' => $this->dossier->receipt_number,
                'document_type'  => $type->value,
            ];
        }

        if ($this->to === DossierStatus::Ready) {
            return [
                'type'           => 'dossier_ready',
                'title'          => 'وثيقتك جاهزة للاستلام ✓',
                'message'        => "وثيقة {$docLabel} (وصل رقم {$this->dossier->receipt_number}) جاهزة. احجز موعدًا لاستلامها من مصلحة الوثائق البيومترية بالبلدية.",
                'dossier_id'     => $this->dossier->id,
                'appointment_id' => $appointment?->id,
                'receipt_number' => $this->dossier->receipt_number,
                'document_type'  => $type->value,
                'action'         => 'book_pickup',
            ];
        }

        return [
            'type'           => 'dossier_status_updated',
            'title'          => "تحديث حالة ملفك: {$this->to->label()}",
            'message'        => "تغيّرت حالة ملفك لطلب {$docLabel} (وصل {$this->dossier->receipt_number}) إلى «{$this->to->label()}».",
            'dossier_id'     => $this->dossier->id,
            'appointment_id' => $appointment?->id,
            'receipt_number' => $this->dossier->receipt_number,
            'document_type'  => $type->value,
        ];
    }
}

