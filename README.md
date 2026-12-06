# Tradewise API - Setup Instructions

## Prerequisites

- **PHP**: 8.4+ (8.4 is recommended for development)
- **MySQL**: 8.0+
- **Composer**: Latest version

## Environment Setup

1. Copy the example environment file:
   ```bash
   cp .env.example .env
   ```
2. Configure your database settings in the `.env` file.
3. Configure the `PAPER_TRADING_INITIAL_BALANCE` for new accounts in `.env`.

## Development Setup

1. Install dependencies:
   ```bash
   composer install
   ```
2. Generate application key:
   ```bash
   php artisan key:generate
   ```
3. Run migrations and seed data:
   ```bash
   php artisan migrate --seed
   ```

## Authentication

The API uses Laravel Sanctum for token-based authentication.

To generate a test token for API testing:
```bash
php artisan tinker
# Inside tinker:
$user = \App\Models\User::factory()->create();
$token = $user->createToken('test-token')->plainTextToken;
echo $token;
```
Use this token in the `Authorization: Bearer <token>` header for all protected API requests.
