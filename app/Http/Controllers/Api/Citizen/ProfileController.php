<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /**
     * بيانات الميلاد تُدخل مرة واحدة، وتُقفل بعد أول حجز؛ بعدها يصحّحها العون فقط.
     */
    public function update(Request $request): UserResource
    {
        $user = $request->user();

        $data = $request->validate([
            'birth_date'  => ['required', 'date', 'before:today', 'after:1900-01-01'],
            'birth_place' => ['required', 'string', 'max:100'],
        ], [
            'birth_date.required'  => 'تاريخ الميلاد مطلوب.',
            'birth_date.before'    => 'تاريخ الميلاد يجب أن يكون قبل اليوم.',
            'birth_date.after'     => 'تاريخ الميلاد يجب أن يكون بعد 1900.',
            'birth_place.required' => 'مكان الميلاد مطلوب.',
        ]);

        if ($user->birthLocked()) {
            throw ValidationException::withMessages([
                'birth_date' => ['بيانات الميلاد مقفلة بعد أول حجز. لتصحيحها راجع العون عند الشباك.'],
            ]);
        }

        $user->update([
            'birth_date'  => $data['birth_date'],
            'birth_place' => trim($data['birth_place']),
        ]);

        return new UserResource($user->fresh());
    }
}
