<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrackController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'receipt_number' => ['required', 'string', 'max:30'],
            'nin'            => ['required', 'digits:18'],
        ]);

        $dossier = Dossier::where('receipt_number', $data['receipt_number'])
            ->whereHas('citizen', fn ($q) => $q->where('nin', $data['nin']))
            ->first();

        abort_unless($dossier, 404, 'لا يوجد ملف بهذه المعطيات.');

        return response()->json([
            'receipt_number'   => $dossier->receipt_number,
            'status'           => ['value' => $dossier->status->value, 'label' => $dossier->status->label()],
            'rejection_reason' => $dossier->rejection_reason,
        ]);
    }
}