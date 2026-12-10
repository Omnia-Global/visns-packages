<?php

namespace Visnsstudio\VisnsPackages\Support;

use Illuminate\Support\Arr;
use Visnsstudio\VisnsPackages\Services\Sms\SmsSystemResult;

/**
 * Zoom Phone SMS refusal codes, and the sentence each one means.
 *
 * ## Why this exists at all
 *
 * Zoom answers a refused send with `{"code": N, "message": "..."}` and the
 * `message` is NOT always a sentence. Code **7037** — the one that took a
 * production inbox down to a red bubble on 11 Sep 2026 — arrives as
 *
 *     {"code": 7037, "message": "61415033181"}
 *
 * The recipient's own number, and nothing else. Services\Zoom\ZoomSmsClient
 * used to hand that straight to the message row's `error`, so the inbox drew
 * **Failed — 61415033181** with a Retry link beside it: a message that reads as
 * this application being broken, over the one refusal that is working exactly
 * as designed.
 *
 * So a code we recognise wins over `data.message`, and an unknown one falls
 * through to it unchanged. The provider's own body is kept verbatim on the
 * result's `raw` either way — the sentence is for the person reading the inbox,
 * not a replacement for the evidence.
 *
 * ## 7037 is Zoom enforcing STOP, and it is permanent until START
 *
 * Once a recipient texts STOP to a Zoom Phone number, **Zoom blocks every
 * further outbound message from that number to that recipient**, in its own
 * layer, before anything reaches a carrier. Nothing this module does lifts it;
 * only the recipient replying START does. That is why `blocksTheNumber()` is a
 * separate question from "was this refused": a caller that knows the send can
 * never work behaves differently from one looking at an ordinary failure, and
 * Services\Sms\SmsService's opt-out confirmation is the first such caller.
 *
 * It is also why the code is never `retryable` — see
 * Services\Sms\ZoomSmsTransport::retryable(), which reads the HTTP status and
 * answers false for every 4xx.
 */
final class ZoomSmsErrors
{
    /**
     * "This consumer number has opted out of receiving SMS".
     *
     * Zoom's own STOP enforcement. The message body is the recipient's number.
     */
    public const OPTED_OUT = 7037;

    /**
     * "You do not have permission to send SMS for this user" - the identity
     * refusal a Server-to-Server token gets for any sender but the account
     * owner. See ZoomSmsClient's header for the whole story.
     */
    public const WRONG_SENDER = 7639;

    /**
     * Code -> what it actually means, in the words the inbox should print.
     *
     * Deliberately short. A code is only in here when its meaning has been
     * confirmed against a live tenant AND Zoom's own text is either absent,
     * misleading or (7037) not a sentence at all; everything else reads better
     * in Zoom's own words than in a guess of ours, and a table full of
     * half-remembered codes is a table that eventually contradicts the provider.
     *
     * @var array<int, string>
     */
    private const SENTENCES = [
        self::OPTED_OUT => 'This number has opted out of texts from this line with Zoom, so nothing can be sent to it until it replies START.',
        self::WRONG_SENDER => 'Zoom will not send as this line\'s user. The Zoom SMS integration has to be connected while signed in to Zoom as the user who holds this number.',
    ];

    /**
     * The code off a client result, when it carried one.
     *
     * `data.code` is where Zoom puts it on every refusal shape seen so far. It
     * is read `is_numeric` rather than `is_int` because the body is decoded
     * JSON and a provider that starts quoting its codes must not silently stop
     * being understood.
     *
     * @param  array{success?: bool, http_code?: int, data?: mixed}  $result
     */
    public static function codeIn(array $result): ?int
    {
        $code = Arr::get($result, 'data.code');

        return is_numeric($code) ? (int) $code : null;
    }

    /**
     * The sentence for a code, or null for one we have nothing better to say
     * about than the provider does.
     */
    public static function sentence(?int $code): ?string
    {
        return $code === null ? null : (self::SENTENCES[$code] ?? null);
    }

    /**
     * Has Zoom blocked this recipient, rather than refused this message?
     *
     * The difference is the whole of it: a refusal is about the request and may
     * be worth showing somebody, and a block is about the number and will
     * answer identically for ever.
     */
    public static function blocksTheNumber(?int $code): bool
    {
        return $code === self::OPTED_OUT;
    }

    /**
     * What a ZoomSmsClient::sendSms() result means, as one of
     * SmsSystemResult's OUTCOME_* constants (4.33.0).
     *
     * The ONE reading of a send result into that vocabulary, so the system
     * sender and anything after it cannot classify the same answer two ways.
     * Checked in this order, because the earlier answers are the more
     * specific:
     *
     *   success                      sent
     *   `not_connected` flag         not_connected  (nothing was attempted)
     *   code 7037                    blocked        (Zoom enforcing a STOP)
     *   HTTP 429, or a code in
     *   `messaging.zoom.limit_codes` throttled      (Zoom's daily cap speaks
     *                                                as a code we cannot list
     *                                                until we have seen it)
     *   `timed_out` flag             timeout
     *   HTTP 401                     not_connected  (the token is dead)
     *   HTTP 0                       unavailable    (no answer at all)
     *   5xx                          unavailable
     *   other 4xx                    rejected
     *   anything else                unavailable
     *
     * @param  array<string, mixed>  $result
     */
    public static function outcomeOf(array $result): string
    {
        if (($result['success'] ?? false) === true) {
            return SmsSystemResult::OUTCOME_SENT;
        }

        if (($result['not_connected'] ?? false) === true) {
            return SmsSystemResult::OUTCOME_NOT_CONNECTED;
        }

        $code = self::codeIn($result);
        $status = (int) ($result['http_code'] ?? 0);

        if ($code === self::OPTED_OUT) {
            return SmsSystemResult::OUTCOME_BLOCKED;
        }

        if ($status === 429 || ($code !== null && in_array($code, self::limitCodes(), true))) {
            return SmsSystemResult::OUTCOME_THROTTLED;
        }

        if (($result['timed_out'] ?? false) === true) {
            return SmsSystemResult::OUTCOME_TIMEOUT;
        }

        if ($status === 401) {
            return SmsSystemResult::OUTCOME_NOT_CONNECTED;
        }

        if ($status === 0 || $status >= 500) {
            return SmsSystemResult::OUTCOME_UNAVAILABLE;
        }

        if ($status >= 400) {
            return SmsSystemResult::OUTCOME_REJECTED;
        }

        return SmsSystemResult::OUTCOME_UNAVAILABLE;
    }

    /**
     * Was this refusal Zoom's daily limit, spoken as a code rather than a 429?
     *
     * @param  array<string, mixed>  $result
     */
    public static function isLimitCode(array $result): bool
    {
        $code = self::codeIn($result);

        return $code !== null && in_array($code, self::limitCodes(), true);
    }

    /**
     * Zoom codes that mean "this user has sent its allowance". Empty by
     * default: no such code has been confirmed against a live tenant, and a
     * guessed one would retire a number over an unrelated refusal.
     *
     * @return array<int, int>
     */
    private static function limitCodes(): array
    {
        $codes = ModuleConfig::get('messaging.zoom.limit_codes', []);

        return array_values(array_map(
            'intval',
            array_filter((array) $codes, static fn ($code): bool => is_numeric($code))
        ));
    }
}
