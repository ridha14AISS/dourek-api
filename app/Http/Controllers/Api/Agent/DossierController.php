<?php

namespace App\Http\Controllers\Api\Agent;

use App\Enums\DossierStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\DossierResource;
use App\Models\Dossier;
use App\Notifications\DossierStatusChanged;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class DossierController extends Controller
{
    /** EF10: عرض الملف ومواعيده */
    public function show(Dossier $dossier): DossierResource
    {
        return DossierResource::make(
            $dossier->load(['citizen', 'appointment.timeSlot', 'pickupAppointment.timeSlot'])
        );
    }

    /** تصحيح تاريخ ميلاد المواطن (مقفل أمامه بعد أول حجز): يُحدَّث على حسابه وعلى هذا الملف */
    public function updateCitizenBirth(Request $request, Dossier $dossier): DossierResource
    {
        $data = $request->validate([
            'birth_date'  => ['required', 'date', 'before:today', 'after:1900-01-01'],
        ], [
            'birth_date.required'  => 'تاريخ الميلاد مطلوب.',
            'birth_date.before'    => 'تاريخ الميلاد يجب أن يكون قبل اليوم.',
            'birth_date.after'     => 'تاريخ الميلاد يجب أن يكون بعد 1900.',
        ]);

        $old = $dossier->birth_date->toDateString();

        \Illuminate\Support\Facades\DB::transaction(function () use ($dossier, $data, $request, $old) {
            $dossier->citizen->forceFill([
                'birth_date'      => $data['birth_date'],
                'birth_locked_at' => $dossier->citizen->birth_locked_at ?? now(),
            ])->save();

            $dossier->update(['birth_date' => $data['birth_date']]);

            $dossier->logs()->create([
                'from_status' => $dossier->status->value,
                'to_status'   => $dossier->status->value,
                'changed_by'  => $request->user()->id,
                'note'        => "تصحيح تاريخ الميلاد من طرف العون: {$old} ← {$data['birth_date']}",
            ]);
        });

        return DossierResource::make($dossier->fresh()->load(['citizen', 'appointment.timeSlot', 'pickupAppointment.timeSlot']));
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

        $from = $dossier->status;

        $dossier->changeStatus(
            $to,
            $request->user(),
            $to === DossierStatus::Rejected ? $data['rejection_reason'] : null
        );

        // «جاهز» يدعو المواطن إلى حجز موعد الاستلام، و«مرفوض» يخبره بالسبب
        if (in_array($to, [DossierStatus::Ready, DossierStatus::Rejected], true)) {
            try {
                $dossier->citizen?->notify(new DossierStatusChanged($dossier, $from, $to, $dossier->rejection_reason));
            } catch (Throwable $e) {
                report($e); // تعثّر الإشعار لا يُلغي تغيير الحالة
            }
        }

        return DossierResource::make($dossier->load(['citizen', 'appointment.timeSlot', 'pickupAppointment.timeSlot']));
    }
}
