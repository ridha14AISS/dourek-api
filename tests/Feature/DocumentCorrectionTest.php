<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\Dossier;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** يرى العون عند المراجعة أي الوثائق صحّحها المواطن بعد إخطاره بنقص ملفه */
class DocumentCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function user(UserRole $role, array $attrs): User
    {
        $user = new User(array_merge(['first_name' => 'اختبار', 'last_name' => 'بلدية', 'birth_date' => '1999-05-15', 'birth_place' => 'تيارت', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت', 'password' => 'Password@123', 'is_active' => true], $attrs));
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create("{$name}.pdf", 100, 'application/pdf');
    }

    private function bookDossier(User $citizen): Dossier
    {
        $slot = TimeSlot::create([
            'slot_date'  => today()->addDays(3)->toDateString(),
            'start_time' => '09:00:00',
            'end_time'   => '09:30:00',
            'capacity'   => 5,
        ]);

        $appointment = app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر تيارت',
            'time_slot_id'  => $slot->id,
        ], [
            'birth_certificate'     => $this->pdf('birth'),
            'residence_certificate' => $this->pdf('residence'),
        ]);

        return $appointment->dossier;
    }

    public function test_agent_sees_which_documents_the_citizen_corrected(): void
    {
        $citizen = $this->user(UserRole::Citizen, ['nin' => '100000000000000001']);
        $agent   = $this->user(UserRole::Agent, ['email' => 'agent@dourek.test']);
        $dossier = $this->bookDossier($citizen);

        // العون يخطر المواطن بنقص الملف
        Sanctum::actingAs($agent);
        $this->postJson("/api/agent/dossiers/{$dossier->id}/review", [
            'decision' => 'needs_correction',
            'note'     => 'شهادة الإقامة غير واضحة',
        ])->assertOk();

        // لا شيء مُصحَّح بعد، ولا يُعتمد الملف قبل أن يصحّحه المواطن
        $this->getJson("/api/agent/dossiers/{$dossier->id}")
            ->assertOk()
            ->assertJsonPath('data.correction', null);
        $this->postJson("/api/agent/dossiers/{$dossier->id}/review", ['decision' => 'approved'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('decision');

        // المواطن يستبدل شهادة الإقامة فقط
        Sanctum::actingAs($citizen);
        $this->post("/api/citizen/dossiers/{$dossier->id}/documents", [
            'documents' => ['residence_certificate' => $this->pdf('residence2')],
        ], ['Accept' => 'application/json'])->assertOk();

        // العون يرى ما صُحّح وما طلبه سابقًا
        Sanctum::actingAs($agent);
        $show = $this->getJson("/api/agent/dossiers/{$dossier->id}")->assertOk();
        $show->assertJsonPath('data.correction.note', 'شهادة الإقامة غير واضحة')
            ->assertJsonCount(1, 'data.correction.documents')
            ->assertJsonPath('data.correction.documents.0.kind', 'residence_certificate');

        $docs = collect($show->json('data.documents'))->keyBy('kind');
        $this->assertNotNull($docs['residence_certificate']['corrected_at']);
        $this->assertNull($docs['birth_certificate']['corrected_at']);

        // الملف يظهر في طابور المراجعة مع علامة التصحيح
        $queue = $this->getJson('/api/agent/review-queue')->assertOk();
        $queue->assertJsonPath('data.0.dossier.correction.documents.0.kind', 'residence_certificate');

        // بعد مراجعة العون تُصفَّر العلامات
        $this->postJson("/api/agent/dossiers/{$dossier->id}/review", ['decision' => 'approved'])->assertOk();
        $this->getJson("/api/agent/dossiers/{$dossier->id}")
            ->assertJsonPath('data.correction', null)
            ->assertJsonPath('data.review.value', 'approved');
    }

    public function test_agent_who_flagged_the_dossier_is_notified_when_citizen_corrects(): void
    {
        $citizen = $this->user(UserRole::Citizen, ['nin' => '100000000000000001']);
        $agent   = $this->user(UserRole::Agent, ['email' => 'agent@dourek.test']);
        $other   = $this->user(UserRole::Agent, ['email' => 'other@dourek.test']);
        $dossier = $this->bookDossier($citizen);

        // استبدال بلا إخطار سابق: لا إشعار
        Sanctum::actingAs($citizen);
        $this->post("/api/citizen/dossiers/{$dossier->id}/documents", [
            'documents' => ['birth_certificate' => $this->pdf('birth2')],
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(0, $agent->notifications()->count());

        // العون يخطر المواطن
        Sanctum::actingAs($agent);
        $this->postJson("/api/agent/dossiers/{$dossier->id}/review", [
            'decision' => 'needs_correction',
            'note'     => 'شهادة الإقامة غير واضحة',
        ])->assertOk();

        // المواطن يصحّح
        Sanctum::actingAs($citizen);
        $this->post("/api/citizen/dossiers/{$dossier->id}/documents", [
            'documents' => ['residence_certificate' => $this->pdf('residence2')],
        ], ['Accept' => 'application/json'])->assertOk();

        // الإشعار يصل للعون الذي أخطره فقط
        $this->assertSame(1, $agent->notifications()->count());
        $this->assertSame(0, $other->notifications()->count());

        Sanctum::actingAs($agent);
        $this->getJson('/api/agent/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.type', 'dossier_corrected')
            ->assertJsonPath('data.0.data.dossier_id', $dossier->id);
    }
}
