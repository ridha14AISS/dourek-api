<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TimeSlotResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $student = $request->boolean('student');

        return [
            'id'            => $this->id,
            'date'          => $this->slot_date->toDateString(),
            'start_time'    => substr($this->start_time, 0, 5),
            'end_time'      => substr($this->end_time, 0, 5),
            'remaining'     => $this->resource->remainingFor(
                (int) ($this->booked_count ?? 0),
                (int) ($this->student_booked_count ?? 0),
                $student
            ),
            // أماكن حصة التلاميذ التي ما زالت محجوزة لهم (تظهر للتلميذ فقط)
            'priority_left' => $student
                ? $this->resource->reservedUnused((int) ($this->student_booked_count ?? 0))
                : 0,
        ];
    }
}
