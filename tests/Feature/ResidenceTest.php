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

/** الولاية والبلدية تُختاران مرة واحدة على الحساب، والخادم يشتق الأسماء ويكتب عنوان الملف منها */
class ResidenceTest extends TestCase
{
    use RefreshDatabase;

    private const TIARET = 483;       // بلدية تيارت، ولاية 14
    private const ALGER_CENTRE = 556; // الجزائر الوسطى، ولاية 16

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function citizen(array $attrs = []): User
    {
        $user = new User(array_merge([
            'nin' => '100000000000000001', 'first_name' => 'اختبار', 'last_name' => 'بلدية',
            'birth_date' => '1990-03-25', 'birth_place' => 'تيارت',
            'password' => 'Password@123', 'is_active' => true,
        ], $attrs));
        $user->role = UserRole::Citizen;
        $user->save();

        return $user;
    }

    private function bookingPayload(): array
    {
        $slot = TimeSlot::create([
            'slot_date' => today()->addDays(3)->toDateString(), 'start_time' => '09:00:00', 'end_time' => '09:30:00', 'capacity' => 5,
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

    public function test_registration_requires_a_valid_wilaya_commune_pair_and_derives_names(): void
    {
        $base = [
            'nin' => '123456789012345678', 'first_name' => 'رضا', 'last_name' => 'عيساني',
            'birth_date' => '1990-03-25', 'birth_place' => 'تيارت',
            'password' => 'Secret@123', 'password_confirmation' => 'Secret@123',
        ];

        $this->postJson('/api/register', $base)
            ->assertStatus(422)->assertJsonValidationErrors(['wilaya_code', 'commune_id']);

        // بلدية من ولاية أخرى مع رمز ولاية مختلف
        $this->postJson('/api/register', $base + ['wilaya_code' => '14', 'commune_id' => self::ALGER_CENTRE])
            ->assertStatus(422)->assertJsonValidationErrors('commune_id');

        $this->postJson('/api/register', $base + ['wilaya_code' => '14', 'commune_id' => self::TIARET])
            ->assertCreated()
            ->assertJsonPath('user.wilaya_code', '14')
            ->assertJsonPath('user.wilaya_name', 'تيارت')
            ->assertJsonPath('user.commune_name', 'تيارت');
    }

    public function test_booking_writes_the_dossier_address_from_the_account_residence(): void
    {
        $citizen = $this->citizen(['wilaya_code' => '16', 'commune_id' => self::ALGER_CENTRE, 'wilaya_name' => 'الجزائر', 'commune_name' => 'الجزائر الوسطى']);
        Sanctum::actingAs($citizen);

        $this->post('/api/citizen/dossiers', $this->bookingPayload(), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.dossier.address', 'الجزائر الوسطى، ولاية الجزائر');
    }

    public function test_booking_is_refused_without_residence(): void
    {
        Sanctum::actingAs($this->citizen());

        $this->post('/api/citizen/dossiers', $this->bookingPayload(), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('profile');
    }

    public function test_residence_stays_editable_even_after_birth_data_is_locked(): void
    {
        $citizen = $this->citizen(['wilaya_code' => '14', 'commune_id' => self::TIARET, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت', 'birth_locked_at' => now()]);
        Sanctum::actingAs($citizen);

        $this->patchJson('/api/citizen/profile', ['wilaya_code' => '16', 'commune_id' => self::ALGER_CENTRE])
            ->assertOk()
            ->assertJsonPath('data.commune_name', 'الجزائر الوسطى')
            ->assertJsonPath('data.wilaya_name', 'الجزائر');

        // الميلاد مقفل، الإقامة لا
        $this->patchJson('/api/citizen/profile', ['birth_date' => '1991-01-01', 'birth_place' => 'وهران'])
            ->assertStatus(422)->assertJsonValidationErrors('birth_date');
    }
}
