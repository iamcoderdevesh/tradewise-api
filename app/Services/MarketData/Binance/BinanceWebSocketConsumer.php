<?php

namespace App\Services\MarketData\Binance;

use Amp\Cancellation;
use Amp\Websocket\Client\WebsocketConnection;
use App\Services\MarketData\DatabaseExceptionClassifier;
use App\Services\MarketData\QuoteBuffer;
use App\Services\MarketData\QuoteDto;
use App\Services\MarketData\QuoteRepository;
use Illuminate\Support\Facades\Log;

/**
 * Message loop for the Binance Spot combined-stream WebSocket.
 *
 * Responsibilities:
 * - Decode incoming JSON messages from the combined stream.
 * - Route by stream type (bookTicker / aggTrade).
 * - Extract the symbol and map it to an instrument ID.
 * - Decimal-validate all price/qty fields (strings only, no PHP float).
 * - Build a QuoteDto and delegate persistence to the QuoteRepository/QuoteBuffer.
 * - Skip unknown symbols and malformed messages (log only, no crash, no DB write).
 */
class BinanceWebSocketConsumer
{
    public function __construct(
        private QuoteRepository $quoteRepository,
        private QuoteBuffer $quoteBuffer,
        private BinanceWebSocketClient $webSocketClient,
        private DatabaseExceptionClassifier $exceptionClassifier,
    ) {
    }

    /**
     * Run the message loop for a single connection. This method blocks until
     * the connection closes or cancellation is requested.
     *
     * @param WebsocketConnection $connection The active WebSocket connection.
     * @param callable(string, QuoteDto): bool $onQuote Callback invoked for each
     *      decoded quote; returns true if the quote was accepted/persisted.
     * @param Cancellation|null $cancellation Cancellation token for shutdown.
     * @return void
     */
    public function run(
        WebsocketConnection $connection,
        callable $onQuote,
        ?Cancellation $cancellation = null,
    ): void {
        while (!$connection->isClosed()) {
            if ($cancellation !== null && $cancellation->isRequested()) {
                break;
            }

            // Backpressure: if the buffer is at the high water mark, stop
            // accepting new market-data messages and retry retained updates
            // once. If the buffer remains full after retrying, hard-fail rather
            // than silently evicting valid buffered updates.
            if ($this->quoteBuffer->atHighWaterMark()) {
                $this->retryBufferedUpdates();
                if ($this->quoteBuffer->atHighWaterMark()) {
                    throw new \RuntimeException(
                        'Buffer remains at high water mark after retry; refusing to accept new messages.'
                    );
                }
            }

            $message = $this->webSocketClient->receive($connection, $cancellation);

            if ($message === null) {
                // Connection closed.
                break;
            }

            if (!$message->isText()) {
                Log::warning('Binance WebSocket received non-text message, skipping.');
                continue;
            }

            $payload = $this->webSocketClient->bufferText($message, $cancellation);
            $this->processMessage($payload, $onQuote);
        }
    }

    /**
     * Retry all buffered entries once during backpressure or shutdown. Entries
     * that remain unpersisted are re-added to the buffer so they are never
     * silently evicted.
     *
     * @return void
     */
    private function retryBufferedUpdates(): void
    {
        $unpersisted = $this->quoteBuffer->drainAndRetry(
            fn (QuoteDto $entry): bool => $this->quoteRepository->upsertQuote(
                $this->quoteRepository->instrumentId($entry->symbol) ?? 0,
                $entry
            )
        );

        // Re-add entries that remain unpersisted so they are not lost.
        // The buffer was emptied by drain(), so re-adding cannot overflow.
        foreach ($unpersisted as $entry) {
            $this->quoteBuffer->add($entry);
        }
    }

    /**
     * Process a single raw message payload from the combined stream.
     *
     * @return void
     */
    private function processMessage(string $payload, callable $onQuote): void
    {
        $decoded = json_decode($payload, true);

        if ($decoded === null || !\is_array($decoded)) {
            Log::warning('Binance WebSocket received undecodable JSON message.', [
                'payload' => substr($payload, 0, 500),
            ]);
            return;
        }

        // Combined-stream messages are wrapped: {"stream": "...", "data": {...}}
        $stream = $decoded['stream'] ?? null;
        $data = $decoded['data'] ?? null;

        if ($stream === null || $data === null || !\is_array($data)) {
            Log::warning('Binance WebSocket message missing stream/data fields.', [
                'payload' => substr($payload, 0, 500),
            ]);
            return;
        }

        $quoteGroup = $this->resolveQuoteGroup($stream);
        if ($quoteGroup === null) {
            Log::warning('Binance WebSocket unknown stream type.', ['stream' => $stream]);
            return;
        }

        $symbol = $data['s'] ?? null;
        if (!\is_string($symbol) || $symbol === '') {
            Log::warning('Binance WebSocket message missing symbol.', [
                'stream' => $stream,
                'payload' => substr($payload, 0, 500),
            ]);
            return;
        }

        $instrumentId = $this->quoteRepository->instrumentId($symbol);
        if ($instrumentId === null) {
            Log::warning('Binance WebSocket unknown symbol, skipping.', [
                'symbol' => $symbol,
                'stream' => $stream,
            ]);
            return;
        }

        $dto = $this->mapToDto($instrumentId, $symbol, $quoteGroup, $data);
        if ($dto === null) {
            Log::warning('Binance WebSocket message failed field mapping, skipping.', [
                'symbol' => $symbol,
                'stream' => $stream,
            ]);
            return;
        }

        // Skip-stale optimization using in-memory tokens (MySQL remains authoritative).
        if ($this->quoteRepository->isStale(
            $instrumentId,
            $quoteGroup,
            $dto->orderingToken,
            $dto->eventTime
        )) {
            return;
        }

        try {
            $accepted = $onQuote($instrumentId, $dto);
        } catch (\Throwable $e) {
            $classification = $this->exceptionClassifier->classify($e);

            if ($classification === DatabaseExceptionClassifier::RESULT_TRANSIENT) {
                // Retain the latest valid quote for retry; do not break the
                // receive loop for a transient database failure.
                Log::warning('Transient database error retaining quote for retry.', [
                    'symbol' => $symbol,
                    'group' => $quoteGroup,
                    'class' => 'transient_db_error',
                ]);

                try {
                    $this->quoteBuffer->add($dto);
                } catch (\Throwable $be) {
                    Log::error('Buffer overflow while retaining failed update.', [
                        'symbol' => $symbol,
                        'group' => $quoteGroup,
                        'error' => $be->getMessage(),
                    ]);
                }

                return;
            }

            // Permanent database/SQL error: surface as fatal, log diagnostics
            // without credentials or connection details, and break the loop.
            Log::error('Permanent database error in quote ingestion.', [
                'symbol' => $symbol,
                'group' => $quoteGroup,
                'class' => 'permanent_db_error',
                'sql_state' => $this->extractSqlState($e),
            ]);

            throw $e;
        }

        if (!$accepted) {
            // Authoritative rejection/no-op (stale, equal, or NULL token).
            // MySQL decided no change is needed — do not buffer for retry.
            return;
        }

        // accepted === true: quote was persisted. Nothing to buffer.
    }

    /**
     * Extract the SQLSTATE from a throwable for diagnostic logging only.
     * Never includes connection details or credentials.
     *
     * @return string|null
     */
    private function extractSqlState(\Throwable $e): ?string
    {
        if ($e instanceof \Illuminate\Database\QueryException) {
            return (string) $e->getCode();
        }

        $previous = $e->getPrevious();
        while ($previous !== null) {
            if ($previous instanceof \Illuminate\Database\QueryException) {
                return (string) $previous->getCode();
            }
            $previous = $previous->getPrevious();
        }

        return null;
    }

    /**
     * Resolve the quote group from a combined-stream name.
     *
     * @return 'bid_ask'|'last_trade'|null
     */
    private function resolveQuoteGroup(string $stream): ?string
    {
        if (\str_ends_with($stream, '@bookTicker')) {
            return 'bid_ask';
        }

        if (\str_ends_with($stream, '@aggTrade')) {
            return 'last_trade';
        }

        return null;
    }

    /**
     * Map a raw Binance stream event to a QuoteDto.
     * All decimal values are kept as strings; no PHP float arithmetic.
     *
     * @return QuoteDto|null
     */
    private function mapToDto(
        int $instrumentId,
        string $symbol,
        string $quoteGroup,
        array $data
    ): ?QuoteDto {
        $receiveTime = (int) (microtime(true) * 1000);

        if ($quoteGroup === 'bid_ask') {
            // bookTicker event:
            //   u = updateId (ordering token)
            //   b = best bid price, B = best bid qty
            //   a = best ask price, A = best ask qty
            $updateId = $data['u'] ?? null;
            $bidPrice = $data['b'] ?? null;
            $bidQty = $data['B'] ?? null;
            $askPrice = $data['a'] ?? null;
            $askQty = $data['A'] ?? null;

            if (!\is_string($bidPrice) || !\is_string($bidQty)
                || !\is_string($askPrice) || !\is_string($askQty)) {
                return null;
            }

            return new QuoteDto(
                symbol: $symbol,
                quoteGroup: 'bid_ask',
                fields: [
                    'bid_price' => $bidPrice,
                    'bid_quantity' => $bidQty,
                    'ask_price' => $askPrice,
                    'ask_quantity' => $askQty,
                ],
                orderingToken: $updateId !== null ? (string) $updateId : null,
                eventTime: null,
                receiveTime: $receiveTime,
                source: 'bookTicker',
            );
        }

        if ($quoteGroup === 'last_trade') {
            // aggTrade event:
            //   a = aggregate trade ID (ordering token)
            //   p = price, q = quantity
            //   E = event time (tiebreaker)
            //   T = trade time
            $tradeId = $data['a'] ?? null;
            $price = $data['p'] ?? null;
            $qty = $data['q'] ?? null;
            $eventTime = $data['E'] ?? null;
            $tradeTime = $data['T'] ?? null;

            if (!\is_string($price) || !\is_string($qty)) {
                return null;
            }

            return new QuoteDto(
                symbol: $symbol,
                quoteGroup: 'last_trade',
                fields: [
                    'last_price' => $price,
                    'last_quantity' => $qty,
                    'last_trade_time' => $tradeTime !== null ? (string) $tradeTime : null,
                ],
                orderingToken: $tradeId !== null ? (string) $tradeId : null,
                eventTime: $eventTime !== null ? (int) $eventTime : null,
                receiveTime: $receiveTime,
                source: 'aggTrade',
            );
        }

        return null;
    }
}
