<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Facades\Socialite;
use Tests\TestCase;

/**
 * Failures must not send the exception's own text to the browser.
 * The user_invitations table is left out on purpose so that creating an
 * invitation fails with a database error.
 */
class ErrorResponseTest extends TestCase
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
            $table->string('phone')->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('role');
            $table->string('table_number')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    private function actingAsAdmin(): void
    {
        Sanctum::actingAs(User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => Hash::make('password123'),
            'role' => 'admin',
        ]));
    }

    public function test_google_callback_failure_redirects_with_fixed_error_code(): void
    {
        $secret = 'secret internal detail from the OAuth library';
        Socialite::shouldReceive('driver')
            ->with('google')
            ->andThrow(new \Exception($secret));

        $response = $this->get('/api/auth/google/callback');

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringEndsWith('/auth/callback?error=google_login_failed', $location);
        $this->assertStringNotContainsString('secret', $location);
    }

    public function test_table_invitation_failure_hides_exception_text(): void
    {
        $this->actingAsAdmin();

        $response = $this->postJson('/api/admin/invitations', ['table_number' => '4']);

        $response->assertStatus(500)
            ->assertExactJson(['message' => 'Failed to create invitation. Please try again.']);
        $this->assertStringNotContainsString('user_invitations', $response->getContent());
    }

    public function test_staff_invite_failure_hides_exception_text(): void
    {
        $this->actingAsAdmin();

        $response = $this->postJson('/api/admin/users/invite', [
            'name' => 'New Staff',
            'email' => 'staff@example.test',
            'role' => 'staff',
        ]);

        $response->assertStatus(500)
            ->assertExactJson(['message' => 'Failed to create user invitation. Please try again.']);
        $this->assertStringNotContainsString('user_invitations', $response->getContent());
    }
}
