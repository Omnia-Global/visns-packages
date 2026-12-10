<?php

namespace Visnsstudio\VisnsPackages\Services\Sms;

use Visnsstudio\VisnsPackages\Models\SmsSystemMessage;

/**
 * What came back from SmsSystemSender.
 *
 * Shaped like SmsSendResult - a value object with static constructors, because
 * three of its four fields are optional and an array would make every caller
 * guess which keys are present - but a separate class rather than a reuse: this
 * one carries an SmsSystemMessage and no `status`/`raw`, and merging the two
 * would give each caller fields that are always null for it.
 *
 * ## The outcome (4.33.0)
 *
 * `ok` says whether the text left; `outcome` says, in a closed vocabulary, WHY
 * it did not - because a login screen has to choose between "try again in a
 * minute", "we cannot text that number" and "texting is down", and reading that
 * off a sentence meant for a log is how a screen ends up saying the wrong one.
 * Support\ZoomSmsErrors::outcomeOf() is the one reading of a Zoom result.
 *
 * Immutable: a result is a statement about something that already happened.
 */
final class SmsSystemResult
{
    /** The provider accepted it. */
    public const OUTCOME_SENT = 'sent';

    /** The recipient opted out at Zoom (code 7037); nothing reaches them until START. */
    public const OUTCOME_BLOCKED = 'blocked';

    /**
     * Too many: a 429, a configured daily-limit code, or no pool number has
     * room left today. Nothing left the building.
     */
    public const OUTCOME_THROTTLED = 'throttled';

    /** Zoom refused this request for a reason of its own (any other 4xx). */
    public const OUTCOME_REJECTED = 'rejected';

    /** Zoom failed (5xx), the network did, or the answer was unrecognisable. */
    public const OUTCOME_UNAVAILABLE = 'unavailable';

    /**
     * The request ran out of time. The text MAY have been delivered - which is
     * why nothing retries a timeout on another number.
     */
    public const OUTCOME_TIMEOUT = 'timeout';

    /** No transport, no usable connection or token, or a 401. Nothing left the building. */
    public const OUTCOME_NOT_CONNECTED = 'not_connected';

    /** The number could not be read as one this module can text. */
    public const OUTCOME_INVALID_NUMBER = 'invalid_number';

    /** One of the OUTCOME_* constants. */
    public readonly string $outcome;

    /**
     * @param  bool                    $ok                 Did the provider take it?
     * @param  string|null             $error              Human-readable; logged, and
     *                                                     turned into the caller's own
     *                                                     failure (a refused login).
     * @param  string|null             $providerMessageId  The provider's id, when it gave
     *                                                     one. Also what the delivery
     *                                                     webhook matches on.
     * @param  SmsSystemMessage|null   $record             The audit row, when one was
     *                                                     written - null only when the
     *                                                     send failed before it could be.
     * @param  string|null             $outcome            Null = sent when ok, else
     *                                                     unavailable (what every
     *                                                     construction before 4.33.0 meant).
     * @param  int|null                $httpCode           The provider's HTTP status, when
     *                                                     one came back.
     * @param  int|null                $lineId             The line it went out (or failed)
     *                                                     on - the LAST one tried.
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $error = null,
        public readonly ?string $providerMessageId = null,
        public readonly ?SmsSystemMessage $record = null,
        ?string $outcome = null,
        public readonly ?int $httpCode = null,
        public readonly ?int $lineId = null
    ) {
        $this->outcome = $outcome ?? ($ok ? self::OUTCOME_SENT : self::OUTCOME_UNAVAILABLE);
    }

    public static function sent(
        ?string $providerMessageId = null,
        ?SmsSystemMessage $record = null,
        ?int $lineId = null,
        ?int $httpCode = null
    ): self {
        return new self(true, null, $providerMessageId, $record, self::OUTCOME_SENT, $httpCode, $lineId);
    }

    public static function failed(
        string $error,
        ?SmsSystemMessage $record = null,
        string $outcome = self::OUTCOME_UNAVAILABLE,
        ?int $httpCode = null,
        ?int $lineId = null
    ): self {
        return new self(false, $error, null, $record, $outcome, $httpCode, $lineId);
    }

    public function successful(): bool
    {
        return $this->ok;
    }
}
