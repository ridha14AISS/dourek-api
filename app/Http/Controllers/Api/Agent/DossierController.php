<?php

namespace App\Http\Controllers\Api\Agent;

use App\Enums\DossierStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\DossierResource;
use App\Models\Dossier;
use App\Models\DossierDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DossierController extends Controller
{
    /** EF10: عرض الملف ووثائقه */
    public function show(Dossier $dossier): DossierResource
    {
        return DossierResource::make(
            $dossier->load(['citizen', 'documents', 'appointment.timeSlot'])
        );
    }

    /** الوثائق محمية: لا تُخدَّم إلا بعد تسجيل دخول عون أو مدير */
    public function document(DossierDocument $document): StreamedResponse
    {
        return Storage::disk('local')->response($document->path, $document->original_name);
    }

    /** EF11: تغيير الحالة، والسبب إجباري عند الرفض */
    public function updateStatus(Request $request, Dossier $dossier): DossierResource
    {
        $data = $request->validate([
            'status'           => ['required', Rule::in([
                DossierStatus::Processing->value,
                DossierStatus::Ready->value,
                DossierStatus::Rejected->value,
            ])],
            'rejection_reason' => ['required_if:status,rejected', 'nullable', 'string', 'max:500'],
        ]);

        $to = DossierStatus::from($data['status']);

        if (! $dossier->status->canTransitionTo($to)) {
            throw ValidationException::withMessages([
                'status' => ["لا يمكن الانتقال من «{$dossier->status->label()}» إلى «{$to->label()}»."],
            ]);
        }

        $dossier->changeStatus(
            $to,
            $request->user(),
            $to === DossierStatus::Rejected ? $data['rejection_reason'] : null
        );

        return DossierResource::make($dossier->load(['citizen', 'documents', 'appointment.timeSlot']));
    }
}
