<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LoginErrorTest extends TestCase
{
    private const FAILED = ['identifier' => ['The provided credentials are incorrect.']];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('phone')->nullable();
            $table->string('role');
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

        User::create([
            'name' => 'Customer', 'email' => 'customer@example.test', 'phone' => '+85512345678',
            'password' => 'password123', 'role' => 'user',
        ]);
    }

    public function test_unknown_account_and_wrong_password_get_the_same_answer(): void
    {
        $attempts = [
            ['email' => 'nobody@example.test'],
            ['email' => 'customer@example.test'],
            ['phone' => '099 999 999'],
            ['phone' => '012 345 678'],
            ['identifier' => 'nobody@example.test'],
            ['identifier' => 'customer@example.test'],
        ];

        foreach ($attempts as $index => $identifier) {
            $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$index}"])
                ->postJson('/api/login', $identifier + ['password' => 'wrong-password'])
                ->assertUnprocessable()
                ->assertJsonPath('errors', self::FAILED);
        }
    }

    public function test_correct_password_still_logs_in_by_email_and_phone(): void
    {
        $this->postJson('/api/login', ['email' => 'customer@example.test', 'password' => 'password123'])
            ->assertOk()->assertJsonStructure(['user', 'token']);

        $this->postJson('/api/login', ['phone' => '012 345 678', 'password' => 'password123'])
            ->assertOk()->assertJsonPath('user.email', 'customer@example.test');
    }
}
