<?php

namespace App\Services;

use App\Models\Dossier;
use App\Models\User;
use App\Support\Algeria;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * يبني بيانات العرض الوهمية في قاعدة dourek_demo.
 *
 * - كل التواريخ نسبية إلى اليوم، فتظهر صفحات اليوم والأسبوع والشهر ممتلئة.
 * - قصة كل ملف تُكتب مرة واحدة ثم تُشتق منها سجل حالات الملف وسجل نشاط الأعوان، فيتطابقان.
 * - الأسماء وأرقام الهواتف وهمية بالكامل.
 * - يتبع قواعد التطبيق الحالية: الوثيقة تصبح جاهزة تلقائيًا بعد 15 يومًا من الإيداع (أو قبلها بقرار العون)،
 *   والموعد الملغى (من المواطن أو بإغلاق اليوم) يُحذف ملفه، فلا ملفات «ملغاة» في العرض.
 * - لا يُستدعى إلا من أمر demo:fill بعد نجاح DemoGuard.
 */
class DemoDataBuilder
{
    private const SEED = 20261113;

    private const FIRST_M = ['محمد', 'أحمد', 'يوسف', 'عبد القادر', 'كريم', 'سمير', 'ياسين', 'مصطفى', 'إسماعيل', 'رضا', 'بلال', 'نبيل', 'هشام', 'طارق', 'عمر', 'إبراهيم', 'مراد', 'فاروق', 'لخضر', 'عبد الرحمن'];
    private const FIRST_F = ['فاطمة', 'أمينة', 'خديجة', 'سارة', 'نادية', 'مريم', 'ليلى', 'سمية', 'آسيا', 'حنان', 'إيمان', 'ريم', 'وفاء', 'سعاد', 'نور الهدى', 'شيماء', 'كوثر', 'جميلة', 'زهرة', 'سلمى'];
    private const LAST = ['بن علي', 'بوزيد', 'حداد', 'مرابط', 'قادري', 'بن عيسى', 'خليفي', 'بلقاسم', 'سعدي', 'عمراني', 'زروقي', 'بن يحيى', 'مزياني', 'بوعلام', 'شريف', 'دحماني', 'عبدلي', 'قاسمي', 'بن عمر', 'تواتي', 'رحماني', 'بوشنافة', 'لعرابي', 'حمدي', 'منصوري', 'بن زيان', 'ولد قاضي', 'بوخالفة', 'غزالي', 'مسعودي'];

    private const REJECT_REASONS = [
        'صورة الوثيقة غير مطابقة للمواصفات المطلوبة.',
        'الوثائق المقدَّمة لا تخص صاحب الطلب.',
        'شهادة الإقامة منتهية الصلاحية.',
        'اختلاف في المعلومات بين الوثائق المقدَّمة.',
        'الوثيقة القديمة غير صالحة للتجديد.',
    ];

    /** @var callable */
    private $report;

    private Carbon $now;
    private string $passwordHash;

    private array $users = [];
    private array $agents = [];       // [id => [..., 'weight', 'reject', 'late', 'suspended_at']]
    private ?int $adminId = null;
    private array $citizenIds = [];
    private array $citizenRow = [];   // id => &users row index
    private array $firstBooking = []; // citizenId => Carbon

    private array $slots = [];        // id => row
    private array $slotsByDate = [];  // date => [slotId]
    private array $slotLoad = [];     // slotId => occupying count
    private array $closedDays = [];   // date => reason

    private array $dossiers = [];
    private array $appointments = [];
    private array $statusLogs = [];
    private array $activity = [];
    private array $activeNow = [];    // "citizen|type" => true
    private array $notifications = [];
    private array $warnings = [];
    private int $readyAfterDays = 15;

    private int $nextUserId = 1;
    private int $nextSlotId = 1;
    private int $nextDossierId = 1;
    private int $nextAppointmentId = 1;

    private array $counters = ['reverted' => 0, 'birth' => 0];

    /** @return array<string,int> ملخص الأعداد */
    public function build(callable $report): array
    {
        $this->report = $report;
        $this->now = now();
        $this->passwordHash = Hash::make((string) config('demo.password'));
        $this->readyAfterDays = Dossier::readyAfterDays();

        mt_srand(self::SEED);

        ($this->report)('الحسابات: مدير وأعوان ومواطنون');
        $this->buildUsers();

        ($this->report)('فترات المواعيد والأيام المغلقة');
        $this->buildSlots();

        ($this->report)('الملفات والمواعيد وسجل الحالات وسجل النشاط');
        $this->buildScriptedCitizens();
        $this->buildScriptedWarning();
        $this->buildGenericDossiers();
        $this->buildAdminEvents();
        $this->settleCitizens();

        ($this->report)('حفظ في قاعدة العرض');
        $this->persist();

        return [
            'المدير' => 1,
            'الأعوان' => count($this->agents),
            'المواطنون' => count($this->citizenIds),
            'فترات المواعيد' => count($this->slots),
            'الملفات' => count($this->dossiers),
            'المواعيد' => count($this->appointments),
            'سجل حالات الملفات' => count($this->statusLogs),
            'سجل نشاط الأعوان' => count($this->activity),
            'الإشعارات' => count($this->notifications),
            'الإنذارات' => count($this->warnings),
        ];
    }

    /* ======================================================================
     |  الحسابات
     * ==================================================================== */

    private function buildUsers(): void
    {
        $this->adminId = $this->addUser(['first_name' => 'مدير', 'last_name' => 'النظام', 'email' => 'admin.demo@dourek.test', 'role' => 'admin'], $this->now->copy()->subDays(95));

        // الاسم، اللقب، البريد، الوزن (نشاطه)، ميله للرفض، يعمل أحيانًا مساءً، موقوف منذ
        $defs = [
            ['كريم', 'بوزيد', 'agent.demo@dourek.test', 1.0, 0.07, false, null],
            ['أمينة', 'حداد', 'amina.demo@dourek.test', 0.7, 0.45, false, null],
            ['يوسف', 'مرابط', 'youcef.demo@dourek.test', 1.3, 0.10, true, null],
            ['سمير', 'قادري', 'samir.demo@dourek.test', 0.5, 0.08, false, null],
            ['نادية', 'بن عيسى', 'nadia.demo@dourek.test', 0.9, 0.09, false, null],
            ['ياسين', 'خليفي', 'yacine.demo@dourek.test', 0.25, 0.08, false, $this->now->copy()->subDays(36)],
        ];

        foreach ($defs as $i => [$first, $last, $email, $weight, $reject, $late, $suspendedAt]) {
            $createdAt = $this->now->copy()->subDays(90 - $i * 4);
            $id = $this->addUser(['first_name' => $first, 'last_name' => $last, 'email' => $email, 'role' => 'agent', 'is_active' => $suspendedAt ? 0 : 1], $createdAt);

            $this->agents[$id] = [
                'id' => $id, 'name' => "{$first} {$last}", 'weight' => $weight, 'reject' => $reject, 'late' => $late,
                'suspended_at' => $suspendedAt, 'created_at' => $createdAt,
            ];
        }

        // حسابا المواطن المعروفان للتجربة، ثم بقية المواطنين
        $named = [['رضا', 'عيساني'], ['سلمى', 'بن يحيى']];
        $tiaretCommunes = array_values(array_filter(Algeria::communes(), fn ($c) => $c['w'] === '14'));
        $allCommunes = array_values(Algeria::communes());

        for ($n = 0; $n < 320; $n++) {
            $female = mt_rand(0, 1) === 1;
            $first = $n < 2 ? $named[$n][0] : $this->pick($female ? self::FIRST_F : self::FIRST_M);
            $last = $n < 2 ? $named[$n][1] : $this->pick(self::LAST);

            $commune = mt_rand(1, 100) <= 70 ? $this->pick($tiaretCommunes) : $this->pick($allCommunes);
            $wilaya = Algeria::wilaya($commune['w']);

            $age = $n === 1 ? 16 : (mt_rand(1, 100) <= 12 ? mt_rand(14, 17) : mt_rand(18, 70));
            $birth = $this->now->copy()->subYears($age)->subDays(mt_rand(1, 360))->startOfDay();

            $id = $this->addUser([
                'first_name' => $first, 'last_name' => $last, 'role' => 'citizen',
                'birth_date' => $birth->toDateString(), 'wilaya_code' => $commune['w'], 'commune_id' => $commune['id'],
                'wilaya_name' => $wilaya['ar'], 'commune_name' => $commune['ar'],
                // رقم فريد يُدخل به المواطن: 0550000001 و 0550000002 للحسابين المعروفين
                'phone' => $n < 2 ? '055000000'.($n + 1) : '0'.(5 + $n % 3).sprintf('%08d', 30000000 + $n),
            ], $this->now->copy()->subDays(mt_rand(10, 110)));

            $this->citizenIds[] = $id;
        }
    }

    private function addUser(array $attrs, Carbon $createdAt): int
    {
        $id = $this->nextUserId++;

        $this->users[$id] = array_merge([
            'id' => $id, 'first_name' => '', 'last_name' => '', 'email' => null, 'phone' => null,
            'password' => $this->passwordHash, 'role' => 'citizen', 'is_active' => 1, 'remember_token' => null,
            'birth_date' => null, 'birth_place' => null, 'birth_locked_at' => null,
            'wilaya_code' => null, 'commune_id' => null, 'wilaya_name' => null, 'commune_name' => null,
            'created_at' => $createdAt->toDateTimeString(), 'updated_at' => $createdAt->toDateTimeString(),
        ], $attrs);

        return $id;
    }

    /* ======================================================================
     |  الفترات والأيام المغلقة
     * ==================================================================== */

    private function isWorkingDay(Carbon $day): bool
    {
        // «اليوم» يوم عمل دائمًا في بيانات العرض، حتى لو شُغّل العرض يوم جمعة أو سبت، فلا تظهر صفحة العون فارغة
        return $day->isSameDay($this->now) || ! in_array($day->dayOfWeek, [Carbon::FRIDAY, Carbon::SATURDAY], true);
    }

    private function buildSlots(): void
    {
        $workingPast = [];
        $workingFuture = [];

        for ($offset = -75; $offset <= 21; $offset++) {
            $day = $this->now->copy()->startOfDay()->addDays($offset);

            if (! $this->isWorkingDay($day)) {
                continue;
            }

            $date = $day->toDateString();
            $this->slotsByDate[$date] = [];

            for ($t = $day->copy()->setTime(8, 0); $t->lt($day->copy()->setTime(16, 0)); $t->addMinutes(30)) {
                $id = $this->nextSlotId++;
                $created = $this->now->copy()->subDays(80)->toDateTimeString();

                $this->slots[$id] = [
                    'id' => $id, 'slot_date' => $date, 'start_time' => $t->format('H:i:s'), 'end_time' => $t->copy()->addMinutes(30)->format('H:i:s'),
                    'capacity' => 6, 'priority_capacity' => 2, 'created_at' => $created, 'updated_at' => $created,
                ];
                $this->slotsByDate[$date][] = $id;
                $this->slotLoad[$id] = 0;
            }

            if ($offset <= -10 && $offset >= -60) {
                $workingPast[] = $date;
            }
            if ($offset >= 5 && $offset <= 12) {
                $workingFuture[] = $date;
            }
        }

        // يومان مغلقان في الماضي (بلا مواعيد) ويوم مغلق قادم (فيه مواعيد ملغاة)
        foreach ([$workingPast[8], $workingPast[28]] as $date) {
            $this->closedDays[$date] = 'عطلة رسمية';
        }
        $this->closedDays[$workingFuture[2]] = 'عطل تقني';
    }

    /* ======================================================================
     |  قصة الملف
     * ==================================================================== */

    private function pick(array $items): mixed
    {
        return $items[mt_rand(0, count($items) - 1)];
    }

    private function chance(float $p): bool
    {
        return mt_rand(0, 999999) / 1000000 < $p;
    }

    private function between(int $a, int $b): int
    {
        return mt_rand($a, $b);
    }

    /** عون عامل في لحظة معيّنة، بحسب نشاطه (الموقوف لا يعمل بعد إيقافه) */
    private function agentAt(Carbon $at, ?int $exclude = null): array
    {
        $pool = array_filter($this->agents, fn ($a) => $a['id'] !== $exclude
            && $at->gte($a['created_at'])
            && ($a['suspended_at'] === null || $at->lt($a['suspended_at'])));

        $total = array_sum(array_column($pool, 'weight'));
        $roll = mt_rand(0, 999999) / 1000000 * $total;

        foreach ($pool as $agent) {
            $roll -= $agent['weight'];
            if ($roll <= 0) {
                return $agent;
            }
        }

        return end($pool);
    }

    private function slotStart(int $slotId): Carbon
    {
        $s = $this->slots[$slotId];

        return Carbon::parse($s['slot_date'].' '.$s['start_time']);
    }

    private function slotEnd(int $slotId): Carbon
    {
        $s = $this->slots[$slotId];

        return Carbon::parse($s['slot_date'].' '.$s['end_time']);
    }

    /** ساعة عمل عشوائية في يوم معيّن، بعيدًا عن الجمعة والسبت */
    private function workingMoment(Carbon $day, bool $evening = false): Carbon
    {
        $d = $day->copy()->startOfDay();
        while (! $this->isWorkingDay($d)) {
            $d->subDay();
        }

        return $evening
            ? $d->setTime($this->between(19, 21), $this->between(0, 59))
            : $d->setTime($this->between(8, 16), $this->between(0, 59));
    }

    private function clampTime(Carbon $t, Carbon $min, Carbon $max): Carbon
    {
        if ($t->lt($min)) {
            return $min->copy();
        }

        return $t->gt($max) ? $max->copy() : $t;
    }

    /**
     * ينشئ ملفًا كاملًا بقصته. $o:
     *  outcome: ready|rejected|processing|received|absent|absent_reverted|upcoming
     *  citizen, type, reason, slot, bookedAt?, agent? (العون المعالج)
     *  early? (للجاهز): جعلها العون جاهزة قبل المدة؛ وإلا تجهز تلقائيًا بعد 15 يومًا من الإيداع
     *  pickup? (للوثيقة الجاهزة): delivered|booked|none، وإلا يُختار عشوائيًا
     */
    private function createDossier(array $o): int
    {
        $citizenId = $o['citizen'];
        $citizen = $this->users[$citizenId];
        $type = $o['type'];
        $reason = $o['reason'];
        $slotId = $o['slot'];
        $outcome = $o['outcome'];

        $slotStart = $this->slotStart($slotId);
        $slotEnd = $this->slotEnd($slotId);

        $birth = Carbon::parse($citizen['birth_date']);
        $age = (int) floor($birth->diffInYears($this->now));
        $student = $type === 'identity_card' && $reason === 'first_time' && $age >= 14 && $age <= 17;

        // وقت الحجز: قبل الموعد بيومين إلى اثني عشر يومًا، وليس في المستقبل
        $bookedAt = $o['bookedAt'] ?? $slotStart->copy()->subDays($this->between(2, 12))->setTime($this->between(8, 18), $this->between(0, 59));
        if ($bookedAt->gte($slotStart->copy()->startOfDay())) {
            $bookedAt = $slotStart->copy()->subDay()->setTime($this->between(8, 17), $this->between(0, 59));
        }
        if ($bookedAt->gt($this->now->copy()->subHour())) {
            $bookedAt = $this->now->copy()->subHours($this->between(2, 30));
        }

        $id = $this->nextDossierId++;
        $receipt = sprintf('DRK-%s-%06d', $bookedAt->format('Y'), $id);
        $phone4 = substr((string) $citizen['phone'], -4);
        $address = Algeria::addressFor((int) $citizen['commune_id']) ?? "{$citizen['commune_name']}، ولاية {$citizen['wilaya_name']}";

        // ---------- ما بعد الموعد ----------
        $status = 'waiting';
        $apptStatus = 'booked';
        $checkedInAt = $checkedInBy = null;
        $rejection = null;
        $reminded24 = $reminded2 = null;
        $handler = $o['agent'] ?? null;

        $this->lastRejection = null;

        $early = (bool) ($o['early'] ?? $this->chance(0.3));

        if ($outcome === 'absent' || $outcome === 'absent_reverted') {
            $apptStatus = 'missed';
            $status = 'absent';
            $markAt = $this->clampTime($slotEnd->copy()->addMinutes($this->between(11, 25)), $slotEnd, $this->now);
            $this->status($id, 'waiting', 'absent', null, 'لم يحضر في موعده', $markAt);
            $this->touch[$id] = $markAt->toDateTimeString();
            $this->act($markAt, null, 'marked_absent', 'dossier', $id, 'waiting', 'absent', null, ['receipt_number' => $receipt, 'phone_last4' => $phone4]);

            if ($outcome === 'absent_reverted') {
                $handler = $handler ?? $this->agentAt($markAt);
                $revAt = $this->clampTime($markAt->copy()->addHours($this->between(1, 5)), $markAt->copy()->addHour(), $this->now->copy()->subMinutes(10));
                $revertNote = 'حضر فعلًا وأخطأنا في الوسم';
                $apptStatus = 'attended';
                $checkedInAt = $revAt;
                $checkedInBy = $handler['id'];
                $this->status($id, 'absent', 'received', $handler['id'], "إلغاء الغياب (attended): {$revertNote}", $revAt);
                $this->act($revAt, $handler['id'], 'absence_reverted', 'dossier', $id, 'absent', 'received', $revertNote, ['mode' => 'attended', 'receipt_number' => $receipt, 'phone_last4' => $phone4]);

                $status = 'received';
                $t = $revAt;
                $t = $this->advance($id, $receipt, $phone4, $handler, $t, 'ready', $status, $early);
            }
        } elseif (in_array($outcome, ['ready', 'rejected', 'processing', 'received'], true)) {
            $apptStatus = 'attended';
            $handler = $handler ?? $this->agentAt($slotStart);
            $checkedInAt = $slotStart->copy()->addMinutes($this->between(-10, 15));
            $checkedInBy = $handler['id'];
            $status = 'received';

            if ($this->chance(0.35)) {
                $reminded24 = $slotStart->copy()->subHours(24);
                if ($reminded24->gt($bookedAt)) {
                    $this->act($reminded24, null, 'reminder_sent', 'dossier', $id, null, null, null, ['window' => '24h', 'receipt_number' => $receipt, 'phone_last4' => $phone4]);
                } else {
                    $reminded24 = null;
                }
            }

            $this->status($id, 'waiting', 'received', $handler['id'], 'مسح رمز QR', $checkedInAt);
            $manual = $this->chance(0.16);
            $this->act($checkedInAt, $handler['id'], 'checked_in', 'dossier', $id, 'waiting', 'received', null, ['method' => $manual ? 'manual' : 'scan', 'appointment_id' => $this->nextAppointmentId, 'receipt_number' => $receipt, 'phone_last4' => $phone4]);

            $target = $outcome === 'received' ? null : $outcome;
            if ($target !== null) {
                $this->advance($id, $receipt, $phone4, $handler, $checkedInAt, $target, $status, $early);
            }
            $rejection = $this->lastRejection;
        } else {
            // موعد قادم أو اليوم (لم ينتهِ بعد)
            if ($slotStart->gt($this->now) && $this->now->diffInHours($slotStart) <= 24) {
                $r = $slotStart->copy()->subHours(24);
                if ($r->lt($this->now) && $r->gt($bookedAt)) {
                    $reminded24 = $r;
                    $this->act($r, null, 'reminder_sent', 'dossier', $id, null, null, null, ['window' => '24h', 'receipt_number' => $receipt, 'phone_last4' => $phone4]);
                }
            }
        }

        // ---------- الصفوف ----------
        $createdAt = $bookedAt->toDateTimeString();
        $this->status($id, null, 'waiting', $citizenId, 'إنشاء الطلب وحجز الموعد', $bookedAt);

        $this->dossiers[$id] = [
            'id' => $id, 'citizen_id' => $citizenId, 'receipt_number' => $receipt, 'document_type' => $type, 'reason' => $reason,
            'is_student_priority' => $student ? 1 : 0, 'birth_date' => $citizen['birth_date'], 'birth_place' => null, 'address' => $address,
            'status' => $status, 'rejection_reason' => $rejection,
            'created_at' => $createdAt, 'updated_at' => $this->lastTouch($id, $createdAt),
        ];

        $apptId = $this->nextAppointmentId++;
        $this->appointments[$apptId] = [
            'id' => $apptId, 'dossier_id' => $id, 'kind' => 'deposit', 'time_slot_id' => $slotId, 'status' => $apptStatus, 'qr_token' => (string) Str::uuid(),
            'checked_in_at' => $checkedInAt?->toDateTimeString(), 'checked_in_by' => $checkedInBy, 'excused_at' => null,
            'reminded_24h_at' => $reminded24?->toDateTimeString(), 'reminded_2h_at' => $reminded2?->toDateTimeString(),
            'created_at' => $createdAt, 'updated_at' => $checkedInAt?->toDateTimeString() ?? $createdAt,
        ];

        $this->slotLoad[$slotId]++;

        if ($status === 'ready') {
            $this->addPickup($id, $receipt, $phone4, $citizenId, $o['pickup'] ?? null);
        }
        if (in_array($this->dossiers[$id]['status'], ['ready', 'delivered'], true) && ($o['notify'] ?? false)) {
            $this->notifyReady($id);
        }
        if (in_array($status, ['waiting', 'received', 'processing'], true)) {
            $this->activeNow["{$citizenId}|{$type}"] = true;
        }

        if (! isset($this->firstBooking[$citizenId]) || $bookedAt->lt($this->firstBooking[$citizenId])) {
            $this->firstBooking[$citizenId] = $bookedAt;
        }

        return $id;
    }

    /**
     * موعد استلام الوثيقة الجاهزة: سُلِّمت، أو موعد قادم، أو فات، أو لم يُحجز بعد.
     * يُكتب بعد موعد الإيداع حتى تبقى أرقام المواعيد المتوقعة في سجل النشاط صحيحة.
     */
    private function addPickup(int $id, string $receipt, string $phone4, int $citizenId, ?string $mode): void
    {
        $readyAt = Carbon::parse($this->touch[$id]);
        if ($readyAt->gt($this->now->copy()->subHours(2))) {
            return; // جاهزة للتو: لم يحجز المواطن بعد
        }

        $mode ??= $this->chance(0.62) ? 'delivered' : ($this->chance(0.55) ? 'booked' : 'none');
        if ($mode === 'none') {
            return;
        }

        $bookedAt = $this->clampTime($readyAt->copy()->addHours($this->between(1, 30)), $readyAt->copy()->addMinutes(20), $this->now->copy()->subHour());

        $date = $mode === 'booked'
            ? $this->dayOffset($this->between(2, 6))
            : $this->workingDayFrom($bookedAt->copy()->addDays($this->between(1, 5)));

        if (! isset($this->slotsByDate[$date])) {
            return;
        }

        $slotId = $this->slotOn($date, $this->between(0, 9));
        $start = $this->slotStart($slotId);
        $ended = $this->slotEnd($slotId)->copy()->addMinutes(10)->lt($this->now);

        if ($start->lte($bookedAt)) {
            return;
        }

        $apptId = $this->nextAppointmentId++;
        $apptStatus = 'booked';
        $checkedInAt = $checkedInBy = null;
        $this->status($id, 'ready', 'ready', $citizenId, 'حجز موعد استلام الوثيقة', $bookedAt);

        if ($ended && $this->chance(0.9)) {
            $agent = $this->agentAt($start);
            $checkedInAt = $start->copy()->addMinutes($this->between(-10, 15));
            $checkedInBy = $agent['id'];
            $apptStatus = 'attended';

            $this->status($id, 'ready', 'delivered', $agent['id'], 'تسليم الوثيقة للمواطن', $checkedInAt);
            $this->act($checkedInAt, $agent['id'], 'document_delivered', 'dossier', $id, 'ready', 'delivered', null, ['appointment_id' => $apptId, 'receipt_number' => $receipt, 'phone_last4' => $phone4]);
            $this->dossiers[$id]['status'] = 'delivered';
            $this->dossiers[$id]['updated_at'] = $checkedInAt->toDateTimeString();
        } elseif ($ended) {
            $apptStatus = 'missed';
            $markAt = $this->clampTime($this->slotEnd($slotId)->copy()->addMinutes($this->between(11, 25)), $this->slotEnd($slotId), $this->now);
            $this->status($id, 'ready', 'ready', null, 'لم يحضر في موعد الاستلام', $markAt);
        }

        $this->appointments[$apptId] = [
            'id' => $apptId, 'dossier_id' => $id, 'kind' => 'pickup', 'time_slot_id' => $slotId, 'status' => $apptStatus, 'qr_token' => (string) Str::uuid(),
            'checked_in_at' => $checkedInAt?->toDateTimeString(), 'checked_in_by' => $checkedInBy, 'excused_at' => null,
            'reminded_24h_at' => null, 'reminded_2h_at' => null,
            'created_at' => $bookedAt->toDateTimeString(), 'updated_at' => $checkedInAt?->toDateTimeString() ?? $bookedAt->toDateTimeString(),
        ];

        if ($apptStatus !== 'missed') {
            $this->slotLoad[$slotId]++;
        }
    }

    private function workingDayFrom(Carbon $day): string
    {
        $d = $day->copy()->startOfDay();
        while (! $this->isWorkingDay($d) || isset($this->closedDays[$d->toDateString()])) {
            $d->addDay();
        }

        return $d->toDateString();
    }

    private ?string $lastRejection = null;
    private array $touch = [];

    private function lastTouch(int $dossierId, string $fallback): string
    {
        return $this->touch[$dossierId] ?? $fallback;
    }

    /**
     * معالجة بعد الاستقبال: قيد الإنجاز ثم جاهز أو مرفوض (الأحداث بعد «الآن» لا تُكتب).
     * الجاهزية: تلقائية من النظام بعد مرور المدة على الإيداع (أمر dossiers:auto-ready كل ساعة)،
     * أو مبكرة بقرار العون إذا $early.
     */
    private function advance(int $id, string $receipt, string $phone4, array $handler, Carbon $from, string $target, string &$status, bool $early = false): Carbon
    {
        $this->lastRejection = null;
        $t = $from->copy()->addMinutes($this->between(8, 40));

        if ($t->gt($this->now)) {
            return $from;
        }

        $this->status($id, 'received', 'processing', $handler['id'], null, $t);
        $this->act($t, $handler['id'], 'processing_started', 'dossier', $id, 'received', 'processing', null, ['receipt_number' => $receipt, 'phone_last4' => $phone4]);
        $status = 'processing';
        $this->touch[$id] = $t->toDateTimeString();

        if ($target === 'processing') {
            return $t;
        }

        $decisionAgent = $this->chance(0.2) ? $this->agentAt($t) : $handler;

        if ($target === 'ready') {
            return $this->markReady($id, $receipt, $phone4, $decisionAgent, $from, $t, $status, $early);
        }

        $d = $t->copy()->addMinutes($this->between(25, 240));
        $endOfDay = $t->copy()->setTime(16, $this->between(20, 55));
        if ($d->gt($endOfDay)) {
            $d = $this->clampTime($endOfDay, $t->copy()->addMinutes(5), $d);
        }

        if ($d->gt($this->now)) {
            return $t;
        }

        $reason = $this->pick(self::REJECT_REASONS);
        $this->status($id, 'processing', 'rejected', $decisionAgent['id'], $reason, $d);
        $this->act($d, $decisionAgent['id'], 'dossier_rejected', 'dossier', $id, 'processing', 'rejected', $reason, ['receipt_number' => $receipt, 'phone_last4' => $phone4]);
        $status = 'rejected';
        $this->lastRejection = $reason;

        $this->touch[$id] = $d->toDateTimeString();

        return $d;
    }

    /**
     * «جاهز للاستلام»: العون قبل المدة (يوم عمل بين يومين و12 يومًا بعد الإيداع)،
     * وإلا النظام تلقائيًا عند أول تشغيل للأمر الساعي بعد مرور المدة على الإيداع.
     * إن كان الموعد المحسوب بعد «الآن» يبقى الملف قيد الإنجاز وتظهر للمواطن تاريخ الجهوزية المتوقع.
     */
    private function markReady(int $id, string $receipt, string $phone4, array $agent, Carbon $depositedAt, Carbon $processingAt, string &$status, bool $early): Carbon
    {
        $due = $depositedAt->copy()->addDays($this->readyAfterDays)->addHour()->startOfHour();

        if ($early) {
            $d = $this->workingMoment($depositedAt->copy()->addDays($this->between(2, 12)));
            $d = $this->clampTime($d, $processingAt->copy()->addMinutes(30), $due->copy()->subHour());

            if ($d->lte($this->now)) {
                $this->status($id, 'processing', 'ready', $agent['id'], null, $d);
                $this->act($d, $agent['id'], 'dossier_ready', 'dossier', $id, 'processing', 'ready', null, ['receipt_number' => $receipt, 'phone_last4' => $phone4]);
                $status = 'ready';
                $this->touch[$id] = $d->toDateTimeString();

                return $d;
            }
        }

        if ($due->gt($this->now)) {
            return $processingAt; // لم تمرّ المدة بعد: الملف قيد الإنجاز
        }

        $this->status($id, 'processing', 'ready', null, "جاهزة تلقائيًا بعد مرور {$this->readyAfterDays} يومًا على إيداع الملف", $due);
        $this->act($due, null, 'dossier_ready', 'dossier', $id, 'processing', 'ready', null, ['receipt_number' => $receipt, 'phone_last4' => $phone4, 'automatic' => true]);
        $status = 'ready';
        $this->touch[$id] = $due->toDateTimeString();

        return $due;
    }

    /** إشعار «وثيقتك جاهزة» كما يرسله التطبيق (DossierStatusChanged) */
    /**
     * سلمى ألغت قبل 20 يومًا موعد إيداع قبل وقته بأقل من 24 ساعة: إنذار واحد (1 من 3)
     * يظهر في شريط «فضائي» وفي إشعاراتها. ملف ذلك الموعد حُذف مع الإلغاء، كما في التطبيق.
     */
    private function buildScriptedWarning(): void
    {
        $citizenId = $this->citizenIds[1];
        $cancelledAt = $this->now->copy()->subDays(20)->setTime(19, 40);
        $startsAt = $cancelledAt->copy()->addDay()->setTime(9, 0);
        $receipt = sprintf('DRK-%s-%06d', $cancelledAt->format('Y'), 990001);
        $policy = User::penaltyPolicy();

        $this->warnings[] = [
            'user_id' => $citizenId, 'reason' => 'late_cancellation',
            'appointment_starts_at' => $startsAt->toDateTimeString(),
            'document_type' => 'driving_license', 'receipt_number' => $receipt,
            'created_at' => $cancelledAt->toDateTimeString(),
        ];

        $at = $cancelledAt->toDateTimeString();
        $this->notifications[] = [
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\LateCancellationWarning',
            'notifiable_type' => (new User)->getMorphClass(),
            'notifiable_id' => $citizenId,
            'data' => json_encode([
                'type' => 'booking_warning',
                'title' => "إنذار 1 من {$policy['max_absences']}: إلغاء متأخر",
                'message' => 'ألغيت موعد رخصة السياقة ('.$startsAt->toDateString().' الساعة 09:00) قبل أقل من 24 ساعة من وقته، فسُجّل عليك إنذار. '
                    ."عند بلوغ {$policy['max_absences']} إنذارات (مع حالات الغياب) خلال {$policy['window_months']} أشهر يُمنع الحجز {$policy['block_days']} يومًا. ألغِ مبكرًا لتتجنب الإنذار.",
                'dossier_id' => null,
                'appointment_id' => null,
                'receipt_number' => $receipt,
                'document_type' => 'driving_license',
                'warnings' => 1,
                'blocked_until' => null,
                'action' => 'rebook',
            ], JSON_UNESCAPED_UNICODE),
            'read_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ];
    }

    private function notifyReady(int $dossierId): void
    {
        $d = $this->dossiers[$dossierId];
        $at = $this->touch[$dossierId] ?? $d['updated_at'];
        $label = match ($d['document_type']) {
            'identity_card' => 'بطاقة التعريف الوطنية',
            'passport' => 'جواز السفر',
            default => 'رخصة السياقة',
        };

        $this->notifications[] = [
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\DossierStatusChanged',
            'notifiable_type' => (new User)->getMorphClass(),
            'notifiable_id' => $d['citizen_id'],
            'data' => json_encode([
                'type' => 'dossier_ready',
                'title' => 'وثيقتك جاهزة للاستلام ✓',
                'message' => "وثيقة {$label} (وصل رقم {$d['receipt_number']}) جاهزة. احجز موعدًا لاستلامها من مصلحة الوثائق البيومترية بالبلدية.",
                'dossier_id' => $dossierId,
                'appointment_id' => null,
                'receipt_number' => $d['receipt_number'],
                'document_type' => $d['document_type'],
                'action' => 'book_pickup',
            ], JSON_UNESCAPED_UNICODE),
            'read_at' => $d['status'] === 'delivered' ? $at : null,
            'created_at' => $at,
            'updated_at' => $at,
        ];
    }

    private function status(int $dossierId, ?string $from, string $to, ?int $by, ?string $note, Carbon $at): void
    {
        $this->statusLogs[] = [
            'dossier_id' => $dossierId, 'from_status' => $from, 'to_status' => $to, 'changed_by' => $by, 'note' => $note,
            'created_at' => $at->toDateTimeString(), 'updated_at' => $at->toDateTimeString(),
        ];
    }

    private function act(Carbon $at, ?int $actorId, string $action, ?string $subjectType, ?int $subjectId, ?string $old, ?string $new, ?string $note, array $meta = []): void
    {
        if ($at->gt($this->now)) {
            return;
        }

        $actor = $actorId ? $this->users[$actorId] : null;

        if ($actor) {
            $meta = ['actor_name' => trim($actor['first_name'].' '.$actor['last_name'])] + $meta;
        }

        $this->activity[] = [
            'actor_id' => $actorId, 'actor_role' => $actor ? $actor['role'] : 'system', 'action' => $action,
            'subject_type' => $subjectType, 'subject_id' => $subjectId, 'old_status' => $old, 'new_status' => $new,
            'note' => $note, 'meta' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
            'ip_address' => $actor ? '10.0.0.'.(10 + ($actorId % 40)) : null, 'created_at' => $at->toDateTimeString(),
        ];
    }

    /* ======================================================================
     |  حسابا المواطن المعروفان
     * ==================================================================== */

    private function slotOn(string $date, int $index = 6): int
    {
        $ids = $this->slotsByDate[$date];

        return $ids[min($index, count($ids) - 1)];
    }

    private function dayOffset(int $days): string
    {
        $d = $this->now->copy()->startOfDay()->addDays($days);
        while (! $this->isWorkingDay($d) || isset($this->closedDays[$d->toDateString()])) {
            $d->addDay();
        }

        return $d->toDateString();
    }

    private function buildScriptedCitizens(): void
    {
        // رضا عيساني: بطاقة جاهزة تلقائيًا بموعد استلام قادم + رخصة قيد الإنجاز (تاريخ جهوزية متوقع) + جواز بموعد إيداع قادم
        // سلمى بن يحيى: جواز جاهز تلقائيًا لم يُحجز استلامه بعد (إشعار + «استلام وثيقة جاهزة») + بطاقة بموعد إيداع قادم
        $first = $this->citizenIds[0];
        $second = $this->citizenIds[1];

        $this->createDossier(['citizen' => $first, 'type' => 'identity_card', 'reason' => 'renewal', 'slot' => $this->slotOn($this->pastWorkingDay(20), 4), 'outcome' => 'ready', 'early' => false, 'agent' => $this->agents[2], 'pickup' => 'booked', 'notify' => true]);
        $this->createDossier(['citizen' => $first, 'type' => 'driving_license', 'reason' => 'renewal', 'slot' => $this->slotOn($this->pastWorkingDay(6), 2), 'outcome' => 'processing', 'agent' => $this->agents[2]]);
        $this->createDossier(['citizen' => $first, 'type' => 'passport', 'reason' => 'first_time', 'slot' => $this->slotOn($this->dayOffset(6), 5), 'outcome' => 'upcoming']);
        $this->createDossier(['citizen' => $second, 'type' => 'passport', 'reason' => 'renewal', 'slot' => $this->slotOn($this->pastWorkingDay(17), 3), 'outcome' => 'ready', 'early' => false, 'agent' => $this->agents[3], 'pickup' => 'none', 'notify' => true]);
        $this->createDossier(['citizen' => $second, 'type' => 'identity_card', 'reason' => 'first_time', 'slot' => $this->slotOn($this->dayOffset(4), 8), 'outcome' => 'upcoming']);
    }

    /** يوم عمل غير مغلق قبل $days يومًا تقريبًا (يرجع إلى الوراء حتى يجد واحدًا له فترات) */
    private function pastWorkingDay(int $days): string
    {
        $d = $this->now->copy()->startOfDay()->subDays($days);
        while (! isset($this->slotsByDate[$d->toDateString()]) || isset($this->closedDays[$d->toDateString()])) {
            $d->subDay();
        }

        return $d->toDateString();
    }

    /* ======================================================================
     |  بقية الملفات
     * ==================================================================== */

    private function buildGenericDossiers(): void
    {
        $revertBudget = 2;
        $birthBudget = 3;

        for ($offset = -70; $offset <= 14; $offset++) {
            $day = $this->now->copy()->startOfDay()->addDays($offset);
            $date = $day->toDateString();

            if (! isset($this->slotsByDate[$date]) || isset($this->closedDays[$date])) {
                continue;
            }

            $volume = $offset < 0 ? $this->between(5, 11) : ($offset === 0 ? 10 : $this->between(6, 12));

            for ($n = 0; $n < $volume; $n++) {
                $slotId = $this->freeSlot($date);

                if ($slotId === null) {
                    break;
                }

                $type = $this->weightedType();
                $reason = $this->weightedReason($type);
                $citizenId = $this->availableCitizen($type);

                if ($citizenId === null) {
                    break;
                }

                $slotEnd = $this->slotEnd($slotId);
                $past = $slotEnd->copy()->addMinutes(10)->lt($this->now);
                $early = null;

                // نحو 8% من المواعيد أُلغيت: ملفاتها حُذفت مع الإلغاء، فلا تظهر في العرض
                if ($this->chance($past ? 0.09 : 0.06)) {
                    continue;
                }

                if ($past) {
                    $r = mt_rand(0, 999) / 1000;
                    $daysAgo = -$offset;

                    if ($r < 0.10) {
                        $outcome = ($offset >= -12 && $offset < 0 && $revertBudget > 0 && ($revertBudget === 2 || $this->chance(0.35))) ? 'absent_reverted' : 'absent';
                        if ($outcome === 'absent_reverted') {
                            $revertBudget--;
                        }
                    } elseif ($daysAgo < $this->readyAfterDays) {
                        // قبل مرور المدة: أغلبها قيد الإنجاز، وبعضها جعله العون جاهزًا مبكرًا
                        $q = mt_rand(0, 999) / 1000;
                        $outcome = $q < ($daysAgo <= 2 ? 0.40 : 0.12) ? 'received' : ($q < 0.80 ? 'processing' : 'ready');
                        $early = true;
                    } else {
                        $outcome = 'ready';
                    }

                    // الرفض يتبع ميل العون المعالج، فتتفاوت النسب بين الأعوان
                    $agent = null;
                    if (in_array($outcome, ['ready', 'processing', 'received'], true)) {
                        $agent = $this->agentAt($this->slotStart($slotId));
                        if ($outcome === 'ready' && $this->chance($agent['reject'])) {
                            $outcome = 'rejected';
                        }
                    }
                } else {
                    $outcome = 'upcoming';
                    $agent = null;
                }

                $id = $this->createDossier(array_filter([
                    'citizen' => $citizenId, 'type' => $type, 'reason' => $reason, 'slot' => $slotId, 'outcome' => $outcome, 'agent' => $agent,
                    'early' => $early,
                ], fn ($v) => $v !== null));

                // تصحيح تاريخ ميلاد من العون على ثلاثة ملفات حضرها أصحابها
                if ($birthBudget > 0 && $offset >= -30 && $offset < 0 && in_array($outcome, ['ready', 'processing'], true) && $this->chance(0.04)) {
                    $this->correctBirthDate($id);
                    $birthBudget--;
                }
            }
        }

        // يوم قادم مغلق: أُلغيت مواعيده الثلاثة إداريًا وحُذفت ملفاتها (يبقى سطر الإغلاق في سجل النشاط)
        $closedFuture = collect(array_keys($this->closedDays))->first(fn ($d) => $d > $this->now->toDateString());
        if ($closedFuture) {
            $this->act($this->now->copy()->subHours(5), $this->adminId, 'day_closed', 'closed_day', null, null, null, $this->closedDays[$closedFuture], ['date' => $closedFuture, 'cancelled_appointments' => 3]);
        }

        // أيام مغلقة ماضية
        foreach ($this->closedDays as $date => $reason) {
            if ($date < $this->now->toDateString()) {
                $at = Carbon::parse($date)->subDays($this->between(8, 15))->setTime(10, $this->between(0, 59));
                $this->act($at, $this->adminId, 'day_closed', 'closed_day', null, null, null, $reason, ['date' => $date, 'cancelled_appointments' => 0]);
            }
        }
    }

    private function correctBirthDate(int $dossierId): void
    {
        $d = &$this->dossiers[$dossierId];
        $old = Carbon::parse($d['birth_date']);
        $new = $old->copy()->addDays($this->between(1, 20));
        $agent = $this->agentAt($this->now->copy()->subDays($this->between(1, 20)));
        $at = Carbon::parse($d['created_at'])->addDays(1)->setTime($this->between(9, 15), $this->between(0, 59));

        if ($at->gt($this->now)) {
            return;
        }

        $this->users[$d['citizen_id']]['birth_date'] = $new->toDateString();
        $d['birth_date'] = $new->toDateString();

        $this->status($dossierId, $d['status'], $d['status'], $agent['id'], "تصحيح تاريخ الميلاد من طرف العون: {$old->toDateString()} ← {$new->toDateString()}", $at);
        $this->act($at, $agent['id'], 'birth_date_corrected', 'dossier', $dossierId, null, null, null, [
            'old_birth_date' => $old->toDateString(), 'new_birth_date' => $new->toDateString(),
            'receipt_number' => $d['receipt_number'], 'phone_last4' => substr((string) $this->users[$d['citizen_id']]['phone'], -4),
        ]);
    }

    private function freeSlot(string $date): ?int
    {
        $open = array_values(array_filter($this->slotsByDate[$date] ?? [], fn ($id) => $this->slotLoad[$id] < $this->slots[$id]['capacity'] - 1));

        return $open ? $this->pick($open) : null;
    }

    private function weightedType(): string
    {
        $r = mt_rand(0, 99);

        return $r < 55 ? 'identity_card' : ($r < 80 ? 'passport' : 'driving_license');
    }

    private function weightedReason(string $type): string
    {
        $r = mt_rand(0, 99);

        return $r < 45 ? 'first_time' : ($r < 85 ? 'renewal' : 'loss');
    }

    private function availableCitizen(string $type): ?int
    {
        // أول مواطنين مخصصان لقصة العرض ولا يُستعملان هنا
        $pool = array_slice($this->citizenIds, 2);

        for ($i = 0; $i < 40; $i++) {
            $id = $this->pick($pool);

            if (! isset($this->activeNow["{$id}|{$type}"])) {
                return $id;
            }
        }

        return null;
    }

    /* ======================================================================
     |  أعمال المدير
     * ==================================================================== */

    private function buildAdminEvents(): void
    {
        $admin = $this->adminId;

        foreach ($this->agents as $agent) {
            $at = $agent['created_at']->copy()->setTime(9, $this->between(0, 59));
            $this->act($at, $admin, 'agent_created', 'user', $agent['id'], null, null, null, ['subject_name' => $agent['name']]);
        }

        $suspended = collect($this->agents)->first(fn ($a) => $a['suspended_at']);
        if ($suspended) {
            $this->act($suspended['suspended_at']->copy()->setTime(11, 15), $admin, 'agent_suspended', 'user', $suspended['id'], null, null, null, ['subject_name' => $suspended['name']]);
        }

        $youcef = $this->agents[4];
        $this->act($this->now->copy()->subDays(20)->setTime(10, 40), $admin, 'agent_password_reset', 'user', $youcef['id'], null, null, null, ['subject_name' => $youcef['name']]);

        // توليد فترات بالجملة وتعديل أماكن
        foreach ([-78, -40, -3] as $off) {
            $from = $this->now->copy()->startOfDay()->addDays($off + 1)->toDateString();
            $to = $this->now->copy()->startOfDay()->addDays($off + 35)->toDateString();
            $this->act($this->now->copy()->addDays($off)->setTime(9, 20), $admin, 'slots_generated', null, null, null, null, null, [
                'date_from' => $from, 'date_to' => $to, 'hours' => '08:00 - 16:00', 'capacity' => 6, 'priority_capacity' => 2, 'created' => 480, 'updated' => 0,
            ]);
        }
        $slotId = $this->slotOn($this->dayOffset(9), 3);
        $this->act($this->now->copy()->subDays(2)->setTime(14, 5), $admin, 'slot_updated', 'time_slot', $slotId, null, null, null, [
            'date' => $this->slots[$slotId]['slot_date'], 'time' => substr($this->slots[$slotId]['start_time'], 0, 5), 'old_capacity' => 4, 'new_capacity' => 6,
        ]);

        // يوم أُغلق ثم أُعيد فتحه
        $reopened = $this->now->copy()->addDays(15)->toDateString();
        $this->act($this->now->copy()->subDays(9)->setTime(10, 0), $admin, 'day_closed', 'closed_day', null, null, null, 'عطلة محلية', ['date' => $reopened, 'cancelled_appointments' => 0]);
        $this->act($this->now->copy()->subDays(8)->setTime(9, 30), $admin, 'day_reopened', 'closed_day', null, null, null, null, ['date' => $reopened]);

        $this->act($this->now->copy()->subDays(15)->setTime(16, 10), $admin, 'documents_purged', null, null, null, null, null, ['older_than_days' => 90, 'notifications' => 210]);

        foreach ([-18, -4] as $off) {
            $this->act($this->now->copy()->addDays($off)->setTime(15, 30), $admin, 'log_exported', null, null, null, null, null, ['scope' => 'summary', 'rows' => count($this->agents) + 1]);
        }
    }


    /** تاريخ إنشاء حساب المواطن قبل أول حجز له، وقفل تاريخ ميلاده منذ ذلك الحجز */
    private function settleCitizens(): void
    {
        foreach ($this->citizenIds as $id) {
            if (! isset($this->firstBooking[$id])) {
                continue;
            }

            $first = $this->firstBooking[$id];
            $created = $first->copy()->subHours($this->between(1, 90));

            $this->users[$id]['created_at'] = $created->toDateTimeString();
            $this->users[$id]['updated_at'] = $first->toDateTimeString();
            $this->users[$id]['birth_locked_at'] = $first->toDateTimeString();
        }
    }

    /* ======================================================================
     |  الحفظ والملفات
     * ==================================================================== */

    private function persist(): void
    {
        DB::transaction(function () {
            $this->insertChunks('users', array_values($this->users));
            $this->insertChunks('time_slots', array_values($this->slots));
            $this->insertChunks('closed_days', array_map(fn ($date, $reason) => [
                'closed_date' => $date, 'reason' => $reason, 'created_at' => $this->now->toDateTimeString(), 'updated_at' => $this->now->toDateTimeString(),
            ], array_keys($this->closedDays), $this->closedDays));
            $this->insertChunks('dossiers', array_values($this->dossiers));
            $this->insertChunks('appointments', array_values($this->appointments));

            usort($this->statusLogs, fn ($a, $b) => strcmp($a['created_at'], $b['created_at']));
            $this->insertChunks('dossier_status_logs', $this->statusLogs);

            usort($this->activity, fn ($a, $b) => strcmp($a['created_at'], $b['created_at']));
            $this->insertChunks('activity_logs', $this->activity);

            $this->insertChunks('notifications', $this->notifications);
            $this->insertChunks('booking_warnings', $this->warnings);
        });
    }

    private function insertChunks(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 400) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}
