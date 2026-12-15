<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Fortify's password reset was on, but with 'views' => false it had no
 * password.reset route: a real account got a 500 and an unknown email a
 * 422, so the routes only showed which emails have accounts.
 */
class ForgotPasswordTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        User::create([
            'name' => 'Customer', 'email' => 'known@example.test',
            'password' => 'password123', 'role' => 'user',
        ]);
    }

    public function test_forgot_password_answers_the_same_for_known_and_unknown_emails(): void
    {
        $known = $this->postJson('/forgot-password', ['email' => 'known@example.test']);
        $unknown = $this->postJson('/forgot-password', ['email' => 'unknown@example.test']);

        $known->assertNotFound();
        $unknown->assertNotFound();
        $this->assertSame($known->json(), $unknown->json());
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_reset_password_route_is_off(): void
    {
        $this->postJson('/reset-password', [
            'token' => 'anything', 'email' => 'known@example.test',
            'password' => 'new-password1', 'password_confirmation' => 'new-password1',
        ])->assertNotFound();
    }
}
