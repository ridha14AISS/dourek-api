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
    /** تصحيح بيانات ميلاد المواطن (مقفلة أمامه بعد أول حجز): تُحدَّث على حسابه وعلى هذا الملف */
    public function updateCitizenBirth(Request $request, Dossier $dossier): DossierResource
    {
        $data = $request->validate([
            'birth_date'  => ['required', 'date', 'before:today', 'after:1900-01-01'],
            'birth_place' => ['required', 'string', 'max:100'],
        ], [
            'birth_date.required'  => 'تاريخ الميلاد مطلوب.',
            'birth_date.before'    => 'تاريخ الميلاد يجب أن يكون قبل اليوم.',
            'birth_date.after'     => 'تاريخ الميلاد يجب أن يكون بعد 1900.',
            'birth_place.required' => 'مكان الميلاد مطلوب.',
        ]);

        $place = trim($data['birth_place']);
        $old   = $dossier->birth_date->toDateString() . ' / ' . $dossier->birth_place;

        \Illuminate\Support\Facades\DB::transaction(function () use ($dossier, $data, $place, $request, $old) {
            $dossier->citizen->forceFill([
                'birth_date'      => $data['birth_date'],
                'birth_place'     => $place,
                'birth_locked_at' => $dossier->citizen->birth_locked_at ?? now(),
            ])->save();

            $dossier->update(['birth_date' => $data['birth_date'], 'birth_place' => $place]);

            $dossier->logs()->create([
                'from_status' => $dossier->status->value,
                'to_status'   => $dossier->status->value,
                'changed_by'  => $request->user()->id,
                'note'        => "تصحيح بيانات الميلاد من طرف العون: {$old} ← {$data['birth_date']} / {$place}",
            ]);
        });

        return DossierResource::make($dossier->fresh()->load(['citizen', 'documents', 'appointment.timeSlot']));
    }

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
