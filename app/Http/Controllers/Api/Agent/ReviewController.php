<?php

namespace App\Http\Controllers\Api\Agent;

use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Enums\ReviewStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\DossierResource;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Notifications\DossierReviewed;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReviewController extends Controller
{
    /** طابور المراجعة: ملفات لم يحضر أصحابها ولم تُراجَع، الأقرب موعدًا أولًا */
    public function queue(): AnonymousResourceCollection
    {
        $base = Appointment::query()
            ->join('time_slots', 'time_slots.id', '=', 'appointments.time_slot_id')
            ->join('dossiers', 'dossiers.id', '=', 'appointments.dossier_id')
            ->where('appointments.status', AppointmentStatus::Booked->value)
            ->where('dossiers.status', DossierStatus::Waiting->value)
            ->where('dossiers.review_status', ReviewStatus::Pending->value)
            ->whereDate('time_slots.slot_date', '>=', today()->toDateString());

        $total = (clone $base)->count();

        $items = $base
            ->select('appointments.*')
            ->orderBy('time_slots.slot_date')
            ->orderBy('time_slots.start_time')
            ->orderByDesc('dossiers.is_student_priority')
            ->with(['dossier.citizen', 'dossier.documents', 'timeSlot'])
            ->limit(100)
            ->get();

        return AppointmentResource::collection($items)->additional(['meta' => ['total' => $total]]);
    }

    /** المراجعة المسبقة: اعتماد الملف، أو إخطار المواطن بما ينقصه */
    public function store(Request $request, Dossier $dossier): DossierResource
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in([
                ReviewStatus::Approved->value,
                ReviewStatus::NeedsCorrection->value,
            ])],
            'note'     => ['required_if:decision,needs_correction', 'nullable', 'string', 'max:500'],
        ], [
            'note.required_if' => 'اكتب ما ينقص الملف ليعرف المواطن ما يصحّحه.',
        ]);

        $decision = ReviewStatus::from($data['decision']);
        $agent    = $request->user();
        $notify   = false;

        DB::transaction(function () use ($dossier, $decision, $data, $agent, &$notify) {
            $locked = Dossier::whereKey($dossier->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== DossierStatus::Waiting) {
                throw ValidationException::withMessages([
                    'decision' => ['المراجعة المسبقة متاحة للملفات التي لم يحضر أصحابها بعد.'],
                ]);
            }

            // اعتماد مكرر: لا تغيير ولا إشعار ثانٍ
            if ($decision === ReviewStatus::Approved && $locked->review_status === ReviewStatus::Approved) {
                return;
            }

            // أُبلغ المواطن بالنقص ولم يرفع تصحيحًا بعد: لا يُعتمد الملف قبل ذلك
            if ($decision === ReviewStatus::Approved
                && $locked->review_status === ReviewStatus::NeedsCorrection
                && ! $locked->documents()->whereNotNull('corrected_at')->exists()) {
                throw ValidationException::withMessages([
                    'decision' => ['المواطن لم يصحّح ملفه بعد. يمكن اعتماد الملف بعد رفعه التصحيح.'],
                ]);
            }

            $note = $decision === ReviewStatus::NeedsCorrection ? trim($data['note']) : null;

            // راجع العون الملف: تُصفَّر علامات «صُحّحت» ليبدأ كل تصحيح لاحق من جديد
            $locked->documents()->update(['corrected_at' => null]);

            $locked->update([
                'review_status' => $decision,
                'review_note'   => $note,
                'correction_note' => null,
                'reviewed_at'   => now(),
                'reviewed_by'   => $agent->id,
            ]);

            $locked->logs()->create([
                'from_status' => DossierStatus::Waiting->value,
                'to_status'   => DossierStatus::Waiting->value,
                'changed_by'  => $agent->id,
                'note'        => $decision === ReviewStatus::Approved
                    ? 'مراجعة مسبقة: الملف مكتمل'
                    : "مراجعة مسبقة: الملف ناقص — {$note}",
            ]);

            $notify = true;
        });

        $dossier->refresh()->load(['citizen', 'documents', 'appointment.timeSlot']);

        if ($notify) {
            $dossier->citizen->notify(new DossierReviewed($dossier, $decision, $dossier->review_note));
        }

        return DossierResource::make($dossier);
    }
}

