<?php

namespace Visnsstudio\VisnsPackages\Tests\Fixtures\Messaging;

use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Services\Zoom\ZoomSmsClient;

/**
 * A ZoomSmsClient that records what it was asked to send and answers with
 * whatever the test set up - so the Zoom transport can be exercised without a
 * Zoom account, and with certainty that nothing reached a live tenant.
 *
 * Bound in the container for ZoomSmsClient::class, which is the seam the real
 * transport resolves through.
 */
class FakeZoomSmsClient extends ZoomSmsClient
{
    /** @var array<int, array{from: string, to: string, body: string, request: array}> */
    public static array $sends = [];

    /** @var array{success: bool, http_code: int, data: mixed} */
    public static array $response = [
        'success' => true,
        'http_code' => 201,
        'data' => ['message_id' => 'zoom-message-1'],
    ];

    /** @var array{success: bool, users: array, error?: string} */
    public static array $users = ['success' => true, 'users' => []];

    public static bool $shouldThrow = false;

    /**
     * An answer for one line's sends, keyed by line id, used instead of
     * `$response` for that line (4.33.0: a pool where one number is not
     * connected or meets a 429 and the others do not).
     *
     * @var array<int, array<string, mixed>>
     */
    public static array $responsesByLine = [];

    public static function reset(): void
    {
        self::$sends = [];
        self::$response = [
            'success' => true,
            'http_code' => 201,
            'data' => ['message_id' => 'zoom-message-1'],
        ];
        self::$users = ['success' => true, 'users' => []];
        self::$shouldThrow = false;
        self::$responsesByLine = [];
    }

    public function sendSms(string $from, string $to, string $body, ?string $userId = null, ?SmsLine $line = null): array
    {
        if (self::$shouldThrow) {
            throw new \RuntimeException('zoom is on fire');
        }

        self::$sends[] = [
            'from' => $from,
            'to' => $to,
            'body' => $body,
            'user_id' => $userId,
            'line_id' => $line?->id,
            // What withTimeout() last set: proves a caller's limit reached the
            // client (4.33.0).
            'timeout' => $this->timeout,
            // The real body builder, not a copy of it - so the test pins the
            // shape that would actually go to Zoom.
            'request' => $this->sendBody($from, $to, $body, $userId),
        ];

        if ($line !== null && array_key_exists((int) $line->id, self::$responsesByLine)) {
            return self::$responsesByLine[(int) $line->id];
        }

        return self::$response;
    }

    public function listPhoneUsers(): array
    {
        if (self::$shouldThrow) {
            throw new \RuntimeException('zoom is on fire');
        }

        return self::$users;
    }
}
