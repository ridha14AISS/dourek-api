<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                    => $this->id,
            'nin'                   => $this->nin,
            'first_name'            => $this->first_name,
            'last_name'             => $this->last_name,
            'email'                 => $this->email,
            'phone'                 => $this->phone,
            'role'                  => $this->role->value,
            'booking_blocked_until' => $this->bookingBlockedUntil()?->toIso8601String(),
        ];
    }
}