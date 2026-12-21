<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Citizen\ProfileController;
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
            $request->safe()->only(['first_name', 'last_name', 'birth_date', 'phone', 'password'])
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

    /** المعرّف: البريد للعون والمدير (فيه @)، ورقم الهاتف للمواطن بأي صيغة شائعة */
    private function findByLogin(string $login): ?User
    {
        if ($login === '') {
            return null;
        }

        // البريد للأعوان والمدير فقط؛ المواطن يدخل برقم هاتفه
        if (str_contains($login, '@')) {
            return User::where('email', strtolower($login))
                ->where('role', '!=', \App\Enums\UserRole::Citizen->value)
                ->first();
        }

        $phone = Phone::normalize($login);

        return $phone ? User::where('phone', $phone)->first() : null;
    }

    public function logout(Request $request): JsonResponse
    {
        // جهاز هذه الجلسة لا يستقبل إشعارات الحساب بعد الخروج (قد يدخل منه شخص آخر)
        if (is_string($endpoint = $request->input('push_endpoint')) && $endpoint !== '') {
            $request->user()->deletePushSubscription($endpoint);
        }

        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'تم تسجيل الخروج.']);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    /**
     * بصمة حالة الحساب: الأجهزة المفتوحة تسألها كل بضع ثوانٍ، وتعيد تحميل بياناتها إذا تغيرت
     * (تغيير حدث من جهاز آخر أو من العون أو من المجدول).
     */
    public function sync(Request $request): JsonResponse
    {
        return response()->json(['stamp' => \App\Support\SyncStamp::for($request->user())]);
    }
}