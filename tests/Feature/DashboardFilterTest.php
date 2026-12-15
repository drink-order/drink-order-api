<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardFilterTest extends TestCase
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
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('category_id')->nullable();
            $table->boolean('is_available')->default(true);
            $table->timestamps();
        });
        Schema::create('product_sizes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id');
            $table->string('size')->nullable();
            $table->decimal('price', 10, 2);
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('session_id')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('order_status')->default('preparing');
            $table->string('order_number')->nullable();
            $table->decimal('total_price', 10, 2);
            $table->timestamps();
        });
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id');
            $table->foreignId('product_size_id')->nullable();
            $table->integer('quantity')->nullable();
            $table->timestamps();
        });

        Sanctum::actingAs(User::create([
            'name' => 'Owner', 'email' => 'owner@example.test',
            'password' => 'password123', 'role' => 'shop_owner',
        ]));
    }

    public function test_unreadable_custom_dates_are_rejected_instead_of_failing(): void
    {
        $this->getJson('/api/dashboard?period=custom&start_date=not-a-date&end_date=2026-12-01')
            ->assertUnprocessable()->assertJsonValidationErrors('start_date');

        $this->getJson('/api/dashboard?period=custom&start_date=2026-12-01&end_date=31/31/2026')
            ->assertUnprocessable()->assertJsonValidationErrors('end_date');
    }

    public function test_unknown_period_is_rejected(): void
    {
        $this->getJson('/api/dashboard?period=decade')
            ->assertUnprocessable()->assertJsonValidationErrors('period');
    }

    public function test_custom_range_counts_only_completed_orders_inside_it(): void
    {
        $this->completedOrder(5, '2026-12-01 10:00:00');
        $this->completedOrder(7, '2026-12-03 23:30:00');
        $this->completedOrder(11, '2026-12-04 00:30:00');

        $this->getJson('/api/dashboard?period=custom&start_date=2026-12-01&end_date=2026-12-03')
            ->assertOk()
            ->assertJsonPath('orders.completed', 2)
            ->assertJsonPath('revenue.total', 12)
            ->assertJsonPath('period_info.period', 'custom');
    }

    public function test_period_defaults_to_all_time(): void
    {
        $this->completedOrder(5, '2020-01-01 10:00:00');

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('orders.completed', 1)
            ->assertJsonPath('period_info.period', 'all');
    }

    private function completedOrder(float $total, string $createdAt): void
    {
        $order = Order::create([
            'user_id' => 1,
            'total_price' => $total,
            'order_status' => 'completed',
        ]);
        $order->forceFill(['created_at' => $createdAt])->save();
    }
}
