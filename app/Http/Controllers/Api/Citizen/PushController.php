<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Notifications\Concerns\PushesToPhone;
use App\Notifications\TestPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * إشعارات الهاتف (Web Push) للمواطن: المفتاح العام، تسجيل جهاز، إلغاؤه، وإشعار تجريبي.
 */
class PushController extends Controller
{
    /** أقصى عدد أجهزة لكل حساب: الأقدم يُحذف عند تجاوزه */
    private const MAX_DEVICES = 10;

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'enabled'    => PushesToPhone::pushConfigured(),
            'public_key' => PushesToPhone::pushConfigured() ? config('webpush.vapid.public_key') : null,
            'devices'    => $request->user()->pushSubscriptions()->count(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(PushesToPhone::pushConfigured(), 503, 'إشعارات الهاتف غير مفعّلة على الخادم بعد.');

        $data = $request->validate([
            'endpoint'        => ['required', 'string', 'url', 'starts_with:https://', 'max:1024'],
            'keys.p256dh'     => ['required', 'string', 'max:255'],
            'keys.auth'       => ['required', 'string', 'max:255'],
            'contentEncoding' => ['nullable', Rule::in(['aesgcm', 'aes128gcm'])],
        ]);

        $user = $request->user();
        $user->updatePushSubscription(
            $data['endpoint'],
            $data['keys']['p256dh'],
            $data['keys']['auth'],
            $data['contentEncoding'] ?? 'aes128gcm',
        );

        // نحتفظ بأحدث الأجهزة فقط
        $stale = $user->pushSubscriptions()->orderByDesc('updated_at')->orderByDesc('id')->skip(self::MAX_DEVICES)->take(100)->pluck('id');
        if ($stale->isNotEmpty()) {
            $user->pushSubscriptions()->whereIn('id', $stale)->delete();
        }

        return response()->json(['message' => 'تم تفعيل الإشعارات على هذا الجهاز.'], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1024']]);

        $request->user()->deletePushSubscription($data['endpoint']);

        return response()->json(['message' => 'تم إيقاف الإشعارات على هذا الجهاز.']);
    }

    /** إشعار تجريبي إلى كل أجهزة المواطن، ليتأكد أنها تصل */
    public function test(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! PushesToPhone::pushEnabledFor($user)) {
            throw ValidationException::withMessages(['push' => ['فعّل الإشعارات على هذا الجهاز أولًا.']]);
        }

        $user->notify(new TestPush);

        return response()->json(['message' => 'أُرسل إشعار تجريبي إلى أجهزتك.']);
    }
}
