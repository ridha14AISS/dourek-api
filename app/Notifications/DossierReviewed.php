<?php

namespace App\Notifications;

use App\Enums\ReviewStatus;
use App\Models\Dossier;
use Illuminate\Notifications\Notification;

class DossierReviewed extends Notification
{
    public function __construct(
        private readonly Dossier $dossier,
        private readonly ReviewStatus $decision,
        private readonly ?string $note = null,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $approved = $this->decision === ReviewStatus::Approved;
        $receipt  = $this->dossier->receipt_number;

        return [
            'type'           => $approved ? 'dossier_approved' : 'dossier_needs_correction',
            'title'          => $approved ? 'ملفك مكتمل' : 'ملفك يحتاج إلى تصحيح',
            'message'        => $approved
                ? "راجع العون ملفك ({$receipt}) وهو مكتمل. احضر في موعدك ومعك الوثائق الأصلية."
                : "ملفك ({$receipt}) ناقص أو غير واضح: {$this->note} — صحّح الوثائق من فضائك قبل موعدك.",
            'dossier_id'     => $this->dossier->id,
            'receipt_number' => $receipt,
        ];
    }
}

