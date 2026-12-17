<?php

namespace App\Services;

use App\Models\Appointment;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class AppointmentReceiptService
{
    /** يعيد محتوى ملف PDF كنص ثنائي */
    public function render(Appointment $appointment): string
    {
        $appointment->loadMissing(['dossier.citizen', 'timeSlot']);

        $dossier = $appointment->dossier;
        $citizen = $dossier->citizen;
        $slot    = $appointment->timeSlot;

        $html = view('pdf.receipt', [
            'citizenName'   => trim($citizen->first_name . ' ' . $citizen->last_name),
            'nin'           => $citizen->nin,
            'ninGrouped'    => trim(chunk_split((string) $citizen->nin, 3, ' ')),
            'receiptNumber' => $dossier->receipt_number,
            'documentType'  => $dossier->document_type->label(),
            'reason'        => $dossier->reason->label(),
            'date'          => $slot->slot_date->toDateString(),
            'dayName'       => $slot->slot_date->locale('ar')->dayName,
            'time'          => substr($slot->start_time, 0, 5),
            'endTime'       => substr($slot->end_time, 0, 5),
            'qrToken'       => $appointment->qr_token,
            'issuedAt'      => now()->format('Y-m-d H:i'),
            'isPickup'      => $appointment->isPickup(),
            'requiredDocuments' => array_map(
                fn ($kind) => $kind->label(),
                DocumentRequirements::for($dossier->document_type, $dossier->reason, (bool) $dossier->is_student_priority)
            ),
        ])->render();

        $tempDir = storage_path('app/mpdf');
        File::ensureDirectoryExists($tempDir);

        $defaults = (new \Mpdf\Config\ConfigVariables())->getDefaults();
        $fonts    = (new \Mpdf\Config\FontVariables())->getDefaults();

        $mpdf = new Mpdf([
            'mode'           => 'utf-8',
            'format'         => 'A5',
            // خط «القاهرة» نفسه المستعمل في الواجهة: أوضح للعربية من DejaVu
            'fontDir'        => array_merge($defaults['fontDir'], [resource_path('fonts')]),
            'fontdata'       => $fonts['fontdata'] + [
                'cairo' => [
                    'R'          => 'Cairo-Regular.ttf',
                    'B'          => 'Cairo-Bold.ttf',
                    'useOTL'     => 0xFF,
                    'useKashida' => 75,
                ],
            ],
            'default_font'   => 'cairo',
            'directionality' => 'rtl',
            'margin_top'     => 8,
            'margin_bottom'  => 8,
            'margin_left'    => 8,
            'margin_right'   => 8,
            'tempDir'        => $tempDir,
        ]);

        $mpdf->SetTitle(($appointment->isPickup() ? 'وصل موعد استلام - ' : 'وصل موعد - ') . $dossier->receipt_number);
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
