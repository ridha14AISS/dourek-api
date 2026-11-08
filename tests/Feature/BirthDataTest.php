<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** بيانات الميلاد تُدخل مرة واحدة على الحساب، تُقفل بعد أول حجز، ويصحّحها العون فقط */
class BirthDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function user(UserRole $role, array $attrs): User
    {
        $user = new User(array_merge(['first_name' => 'اختبار', 'last_name' => 'بلدية', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت', 'password' => 'Password@123', 'is_active' => true], $attrs));
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function bookingPayload(): array
    {
        $slot = TimeSlot::create([
            'slot_date'  => today()->addDays(3)->toDateString(),
            'start_time' => '09:00:00',
            'end_time'   => '09:30:00',
            'capacity'   => 5,
        ]);

        return [
            'document_type' => 'identity_card',
            'reason'        => 'first_time',
            'time_slot_id'  => $slot->id,
            'documents'     => [
                'birth_certificate'     => UploadedFile::fake()->create('b.pdf', 50, 'application/pdf'),
                'residence_certificate' => UploadedFile::fake()->create('r.pdf', 50, 'application/pdf'),
            ],
        ];
    }

    public function test_registration_requires_birth_data_and_returns_it(): void
    {
        $base = [
            'nin'                   => '123456789012345678',
            'first_name'            => 'رضا',
            'last_name'             => 'عيساني',
            'password'              => 'Secret@123',
            'password_confirmation' => 'Secret@123',
        ];

        $this->postJson('/api/register', $base)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['birth_date', 'birth_place']);

        $this->postJson('/api/register', $base + ['birth_date' => '1990-03-25', 'birth_place' => 'تيارت', 'wilaya_code' => '14', 'commune_id' => 483])
            ->assertCreated()
            ->assertJsonPath('user.birth_date', '1990-03-25')
            ->assertJsonPath('user.birth_place', 'تيارت')
            ->assertJsonPath('user.birth_locked', false);
    }

    public function test_citizen_edits_birth_data_until_first_booking_then_it_locks(): void
    {
        $citizen = $this->user(UserRole::Citizen, ['nin' => '100000000000000001', 'birth_date' => '1990-03-25', 'birth_place' => 'تيارت']);
        Sanctum::actingAs($citizen);

        // قبل أي حجز: التعديل مسموح
        $this->patchJson('/api/citizen/profile', ['birth_date' => '1990-03-26', 'birth_place' => 'وهران'])
            ->assertOk()
            ->assertJsonPath('data.birth_date', '1990-03-26')
            ->assertJsonPath('data.birth_locked', false);

        // الحجز يأخذ البيانات من الحساب ويقفلها
        $this->post('/api/citizen/dossiers', $this->bookingPayload(), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.dossier.birth_date', '1990-03-26')
            ->assertJsonPath('data.dossier.birth_place', 'وهران');

        $this->assertNotNull($citizen->fresh()->birth_locked_at);
        Sanctum::actingAs($citizen->fresh()); // الطلب التالي يحمّل المستخدم من جديد كما في الإنتاج
        $this->getJson('/api/me')->assertJsonPath('data.birth_locked', true)->assertJsonPath('data.commune_name', 'تيارت');

        // بعد القفل: المواطن لا يستطيع التعديل
        $this->patchJson('/api/citizen/profile', ['birth_date' => '1991-01-01', 'birth_place' => 'الجزائر'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('birth_date');
        $this->assertSame('1990-03-26', $citizen->fresh()->birth_date->toDateString());
    }

    public function test_booking_is_refused_when_the_account_has_no_birth_data(): void
    {
        $citizen = $this->user(UserRole::Citizen, ['nin' => '100000000000000002']);
        Sanctum::actingAs($citizen);

        $this->post('/api/citizen/dossiers', $this->bookingPayload(), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('profile');
    }

    public function test_agent_corrects_birth_data_on_the_account_and_the_dossier(): void
    {
        $citizen = $this->user(UserRole::Citizen, ['nin' => '100000000000000003', 'birth_date' => '1990-03-25', 'birth_place' => 'تيارت']);
        $agent   = $this->user(UserRole::Agent, ['email' => 'agent@dourek.test']);

        Sanctum::actingAs($citizen);
        $dossierId = $this->post('/api/citizen/dossiers', $this->bookingPayload(), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.dossier.id');

        Sanctum::actingAs($agent);
        $this->patchJson("/api/agent/dossiers/{$dossierId}/citizen-birth", ['birth_date' => '1990-05-25', 'birth_place' => 'تيسمسيلت'])
            ->assertOk()
            ->assertJsonPath('data.birth_date', '1990-05-25')
            ->assertJsonPath('data.birth_place', 'تيسمسيلت');

        $fresh = $citizen->fresh();
        $this->assertSame('1990-05-25', $fresh->birth_date->toDateString());
        $this->assertSame('تيسمسيلت', $fresh->birth_place);
        $this->assertNotNull($fresh->birth_locked_at);
    }
}
