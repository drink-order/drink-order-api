<?php

namespace Tests\Feature;

use App\Actions\Fortify\CreateNewUser;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccessAndPollingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // These tables keep the tests independent of PostgreSQL-specific migrations.
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('phone')->nullable();
            $table->string('role');
            $table->string('table_number')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('user_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('token');
            $table->string('role');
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
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('session_id')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('order_status');
            $table->string('order_number')->nullable();
            $table->decimal('total_price', 10, 2);
            $table->timestamps();
        });
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id');
            $table->foreignId('product_size_id')->nullable();
            $table->integer('quantity')->nullable();
            $table->decimal('unit_price', 10, 2)->nullable();
            $table->string('sugar_level')->nullable();
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_available');
            $table->timestamps();
        });
        Schema::create('product_sizes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id');
            $table->decimal('price', 10, 2);
            $table->timestamps();
        });
        Schema::create('order_toppings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id');
            $table->timestamps();
        });
    }

    public function test_public_registration_and_fortify_ignore_requested_roles(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Customer',
            'email' => 'customer@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'admin',
        ])->assertCreated()->assertJsonPath('user.role', 'user');

        $fortifyUser = app(CreateNewUser::class)->create([
            'name' => 'Another Customer',
            'email' => 'fortify@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'shop_owner',
        ]);
        $this->assertSame('user', $fortifyUser->role);
    }

    public function test_customer_cannot_view_shop_dashboard(): void
    {
        $customer = User::create([
            'name' => 'Customer', 'email' => 'customer@example.test',
            'password' => 'password123', 'role' => 'user',
        ]);
        Sanctum::actingAs($customer);

        $this->getJson('/api/dashboard')->assertForbidden();
    }

    public function test_guest_verification_uses_current_token(): void
    {
        $guest = User::create([
            'name' => 'Table 4', 'email' => 'guest@example.test',
            'password' => 'password123', 'role' => 'guest', 'table_number' => '4',
        ]);
        $sessionId = 'sess_test';
        $token = $guest->createToken("session_{$sessionId}", [
            'guest:read', 'expires_at:'.now()->addHour()->timestamp,
        ])->plainTextToken;

        $this->withToken($token)->getJson('/api/guest/verify-session')
            ->assertOk()
            ->assertJsonPath('session_id', $sessionId)
            ->assertJsonPath('table_number', '4');
    }

    public function test_qr_invitation_token_verifies_as_the_same_table_session(): void
    {
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.test',
            'password' => 'password123', 'role' => 'shop_owner',
        ]);
        DB::table('user_invitations')->insert([
            'user_id' => $owner->id,
            'token' => 'invitation-test',
            'role' => 'guest',
            'table_number' => 'A5',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $session = $this->postJson('/api/auth/invitation/invitation-test')
            ->assertOk()->json();
        $verified = $this->withToken($session['token'])
            ->getJson('/api/guest/verify-session')->assertOk()->json();

        $this->assertSame($session['session_id'], $verified['session_id']);
        $this->assertSame($session['table_number'], $verified['table_number']);
        $this->assertSame(
            \Carbon\Carbon::parse($session['expires_at'])->timestamp,
            \Carbon\Carbon::parse($verified['expires_at'])->timestamp
        );

        $productId = DB::table('products')->insertGetId([
            'name' => 'Tea', 'is_available' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $sizeId = DB::table('product_sizes')->insertGetId([
            'product_id' => $productId, 'price' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderData = [
            'session_id' => $session['session_id'],
            'table_number' => 'A5',
            'customer_name' => 'Guest',
            'items' => [[
                'product_size_id' => $sizeId,
                'quantity' => 1,
                'sugar_level' => '50%',
                'toppings' => [],
            ]],
        ];
        $this->postJson('/api/orders', $orderData)
            ->assertCreated()->assertJsonPath('pickup_info.table_number', 'A5');
        $this->getJson('/api/orders/session/'.$session['session_id'])
            ->assertOk()->assertJsonCount(1, 'orders');
        $this->getJson('/api/orders/session/another-session')->assertForbidden();
        $this->postJson('/api/orders', array_merge($orderData, [
            'session_id' => 'another-session',
        ]))->assertForbidden();
    }

    public function test_expired_guest_token_is_rejected(): void
    {
        $guest = User::create([
            'name' => 'Table 4', 'email' => 'guest@example.test',
            'password' => 'password123', 'role' => 'guest', 'table_number' => '4',
        ]);
        $expired = $guest->createToken('session_expired', [
            'guest:read', 'expires_at:'.now()->subMinute()->timestamp,
        ])->plainTextToken;
        $this->withToken($expired)->getJson('/api/guest/verify-session')
            ->assertUnauthorized();
    }

    public function test_active_order_limit_is_applied_before_loading_orders(): void
    {
        $customer = User::create([
            'name' => 'Customer', 'email' => 'customer@example.test',
            'password' => 'password123', 'role' => 'user',
        ]);
        Sanctum::actingAs($customer);

        foreach (['preparing', 'completed', 'ready_for_pickup', 'preparing'] as $index => $status) {
            DB::table('orders')->insert([
                'user_id' => $customer->id,
                'order_status' => $status,
                'total_price' => 1,
                'created_at' => now()->subMinutes(4 - $index),
                'updated_at' => now(),
            ]);
        }

        $orders = $this->getJson('/api/orders?active=1&limit=2')
            ->assertOk()->json('orders');
        $this->assertCount(2, $orders);
        $this->assertSame(['preparing', 'ready_for_pickup'], array_column($orders, 'order_status'));

        $this->getJson('/api/orders?limit=1000')->assertUnprocessable();
    }
}
