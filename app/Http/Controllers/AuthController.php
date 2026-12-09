<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): ApiResponse
    {
        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => $request->password,
        ]);

        return $this->issueToken($user, 'Registration successful.', 201);
    }

    public function login(LoginRequest $request): ApiResponse
    {
        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        return $this->issueToken($user, 'Login successful.');
    }

    public function logout(Request $request): ApiResponse
    {
        $request->user()->currentAccessToken()->delete();

        return ApiResponse::success('Logged out successfully.');
    }

    public function me(Request $request): ApiResponse
    {
        return $this->userResponse($request->user(), 'User retrieved successfully.');
    }

    public function updateProfile(UpdateProfileRequest $request): ApiResponse
    {
        $user = $request->user();
        $user->fill($request->only(['name', 'email']));
        $user->save();

        return $this->userResponse($user, 'Profile updated successfully.');
    }

    private function issueToken(User $user, string $message, int $status = 200): ApiResponse
    {
        $expiresAt = now()->addMinutes(config('sanctum.expiration', 1440));
        $tokenResult = $user->createToken('tradewise-api', ['*'], $expiresAt);

        if ($status === 201) {
            return ApiResponse::created($message, [
                'token_type' => 'Bearer',
                'token' => $tokenResult->plainTextToken,
            ]);
        }

        return ApiResponse::success($message, [
            'token_type' => 'Bearer',
            'token' => $tokenResult->plainTextToken,
        ]);
    }

    private function userResponse(User $user, string $message): ApiResponse
    {
        return ApiResponse::success($message, [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'created_at' => format_ist($user->created_at),
        ]);
    }
}
