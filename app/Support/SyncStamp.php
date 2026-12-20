<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\ClosedDay;
use App\Models\Dossier;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «بصمة» حالة الحساب: تتغير عند أي تغيير يخص المستخدم، فيعرف كل جهاز مفتوح عليه أن يعيد التحميل
 * (الهاتف والحاسوب والتبويبات). خفيفة: استعلامات على أعمدة مفهرسة فقط، بلا مسح جداول كاملة.
 * - المواطن: ملفاته ومواعيده وإشعاراته وإنذاراته وحسابه.
 * - العون والمدير: نسخة عامة تُحدَّث عند حفظ أو حذف ملف/موعد/فترة/يوم مغلق/حساب، مع إشعاراتهم وحسابهم.
 */
class SyncStamp
{
    private const GLOBAL_KEY = 'sync:global';

    /** يُستدعى من أحداث النماذج: تغيّر شيء يراه الأعوان والمدير */
    public static function bump(): void
    {
        Cache::forever(self::GLOBAL_KEY, (string) Str::ulid());
    }

    public static function for(User $user): string
    {
        $parts = [
            'user' => optional($user->updated_at)->getTimestamp(),
            // فهرس (notifiable_type, notifiable_id)
            'notifications' => DB::table('notifications')
                ->where('notifiable_type', $user->getMorphClass())
                ->where('notifiable_id', $user->id)
                ->selectRaw('count(*) as n, sum(read_at is null) as unread, max(updated_at) as at')
                ->first(),
        ];

        if ($user->role === UserRole::Citizen) {
            // فهرس (citizen_id, document_type, status)
            $parts['dossiers'] = Dossier::where('citizen_id', $user->id)
                ->selectRaw('count(*) as n, max(updated_at) as at')
                ->first()?->only(['n', 'at']);
            // فهرس الفريد (dossier_id, kind)
            $parts['appointments'] = Appointment::join('dossiers', 'dossiers.id', '=', 'appointments.dossier_id')
                ->where('dossiers.citizen_id', $user->id)
                ->selectRaw('count(*) as n, max(appointments.updated_at) as at')
                ->first()?->only(['n', 'at']);
            // فهرس (user_id, created_at)
            $parts['warnings'] = $user->bookingWarnings()->count();
        } else {
            $parts['global'] = Cache::get(self::GLOBAL_KEY);
        }

        return sha1(json_encode($parts));
    }

    /** النماذج التي يغيّر حفظها أو حذفها ما يراه الأعوان والمدير */
    public static function watchedModels(): array
    {
        return [Dossier::class, Appointment::class, TimeSlot::class, ClosedDay::class, User::class];
    }
}
