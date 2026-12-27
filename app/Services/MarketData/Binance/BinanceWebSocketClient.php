<?php

namespace App\Services\MarketData\Binance;

use Amp\Cancellation;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\Client\WebsocketConnector;
use Amp\Websocket\WebsocketMessage;
use Amp\Websocket\WebsocketClosedException;
use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper over amphp/websocket-client for the Binance Spot combined-stream
 * connection.
 *
 * Responsibilities:
 * - Establish a single combined-stream WebSocket connection with all 100
 *   lowercase streams declared in the URL.
 * - Provide receive() for the message loop (blocking, yields to event loop).
 * - Detect connection closure and surface close info.
 * - Expose close() for graceful shutdown.
 *
 * No SUBSCRIBE frame is sent: streams are established at connection time.
 * Reconnect uses the same combined-stream URL (subscriptions restored via URL).
 */
class BinanceWebSocketClient
{
    public function __construct(
        private WebsocketConnector $connector,
    ) {
    }

    /**
     * Connect to the Binance combined-stream WebSocket.
     *
     * @param string $uri Combined-stream URL with all streams in the query string.
     * @return WebsocketConnection
     */
    public function connect(string $uri): WebsocketConnection
    {
        $handshake = new WebsocketHandshake($uri);

        try {
            return $this->connector->connect($handshake);
        } catch (\Throwable $e) {
            Log::error('Binance WebSocket connect failed', [
                'uri' => $uri,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Receive the next message from the connection. Blocks (yields to the
     * event loop) until a message arrives or the connection closes.
     *
     * @return WebsocketMessage|null Null if the connection has closed.
     */
    public function receive(WebsocketConnection $connection, ?Cancellation $cancellation = null): ?WebsocketMessage
    {
        try {
            return $connection->receive($cancellation);
        } catch (WebsocketClosedException $e) {
            Log::warning('Binance WebSocket receive: connection closed', [
                'code' => $e->getCode(),
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Whether the connection is closed.
     */
    public function isClosed(WebsocketConnection $connection): bool
    {
        return $connection->isClosed();
    }

    /**
     * Close the connection gracefully.
     */
    public function close(WebsocketConnection $connection, int $code = 1000, string $reason = ''): void
    {
        try {
            $connection->close($code, $reason);
        } catch (\Throwable $e) {
            Log::warning('Binance WebSocket close failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Attach a close-handler callback.
     */
    public function onClose(WebsocketConnection $connection, \Closure $onClose): void
    {
        $connection->onClose($onClose);
    }

    /**
     * Buffer a text message into a string.
     */
    public function bufferText(WebsocketMessage $message, ?Cancellation $cancellation = null): string
    {
        return $message->buffer($cancellation);
    }
}
