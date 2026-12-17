<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'kind'       => ['value' => $this->kind->value, 'label' => $this->kind->label()],
            'status'     => ['value' => $this->status->value, 'label' => $this->status->label()],
            'qr_token'   => $this->qr_token,
            'date'       => $this->timeSlot->slot_date->toDateString(),
            'start_time' => substr($this->timeSlot->start_time, 0, 5),
            'end_time'   => substr($this->timeSlot->end_time, 0, 5),
            'excused_at' => $this->excused_at?->toIso8601String(),
            'dossier'    => DossierResource::make($this->whenLoaded('dossier')),
        ];
    }
}