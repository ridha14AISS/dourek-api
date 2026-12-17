<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** تتبع ملف برقم الوصل ورقم هاتف صاحبه معًا */
class TrackController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'receipt_number' => ['required', 'string', 'max:30'],
            'phone'          => ['required', 'string', 'max:20'],
        ]);

        $phone = Phone::normalize($data['phone']);

        $dossier = $phone
            ? Dossier::where('receipt_number', $data['receipt_number'])
                ->whereHas('citizen', fn ($q) => $q->where('phone', $phone))
                ->first()
            : null;

        abort_unless($dossier, 404, 'لا يوجد ملف بهذه المعطيات.');

        return response()->json([
            'receipt_number'   => $dossier->receipt_number,
            'status'           => ['value' => $dossier->status->value, 'label' => $dossier->status->label()],
            'rejection_reason' => $dossier->rejection_reason,
        ]);
    }
}
