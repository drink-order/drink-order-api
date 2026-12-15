<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationLimitTest extends TestCase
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
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('order_id')->nullable();
            $table->string('title');
            $table->string('message');
            $table->string('type');
            $table->boolean('read')->default(false);
            $table->timestamps();
        });

        $user = User::create([
            'name' => 'Customer', 'email' => 'customer@example.test',
            'password' => 'password123', 'role' => 'user',
        ]);
        Sanctum::actingAs($user);

        DB::table('notifications')->insert(array_map(fn ($i) => [
            'user_id' => $user->id, 'title' => "Title {$i}", 'message' => 'Message',
            'type' => 'order', 'created_at' => now(), 'updated_at' => now(),
        ], range(1, 120)));
    }

    public function test_index_rejects_a_limit_that_is_not_a_positive_integer(): void
    {
        foreach (['-1', '0', 'abc', '1.5'] as $limit) {
            $this->getJson('/api/notifications?limit='.$limit)
                ->assertUnprocessable()->assertJsonValidationErrors('limit');
        }
    }

    public function test_index_still_caps_large_limits_and_defaults_to_50(): void
    {
        $this->getJson('/api/notifications?limit=500')->assertOk()->assertJsonCount(100, 'notifications');
        $this->getJson('/api/notifications?limit=3')->assertOk()->assertJsonCount(3, 'notifications');
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(50, 'notifications');
    }

    public function test_latest_rejects_a_bad_limit_and_caps_large_ones(): void
    {
        $this->getJson('/api/notifications/latest?limit=-1')
            ->assertUnprocessable()->assertJsonValidationErrors('limit');

        $this->getJson('/api/notifications/latest?limit=500')->assertOk()->assertJsonCount(50, 'notifications');
        $this->getJson('/api/notifications/latest')->assertOk()->assertJsonCount(20, 'notifications');
    }
}
