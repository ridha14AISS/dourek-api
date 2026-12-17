<?php

namespace App\Http\Resources;

use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Models\Dossier;
use App\Services\DocumentRequirements;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DossierResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'receipt_number'      => $this->receipt_number,
            'document_type'       => ['value' => $this->document_type->value, 'label' => $this->document_type->label()],
            'reason'              => ['value' => $this->reason->value, 'label' => $this->reason->label()],
            'is_student_priority' => (bool) $this->is_student_priority,
            'status'              => ['value' => $this->status->value, 'label' => $this->status->label()],
            'rejection_reason'    => $this->rejection_reason,
            'birth_date'          => $this->birth_date->toDateString(),
            'birth_place'         => $this->birth_place,
            'address'             => $this->address,
            'created_at'          => $this->created_at->toIso8601String(),
            'citizen'             => $this->whenLoaded('citizen', fn () => [
                'first_name' => $this->citizen->first_name,
                'last_name'  => $this->citizen->last_name,
                'phone'      => $this->citizen->phone,
            ]),
            // الوثائق التي يُحضرها المواطن يوم موعد الإيداع (لا تُرفع)، وقائمة تحقق العون عند الشباك
            'required_documents'  => array_map(fn ($kind) => [
                'kind'  => $kind->value,
                'label' => $kind->label(),
            ], DocumentRequirements::for($this->document_type, $this->reason, (bool) $this->is_student_priority)),
            // الخط الزمني لحالات الملف (للمواطن): متى دخل كل حالة
            'timeline'            => $this->whenLoaded('logs', function () {
                $steps = ['waiting' => $this->created_at];
                foreach ($this->logs->sortBy('created_at') as $log) {
                    if ($log->from_status !== $log->to_status && ! isset($steps[$log->to_status])) {
                        $steps[$log->to_status] = $log->created_at;
                    }
                }

                return collect($steps)->map(fn ($at, $status) => [
                    'status' => $status,
                    'at'     => $at?->toIso8601String(),
                ])->values();
            }),
            // متى تصبح الوثيقة جاهزة تلقائيًا: بعد مدة ثابتة من إيداع الملف عند الشباك
            'expected_ready_on'   => $this->when(
                $this->relationLoaded('appointment'),
                fn () => in_array($this->status, [DossierStatus::Received, DossierStatus::Processing], true)
                    && $this->appointment?->checked_in_at
                    ? $this->appointment->checked_in_at->copy()->addDays(Dossier::readyAfterDays())->toDateString()
                    : null
            ),
            'appointment'         => AppointmentResource::make($this->whenLoaded('appointment')),
            'pickup_appointment'  => AppointmentResource::make($this->whenLoaded('pickupAppointment')),
            // يحجز المواطن موعد الاستلام حين تكون الوثيقة جاهزة ولا موعد استلام محجوزًا لها
            'can_book_pickup'     => $this->when(
                $this->relationLoaded('pickupAppointment'),
                fn () => $this->status === DossierStatus::Ready
                    && $this->pickupAppointment?->status !== AppointmentStatus::Booked
            ),
        ];
    }
}
