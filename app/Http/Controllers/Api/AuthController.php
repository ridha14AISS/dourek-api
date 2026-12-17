<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Api\Citizen\ProfileController;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = new User(
            $request->safe()->except(['wilaya_code', 'commune_id'])
            + ProfileController::residenceAttributes($request->validated())
        );
        $user->role = UserRole::Citizen;
        $user->save();

        return response()->json([
            'token' => $user->createToken('auth')->plainTextToken,
            'user'  => new UserResource($user),
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = $this->findByLogin(trim((string) $request->validated('login')));

        if (! $user || ! Hash::check($request->validated('password'), $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['بيانات الدخول غير صحيحة.'],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'login' => ['هذا الحساب مجمّد، تواصل مع الإدارة.'],
            ]);
        }

        return response()->json([
            'token' => $user->createToken('auth')->plainTextToken,
            'user'  => new UserResource($user),
        ]);
    }

    /** المعرّف واحد من ثلاثة: بريد (فيه @)، أو رقم تعريف (18 رقمًا)، أو رقم هاتف بأي صيغة شائعة */
    private function findByLogin(string $login): ?User
    {
        if ($login === '') {
            return null;
        }

        if (str_contains($login, '@')) {
            return User::where('email', $login)->first();
        }

        if (preg_match('/^\d{18}$/', $login)) {
            return User::where('nin', $login)->first();
        }

        $phone = Phone::normalize($login);

        return $phone ? User::where('phone', $phone)->first() : null;
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'تم تسجيل الخروج.']);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }
}