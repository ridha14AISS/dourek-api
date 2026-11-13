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

    public function test_export_matches_the_view_and_is_itself_logged(): void
    {
        foreach (range(1, 3) as $i) {
            $this->record($this->karim, ActivityAction::ReviewApproved, '2026-11-11 09:00:00', ['meta' => ['receipt_number' => "DRK-2026-00000{$i}", 'nin_last4' => '4321']]);
        }
        $this->record($this->karim, ActivityAction::DossierRejected, '2026-11-11 09:30:00', ['note' => '=HYPERLINK("http://x")']);
        $this->record($this->karim, ActivityAction::ReviewApproved, '2026-11-01 09:00:00'); // خارج اليوم
        $this->record($this->amina, ActivityAction::CheckedIn, '2026-11-11 09:00:00');

        Sanctum::actingAs($this->admin);

        // تصدير الملخص: نفس أرقام الصفحة
        $summary  = $this->getJson('/api/admin/activity/summary?period=today')->json('data');
        $response = $this->get('/api/admin/activity/export?period=today&scope=summary')->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $this->assertStringContainsString('dourek-activity-summary-2026-11-11_2026-11-11.csv', $response->headers->get('content-disposition'));

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv); // BOM ليفتحه Excel بالعربية

        $lines = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));
        $this->assertCount(count($summary) + 1, $lines);

        $karimCsv  = collect($lines)->first(fn ($l) => $l[0] === 'كريم بوزيد');
        $karimJson = collect($summary)->firstWhere('actor_id', $this->karim->id);
        $this->assertSame(
            [(string) $karimJson['reviewed'], (string) $karimJson['approved'], (string) $karimJson['corrections'], (string) $karimJson['rejected'], (string) $karimJson['ready'], (string) $karimJson['checked_in']],
            array_slice($karimCsv, 2, 6)
        );
        $this->assertSame('100%', $karimCsv[9]); // رفض 1 من قرار واحد

        // تصدير السجل المفصّل بالمرشحات نفسها
        $total = $this->getJson("/api/admin/activity/logs?period=today&actor_id={$this->karim->id}")->json('meta.total');
        $csv   = $this->get("/api/admin/activity/export?period=today&scope=logs&actor_id={$this->karim->id}")->assertOk()->streamedContent();
        $lines = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));
        $this->assertCount($total + 1, $lines);
        $this->assertSame(4, $total);
        $this->assertStringContainsString('••••4321', $csv);
        $this->assertDoesNotMatchRegularExpression('/\d{18}/', $csv);
        // حماية من حقن الصيغ في Excel
        $this->assertStringContainsString("'=HYPERLINK", $csv);

        // التصدير نفسه مسجَّل، مرة لكل تصدير، ولا يظهر داخل ملفه
        $exports = ActivityLog::where('action', 'log_exported')->orderBy('id')->get();
        $this->assertCount(2, $exports);
        $this->assertSame($this->admin->id, $exports[0]->actor_id);
        $this->assertSame(['summary', '2026-11-11', '2026-11-11'], [$exports[0]->meta['scope'], $exports[0]->meta['from'], $exports[0]->meta['to']]);
        $this->assertSame(['logs', 4, $this->karim->id], [$exports[1]->meta['scope'], $exports[1]->meta['rows'], $exports[1]->meta['actor_id']]);
        $this->assertStringNotContainsString('تصدير السجل', $csv);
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
