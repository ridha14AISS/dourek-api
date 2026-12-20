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
            'first_name'            => $this->first_name,
            'last_name'             => $this->last_name,
            'email'                 => $this->email,
            'phone'                 => $this->phone,
            'birth_date'            => $this->birth_date?->toDateString(),
            'birth_place'           => $this->birth_place,
            'birth_locked'          => $this->birthLocked(),
            'wilaya_code'           => $this->wilaya_code,
            'commune_id'            => $this->commune_id,
            'wilaya_name'           => $this->wilaya_name,
            'commune_name'          => $this->commune_name,
            'role'                  => $this->role->value,
            'booking_blocked_until' => $this->bookingBlockedUntil()?->toIso8601String(),
            // الإنذارات خلال المدة (غياب غير معذور + إلغاء متأخر) للمواطن فقط
            'warnings'              => $this->role === \App\Enums\UserRole::Citizen ? [
                'count'         => $this->strikes()->count(),
                'max'           => \App\Models\User::penaltyPolicy()['max_absences'],
                'window_months' => \App\Models\User::penaltyPolicy()['window_months'],
                'block_days'    => \App\Models\User::penaltyPolicy()['block_days'],
            ] : null,
        ];
    }
}