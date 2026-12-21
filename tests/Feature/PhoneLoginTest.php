<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** المواطن يسجّل برقم هاتفه ويدخل به؛ لا رقم تعريف وطني في المنصة */
class PhoneLoginTest extends TestCase
{
    use RefreshDatabase;

    private function registration(array $overrides = []): array
    {
        return array_merge([
            'first_name'            => 'رضا',
            'last_name'             => 'عيساني',
            'birth_date'            => '1995-04-12',
            'wilaya_code'           => '14',
            'commune_id'            => 483,
            'phone'                 => '0661234567',
            'password'              => 'Secret@123',
            'password_confirmation' => 'Secret@123',
        ], $overrides);
    }

    public function test_phone_formats_are_normalized(): void
    {
        $this->assertSame('0661234567', Phone::normalize('0661234567'));
        $this->assertSame('0661234567', Phone::normalize('0661 23 45 67'));
        $this->assertSame('0661234567', Phone::normalize('066-123-4567'));
        $this->assertSame('0661234567', Phone::normalize('+213 661 23 45 67'));
        $this->assertSame('0661234567', Phone::normalize('00213661234567'));
        $this->assertSame('0661234567', Phone::normalize('٠٦٦١٢٣٤٥٦٧'));

        $this->assertNull(Phone::normalize('0461234567')); // ليس جوالًا
        $this->assertNull(Phone::normalize('066123456'));  // ناقص رقمًا
        $this->assertNull(Phone::normalize(''));
    }

    public function test_registration_requires_a_unique_phone_whatever_its_format(): void
    {
        $this->postJson('/api/register', $this->registration(['phone' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->postJson('/api/register', $this->registration(['phone' => '0461234567']))
            ->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->postJson('/api/register', $this->registration(['phone' => '+213 661 23 45 67']))
            ->assertCreated()
            ->assertJsonPath('user.phone', '0661234567');

        // الرقم نفسه بصيغة أخرى، لحساب آخر
        $this->postJson('/api/register', $this->registration(['first_name' => 'آخر', 'phone' => '0661 23 45 67']))
            ->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    public function test_citizen_logs_in_with_phone_only_and_staff_with_email(): void
    {
        $this->postJson('/api/register', $this->registration())->assertCreated()
            ->assertJsonMissingPath('user.nin');

        foreach (['0661234567', '0661 23 45 67', '+213661234567'] as $login) {
            $this->postJson('/api/login', ['login' => $login, 'password' => 'Secret@123'])
                ->assertOk()
                ->assertJsonPath('user.phone', '0661234567');
        }

        // رقم تعريف من 18 رقمًا لم يعد معرّفًا للدخول
        $this->postJson('/api/login', ['login' => '123456789012345678', 'password' => 'Secret@123'])
            ->assertStatus(422)->assertJsonValidationErrors('login');

        $this->postJson('/api/login', ['login' => '0661234567', 'password' => 'wrong-password'])
            ->assertStatus(422)->assertJsonValidationErrors('login');

        $this->postJson('/api/login', ['login' => '0770000000', 'password' => 'Secret@123'])
            ->assertStatus(422)->assertJsonValidationErrors('login');

        $agent = new User(['first_name' => 'عون', 'last_name' => 'الشباك', 'email' => 'agent@dourek.test', 'password' => 'Agent@12345']);
        $agent->role = UserRole::Agent;
        $agent->save();

        $this->postJson('/api/login', ['login' => 'agent@dourek.test', 'password' => 'Agent@12345'])
            ->assertOk()->assertJsonPath('user.role', 'agent');
    }

    public function test_an_account_without_phone_can_add_one_from_its_profile(): void
    {
        $old = new User([
            'first_name' => 'قديم', 'last_name' => 'بلا هاتف',
            'birth_date' => '1990-03-25', 'password' => 'Secret@123', 'is_active' => true,
        ]);
        $old->role = UserRole::Citizen;
        $old->save();

        $other = new User([
            'first_name' => 'آخر', 'last_name' => 'مواطن',
            'birth_date' => '1990-03-25', 'phone' => '0550000001', 'password' => 'Secret@123', 'is_active' => true,
        ]);
        $other->role = UserRole::Citizen;
        $other->save();

        Sanctum::actingAs($old);

        $this->patchJson('/api/citizen/profile', ['phone' => '0550 00 00 01'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->patchJson('/api/citizen/profile', ['phone' => '0550 00 00 02'])
            ->assertOk()->assertJsonPath('data.phone', '0550000002');

        $this->postJson('/api/login', ['login' => '0550000002', 'password' => 'Secret@123'])
            ->assertOk()->assertJsonPath('user.first_name', 'قديم');
    }

    public function test_citizen_email_is_not_accepted_and_email_login_is_for_staff_only(): void
    {
        // البريد لم يعد جزءًا من التسجيل: يُتجاهل
        $this->postJson('/api/register', $this->registration(['email' => 'ridha@gmail.com']))
            ->assertCreated()
            ->assertJsonPath('user.email', null);

        // حتى لو بقي بريد قديم في حساب مواطن، لا يُدخل به
        User::where('phone', '0661234567')->update(['email' => 'ridha@gmail.com']);
        $this->postJson('/api/login', ['login' => 'ridha@gmail.com', 'password' => 'Secret@123'])
            ->assertStatus(422)->assertJsonValidationErrors('login');
        $this->postJson('/api/login', ['login' => '0661234567', 'password' => 'Secret@123'])->assertOk();
    }
}
