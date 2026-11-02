<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Services\AppointmentReceiptService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class ReceiptController extends Controller
{
    public function __invoke(
        Request $request,
        Appointment $appointment,
        AppointmentReceiptService $receipts
    ): Response {
        $appointment->load('dossier');

        // موعد مواطن آخر يُعامل كأنه غير موجود
        abort_unless($appointment->dossier->citizen_id === $request->user()->id, 404);

        if ($appointment->status !== AppointmentStatus::Booked) {
            throw ValidationException::withMessages([
                'appointment' => ['الوصل متاح للمواعيد المحجوزة فقط.'],
            ]);
        }

        $pdf = $receipts->render($appointment);

        $safe     = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $appointment->dossier->receipt_number);
        $filename = 'receipt-' . ($safe !== '' ? $safe : $appointment->id) . '.pdf';

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }
}