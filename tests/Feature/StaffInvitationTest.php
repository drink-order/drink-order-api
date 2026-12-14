<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserInvitation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffInvitationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Minimal tables, so the tests don't depend on PostgreSQL-specific migrations.
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('phone')->nullable()->unique();
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('google_id')->nullable();
            $table->string('role');
            $table->string('table_number')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('user_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('token');
            $table->string('role')->default('user');
            $table->string('table_number')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('used_at')->nullable();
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

        Sanctum::actingAs(User::create([
            'name' => 'Admin', 'email' => 'admin@example.test',
            'password' => 'password123', 'role' => 'admin',
        ]));
    }

    public function test_invite_stores_phone_in_plus_855_format_and_keeps_response_shape(): void
    {
        $response = $this->postJson('/api/admin/users/invite', [
            'name' => 'Staff One',
            'email' => 'staff1@example.test',
            'phone' => '012 345 678',
            'role' => 'staff',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['user', 'invitation', 'password', 'invitation_url'])
            ->assertJsonPath('user.phone', '+85512345678');

        $this->assertSame('+85512345678', User::where('email', 'staff1@example.test')->value('phone'));
        $this->assertSame(1, UserInvitation::count());
    }

    public function test_same_number_in_another_format_is_rejected(): void
    {
        $this->postJson('/api/admin/users/invite', [
            'name' => 'Staff One', 'email' => 'staff1@example.test',
            'phone' => '012 345 678', 'role' => 'staff',
        ])->assertCreated();

        $this->postJson('/api/admin/users/invite', [
            'name' => 'Staff Two', 'email' => 'staff2@example.test',
            'phone' => '+855 12-345-678', 'role' => 'staff',
        ])->assertUnprocessable()->assertJsonValidationErrors('phone');

        $this->assertFalse(User::where('email', 'staff2@example.test')->exists());
    }

    public function test_past_expiry_date_is_rejected(): void
    {
        $this->postJson('/api/admin/users/invite', [
            'name' => 'Staff One', 'email' => 'staff1@example.test',
            'role' => 'staff', 'expires_at' => now()->subDay()->toDateTimeString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('expires_at');

        $this->assertFalse(User::where('email', 'staff1@example.test')->exists());
    }

    public function test_future_expiry_date_is_kept(): void
    {
        $expires = now()->addDays(3)->startOfSecond();

        $this->postJson('/api/admin/users/invite', [
            'name' => 'Staff One', 'email' => 'staff1@example.test',
            'role' => 'staff', 'expires_at' => $expires->toDateTimeString(),
        ])->assertCreated();

        $this->assertTrue(UserInvitation::first()->expires_at->equalTo($expires));
    }

    public function test_user_is_not_kept_when_the_invitation_cannot_be_saved(): void
    {
        // Break the second insert, so the invitation fails after the user was created.
        Schema::drop('user_invitations');

        $this->postJson('/api/admin/users/invite', [
            'name' => 'Staff One', 'email' => 'staff1@example.test',
            'phone' => '012345678', 'role' => 'staff',
        ])->assertStatus(500);

        $this->assertFalse(User::where('email', 'staff1@example.test')->exists());
    }
}
