<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderCreationTest extends TestCase
{
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        // These tables keep the tests independent of PostgreSQL-specific migrations.
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('session_id')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('order_status')->default('preparing');
            $table->string('order_number')->nullable()->unique();
            $table->decimal('total_price', 10, 2);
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
        Schema::create('toppings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_available')->default(true);
            $table->timestamps();
        });
        Schema::create('product_toppings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('topping_id')->constrained()->cascadeOnDelete();
            $table->decimal('price', 8, 2);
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
        Schema::create('order_toppings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('topping_id')->constrained();
            $table->decimal('price', 8, 2);
            $table->timestamps();
        });

        $this->customer = User::create([
            'name' => 'Customer', 'email' => 'customer@example.test',
            'password' => 'password123', 'role' => 'user',
        ]);
        Sanctum::actingAs($this->customer);
    }

    public function test_total_is_size_price_plus_toppings_times_quantity(): void
    {
        [$teaId, $teaLarge] = $this->createProduct('Tea', 3.50);
        [, $coffeeSmall] = $this->createProduct('Coffee', 2.00);
        $pearls = $this->createTopping($teaId, 'Pearls', 0.50);
        $jelly = $this->createTopping($teaId, 'Jelly', 0.75);

        $response = $this->postJson('/api/orders', ['items' => [
            $this->item($teaLarge, 2, [$pearls, $jelly]),
            $this->item($coffeeSmall, 3),
        ]])->assertCreated();

        // (3.50 + 0.50 + 0.75) * 2 + 2.00 * 3 = 9.50 + 6.00
        $response->assertJsonPath('order.total_price', '15.50');
        $this->assertDatabaseHas('orders', ['id' => $response->json('order.id'), 'total_price' => 15.50]);
        $this->assertDatabaseCount('order_items', 2);
        $this->assertDatabaseCount('order_toppings', 2);
        $this->assertDatabaseHas('order_toppings', ['topping_id' => $pearls, 'price' => 0.50]);
        $this->assertDatabaseHas('order_toppings', ['topping_id' => $jelly, 'price' => 0.75]);
    }

    public function test_quantity_is_capped_at_100(): void
    {
        [, $sizeId] = $this->createProduct('Tea', 2.00);

        $this->postJson('/api/orders', ['items' => [$this->item($sizeId, 101)]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
        $this->postJson('/api/orders', ['items' => [$this->item($sizeId, 100)]])
            ->assertCreated()->assertJsonPath('order.total_price', '200.00');
    }

    public function test_items_are_capped_at_50_entries(): void
    {
        [, $sizeId] = $this->createProduct('Tea', 2.00);

        $this->postJson('/api/orders', ['items' => array_fill(0, 51, $this->item($sizeId, 1))])
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertDatabaseCount('orders', 0);

        $this->postJson('/api/orders', ['items' => array_fill(0, 50, $this->item($sizeId, 1))])
            ->assertCreated();
    }

    public function test_repeated_topping_in_one_item_is_rejected(): void
    {
        [$teaId, $sizeId] = $this->createProduct('Tea', 2.00);
        $pearls = $this->createTopping($teaId, 'Pearls', 0.50);

        $this->postJson('/api/orders', ['items' => [$this->item($sizeId, 1, [$pearls, (string) $pearls])]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.toppings');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_same_topping_on_different_items_is_allowed(): void
    {
        [$teaId, $sizeId] = $this->createProduct('Tea', 2.00);
        $pearls = $this->createTopping($teaId, 'Pearls', 0.50);

        $this->postJson('/api/orders', ['items' => [
            $this->item($sizeId, 1, [$pearls]),
            $this->item($sizeId, 1, [$pearls]),
        ]])->assertCreated()->assertJsonPath('order.total_price', '5.00');
    }

    public function test_unavailable_product_is_rejected(): void
    {
        [, $sizeId] = $this->createProduct('Tea', 2.00, false);

        $this->postJson('/api/orders', ['items' => [$this->item($sizeId, 1)]])
            ->assertUnprocessable()->assertJsonPath('message', "Product 'Tea' is not available");
        $this->assertSame(0, Order::count());
    }

    private function createProduct(string $name, float $price, bool $available = true): array
    {
        $productId = DB::table('products')->insertGetId(['name' => $name, 'is_available' => $available]);
        $sizeId = DB::table('product_sizes')->insertGetId([
            'product_id' => $productId, 'size' => 'large', 'price' => $price,
        ]);

        return [$productId, $sizeId];
    }

    private function createTopping(int $productId, string $name, float $price): int
    {
        $toppingId = DB::table('toppings')->insertGetId(['name' => $name, 'is_available' => true]);
        DB::table('product_toppings')->insert([
            'product_id' => $productId, 'topping_id' => $toppingId, 'price' => $price,
        ]);

        return $toppingId;
    }

    private function item(int $sizeId, int $quantity, array $toppingIds = []): array
    {
        return [
            'product_size_id' => $sizeId,
            'quantity' => $quantity,
            'sugar_level' => '50%',
            'toppings' => array_map(fn ($id) => ['topping_id' => $id], $toppingIds),
        ];
    }
}
