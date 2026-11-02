<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // المدير (الدور يُعيَّن مباشرة لأنه غير قابل للتعبئة الجماعية)
        $admin = User::firstOrNew(['email' => 'admin@dourek.test']);
        if (! $admin->exists) {
            $admin->fill([
                'first_name' => 'مدير',
                'last_name'  => 'النظام',
                'password'   => 'Admin@12345',
            ]);
            $admin->role = UserRole::Admin;
            $admin->save();
        }

        // عون الشباك
        $agent = User::firstOrNew(['email' => 'agent@dourek.test']);
        if (! $agent->exists) {
            $agent->fill([
                'first_name' => 'عون',
                'last_name'  => 'الشباك',
                'password'   => 'Agent@12345',
            ]);
            $agent->role = UserRole::Agent;
            $agent->save();
        }

        // فترات 14 يومًا: من الأحد إلى الخميس، من 08:00 إلى 15:00، كل 30 دقيقة
        for ($i = 0; $i < 14; $i++) {
            $day = today()->addDays($i);

            // عطلة نهاية الأسبوع في الجزائر: الجمعة والسبت
            if ($day->isFriday() || $day->isSaturday()) {
                continue;
            }

            $cursor = $day->copy()->setTime(8, 0);
            $end    = $day->copy()->setTime(15, 0);

            while ($cursor->lt($end)) {
                TimeSlot::firstOrCreate(
                    [
                        'slot_date'  => $day->toDateString(),
                        'start_time' => $cursor->format('H:i:s'),
                    ],
                    [
                        'end_time'          => $cursor->copy()->addMinutes(30)->format('H:i:s'),
                        'capacity'          => 5,
                        'priority_capacity' => 2,
                    ]
                );
                $cursor->addMinutes(30);
            }
        }
    }
}