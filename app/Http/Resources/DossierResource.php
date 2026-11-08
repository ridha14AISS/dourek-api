<?php

namespace App\Http\Resources;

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
            'review'              => [
                'value'       => $this->review_status->value,
                'label'       => $this->review_status->label(),
                'note'        => $this->review_note,
                'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            ],
            'birth_date'          => $this->birth_date->toDateString(),
            'birth_place'         => $this->birth_place,
            'address'             => $this->address,
            'created_at'          => $this->created_at->toIso8601String(),
            'citizen'             => $this->whenLoaded('citizen', fn () => [
                'first_name' => $this->citizen->first_name,
                'last_name'  => $this->citizen->last_name,
                'nin'        => $this->citizen->nin,
            ]),
            'documents'           => $this->whenLoaded('documents', fn () => $this->documents->map(fn ($d) => [
                'id'            => $d->id,
                'kind'          => $d->kind->value,
                'label'         => $d->kind->label(),
                'original_name' => $d->original_name,
                'corrected_at'  => $d->corrected_at?->toIso8601String(),
            ])),
            // ما صحّحه المواطن بعد إخطاره، ليراه العون عند المراجعة
            'correction'          => $this->whenLoaded('documents', function () {
                $corrected = $this->documents->filter(fn ($d) => $d->corrected_at !== null);

                if ($corrected->isEmpty()) {
                    return null;
                }

                return [
                    'note'         => $this->correction_note,
                    'corrected_at' => $corrected->max('corrected_at')->toIso8601String(),
                    'documents'    => $corrected->map(fn ($d) => [
                        'id'    => $d->id,
                        'kind'  => $d->kind->value,
                        'label' => $d->kind->label(),
                    ])->values(),
                ];
            }),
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
            'appointment'         => AppointmentResource::make($this->whenLoaded('appointment')),
        ];
    }
}
