<?php

namespace Tests\Feature;

use App\Actions\Fortify\CreateNewUser;
use App\Events\OrderStatusChanged;
use App\Listeners\SendOrderStatusNotification;
use App\Models\Notification;
use App\Models\Order;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\SupabaseStorageService;
use App\Services\TwilioService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('role');
            $table->string('table_number')->nullable();
            $table->timestamp('expires_at')->nullable();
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
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('session_id')->nullable();
            $table->string('customer_name')->nullable();
            $table->enum('order_status', ['preparing', 'ready_for_pickup', 'completed', 'cancelled'])->default('preparing');
            $table->string('order_number')->nullable()->unique();
            $table->decimal('total_price', 10, 2);
            $table->timestamps();
        });
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_size_id')->nullable()->constrained();
            $table->integer('quantity')->nullable();
            $table->decimal('unit_price', 10, 2)->nullable();
            $table->string('sugar_level')->nullable();
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('category_id')->nullable();
            $table->string('image_url')->nullable();
            $table->boolean('is_available');
            $table->timestamps();
        });
        Schema::create('product_sizes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('size')->nullable();
            $table->decimal('price', 10, 2);
            $table->timestamps();
        });
        Schema::create('order_toppings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id');
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('message');
            $table->string('type');
            $table->boolean('read')->default(false);
            $table->timestamps();
        });
        Schema::create('phone_otps', function (Blueprint $table) {
            $table->id();
            $table->string('phone');
            $table->string('name');
            $table->string('otp');
            $table->timestamp('expires_at');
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
        ])->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'customer@example.test', 'role' => 'user']);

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

    public function test_table_invitation_expiration_is_configurable_without_extending_guest_sessions(): void
    {
        $this->freezeSecond();
        Sanctum::actingAs($this->createAccount('admin'));
        $this->postJson('/api/admin/invitations', ['table_number' => 'A1'])
            ->assertCreated()->assertJsonPath('expires_at', now()->addHours(2)->toISOString());

        Sanctum::actingAs($this->createAccount('shop_owner'));
        foreach ([0, 8761, 1.5] as $hours) {
            $this->postJson('/api/shop/invitations', ['table_number' => 'A2', 'expires_in_hours' => $hours])
                ->assertUnprocessable()->assertJsonValidationErrors('expires_in_hours');
        }

        $token = $this->postJson('/api/shop/invitations', ['table_number' => 'A2', 'expires_in_hours' => 8760])
            ->assertCreated()->assertJsonPath('expires_at', now()->addHours(8760)->toISOString())->json('token');

        $this->travel(3)->hours();
        $this->postJson('/api/auth/invitation/'.$token)->assertOk()
            ->assertJsonPath('expires_at', now()->addHours(2)->toISOString());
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

    public function test_guest_cannot_read_another_session_at_the_same_table(): void
    {
        $guest = User::create([
            'name' => 'Table 4', 'email' => 'guest@example.test',
            'password' => 'password123', 'role' => 'guest', 'table_number' => '4',
        ]);
        $token = $guest->createToken('session_current', [
            'guest:read', 'expires_at:'.now()->addHour()->timestamp,
        ])->plainTextToken;

        $ids = [];
        foreach (['current', 'other'] as $session) {
            $ids[$session] = DB::table('orders')->insertGetId([
                'user_id' => $guest->id, 'session_id' => $session,
                'order_status' => 'preparing', 'total_price' => 2,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->withToken($token)->getJson('/api/orders')->assertOk()
            ->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.id', $ids['current']);
        $this->getJson('/api/orders/'.$ids['current'])->assertOk();
        $this->getJson('/api/orders/'.$ids['other'])->assertForbidden();
    }

    public function test_sending_otp_does_not_expose_the_code(): void
    {
        $this->mock(\App\Services\TwilioService::class)
            ->shouldReceive('sendOTP')->once()
            ->with('+85512345678', \Mockery::pattern('/^\d{6}$/'))->andReturn(true);

        $this->postJson('/api/send-otp', [
            'phone' => '+85512345678', 'name' => 'Customer',
        ])->assertOk()->assertExactJson([
            'message' => 'OTP sent successfully to your phone',
        ]);
        $this->assertDatabaseCount('phone_otps', 1);
    }

    public function test_product_availability_accepts_json_and_form_values(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('product_toppings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id');
        });
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Drinks']);
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.test',
            'password' => 'password123', 'role' => 'shop_owner',
        ]);
        Sanctum::actingAs($owner);
        $this->mock(\App\Services\SupabaseStorageService::class);

        foreach ([true, 1, '1', false, 0, '0'] as $index => $value) {
            $id = $this->postJson('/api/products', [
                'name' => 'Tea '.$index, 'category_id' => $categoryId,
                'is_available' => $value, 'price' => 2,
            ])->assertCreated()->assertJsonPath('product.is_available', (bool) $value)
                ->json('product.id');

            $this->putJson('/api/products/'.$id, ['is_available' => !$value])
                ->assertOk()->assertJsonPath('product.is_available', !$value);
        }
    }

    public function test_new_orders_have_a_six_digit_order_number(): void
    {
        $customer = $this->createAccount('user');
        $order = $this->createOrder($customer);

        $this->assertMatchesRegularExpression('/^ORD[0-9]{6}$/', $order->order_number);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'order_number' => $order->order_number]);
    }

    public function test_login_throttle_groups_case_insensitive_identifiers_by_ip(): void
    {
        foreach (['email', 'identifier', 'email', 'identifier', 'email'] as $field) {
            $this->postJson('/api/login', [$field => 'Customer@example.test', 'password' => 'wrong'])
                ->assertUnprocessable();
        }

        $this->postJson('/api/login', ['email' => 'customer@example.test', 'password' => 'wrong'])
            ->assertStatus(429);
        $this->postJson('/api/login', ['email' => 'other@example.test', 'password' => 'wrong'])
            ->assertUnprocessable();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->postJson('/api/login', ['email' => 'customer@example.test', 'password' => 'wrong'])
            ->assertUnprocessable();
    }

    public function test_otp_login_normalizes_phone_and_returns_a_working_token(): void
    {
        $customer = $this->createAccount('user');
        $customer->update(['phone' => '+85512345678']);
        $this->mock(TwilioService::class)->shouldReceive('sendOTP')->once()
            ->with($customer->phone, \Mockery::pattern('/^\d{6}$/'))->andReturn(true);

        $this->postJson('/api/send-otp', ['phone' => '012 345 678', 'name' => $customer->name])
            ->assertOk();
        $otp = DB::table('phone_otps')->where('phone', $customer->phone)->value('otp');
        $this->assertNotNull($otp);

        $token = $this->postJson('/api/verify-otp', ['phone' => '85512345678', 'otp' => $otp])
            ->assertOk()->assertJsonPath('user.id', $customer->id)->json('token');

        $this->assertIsString($token);
        $this->withToken($token)->getJson('/api/user')->assertOk()->assertJsonPath('id', $customer->id);
        $this->assertNotNull($customer->fresh()->phone_verified_at);
        $this->assertDatabaseCount('phone_otps', 0);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_otp_registration_stores_the_normalized_phone(): void
    {
        DB::table('phone_otps')->insert([
            'phone' => '+85512345678', 'name' => 'Customer', 'otp' => '123456',
            'expires_at' => now()->addMinute(),
        ]);

        $this->postJson('/api/verify-otp', [
            'phone' => '012-345-678', 'otp' => '123456', 'password' => 'password123',
        ])->assertOk()->assertJsonPath('user.phone', '+85512345678')->assertJsonStructure(['token']);
    }

    public function test_profile_password_change_requires_the_current_password(): void
    {
        $customer = $this->createAccount('user');
        Sanctum::actingAs($customer);
        $original = $customer->only(['id', 'name', 'email', 'phone', 'password']);
        $profile = ['name' => 'Updated Name', 'email' => 'updated@example.test', 'phone' => '+85512345678'];
        $update = $profile + ['password' => 'replacement123', 'password_confirmation' => 'replacement123'];

        foreach ([[], ['current_password' => 'wrong-password'], ['current_password' => []]] as $currentPassword) {
            $this->putJson('/api/profile', $update + $currentPassword)->assertUnprocessable()
                ->assertJsonPath('errors.current_password', ['The current password is incorrect.']);
            $this->assertDatabaseHas('users', $original);
        }

        $this->putJson('/api/profile', $update + ['current_password' => 'password123'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $customer->id] + $profile);
        $this->assertTrue(Hash::check('replacement123', $customer->fresh()->password));

        $this->putJson('/api/profile', ['name' => 'Profile Only'])->assertOk()
            ->assertJsonPath('user.name', 'Profile Only');
        $this->assertTrue(Hash::check('replacement123', $customer->fresh()->password));
    }

    public function test_only_admins_can_send_test_notifications(): void
    {
        $guest = $this->createAccount('guest');
        $this->withToken($this->guestToken($guest, 'current'))->postJson('/api/notifications/test')->assertForbidden();
        $this->flushHeaders();

        foreach (['user', 'staff', 'shop_owner'] as $role) {
            Sanctum::actingAs($this->createAccount($role));
            $this->postJson('/api/notifications/test')->assertForbidden();
        }
        $this->assertDatabaseCount('notifications', 0);

        $admin = $this->createAccount('admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/notifications/test')->assertOk()->assertJsonPath('notification.user_id', $admin->id);
        $this->assertDatabaseHas('notifications', ['user_id' => $admin->id, 'type' => 'system']);
    }

    public function test_guest_notifications_and_counts_are_scoped_to_the_token_session(): void
    {
        $guest = $this->createAccount('guest');
        $currentOrder = $this->createOrder($guest, 'current');
        $otherOrder = $this->createOrder($guest, 'other');
        $notifications = [];
        foreach ([$currentOrder, $currentOrder, $otherOrder, null] as $index => $order) {
            $notifications[] = Notification::create([
                'user_id' => $guest->id, 'order_id' => $order?->id, 'type' => 'order',
                'title' => 'Update '.$index, 'message' => 'Order update',
            ]);
        }

        Cache::put("notification_count_user_{$guest->id}", 99, 15);
        $this->withToken($this->guestToken($guest, 'current'));

        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonCount(2, 'notifications')->assertJsonPath('total_count', 2)->assertJsonPath('unread_count', 2);
        $this->getJson('/api/notifications/latest')->assertOk()
            ->assertJsonCount(2, 'notifications')->assertJsonPath('unread_count', 2);
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('unread_count', 2);
        $this->patchJson('/api/notifications/'.$notifications[2]->id.'/read')->assertForbidden();
        $this->patchJson('/api/notifications/'.$notifications[3]->id.'/read')->assertForbidden();
        $this->patchJson('/api/notifications/'.$notifications[0]->id.'/read')->assertOk()
            ->assertJsonPath('unread_count', 1);
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('unread_count', 1);
        $this->patchJson('/api/notifications/read-all')->assertOk()->assertJsonPath('updated_count', 1);
        $this->assertTrue($notifications[1]->fresh()->read);
        $this->assertFalse($notifications[2]->fresh()->read);
        $this->assertFalse($notifications[3]->fresh()->read);

        app('auth')->forgetGuards();
        $this->withToken($this->guestToken($guest, 'other'))->getJson('/api/notifications')
            ->assertOk()->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.id', $notifications[2]->id)->assertJsonPath('unread_count', 1);
    }

    public function test_notification_polling_limits_each_guest_token_and_the_shared_ip(): void
    {
        $guest = $this->createAccount('guest');
        $this->withToken($this->guestToken($guest, 'first'));
        for ($request = 0; $request < 6; $request++) {
            $this->getJson('/api/notifications/unread-count')->assertOk();
        }
        $this->getJson('/api/notifications/latest')->assertStatus(429)->assertExactJson([
            'unread_count' => 0,
            'error' => 'Too many requests. Please slow down.',
            'retry_after' => 60,
        ]);

        for ($session = 1; $session < 20; $session++) {
            app('auth')->forgetGuards();
            $this->withToken($this->guestToken($guest, 'shared-ip-'.$session));
            for ($request = 0; $request < 6; $request++) {
                $this->getJson('/api/notifications/unread-count')->assertOk();
            }
        }

        app('auth')->forgetGuards();
        $this->withToken($this->guestToken($guest, 'last'))->getJson('/api/notifications/unread-count')
            ->assertStatus(429);
    }

    public function test_guest_order_rechecks_for_an_active_order_after_the_early_check(): void
    {
        $guest = $this->createAccount('guest');
        [, $sizeId] = $this->createProductSize();
        $existingOrder = null;

        DB::listen(function (QueryExecuted $query) use ($guest, &$existingOrder) {
            if ($existingOrder === null && str_starts_with($query->sql, 'select * from "orders"')) {
                $existingOrder = Order::create([
                    'user_id' => $guest->id, 'session_id' => 'current', 'order_status' => 'preparing',
                    'order_number' => 'ORD000001', 'total_price' => 2,
                ]);
            }
        });

        $response = $this->withToken($this->guestToken($guest, 'current'))->postJson('/api/orders', [
            'session_id' => 'current', 'table_number' => '4', 'customer_name' => 'Guest',
            'items' => [['product_size_id' => $sizeId, 'quantity' => 1, 'sugar_level' => '50%']],
        ])->assertConflict()->assertJsonPath('message', 'You already have an active order in this session');

        $this->assertNotNull($existingOrder);
        $response->assertJsonPath('existing_order.id', $existingOrder->id);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_ordered_product_cannot_be_deleted_before_its_image(): void
    {
        $owner = $this->createAccount('shop_owner');
        Sanctum::actingAs($owner);
        $this->mock(SupabaseStorageService::class)->shouldNotReceive('deleteFile');
        [$productId, $sizeId] = $this->createProductSize('https://storage.example.test/drinks/tea.png');
        $this->createOrder($owner)->orderItems()->create(['product_size_id' => $sizeId]);

        $this->deleteJson('/api/products/'.$productId)->assertUnprocessable()->assertExactJson([
            'message' => "This product has orders and can't be deleted. Mark it unavailable instead.",
        ]);
        $this->assertDatabaseHas('products', ['id' => $productId]);
        $this->assertDatabaseHas('product_sizes', ['id' => $sizeId]);
    }

    public function test_product_update_rejects_removing_ordered_sizes_before_writing(): void
    {
        $owner = $this->createAccount('shop_owner');
        Sanctum::actingAs($owner);
        $this->mock(SupabaseStorageService::class);
        [$productId, $sizeId] = $this->createProductSize();
        $this->createOrder($owner)->orderItems()->create(['product_size_id' => $sizeId]);

        foreach ([[], [['size' => 'large', 'price' => 4]]] as $sizes) {
            $this->putJson('/api/products/'.$productId, ['name' => 'Changed', 'sizes' => $sizes])
                ->assertUnprocessable()->assertExactJson([
                    'message' => "Sizes that already have orders can't be removed.",
                ]);
            $this->assertDatabaseHas('products', ['id' => $productId, 'name' => 'Tea']);
            $this->assertDatabaseCount('product_sizes', 1);
        }
    }

    public function test_admin_and_shop_owner_can_only_delete_accounts_without_orders(): void
    {
        foreach (['admin' => '/api/admin/users/', 'shop_owner' => '/api/shop/staff/'] as $role => $route) {
            Sanctum::actingAs($this->createAccount($role));
            $ordered = $this->createAccount('staff');
            $orderedToken = $ordered->createToken('phone')->accessToken;
            $this->createOrder($ordered);
            $unused = $this->createAccount('staff');
            $unusedToken = $unused->createToken('phone')->accessToken;

            $this->deleteJson($route.$ordered->id)->assertUnprocessable()->assertExactJson([
                'message' => "This user has orders and can't be deleted.",
            ]);
            $this->assertDatabaseHas('users', ['id' => $ordered->id]);
            $this->assertDatabaseHas('personal_access_tokens', ['id' => $orderedToken->id]);

            $this->deleteJson($route.$unused->id)->assertOk();
            $this->assertDatabaseMissing('users', ['id' => $unused->id]);
            $this->assertDatabaseMissing('personal_access_tokens', ['id' => $unusedToken->id]);
        }
    }

    public function test_the_last_admin_cannot_lose_the_admin_role(): void
    {
        $admin = $this->createAccount('admin');
        Sanctum::actingAs($admin);

        $this->putJson('/api/admin/users/'.$admin->id, ['role' => 'staff'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Cannot remove the admin role from the last admin user.']);
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => 'admin']);

        $this->putJson('/api/admin/users/'.$admin->id, ['name' => 'Renamed Admin', 'role' => 'admin'])
            ->assertOk()
            ->assertJsonPath('user.name', 'Renamed Admin')
            ->assertJsonPath('user.role', 'admin');
    }

    public function test_an_admin_can_be_demoted_while_another_admin_remains(): void
    {
        $admin = $this->createAccount('admin');
        $other = $this->createAccount('admin');
        Sanctum::actingAs($admin);

        $this->putJson('/api/admin/users/'.$other->id, ['role' => 'staff'])
            ->assertOk()
            ->assertJsonPath('user.role', 'staff');
        $this->assertDatabaseHas('users', ['id' => $other->id, 'role' => 'staff']);

        $this->putJson('/api/admin/users/'.$admin->id, ['role' => 'staff'])->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => 'admin']);
    }

    public function test_google_oauth_uses_default_tls_verification(): void
    {
        $this->assertArrayNotHasKey('guzzle', config('services.google'));
    }

    public function test_non_numeric_ids_do_not_reach_model_binding_and_static_routes_still_work(): void
    {
        $guest = $this->createAccount('guest');
        $this->withToken($this->guestToken($guest, 'non-numeric-session'));
        DB::enableQueryLog();

        foreach (['categories', 'products', 'toppings', 'orders', 'admin/users'] as $path) {
            $this->getJson('/api/'.$path.'/abc')->assertNotFound();
        }
        $this->patchJson('/api/notifications/abc/read')->assertNotFound();
        $this->assertSame([], DB::getQueryLog());

        $this->getJson('/api/orders/session/non-numeric-session')->assertOk();
        $this->patchJson('/api/notifications/read-all')->assertOk();
    }

    public function test_guest_can_cancel_own_preparing_order_and_place_another(): void
    {
        $guest = $this->createAccount('guest');
        $otherGuest = $this->createAccount('guest');
        $current = $this->createOrder($guest, 'current');
        $wrongSession = $this->createOrder($guest, 'other');
        $wrongOwner = $this->createOrder($otherGuest, 'current');
        $ready = $this->createOrder($guest, 'current', 'ready_for_pickup');
        [, $sizeId] = $this->createProductSize();
        $current->orderItems()->create(['product_size_id' => $sizeId]);
        $this->withToken($this->guestToken($guest, 'current'));

        $this->postJson('/api/orders/'.$wrongSession->id.'/cancel')->assertForbidden();
        $this->postJson('/api/orders/'.$wrongOwner->id.'/cancel')->assertForbidden();
        $this->postJson('/api/orders/'.$ready->id.'/cancel')->assertUnprocessable()->assertExactJson([
            'message' => 'This order can no longer be cancelled.',
        ]);
        $ready->update(['order_status' => 'completed']);

        $this->postJson('/api/orders/'.$current->id.'/cancel')->assertOk()
            ->assertJsonPath('order.order_status', 'cancelled')
            ->assertJsonPath('order.user.id', $guest->id)
            ->assertJsonPath('order.order_items.0.product_size.product.name', 'Tea')
            ->assertJsonPath('order.order_items.0.toppings', []);
        $this->assertDatabaseHas('notifications', [
            'order_id' => $current->id, 'title' => 'Order Cancelled',
            'message' => "Your order #{$current->order_number} has been cancelled",
        ]);
        $this->postJson('/api/orders/'.$current->id.'/cancel')->assertUnprocessable();
        $this->getJson('/api/orders?status=cancelled')->assertOk()
            ->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.id', $current->id);
        $this->getJson('/api/orders?active=1')->assertOk()->assertJsonCount(0, 'orders');

        $this->postJson('/api/orders', [
            'session_id' => 'current', 'table_number' => '4', 'customer_name' => 'Guest',
            'items' => [['product_size_id' => $sizeId, 'quantity' => 1, 'sugar_level' => '50%']],
        ])->assertCreated();
    }

    public function test_staff_can_cancel_an_order_and_terminal_statuses_cannot_change(): void
    {
        $customer = $this->createAccount('user');
        $order = $this->createOrder($customer, null, 'ready_for_pickup');
        $completed = $this->createOrder($customer, null, 'completed');
        $route = '/api/orders/'.$order->id.'/status';

        Sanctum::actingAs($customer);
        $this->patchJson($route, ['order_status' => 'cancelled'])->assertForbidden();
        Sanctum::actingAs($this->createAccount('staff'));
        $this->patchJson($route, ['order_status' => 'cancelled'])->assertOk()
            ->assertJsonPath('order.order_status', 'cancelled');

        foreach ([$order, $completed] as $terminal) {
            $this->patchJson('/api/orders/'.$terminal->id.'/status', ['order_status' => 'preparing'])
                ->assertUnprocessable()->assertExactJson(['message' => 'This order can no longer be changed.']);
        }
    }

    public function test_cancellation_fallback_sends_the_order_cancelled_notification(): void
    {
        $customer = $this->createAccount('user');
        $order = $this->createOrder($customer, null, 'cancelled');
        $service = $this->mock(NotificationService::class);
        $service->shouldReceive('sendOrderStatusNotification')->once()->andThrow(new \RuntimeException());

        (new SendOrderStatusNotification($service))->handle(new OrderStatusChanged(
            $order, $customer, 'preparing', 'cancelled'
        ));

        $this->assertDatabaseHas('notifications', [
            'order_id' => $order->id, 'title' => 'Order Cancelled',
            'message' => "Your order #{$order->order_number} has been cancelled.",
        ]);
    }

    public function test_cancellation_migration_expands_and_restores_the_sqlite_constraint(): void
    {
        $migration = require database_path('migrations/2026_12_11_000000_allow_cancelled_order_status.php');
        $migration->down();
        $order = $this->createOrder($this->createAccount('user'));
        [, $sizeId] = $this->createProductSize();
        $item = $order->orderItems()->create(['product_size_id' => $sizeId]);

        $migration->up();
        $order->update(['order_status' => 'cancelled']);
        $this->assertDatabaseHas('order_items', ['id' => $item->id]);
        $this->assertSame('cancelled', $order->fresh()->order_status);

        $order->update(['order_status' => 'preparing']);
        $migration->down();
        $this->expectException(QueryException::class);
        $order->update(['order_status' => 'cancelled']);
    }

    private function createAccount(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => uniqid($role).'@example.test',
            'password' => 'password123', 'role' => $role,
        ]);
    }

    private function createOrder(User $user, ?string $session = null, string $status = 'preparing'): Order
    {
        return Order::create([
            'user_id' => $user->id, 'session_id' => $session,
            'order_status' => $status, 'total_price' => 2,
        ]);
    }

    private function guestToken(User $guest, string $session): string
    {
        return $guest->createToken('session_'.$session, [
            'guest:read', 'expires_at:'.now()->addHour()->timestamp,
        ])->plainTextToken;
    }

    private function createProductSize(?string $imageUrl = null): array
    {
        $productId = DB::table('products')->insertGetId([
            'name' => 'Tea', 'is_available' => true, 'image_url' => $imageUrl,
        ]);
        $sizeId = DB::table('product_sizes')->insertGetId([
            'product_id' => $productId, 'size' => 'small', 'price' => 2,
        ]);

        return [$productId, $sizeId];
    }
}
