<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\SupabaseStorageService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductImageUpdateTest extends TestCase
{
    private const OLD_URL = 'https://project.supabase.co/storage/v1/object/public/products/drinks/old.png';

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
            $table->foreignId('user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('category_id')->nullable();
            $table->string('image_url')->nullable();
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
        Schema::create('product_toppings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id');
            $table->foreignId('topping_id');
            $table->decimal('price', 10, 2);
            $table->timestamps();
        });

        Sanctum::actingAs(User::create([
            'name' => 'Owner', 'email' => 'owner@example.test',
            'password' => 'password123', 'role' => 'shop_owner',
        ]));
    }

    public function test_failed_upload_keeps_the_current_image(): void
    {
        $product = Product::create(['name' => 'Tea', 'image_url' => self::OLD_URL, 'is_available' => true]);

        $storage = $this->mock(SupabaseStorageService::class);
        $storage->shouldReceive('uploadFile')->once()->andReturn(['success' => false, 'error' => 'Storage is down']);
        $storage->shouldNotReceive('deleteFile');

        $this->put('/api/products/'.$product->id, ['image' => UploadedFile::fake()->image('new.png')], ['Accept' => 'application/json'])
            ->assertStatus(500);

        $this->assertSame(self::OLD_URL, $product->fresh()->image_url);
    }

    public function test_successful_upload_replaces_and_then_deletes_the_old_image(): void
    {
        $product = Product::create(['name' => 'Tea', 'image_url' => self::OLD_URL, 'is_available' => true]);
        $newUrl = 'https://project.supabase.co/storage/v1/object/public/products/drinks/new.png';

        $storage = $this->mock(SupabaseStorageService::class);
        $storage->shouldReceive('uploadFile')->once()->ordered()->andReturn(['success' => true, 'url' => $newUrl]);
        $storage->shouldReceive('deleteFile')->once()->ordered()->with('drinks/old.png')->andReturn(true);

        $this->put('/api/products/'.$product->id, ['image' => UploadedFile::fake()->image('new.png')], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('product.image_url', $newUrl);

        $this->assertSame($newUrl, $product->fresh()->image_url);
    }
}
