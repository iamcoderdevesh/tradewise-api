<?php

use App\Http\Controllers\AuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/v1/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/v1/login', [AuthController::class, 'login'])->middleware('throttle:auth');

Route::middleware(['auth.api'])->group(function () {
    Route::post('/v1/logout', [AuthController::class, 'logout']);
    Route::get('/v1/me', [AuthController::class, 'me']);
    Route::patch('/v1/me', [AuthController::class, 'updateProfile']);
});

// Legacy endpoint for backward compatibility
Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
