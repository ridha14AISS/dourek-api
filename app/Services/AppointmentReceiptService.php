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
            'receiptNumber' => $dossier->receipt_number,
            'documentType'  => $dossier->document_type->label(),
            'reason'        => $dossier->reason->label(),
            'date'          => $slot->slot_date->toDateString(),
            'time'          => substr($slot->start_time, 0, 5),
            'endTime'       => substr($slot->end_time, 0, 5),
            'qrToken'       => $appointment->qr_token,
            'issuedAt'      => now()->format('Y-m-d H:i'),
        ])->render();

        $tempDir = storage_path('app/mpdf');
        File::ensureDirectoryExists($tempDir);

        $mpdf = new Mpdf([
            'mode'           => 'utf-8',
            'format'         => 'A5',
            'default_font'   => 'dejavusans',
            'directionality' => 'rtl',
            'margin_top'     => 8,
            'margin_bottom'  => 8,
            'margin_left'    => 8,
            'margin_right'   => 8,
            'tempDir'        => $tempDir,
        ]);

        $mpdf->SetTitle('وصل موعد - ' . $dossier->receipt_number);
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
