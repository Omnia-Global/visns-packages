<?php

namespace Visnsstudio\VisnsPackages\Services\Sms;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Models\SmsSystemMessage;
use Visnsstudio\VisnsPackages\Services\Zoom\ZoomSmsClient;
use Visnsstudio\VisnsPackages\Support\ModuleConfig;
use Visnsstudio\VisnsPackages\Support\PhoneNumber;
use Visnsstudio\VisnsPackages\Support\SchemaColumns;
use Visnsstudio\VisnsPackages\Support\ZoomSmsErrors;

/**
 * Application-originated texts: login codes, portal OTPs, anything the software
 * sends on its own behalf.
 *
 * This is a SEPARATE path from SmsService::send() and that is the entire reason
 * it exists. SmsService writes a message into a thread, and a thread is an inbox
 * every staff member attached to the line can read - so routing a two-factor
 * code through it would publish one person's second factor to their colleagues.
 * Here there is no thread, no broadcast, no unread count, and the body is never
 * written down: what survives is an SmsSystemMessage saying a `two_factor` text
 * went to a number at a time, which is what an incident review needs and
 * nothing more.
 *
 * The other half of the separation lives in SmsWebhookHandler: Zoom answers
 * every send with a `phone.sms_sent` event, and without a guard the handler
 * would helpfully thread the login code it has never seen before as "an
 * outbound from the Zoom app". The provider id written here is what that guard
 * matches on, which is why the row is written before the provider is called.
 *
 * ## Which number (4.33.0)
 *
 * When any house line is in the login-code pool (SmsLinePool::ROLE_CODES), a
 * text goes out on the pool's least-used number with room left today, and
 * fails as `throttled` - writing nothing - when none has. With no line in the
 * pool it goes out on SmsLineResolver's line exactly as before, so an
 * installation that never flags a line sees no difference. A caller may name
 * the line itself (`line` option), and a campaign test (4.34.0) may name a
 * client's own line with `any_owner`. One retry on another pool number follows a
 * send that cannot have left the building (throttled, not connected); the
 * result's `outcome` says which of a closed set of things happened.
 *
 * NOTHING here throws. A caller that must refuse on failure (the two-factor
 * sender does) decides that from the result; a caller that must not (a
 * reminder) simply carries on. An exception escaping into a login controller
 * would be a 500 on the login page.
 */
class SmsSystemSender
{
    /** Ids Zoom might give a sent message, in the order they are trusted. */
    private const ID_KEYS = ['message_id', 'id', 'data.message_id', 'data.id'];

    public function __construct(private SmsService $sms)
    {
    }

    /**
     * Send one transactional text.
     *
     * @param  string  $to       The recipient, in any spelling; normalised here.
     * @param  string  $body     The rendered message. Never stored, never logged.
     * @param  string  $purpose  Why the application is texting: 'two_factor',
     *                           'portal_otp', or whatever the application calls
     *                           its own. Free-form, and the only thing an
     *                           auditor can group these rows by.
     * @param  array{line?: SmsLine, any_owner?: bool, timeout?: float|int, retry?: bool}  $options
     *         `line`     send on exactly this HOUSE line, never another (4.33.0)
     *         `any_owner` with `line`: the line may be a client's own too
     *                    (4.34.0). Only for a caller already acting for that
     *                    line's owner - a campaign test from the campaign's
     *                    own number - never for the application's own codes.
     *                    A named line is never retried on another either way.
     *         `timeout`  seconds the provider may take before the send is
     *                    reported as a timeout
     *         `retry`    allow ONE retry on another pool number when the first
     *                    could not send at all (default true)
     */
    public function send(string $to, string $body, string $purpose, array $options = []): SmsSystemResult
    {
        $chosen = $options['line'] ?? null;
        $anyOwner = (bool) ($options['any_owner'] ?? false);

        if ($chosen !== null && (! $chosen instanceof SmsLine || (! $anyOwner && ! $chosen->isHouse()))) {
            // A client's number sending the application's own codes would be a
            // stranger's business texting our users - see SmsLineResolver.
            Log::warning('sms.system send was given a line that is not the house\'s', ['purpose' => $purpose]);

            return SmsSystemResult::failed('Not a house line', null, SmsSystemResult::OUTCOME_REJECTED);
        }

        $e164 = PhoneNumber::toE164(
            $to,
            (string) ModuleConfig::get('messaging.default_country', 'AU')
        );

        if ($e164 === null) {
            // Nothing is written: there is no number to record it against, and
            // a row full of "we could not read this" would be noise in the one
            // table an auditor reads.
            Log::warning('sms.system send has an unusable number', ['purpose' => $purpose]);

            return SmsSystemResult::failed('unusable number', null, SmsSystemResult::OUTCOME_INVALID_NUMBER);
        }

        $timeout = isset($options['timeout']) && is_numeric($options['timeout']) && (float) $options['timeout'] > 0
            ? (float) $options['timeout']
            : null;
        $retry = (bool) ($options['retry'] ?? true);

        $pool = app(SmsLinePool::class);
        $fromPool = false;

        if ($chosen !== null) {
            $line = $chosen;
        } elseif ($pool->hasMembers(SmsLinePool::ROLE_CODES, null)) {
            // A pool is configured: rotate across it, and when every number
            // in it has used today's allowance say so rather than quietly
            // falling back to a line the administrator deliberately left out.
            $line = $pool->pick(SmsLinePool::ROLE_CODES, null, $e164);

            if ($line === null) {
                Log::warning('sms.system pool exhausted', ['purpose' => $purpose]);

                return SmsSystemResult::failed(
                    'No sending number has capacity left today',
                    null,
                    SmsSystemResult::OUTCOME_THROTTLED
                );
            }

            $fromPool = true;
        } else {
            // No pool: exactly the one line this always sent on.
            $line = SmsLineResolver::resolve();

            if ($line === null) {
                Log::warning('sms.system send has no line to send from', [
                    'purpose' => $purpose,
                ]);

                return SmsSystemResult::failed(
                    'No SMS line is configured',
                    null,
                    SmsSystemResult::OUTCOME_NOT_CONNECTED
                );
            }
        }

        $result = $this->attempt($line, $e164, $body, $purpose, $timeout);

        // ONE retry on another number, and only when the first attempt cannot
        // have delivered anything: Zoom said "too many" or the line's
        // connection was unusable. Never after a timeout (the code may already
        // be on the phone, and two codes is a support call), never after a
        // refusal that would be the same on every number, and never on a line
        // the caller chose or the resolver's single line. A transport that is
        // not Zoom at all is not connected on every number alike.
        if ($retry
            && $fromPool
            && in_array($result->outcome, [SmsSystemResult::OUTCOME_THROTTLED, SmsSystemResult::OUTCOME_NOT_CONNECTED], true)
            && $this->sms->transportName() === 'zoom'
        ) {
            $second = $pool->pick(SmsLinePool::ROLE_CODES, null, $e164, [(int) $line->id]);

            if ($second !== null) {
                Log::info('sms.system retrying on another pool number', [
                    'purpose' => $purpose,
                    'first_line_id' => $line->id,
                    'second_line_id' => $second->id,
                    'outcome' => $result->outcome,
                ]);

                return $this->attempt($second, $e164, $body, $purpose, $timeout);
            }
        }

        return $result;
    }

    /**
     * One row, one send, on one line.
     */
    private function attempt(SmsLine $line, string $e164, string $body, string $purpose, ?float $timeout): SmsSystemResult
    {
        // Written BEFORE the provider is contacted, for two reasons: a provider
        // that accepts the text and then times out must not leave no trace of a
        // code the user is about to type in, and the webhook guard needs a row
        // to match the provider id against by the time the event arrives - Zoom
        // can beat its own HTTP response.
        $row = [
            'line_id' => $line->id,
            'purpose' => $purpose,
            'to_number' => $e164,
            'status' => SmsSystemMessage::STATUS_QUEUED,
        ];

        // The text itself (4.35.0): kept on this row for the codes archive, so
        // nobody ever needs it from a thread. Only once the column exists, so
        // an application that has not migrated yet sends exactly as before.
        if (SchemaColumns::has((new SmsSystemMessage())->getTable(), 'body')) {
            $row['body'] = $body;
        }

        $record = SmsSystemMessage::create($row);

        return $this->deliver($record, $line, $e164, $body, $purpose, $timeout);
    }

    /**
     * Hand the text to whichever transport is configured, and stamp the row with
     * what happened.
     *
     * Dispatching on the transport's NAME rather than calling the transport
     * itself is deliberate: Contracts\SmsTransport::send() takes an SmsMessage,
     * and an SmsMessage means a thread - the very thing this path exists to
     * avoid. The three names are the three the module ships; anything else is
     * treated as "not connected", which is the safe direction.
     */
    private function deliver(
        SmsSystemMessage $record,
        SmsLine $line,
        string $to,
        string $body,
        string $purpose,
        ?float $timeout = null
    ): SmsSystemResult {
        $transport = $this->sms->transportName();

        if ($transport === 'zoom') {
            return $this->viaZoom($record, $line, $to, $body, $purpose, $timeout);
        }

        if ($transport === 'log') {
            return $this->viaLog($record, $line, $to, $purpose);
        }

        return $this->finishFailed(
            $record,
            'SMS is not connected',
            SmsSystemMessage::STATUS_NOT_CONNECTED,
            SmsSystemResult::OUTCOME_NOT_CONNECTED,
            null,
            $line
        );
    }

    /**
     * The real path: Zoom Phone.
     */
    private function viaZoom(
        SmsSystemMessage $record,
        SmsLine $line,
        string $to,
        string $body,
        string $purpose,
        ?float $timeout = null
    ): SmsSystemResult {
        try {
            $client = app(ZoomSmsClient::class);

            // Set on every send, null included, so a client instance something
            // else bound for the request never carries one send's limit into
            // the next.
            $client->withTimeout($timeout);

            $result = $client->sendSms(
                (string) $line->phone_number,
                $to,
                $body,
                $line->zoom_user_id !== null ? (string) $line->zoom_user_id : null,
                // A house line (the pool, the resolver and the `line` option
                // answer nothing else) unless a campaign test named a client's
                // own with `any_owner`; passed so the client sends on that
                // line's own Zoom user, or the client's own connection.
                $line
            );
        } catch (\Throwable $e) {
            // The row already exists and something has to end up in its status
            // column - and a throwing HTTP client must never become a 500 on
            // the login page.
            Log::error('sms.system send threw', [
                'purpose' => $purpose,
                'system_message_id' => $record->id,
                'error' => $e->getMessage(),
            ]);

            return $this->finishFailed(
                $record,
                'Could not reach Zoom: ' . $e->getMessage(),
                SmsSystemMessage::STATUS_FAILED,
                SmsSystemResult::OUTCOME_UNAVAILABLE,
                null,
                $line
            );
        }

        $outcome = ZoomSmsErrors::outcomeOf($result);
        $status = (int) ($result['http_code'] ?? 0);

        if ($outcome === SmsSystemResult::OUTCOME_SENT) {
            $raw = is_array($result['data'] ?? null) ? $result['data'] : [];

            return $this->finishSent($record, $this->providerId($raw), $line, $status > 0 ? $status : null);
        }

        if ($outcome === SmsSystemResult::OUTCOME_THROTTLED) {
            $this->coolDown($line, $result, $status);
        }

        return $this->finishFailed(
            $record,
            $client->errorMessage($result),
            SmsSystemMessage::STATUS_FAILED,
            $outcome,
            $status > 0 ? $status : null,
            $line
        );
    }

    /**
     * Take a throttled line out of the rotation for a while - the same
     * per-line cooldown campaigns honour, so a pool and a campaign agree on
     * which numbers Zoom has asked to slow down.
     *
     * A 429 waits for as long as `Retry-After` says (read the way the
     * transport reads it). A configured daily-limit code really means "until
     * tomorrow", which the cooldown cannot say (it stops at fifteen minutes);
     * fifteen minutes it is, and the usage counter does the rest.
     *
     * @param  array<string, mixed>  $result
     */
    private function coolDown(SmsLine $line, array $result, int $status): void
    {
        try {
            $pacing = app(SmsBulkPacing::class);

            if ($status === 429) {
                $pacing->cool((int) $line->id, ZoomSmsTransport::retryAfterFrom($result['headers'] ?? []));
            } elseif (ZoomSmsErrors::isLimitCode($result)) {
                $pacing->cool((int) $line->id, SmsBulkPacing::MAX_COOLDOWN_SECONDS);
            }
        } catch (\Throwable $e) {
            Log::warning('sms.system could not cool the line', [
                'line_id' => $line->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The development path: say it happened, send nothing.
     *
     * The body is NOT logged, unlike LogSmsTransport's - that one exists to let
     * a developer read the text they just composed, and this one would be
     * writing somebody's login code into storage/logs. Purpose, recipient and
     * line are enough to prove the wiring works.
     */
    private function viaLog(
        SmsSystemMessage $record,
        SmsLine $line,
        string $to,
        string $purpose
    ): SmsSystemResult {
        Log::info('sms.system log transport send', [
            'purpose' => $purpose,
            'to' => $to,
            'from' => $line->phone_number,
            'system_message_id' => $record->id,
        ]);

        // Counted as a real send would be, so a pool's rotation shows on a
        // laptop with no Zoom account.
        SmsLineUsage::record((int) $line->id);

        // Derived from the row rather than random so the id in the log line and
        // the id in the table are the same string.
        return $this->finishSent($record, 'log-' . $record->id, $line);
    }

    private function finishSent(
        SmsSystemMessage $record,
        ?string $providerMessageId,
        ?SmsLine $line = null,
        ?int $httpCode = null
    ): SmsSystemResult {
        // The webhook may already have claimed the row (see
        // SmsWebhookHandler::systemMessage()); its id and status win.
        $record->refresh();

        $record->forceFill([
            'status' => $record->status === SmsSystemMessage::STATUS_QUEUED
                ? SmsSystemMessage::STATUS_SENT
                : $record->status,
            'provider_message_id' => $record->provider_message_id ?? $providerMessageId,
            'error' => $record->status === SmsSystemMessage::STATUS_FAILED ? $record->error : null,
            'sent_at' => $record->sent_at ?? now(),
        ])->save();

        return SmsSystemResult::sent($providerMessageId, $record, $line?->id, $httpCode);
    }

    private function finishFailed(
        SmsSystemMessage $record,
        string $error,
        string $status = SmsSystemMessage::STATUS_FAILED,
        string $outcome = SmsSystemResult::OUTCOME_UNAVAILABLE,
        ?int $httpCode = null,
        ?SmsLine $line = null
    ): SmsSystemResult {
        $record->forceFill([
            'status' => $status,
            'error' => $error,
        ])->save();

        return SmsSystemResult::failed($error, $record, $outcome, $httpCode, $line?->id);
    }

    /**
     * Zoom's id for the message just sent, if it gave one.
     *
     * A send with no id back is still a send; it only means the delivery webhook
     * cannot be matched to this row - and, more to the point here, that the
     * webhook guard cannot recognise it and will fall through to its ordinary
     * "an outbound from the Zoom app" handling. Worth a log line for that
     * reason, not worth failing the login over.
     */
    private function providerId(array $raw): ?string
    {
        foreach (self::ID_KEYS as $key) {
            $value = Arr::get($raw, $key);

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        Log::info('sms.system send returned no message id', ['keys' => array_keys($raw)]);

        return null;
    }
}
