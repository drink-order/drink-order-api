<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Models\User;
use App\Services\TwilioService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Sign-up and the phone-code flow must not tell a stranger whether an
 * email or phone number already has an account.
 */
class RegistrationPrivacyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('phone')->nullable()->unique();
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('role');
            $table->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('phone_otps', function (Blueprint $table) {
            $table->id();
            $table->string('phone');
            $table->string('name')->nullable();
            $table->string('otp');
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        User::create([
            'name' => 'Existing', 'email' => 'taken@example.test', 'phone' => '+85512345678',
            'password' => 'original-password', 'role' => 'user',
        ]);
    }

    private function register(array $overrides = [])
    {
        return $this->postJson('/api/register', $overrides + [
            'name' => 'New Customer',
            'email' => 'new@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);
    }

    public function test_new_email_creates_an_account_that_can_sign_in(): void
    {
        $this->register()->assertCreated()
            ->assertExactJson(['message' => AuthController::REGISTERED_MESSAGE]);

        $this->assertDatabaseHas('users', ['email' => 'new@example.test', 'role' => 'user']);
        $this->postJson('/api/login', ['email' => 'new@example.test', 'password' => 'password123'])
            ->assertOk()->assertJsonStructure(['token']);
    }

    public function test_taken_email_gets_the_same_answer_and_changes_nothing(): void
    {
        $fresh = $this->register()->assertCreated();
        $taken = $this->register(['email' => 'taken@example.test', 'name' => 'Intruder'])->assertCreated();

        $this->assertSame($fresh->json(), $taken->json());
        $this->assertDatabaseCount('users', 2);
        $existing = User::where('email', 'taken@example.test')->first();
        $this->assertSame('Existing', $existing->name);
        $this->assertTrue(Hash::check('original-password', $existing->password));
    }

    public function test_taken_phone_in_another_format_gets_the_same_answer(): void
    {
        $this->register(['phone' => '012 345 678'])->assertCreated()
            ->assertExactJson(['message' => AuthController::REGISTERED_MESSAGE]);

        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
    }

    public function test_invalid_input_is_still_rejected(): void
    {
        $this->register(['email' => 'not-an-email'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->register(['password_confirmation' => 'different'])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_fortify_sign_up_route_is_off(): void
    {
        $this->postJson('/register', [
            'name' => 'Someone', 'email' => 'taken@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertNotFound();
    }

    public function test_sending_a_phone_code_answers_the_same_for_known_and_unknown_numbers(): void
    {
        $this->mock(TwilioService::class)->shouldReceive('sendOTP')->twice()->andReturn(true);

        $known = $this->postJson('/api/send-otp', ['phone' => '012 345 678', 'name' => 'A'])->assertOk();
        $unknown = $this->postJson('/api/send-otp', ['phone' => '099 999 999', 'name' => 'B'])->assertOk();

        $this->assertSame($known->json(), $unknown->json());
    }

    public function test_a_wrong_phone_code_answers_the_same_for_known_and_unknown_numbers(): void
    {
        foreach (['+85512345678', '+85599999999'] as $phone) {
            \App\Models\PhoneOtp::create(['phone' => $phone, 'otp' => '123456', 'name' => 'X', 'expires_at' => now()->addMinutes(10)]);
        }

        $known = $this->postJson('/api/verify-otp', ['phone' => '012 345 678', 'otp' => '000000']);
        $unknown = $this->postJson('/api/verify-otp', ['phone' => '099 999 999', 'otp' => '000000']);

        $known->assertUnprocessable();
        $this->assertSame($known->json(), $unknown->json());
    }
}
