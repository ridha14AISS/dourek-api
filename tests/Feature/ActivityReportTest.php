<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** صفحة المدير: الصلاحيات، الملخص عند حدود الفترات، المرشحات، التنبيهات، التصدير، و«نشاطي» للعون */
class ActivityReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $karim;
    private User $amina;

    protected function setUp(): void
    {
        parent::setUp();

        // الأربعاء 11 نوفمبر 2026، 10:00 بتوقيت الجزائر. الأسبوع (يبدأ الأحد): 08 → 14 نوفمبر
        $this->travelTo('2026-11-11 10:00:00');

        $this->admin = $this->staff(UserRole::Admin, 'admin@dourek.test', 'مدير', 'النظام');
        $this->karim = $this->staff(UserRole::Agent, 'karim@dourek.test', 'كريم', 'بوزيد');
        $this->amina = $this->staff(UserRole::Agent, 'amina@dourek.test', 'أمينة', 'حداد');
    }

    private function staff(UserRole $role, string $email, string $first, string $last): User
    {
        $user = new User(['first_name' => $first, 'last_name' => $last, 'email' => $email, 'password' => 'Password@123', 'is_active' => true]);
        $user->role = $role;
        $user->save();

        return $user;
    }

    /** يكتب سطرًا عبر الخدمة نفسها، في لحظة معيّنة وباسم فاعل معيّن (null = النظام) */
    private function record(?User $actor, ActivityAction $action, string $at, array $details = []): ActivityLog
    {
        $logger = app(ActivityLogger::class);
        $this->travelTo($at);

        if ($actor === null) {
            $log = $logger->asSystem(fn () => $logger->log($action, null, $details));
        } else {
            Sanctum::actingAs($actor);
            $log = $logger->log($action, null, $details);
        }

        $this->travelTo('2026-11-11 10:00:00');

        return $log;
    }

    private function summaryRow(string $query, User $user): array
    {
        Sanctum::actingAs($this->admin);

        return collect($this->getJson("/api/admin/activity/summary?{$query}")->assertOk()->json('data'))
            ->firstWhere('actor_id', $user->id);
    }

    public function test_only_the_admin_can_open_the_activity_pages(): void
    {
        $citizen = new User(['nin' => '100000000000000001', 'first_name' => 'مواطن', 'last_name' => 'عادي', 'password' => 'Password@123', 'is_active' => true]);
        $citizen->role = UserRole::Citizen;
        $citizen->save();

        $paths = ['/api/admin/activity/summary', '/api/admin/activity/logs', '/api/admin/activity/export'];

        foreach ($paths as $path) {
            $this->getJson($path)->assertUnauthorized(); // زائر بلا جلسة
        }

        foreach ([$this->karim, $citizen] as $user) {
            Sanctum::actingAs($user);
            foreach ($paths as $path) {
                $this->getJson($path)->assertForbidden();
            }
        }

        Sanctum::actingAs($this->admin);
        foreach ($paths as $path) {
            $this->get($path)->assertOk();
        }
    }

    public function test_summary_counts_respect_day_week_and_month_boundaries(): void
    {
        $this->assertSame('Africa/Algiers', config('app.timezone'));

        $moments = [
            '2026-10-31 23:59:59', // خارج الشهر
            '2026-11-01 00:00:00', // أول لحظة في الشهر
            '2026-11-07 23:59:59', // السبت: خارج الأسبوع
            '2026-11-08 00:00:00', // الأحد: أول لحظة في الأسبوع
            '2026-11-10 23:59:59', // أمس
            '2026-11-11 00:00:00', // أول لحظة اليوم
            '2026-11-11 00:30:00', // اليوم في الجزائر، وما زال «أمس» بتوقيت UTC
            '2026-11-11 23:59:59', // آخر لحظة اليوم
            '2026-11-12 00:00:00', // غدًا
            '2026-11-14 23:59:59', // السبت: آخر لحظة في الأسبوع
            '2026-11-15 00:00:00', // الأحد القادم
            '2026-11-30 23:59:59', // آخر لحظة في الشهر
            '2026-12-01 00:00:00', // خارج الشهر
        ];

        foreach ($moments as $at) {
            $this->record($this->karim, ActivityAction::ReviewApproved, $at);
        }

        $this->assertSame(3, $this->summaryRow('period=today', $this->karim)['approved']);
        $this->assertSame(3, $this->summaryRow('', $this->karim)['approved']); // الافتراضي = اليوم
        $this->assertSame(7, $this->summaryRow('period=week', $this->karim)['approved']);
        $this->assertSame(11, $this->summaryRow('period=month', $this->karim)['approved']);
        $this->assertSame(2, $this->summaryRow('period=custom&from=2026-11-07&to=2026-11-08', $this->karim)['approved']);
        $this->assertSame(13, $this->summaryRow('period=custom&from=2026-10-31&to=2026-12-01', $this->karim)['approved']);

        // بداية الأسبوع قابلة للتعديل: بالاثنين يصير الأسبوع 09 → 15 نوفمبر
        config(['activity.week_starts_on' => 1]);
        $this->assertSame(7, $this->summaryRow('period=week', $this->karim)['approved']);
        $range = $this->getJson('/api/admin/activity/summary?period=week')->json('range');
        $this->assertSame(['2026-11-09', '2026-11-15'], [$range['from'], $range['to']]);

        // فترة مخصصة ناقصة أو مقلوبة تُرفض
        $this->getJson('/api/admin/activity/summary?period=custom')->assertStatus(422);
        $this->getJson('/api/admin/activity/summary?period=custom&from=2026-11-10&to=2026-11-01')->assertStatus(422);
    }

    public function test_summary_columns_rates_and_alphabetical_order(): void
    {
        $at = '2026-11-11 09:00:00';

        foreach (range(1, 6) as $i) {
            $this->record($this->karim, ActivityAction::ReviewApproved, $at);
        }
        foreach (range(1, 2) as $i) {
            $this->record($this->karim, ActivityAction::CorrectionRequested, $at, ['note' => 'ينقص']);
        }
        $this->record($this->karim, ActivityAction::DossierRejected, $at, ['note' => 'سبب']);
        foreach (range(1, 3) as $i) {
            $this->record($this->karim, ActivityAction::DossierReady, $at);
        }
        foreach (range(1, 5) as $i) {
            $this->record($this->karim, ActivityAction::CheckedIn, $at);
        }
        // لا تدخل الأعمدة: تعديل ملاحظة، بدء معالجة
        $this->record($this->karim, ActivityAction::CorrectionNoteEdited, $at);
        $this->record($this->karim, ActivityAction::ProcessingStarted, $at);

        // النظام الآلي لا يُنسب لأحد، والمدير يظهر بصفّه
        $this->record(null, ActivityAction::MarkedAbsent, $at);
        $this->record(null, ActivityAction::ReminderSent, $at);
        $this->record($this->admin, ActivityAction::ReviewApproved, $at);

        Sanctum::actingAs($this->admin);
        $rows = $this->getJson('/api/admin/activity/summary?period=today')->assertOk()->json('data');

        $karim = collect($rows)->firstWhere('actor_id', $this->karim->id);
        $this->assertSame(
            ['reviewed' => 8, 'approved' => 6, 'corrections' => 2, 'rejected' => 1, 'ready' => 3, 'checked_in' => 5, 'total' => 19],
            array_intersect_key($karim, array_flip(['reviewed', 'approved', 'corrections', 'rejected', 'ready', 'checked_in', 'total']))
        );
        $this->assertEqualsWithDelta(0.25, $karim['correction_rate'], 0.0001); // 2 ÷ 8
        $this->assertEqualsWithDelta(0.25, $karim['rejection_rate'], 0.0001);  // 1 ÷ (1 + 3)

        // عون بلا نشاط يظهر بأصفار وبلا نسب
        $amina = collect($rows)->firstWhere('actor_id', $this->amina->id);
        $this->assertSame(0, $amina['total']);
        $this->assertNull($amina['correction_rate']);
        $this->assertNull($amina['rejection_rate']);

        // المدير يظهر لأنه عمل
        $admin = collect($rows)->firstWhere('actor_id', $this->admin->id);
        $this->assertSame(['admin', 1], [$admin['role'], $admin['approved']]);

        // أبجدي بالاسم، لا بالأرقام
        $names = array_column($rows, 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
        $this->assertCount(3, $rows);
    }

    public function test_detail_log_filters_pagination_and_masked_nin(): void
    {
        foreach (range(1, 30) as $i) {
            $this->record($this->karim, ActivityAction::ReviewApproved, '2026-11-11 09:00:00', [
                'meta' => ['receipt_number' => sprintf('DRK-2026-%06d', $i), 'nin_last4' => '4321'],
            ]);
        }
        $this->record($this->karim, ActivityAction::DossierRejected, '2026-11-11 09:30:00', ['note' => 'وثيقة مزوّرة']);
        $this->record($this->karim, ActivityAction::ReviewApproved, '2026-11-09 09:00:00');
        $this->record($this->amina, ActivityAction::ReviewApproved, '2026-11-11 09:00:00');
        $this->record($this->admin, ActivityAction::DayClosed, '2026-11-11 09:00:00', ['note' => 'عطلة']);
        $this->record(null, ActivityAction::MarkedAbsent, '2026-11-11 09:00:00');

        Sanctum::actingAs($this->admin);

        // عون واحد، اليوم: 31 سطرًا في صفحتين من 25
        $page1 = $this->getJson("/api/admin/activity/logs?period=today&actor_id={$this->karim->id}")->assertOk();
        $page1->assertJsonPath('meta.total', 31)->assertJsonPath('meta.per_page', 25)->assertJsonPath('meta.last_page', 2);
        $this->assertCount(25, $page1->json('data'));
        $this->assertCount(6, $this->getJson("/api/admin/activity/logs?period=today&actor_id={$this->karim->id}&page=2")->json('data'));

        // الأحدث أولًا، والسطر يحمل الساعة والعملية والمرجع والسبب
        $first = $page1->json('data.0');
        $this->assertSame('dossier_rejected', $first['action']['value']);
        $this->assertSame('رفض نهائي', $first['action']['label']);
        $this->assertSame('وثيقة مزوّرة', $first['note']);
        $this->assertStringStartsWith('2026-11-11T09:30:00', $first['at']);

        // رقم التعريف: آخر 4 أرقام فقط، ولا يظهر كاملًا في أي مكان
        $second = $page1->json('data.1');
        $this->assertSame('4321', $second['subject']['nin_last4']);
        $this->assertStringStartsWith('DRK-2026-', $second['subject']['reference']);
        $this->assertDoesNotMatchRegularExpression('/\d{18}/', $page1->getContent());

        // مرشّح نوع العملية + التاريخ
        $this->getJson("/api/admin/activity/logs?period=today&actor_id={$this->karim->id}&action=dossier_rejected")->assertJsonPath('meta.total', 1);
        $this->getJson("/api/admin/activity/logs?period=week&actor_id={$this->karim->id}&action=review_approved")->assertJsonPath('meta.total', 31);
        $this->getJson("/api/admin/activity/logs?period=custom&from=2026-11-09&to=2026-11-09&actor_id={$this->karim->id}")->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/activity/logs?period=today&action=not_an_action')->assertStatus(422);

        // مرشّح «المدير» لعرض أعماله هو
        $mine = $this->getJson('/api/admin/activity/logs?period=today&actor_role=admin')->assertJsonPath('meta.total', 1);
        $this->assertSame('day_closed', $mine->json('data.0.action.value'));
        $this->assertSame('مدير النظام', $mine->json('data.0.actor.name'));

        // النظام يُعرض عند طلبه صراحة فقط
        $system = $this->getJson('/api/admin/activity/logs?period=today&actor_role=system')->assertJsonPath('meta.total', 1);
        $this->assertSame('النظام الآلي', $system->json('data.0.actor.name'));
    }

    public function test_neutral_alerts_use_configurable_thresholds(): void
    {
        config([
            'activity.alerts.rejection_rate' => 0.30,
            'activity.alerts.min_decisions'  => 10,
            'activity.working_hours'         => ['start' => '08:00', 'end' => '16:30', 'days' => [0, 1, 2, 3, 4]],
        ]);

        // كريم: 4 رفض من 10 قرارات = 40% (فوق العتبة وبلغ الحد الأدنى)
        foreach (range(1, 4) as $i) {
            $this->record($this->karim, ActivityAction::DossierRejected, '2026-11-11 09:00:00', ['note' => 'سبب']);
        }
        foreach (range(1, 6) as $i) {
            $this->record($this->karim, ActivityAction::DossierReady, '2026-11-11 09:00:00');
        }

        // أمينة: رفضت ملفين من ملفين = 100% لكن دون الحد الأدنى، فلا تنبيه
        $this->record($this->amina, ActivityAction::DossierRejected, '2026-11-11 09:00:00', ['note' => 'سبب']);
        $this->record($this->amina, ActivityAction::DossierRejected, '2026-11-11 09:05:00', ['note' => 'سبب']);
        // وعملت خارج ساعات العمل: ليلًا يوم الأربعاء، ويوم الجمعة
        $this->record($this->amina, ActivityAction::ReviewApproved, '2026-11-11 21:15:00');
        $this->record($this->amina, ActivityAction::ReviewApproved, '2026-11-13 10:00:00');
        // النظام يعمل ليلًا دائمًا ولا يُحسب
        $this->record(null, ActivityAction::ReminderSent, '2026-11-11 03:00:00');

        // ملف تغيّرت حالته 4 مرات
        $logger = app(ActivityLogger::class);
        Sanctum::actingAs($this->karim);
        foreach ([['waiting', 'received'], ['received', 'processing'], ['processing', 'rejected'], ['absent', 'received']] as [$old, $new]) {
            ActivityLog::create([
                'actor_id' => $this->karim->id, 'actor_role' => 'agent', 'action' => ActivityAction::ProcessingStarted,
                'subject_type' => 'dossier', 'subject_id' => 77, 'old_status' => $old, 'new_status' => $new,
                'meta' => ['receipt_number' => 'DRK-2026-000077'], 'created_at' => '2026-11-11 09:10:00',
            ]);
        }

        Sanctum::actingAs($this->admin);
        $alerts = collect($this->getJson('/api/admin/activity/summary?period=week')->assertOk()->json('alerts'));

        $rate = $alerts->where('type', 'rejection_rate');
        $this->assertCount(1, $rate);
        $this->assertSame($this->karim->id, $rate->first()['actor_id']);
        $this->assertEqualsWithDelta(0.4, $rate->first()['rate'], 0.0001);

        $changes = $alerts->where('type', 'status_changes');
        $this->assertCount(1, $changes);
        $this->assertSame(['DRK-2026-000077', 4], [$changes->first()['receipt'], $changes->first()['changes']]);

        $outside = $alerts->where('type', 'outside_hours');
        $this->assertCount(1, $outside);
        $this->assertSame([$this->amina->id, 2], [$outside->first()['actor_id'], $outside->first()['count']]);

        // رفع العتبة يُسكت تنبيه النسبة
        config(['activity.alerts.rejection_rate' => 0.50]);
        $this->assertCount(0, collect($this->getJson('/api/admin/activity/summary?period=week')->json('alerts'))->where('type', 'rejection_rate'));
    }

    /**
     * يقرأ ملف xlsx الذي نولّده (أرشيف zip بالتخزين دون ضغط) ويعيد أسطر الورقة الأولى:
     * [رقم الصف => [رقم العمود => ['v' => القيمة، 't' => str|num]]].
     */
    private function readXlsx(string $bytes): array
    {
        $this->assertStringStartsWith('PK', $bytes);

        $files = [];
        $pos = 0;

        while (substr($bytes, $pos, 4) === "PK\x03\x04") {
            $h = unpack('Vsig/vver/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen', substr($bytes, $pos, 30));
            $name = substr($bytes, $pos + 30, $h['nlen']);
            $data = substr($bytes, $pos + 30 + $h['nlen'] + $h['elen'], $h['csize']);

            $this->assertSame(0, $h['method'], 'التخزين بلا ضغط');
            $this->assertSame(crc32($data) & 0xFFFFFFFF, $h['crc'], "CRC للملف {$name}");

            $files[$name] = $data;
            $pos += 30 + $h['nlen'] + $h['elen'] + $h['csize'];
        }

        foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'] as $required) {
            $this->assertArrayHasKey($required, $files);
        }

        $sheet = simplexml_load_string($files['xl/worksheets/sheet1.xml']);
        $this->assertNotFalse($sheet, 'ورقة XML سليمة');
        $this->assertSame('1', (string) $sheet->sheetViews->sheetView['rightToLeft'], 'الورقة من اليمين لليسار');

        $rows = [];

        foreach ($sheet->sheetData->row as $row) {
            foreach ($row->c as $c) {
                preg_match('/^([A-Z]+)(\d+)$/', (string) $c['r'], $m);
                $col = 0;
                foreach (str_split($m[1]) as $ch) {
                    $col = $col * 26 + (ord($ch) - 64);
                }

                if (isset($c->is)) {
                    $rows[(int) $m[2]][$col] = ['v' => (string) $c->is->t, 't' => 'str'];
                } elseif (isset($c->v)) {
                    $rows[(int) $m[2]][$col] = ['v' => (float) $c->v, 't' => 'num'];
                }
            }
        }

        return ['rows' => $rows, 'sheet' => $sheet, 'xml' => $files['xl/worksheets/sheet1.xml']];
    }

    private function rowWhere(array $rows, int $col, string $value): ?array
    {
        foreach ($rows as $cells) {
            if (($cells[$col]['v'] ?? null) === $value) {
                return $cells;
            }
        }

        return null;
    }

    public function test_export_is_a_real_excel_file_matching_the_view_and_is_itself_logged(): void
    {
        foreach (range(1, 3) as $i) {
            $this->record($this->karim, ActivityAction::ReviewApproved, '2026-11-11 09:00:00', ['meta' => ['receipt_number' => "DRK-2026-00000{$i}", 'nin_last4' => '4321']]);
        }
        $this->record($this->karim, ActivityAction::DossierRejected, '2026-11-11 09:30:00', ['note' => '=HYPERLINK("http://x")']);
        $this->record($this->karim, ActivityAction::ReviewApproved, '2026-11-01 09:00:00'); // خارج اليوم
        $this->record($this->amina, ActivityAction::CheckedIn, '2026-11-11 09:00:00');

        Sanctum::actingAs($this->admin);

        // ---- الملخص: نفس أرقام الصفحة، بأرقام حقيقية ونسب حقيقية
        $summary  = $this->getJson('/api/admin/activity/summary?period=today')->json('data');
        $response = $this->get('/api/admin/activity/export?period=today&scope=summary')->assertOk();

        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('content-type'));
        $this->assertStringContainsString('dourek-activity-summary-2026-11-11_2026-11-11.xlsx', $response->headers->get('content-disposition'));

        $book = $this->readXlsx($response->getContent());
        $rows = $book['rows'];

        $this->assertSame('سجل نشاط الأعوان: الملخص', $rows[1][1]['v']);
        $this->assertSame('الفترة: 2026-11-11', $rows[2][1]['v']);

        $headerRow = array_key_first(array_filter($rows, fn ($r) => ($r[1]['v'] ?? null) === 'العون'));
        $this->assertSame(['العون', 'الصفة', 'ملفات راجعها', 'قبلها', 'طلب تصحيحها', 'رفضها نهائيًا', 'جاهزة للاستلام', 'استقبلهم', 'نسبة طلبات التصحيح', 'نسبة الرفض'], array_column($rows[$headerRow], 'v'));

        $karimJson = collect($summary)->firstWhere('actor_id', $this->karim->id);
        $karim = $this->rowWhere($rows, 1, 'كريم بوزيد');
        $this->assertSame(
            [$karimJson['reviewed'], $karimJson['approved'], $karimJson['corrections'], $karimJson['rejected'], $karimJson['ready'], $karimJson['checked_in']],
            array_map(fn ($i) => (int) $karim[$i]['v'], [3, 4, 5, 6, 7, 8]),
            'أرقام كريم في Excel = أرقام الصفحة'
        );
        $this->assertSame('num', $karim[3]['t'], 'الأعداد أعداد حقيقية لا نصوص');
        $this->assertEqualsWithDelta(1.0, $karim[10]['v'], 0.0001); // نسبة الرفض: 1 من قرار واحد = 100% (رقم لا نص)
        $this->assertSame('num', $karim[10]['t']);

        // سطر المجاميع
        $total = $this->rowWhere($rows, 1, 'المجموع');
        $this->assertNotNull($total);
        foreach ([3 => 'reviewed', 4 => 'approved', 5 => 'corrections', 6 => 'rejected', 7 => 'ready', 8 => 'checked_in'] as $col => $key) {
            $this->assertSame(array_sum(array_column($summary, $key)), (int) $total[$col]['v'], "مجموع {$key}");
        }

        // الفلتر على صفوف الأعوان فقط لا على المجاميع، وصف العناوين مجمَّد
        $this->assertSame('A'.$headerRow.':J'.($headerRow + count($summary)), (string) $book['sheet']->autoFilter['ref']);
        $this->assertSame((string) $headerRow, (string) $book['sheet']->sheetViews->sheetView->pane['ySplit']);

        // ---- السجل المفصّل بالمرشحات نفسها
        $total = $this->getJson("/api/admin/activity/logs?period=today&actor_id={$this->karim->id}")->json('meta.total');
        $bytes = $this->get("/api/admin/activity/export?period=today&scope=logs&actor_id={$this->karim->id}")->assertOk()->getContent();
        $book  = $this->readXlsx($bytes);
        $rows  = $book['rows'];

        $this->assertSame(4, $total);
        $this->assertNotNull($this->rowWhere($rows, 1, 'المرشحات: العون: كريم بوزيد'));

        $headerRow = array_key_first(array_filter($rows, fn ($r) => ($r[1]['v'] ?? null) === 'التاريخ'));
        $this->assertSame(['التاريخ', 'الساعة', 'الفاعل', 'الصفة', 'العملية', 'المرجع', 'آخر 4 من رقم التعريف', 'الحالة السابقة', 'الحالة الجديدة', 'الملاحظة أو السبب', 'تفاصيل'], array_column($rows[$headerRow], 'v'));

        $data = array_filter($rows, fn ($k) => $k > $headerRow, ARRAY_FILTER_USE_KEY);
        $this->assertCount($total, $data, 'عدد صفوف Excel = عدد عمليات الصفحة');

        // التاريخ والساعة قيمتان حقيقيتان (يمكن فرزهما) لا نصان
        $first = reset($data);
        $serial = (int) \Illuminate\Support\Carbon::parse('1899-12-30')->diffInDays(\Illuminate\Support\Carbon::parse('2026-11-11'));
        $this->assertSame('num', $first[1]['t']);
        $this->assertSame($serial, (int) $first[1]['v']);
        $this->assertEqualsWithDelta(9.5 / 24, $first[2]['v'], 0.0001); // 09:30 (الأحدث أولًا)
        $this->assertSame('رفض نهائي', $first[5]['v']);

        // رقم التعريف: آخر 4 أرقام فقط
        $this->assertSame('••••4321', $this->rowWhere($rows, 6, 'DRK-2026-000001')[7]['v']);
        $this->assertDoesNotMatchRegularExpression('/\d{18}/', $book['xml']);

        // حقن الصيغ مستحيل: النص يُحفظ نصًّا صرفًا كما كُتب، ولا توجد أي صيغة في الملف
        $note = $this->rowWhere($rows, 10, '=HYPERLINK("http://x")');
        $this->assertNotNull($note, 'الملاحظة محفوظة كما كُتبت دون إضافة أي حرف');
        $this->assertSame('str', $note[10]['t']);
        $this->assertStringNotContainsString('<f>', $book['xml']);
        $this->assertStringNotContainsString('<f ', $book['xml']);

        // التصدير نفسه مسجَّل، مرة لكل تصدير، ولا يظهر داخل ملفه
        $exports = ActivityLog::where('action', 'log_exported')->orderBy('id')->get();
        $this->assertCount(2, $exports);
        $this->assertSame($this->admin->id, $exports[0]->actor_id);
        $this->assertSame(['summary', '2026-11-11', '2026-11-11'], [$exports[0]->meta['scope'], $exports[0]->meta['from'], $exports[0]->meta['to']]);
        $this->assertSame(['logs', 4, $this->karim->id], [$exports[1]->meta['scope'], $exports[1]->meta['rows'], $exports[1]->meta['actor_id']]);
        $this->assertStringNotContainsString('تصدير السجل', $book['xml']);
    }

    public function test_export_of_an_empty_period_is_still_a_valid_workbook(): void
    {
        Sanctum::actingAs($this->admin);

        $book = $this->readXlsx($this->get('/api/admin/activity/export?period=today&scope=logs&actor_role=system')->assertOk()->getContent());
        $this->assertNotNull($this->rowWhere($book['rows'], 1, 'لا توجد عمليات في هذه الفترة.'));

        // لا نشاط اليوم: يبقى الملخص بأصفار لكل عون
        $book = $this->readXlsx($this->get('/api/admin/activity/export?period=today&scope=summary')->assertOk()->getContent());
        $this->assertSame(0, (int) $this->rowWhere($book['rows'], 1, 'كريم بوزيد')[3]['v']);
    }

    public function test_agent_sees_only_their_own_activity(): void
    {
        foreach (range(1, 3) as $i) {
            $this->record($this->karim, ActivityAction::ReviewApproved, '2026-11-11 09:00:00');
        }
        $this->record($this->karim, ActivityAction::CheckedIn, '2026-11-11 09:10:00');
        $this->record($this->amina, ActivityAction::ReviewApproved, '2026-11-11 09:00:00');
        $this->record($this->admin, ActivityAction::ReviewApproved, '2026-11-11 09:00:00');
        $this->record(null, ActivityAction::MarkedAbsent, '2026-11-11 09:00:00');

        Sanctum::actingAs($this->karim);
        $mine = $this->getJson('/api/agent/activity?period=today')->assertOk()->assertJsonPath('meta.total', 4);
        $this->assertSame([$this->karim->id], array_values(array_unique(array_column(array_column($mine->json('data'), 'actor'), 'id'))));

        // لا يمكن طلب سجل زميل: المرشّح يُتجاهل
        $this->getJson("/api/agent/activity?period=today&actor_id={$this->amina->id}")->assertJsonPath('meta.total', 4);
        $this->getJson('/api/agent/activity?period=today&action=checked_in')->assertJsonPath('meta.total', 1);

        Sanctum::actingAs($this->amina);
        $this->getJson('/api/agent/activity?period=today')->assertJsonPath('meta.total', 1);

        // المدير العامل في فضاء العون يرى سجله هو
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/agent/activity?period=today')->assertJsonPath('meta.total', 1);

        // المواطن لا يدخل
        $citizen = new User(['nin' => '100000000000000002', 'first_name' => 'مواطن', 'last_name' => 'عادي', 'password' => 'Password@123', 'is_active' => true]);
        $citizen->role = UserRole::Citizen;
        $citizen->save();
        Sanctum::actingAs($citizen);
        $this->getJson('/api/agent/activity')->assertForbidden();
    }
}
