<?php

namespace App\Http\Responses;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

class ApiResponse implements Responsable
{
    public function __construct(
        protected bool $status,
        protected string $message,
        protected mixed $data = null,
        protected ?array $errors = null,
        protected int $statusCode = 200,
        protected array $headers = [],
    ) {
    }

    public static function success(string $message, mixed $data = null, int $statusCode = 200): self
    {
        return new self(true, $message, $data, null, $statusCode);
    }

    public static function created(string $message, mixed $data = null): self
    {
        return new self(true, $message, $data, null, 201);
    }

    public static function error(string $message, mixed $data = null, int $statusCode = 400, ?array $errors = null): self
    {
        return new self(false, $message, $data, $errors, $statusCode);
    }

    public static function validationError(string $message = 'The given data was invalid.', array $errors = [], int $statusCode = 422): self
    {
        return new self(false, $message, null, $errors, $statusCode);
    }

    public static function unauthorized(string $message = 'Unauthenticated.'): self
    {
        return new self(false, $message, null, null, 401);
    }

    public static function forbidden(string $message = 'Unauthorized.'): self
    {
        return new self(false, $message, null, null, 403);
    }

    public static function notFound(string $message = 'Resource not found.'): self
    {
        return new self(false, $message, null, null, 404);
    }

    public static function tooManyRequests(string $message = 'Too many requests. Please try again later.'): self
    {
        return new self(false, $message, null, null, 429);
    }

    public static function serverError(string $message = 'An unexpected error occurred.'): self
    {
        return new self(false, $message, null, null, 500);
    }

    public function toResponse($request): JsonResponse
    {
        $payload = [
            'status' => $this->status,
            'message' => $this->message,
            'data' => $this->data,
        ];

        if ($this->errors !== null) {
            $payload['errors'] = $this->errors;
        }

        // In production, never expose exception traces or sensitive internal details
        if (App::environment('production') && $this->statusCode >= 500) {
            $payload['data'] = null;
            $payload['message'] = 'An unexpected error occurred.';
        }

        return response()->json($payload, $this->statusCode, $this->headers);
    }
}