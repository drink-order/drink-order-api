<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InvitationQrCodeTest extends TestCase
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

        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.test',
            'password' => 'password123', 'role' => 'shop_owner',
        ]);
        Sanctum::actingAs($owner);

        DB::table('user_invitations')->insert([
            'user_id' => $owner->id,
            'token' => 'secret-invitation-token',
            'table_number' => 'A1',
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_qr_code_is_returned_as_svg(): void
    {
        $response = $this->get('/api/shop/invitations/secret-invitation-token/qrcode')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml');

        $this->assertStringContainsString('<svg', $response->getContent());
    }

    public function test_failed_qr_rendering_does_not_send_the_token_to_another_service(): void
    {
        // Far more data than a QR code can hold, so rendering fails.
        config(['app.frontend_url' => 'https://example.test/'.str_repeat('a', 5000)]);

        $response = $this->get('/api/shop/invitations/secret-invitation-token/qrcode');

        $response->assertStatus(500)->assertExactJson(['message' => 'Failed to generate QR code']);
        $this->assertNull($response->headers->get('Location'));
        $this->assertStringNotContainsString('secret-invitation-token', $response->getContent());
    }
}
