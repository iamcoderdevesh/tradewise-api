<?php

namespace App\Providers;

use Amp\Websocket\Client\Rfc6455Connector;
use Amp\Websocket\Client\WebsocketConnector;
use App\Console\Commands\BinanceIngestQuotesCommand;
use App\Services\MarketData\Binance\BinanceQuoteProvider;
use App\Services\MarketData\Binance\BinanceRestQuoteClient;
use App\Services\MarketData\Binance\BinanceWebSocketClient;
use App\Services\MarketData\Binance\BinanceWebSocketConsumer;
use App\Services\MarketData\CircuitBreaker;
use App\Services\MarketData\DatabaseExceptionClassifier;
use App\Services\MarketData\QuoteBuffer;
use App\Services\MarketData\QuoteProviderInterface;
use App\Services\MarketData\QuoteRepository;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(QuoteRepository::class, function ($app) {
            return new QuoteRepository($app->make('db')->connection());
        });

        $this->app->singleton(CircuitBreaker::class, function () {
            $config = config('binance.circuit_breaker', []);
            return new CircuitBreaker(
                $config['failure_threshold'] ?? 5,
                $config['cooldown_seconds'] ?? 60,
                'database',
                $config['lock_ttl_seconds'] ?? 10,
            );
        });

        $this->app->singleton(BinanceRestQuoteClient::class, function ($app) {
            return new BinanceRestQuoteClient($app->make(CircuitBreaker::class));
        });

        $this->app->singleton(QuoteProviderInterface::class, function ($app) {
            return new BinanceQuoteProvider(
                $app->make(BinanceRestQuoteClient::class),
            );
        });

        $this->app->singleton(QuoteBuffer::class, function ($app) {
            $config = config('binance_websocket.buffer', []);
            return new QuoteBuffer(
                $config['capacity'] ?? 100,
                $config['high_water_mark'] ?? 80,
                $config['resume_threshold'] ?? null,
            );
        });

        $this->app->singleton(DatabaseExceptionClassifier::class, function () {
            return new DatabaseExceptionClassifier();
        });

        $this->app->singleton(WebsocketConnector::class, function () {
            return new Rfc6455Connector();
        });

        $this->app->singleton(BinanceWebSocketClient::class, function ($app) {
            return new BinanceWebSocketClient($app->make(WebsocketConnector::class));
        });

        $this->app->singleton(BinanceWebSocketConsumer::class, function ($app) {
            return new BinanceWebSocketConsumer(
                $app->make(QuoteRepository::class),
                $app->make(QuoteBuffer::class),
                $app->make(BinanceWebSocketClient::class),
                $app->make(DatabaseExceptionClassifier::class),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('auth', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(3)->by($request->ip());
        });
    }

    /**
     * Get the commands for the application.
     *
     * @return array<string, class-string>
     */
    public function commands($commands = []): array
    {
        return array_merge((array) $commands, [
            BinanceIngestQuotesCommand::class,
        ]);
    }
}
