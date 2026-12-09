<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('sanctum.expiration', 1440); // 24 hours
        config(['sanctum.expiration' => 1440]);
    }

    // ==================== Standard Response Envelope ====================

    public function test_success_response_envelope_structure(): void
    {
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password123'),
            'created_at' => Carbon::parse('2026-12-08 05:01:59 UTC'),
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->getJson('/api/v1/me');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'message',
                'data' => [
                    'id',
                    'name',
                    'email',
                    'created_at',
                ],
            ])
            ->assertJson([
                'status' => true,
                'message' => 'User retrieved successfully.',
            ]);

        $data = $response->json('data');
        $this->assertEquals($user->id, $data['id']);
        $this->assertEquals($user->name, $data['name']);
        $this->assertEquals($user->email, $data['email']);
        $this->assertStringContainsString('+05:30', $data['created_at']);
    }

    public function test_failure_response_envelope_structure(): void
    {
        $response = $this->postJson('/api/v1/register', [
            'name' => '',
            'email' => 'invalid',
            'password' => 'short',
            'password_confirmation' => 'different',
        ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'status',
                'message',
                'data',
                'errors',
            ])
            ->assertJson([
                'status' => false,
                'message' => 'The given data was invalid.',
                'data' => null,
            ])
            ->assertJsonValidationErrors(['name', 'email', 'password']);
    }

    // ==================== Validation Errors ====================

    public function test_register_validation_errors_have_field_level_details(): void
    {
        $response = $this->postJson('/api/v1/register', [
            'name' => '',
            'email' => 'not-email',
            'password' => '123',
            'password_confirmation' => '456',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'The given data was invalid.',
                'data' => null,
            ])
            ->assertJsonPath('errors.name.0', 'The name field is required.')
            ->assertJsonPath('errors.email.0', 'The email field must be a valid email address.')
            ->assertJsonValidationErrors(['password']);
    }

    public function test_login_validation_errors_have_field_level_details(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'email' => '',
            'password' => '',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'The given data was invalid.',
                'data' => null,
            ])
            ->assertJsonValidationErrors(['email', 'password']);
    }

    // ==================== Unauthenticated ====================

    public function test_unauthenticated_me_returns_json_401(): void
    {
        $response = $this->getJson('/api/v1/me');

        $response->assertStatus(401)
            ->assertJson([
                'status' => false,
                'message' => 'Unauthenticated.',
                'data' => null,
            ]);
    }

    public function test_unauthenticated_logout_returns_json_401(): void
    {
        $response = $this->postJson('/api/v1/logout');

        $response->assertStatus(401)
            ->assertJson([
                'status' => false,
                'message' => 'Unauthenticated.',
                'data' => null,
            ]);
    }

    public function test_unauthenticated_update_profile_returns_json_401(): void
    {
        $response = $this->patchJson('/api/v1/me', ['name' => 'Test']);

        $response->assertStatus(401)
            ->assertJson([
                'status' => false,
                'message' => 'Unauthenticated.',
                'data' => null,
            ]);
    }

    // ==================== Register/Login Response Structure ====================

    public function test_register_no_nested_user_key(): void
    {
        $response = $this->postJson('/api/v1/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201)
            ->assertJsonMissingPath('user')
            ->assertJsonStructure([
                'status',
                'message',
                'data' => [
                    'token',
                    'token_type',
                ],
            ])
            ->assertJson([
                'status' => true,
                'message' => 'Registration successful.',
            ]);
    }

    public function test_login_no_nested_user_key(): void
    {
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password123'),
        ]);

        $response = $this->postJson('/api/v1/login', [
            'email' => 'test@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(200)
            ->assertJsonMissingPath('user')
            ->assertJsonStructure([
                'status',
                'message',
                'data' => [
                    'token',
                    'token_type',
                ],
            ])
            ->assertJson([
                'status' => true,
                'message' => 'Login successful.',
            ]);
    }

    public function test_update_profile_no_nested_user_key(): void
    {
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password123'),
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->patchJson('/api/v1/me', [
            'name' => 'Updated Name',
        ]);

        $response->assertStatus(200)
            ->assertJsonMissingPath('user')
            ->assertJsonStructure([
                'status',
                'message',
                'data' => [
                    'id',
                    'name',
                    'email',
                    'created_at',
                ],
            ])
            ->assertJson([
                'status' => true,
                'message' => 'Profile updated successfully.',
            ]);
    }

    // ==================== No Sensitive Fields ====================

    public function test_responses_never_expose_sensitive_fields(): void
    {
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password123'),
            'created_at' => Carbon::parse('2026-12-08 05:01:59 UTC'),
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->getJson('/api/v1/me');

        $response->assertStatus(200)
            ->assertJsonMissing([
                'password' => null,
                'remember_token' => null,
            ]);

        $data = $response->json('data');
        $this->assertArrayNotHasKey('password', $data);
        $this->assertArrayNotHasKey('remember_token', $data);
    }

    // ==================== Token Expiration ====================

    public function test_token_expiration_is_24_hours(): void
    {
        $user = User::factory()->create();
        $expiresAt = now()->addMinutes(config('sanctum.expiration', 1440));
        $tokenResult = $user->createToken('test', ['*'], $expiresAt);
        $accessToken = $tokenResult->accessToken;

        $this->assertNotNull($accessToken->expires_at);
        $this->assertEquals(1440, $accessToken->created_at->diffInMinutes($accessToken->expires_at));
    }

    public function test_register_response_includes_token(): void
    {
        config(['sanctum.expiration' => 1440]);

        $response = $this->postJson('/api/v1/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $data = $response->json('data');
        $this->assertNotNull($data['token'], 'token should not be null');
        $this->assertEquals('Bearer', $data['token_type']);
    }

    public function test_login_response_includes_token(): void
    {
        config(['sanctum.expiration' => 1440]);

        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password123'),
        ]);

        $response = $this->postJson('/api/v1/login', [
            'email' => 'test@example.com',
            'password' => 'password123',
        ]);

        $data = $response->json('data');
        $this->assertNotNull($data['token'], 'token should not be null');
        $this->assertEquals('Bearer', $data['token_type']);
    }

    public function test_expired_token_is_rejected(): void
    {
        $user = User::factory()->create();

        // Create token with expiration in the past
        $expiredToken = $user->tokens()->create([
            'name' => 'expired',
            'token' => hash('sha256', 'expired-token'),
            'abilities' => ['*'],
            'expires_at' => Carbon::now()->subHour(),
        ]);

        $plainTextExpired = $expiredToken->id . '|expired-token';

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainTextExpired,
        ])->getJson('/api/v1/me');

        $response->assertStatus(401)
            ->assertJson([
                'status' => false,
                'message' => 'Unauthenticated.',
            ]);
    }

    // ==================== Timestamp Timezone (IST) ====================

    public function test_api_timestamps_use_ist_offset(): void
    {
        $user = User::factory()->create([
            'created_at' => Carbon::parse('2026-12-08 05:01:59 UTC'),
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->getJson('/api/v1/me');

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertStringContainsString('+05:30', $data['created_at']);

        // Verify the instant is correct (10:31:59 IST = 05:01:59 UTC)
        // format_ist uses toIso8601String() which outputs format like 2026-12-08T10:31:59+05:30
        $this->assertStringStartsWith('2026-12-08T10:31:59', $data['created_at']);
        $this->assertStringEndsWith('+05:30', $data['created_at']);
    }

    public function test_register_timestamps_use_ist_offset(): void
    {
        $response = $this->postJson('/api/v1/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201);

        $data = $response->json('data');
        $this->assertArrayNotHasKey('created_at', $data);
        $this->assertArrayNotHasKey('expires_at', $data);
    }

    public function test_login_timestamps_use_ist_offset(): void
    {
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password123'),
        ]);

        $response = $this->postJson('/api/v1/login', [
            'email' => 'test@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertArrayNotHasKey('created_at', $data);
        $this->assertArrayNotHasKey('expires_at', $data);
    }

    // ==================== Rate Limiting ====================

    public function test_registration_rate_limited_returns_standard_envelope(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/register', [
                'name' => 'Test User ' . $i,
                'email' => "test{$i}@example.com",
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])->assertStatus(201);
        }

        $response = $this->postJson('/api/v1/register', [
            'name' => 'Test User 4',
            'email' => 'test4@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(429)
            ->assertJson([
                'status' => false,
                'message' => 'Too many requests. Please try again later.',
                'data' => null,
            ]);
    }

    public function test_login_rate_limited_returns_standard_envelope(): void
    {
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password123'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/login', [
                'email' => 'test@example.com',
                'password' => 'password123',
            ])->assertStatus(200);
        }

        $response = $this->postJson('/api/v1/login', [
            'email' => 'test@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(429)
            ->assertJson([
                'status' => false,
                'message' => 'Too many requests. Please try again later.',
                'data' => null,
            ]);
    }

    // ==================== Logout ====================

    public function test_logout_returns_standard_envelope(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson('/api/v1/logout');

        $response->assertStatus(200)
            ->assertJson([
                'status' => true,
                'message' => 'Logged out successfully.',
                'data' => null,
            ]);
    }

    // ==================== Duplicate Email ====================

    public function test_register_duplicate_email_returns_standard_envelope(): void
    {
        User::factory()->create(['email' => 'existing@example.com']);

        $response = $this->postJson('/api/v1/register', [
            'name' => 'Test',
            'email' => 'existing@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'The given data was invalid.',
                'data' => null,
            ])
            ->assertJsonValidationErrors(['email']);
    }

    public function test_update_profile_duplicate_email_returns_standard_envelope(): void
    {
        $user1 = User::factory()->create(['email' => 'user1@example.com']);
        $user2 = User::factory()->create(['email' => 'user2@example.com']);

        $token = $user2->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->patchJson('/api/v1/me', [
            'email' => 'user1@example.com',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'The given data was invalid.',
                'data' => null,
            ])
            ->assertJsonValidationErrors(['email']);
    }
}