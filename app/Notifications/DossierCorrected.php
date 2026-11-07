<?php

namespace App\Notifications;

use App\Models\Dossier;
use Illuminate\Notifications\Notification;

/** إشعار للعون: المواطن صحّح وثائق ملفه بعد أن أُخطر بنقصه، والملف بانتظار مراجعته. */
class DossierCorrected extends Notification
{
    /** @param  list<string>  $labels  أسماء الوثائق التي صُحّحت */
    public function __construct(
        private readonly Dossier $dossier,
        private readonly array $labels,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $citizen = $this->dossier->citizen;
        $name    = trim("{$citizen->first_name} {$citizen->last_name}");
        $receipt = $this->dossier->receipt_number;
        $docs    = implode('، ', $this->labels);

        return [
            'type'           => 'dossier_corrected',
            'title'          => 'المواطن صحّح ملفه',
            'message'        => "{$name} صحّح ({$docs}) في ملفه ({$receipt}). الملف بانتظار مراجعتك.",
            'dossier_id'     => $this->dossier->id,
            'receipt_number' => $receipt,
        ];
    }
}
