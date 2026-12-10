<?php

namespace Visnsstudio\VisnsPackages\Support;

use Visnsstudio\VisnsPackages\Models\SmsCampaign;
use Visnsstudio\VisnsPackages\Models\SmsCampaignRecipient;
use Visnsstudio\VisnsPackages\Models\SmsMessage;
use Visnsstudio\VisnsPackages\Models\SmsOptOut;
use Visnsstudio\VisnsPackages\Models\SmsThread;
use Visnsstudio\VisnsPackages\Services\Sms\SmsBulkPacing;
use Visnsstudio\VisnsPackages\Services\Sms\SmsOptOuts;
use Visnsstudio\VisnsPackages\Support\PhoneNumber;

/**
 * The wire shape of a thread and a message.
 *
 * One class rather than a serialiser per caller, because the same two shapes go
 * out of the HTTP endpoints AND over the broadcast: a front end that renders a
 * thread row from `GET /threads` and then has to render a different one from a
 * `sms.received` push is a front end with two renderers and one of them
 * permanently slightly wrong.
 *
 * `unread_count` is the one field that cannot be in the broadcast: it is per
 * user, and a broadcast goes to everybody on the line. Pass a user for the HTTP
 * payloads; the events pass none and the key comes back null, which the front
 * end reads as "recount it yourself" (it knows whether the thread is open).
 */
class SmsPayload
{
    /**
     * @param  bool|null  $optedOut  Whether this number has asked not to be
     *                               texted. Null means "work it out", which
     *                               costs one query - right for one thread, and
     *                               wrong for a list of fifty, so the list
     *                               endpoints batch the answer
     *                               (Services\Sms\SmsOptOuts::optedOutAmong)
     *                               and pass it in. A parameter rather than a
     *                               memo on a support class, deliberately: a
     *                               static cache would outlive the request under
     *                               Octane and go on answering yesterday's
     *                               question.
     * @return array<string, mixed>
     */
    public static function thread(SmsThread $thread, $user = null, ?bool $optedOut = null): array
    {
        return [
            'id' => $thread->id,
            'line_id' => $thread->line_id,
            'external_number' => $thread->external_number,
            'display_number' => $thread->display_number,
            'client' => $thread->client_id === null ? null : [
                'id' => (int) $thread->client_id,
                'name' => $thread->client_name,
            ],
            'contact_name' => $thread->contact_name,
            // Whether there is a handset at the other end. False for a sender
            // ID (`Apple`, `ANZ`, a short code): those threads receive and can
            // never answer. Decided here, on the server, so the compose box and
            // the endpoint that would refuse the send cannot disagree - and
            // sent on every thread, because a missing key would read to an
            // older front end exactly like `false`.
            'can_reply' => ! PhoneNumber::isSenderId($thread->external_number),
            // Has this number texted STOP? On every thread, for the same reason
            // `can_reply` is: a key that appeared on some rows and not others
            // would read as false wherever it was missing.
            //
            // It is a LABEL, not a gate. An opt-out stops bulk; a staff member
            // answering somebody who has written in is a conversation, and
            // refusing that would be a worse failure than the one opting out
            // protects against. The screen says so and the Send button still
            // works.
            'opted_out' => $optedOut ?? self::optedOut($thread),
            'last_message' => $thread->last_message_at === null ? null : [
                'body' => $thread->last_message_preview,
                'direction' => $thread->last_direction,
                'status' => $thread->last_message_status,
                'at' => $thread->last_message_at?->toIso8601String(),
            ],
            'unread_count' => $user === null ? null : $thread->unreadCountFor($user),
            'archived_at' => $thread->archived_at?->toIso8601String(),
            'updated_at' => $thread->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function message(SmsMessage $message): array
    {
        return [
            'id' => $message->id,
            'thread_id' => $message->thread_id,
            'direction' => $message->direction,
            'body' => $message->body,
            'status' => $message->status,
            'error' => $message->error,
            'user' => self::messageSender($message),
            'attachments' => is_array($message->attachments) ? $message->attachments : [],
            'created_at' => $message->created_at?->toIso8601String(),
            'sent_at' => $message->sent_at?->toIso8601String(),
            'delivered_at' => $message->delivered_at?->toIso8601String(),
            'received_at' => $message->received_at?->toIso8601String(),
        ];
    }

    /**
     * The wire shape of a bulk campaign.
     *
     * `counts` and `progress` are what the list screen draws, and both come off
     * the denormalised counters rather than the recipients table - twenty
     * campaigns on a page would otherwise be twenty grouped queries over
     * hundreds of thousands of rows. The sender reconciles those counters at the
     * end of every run (SmsCampaign::syncCounts), which is what makes reading
     * them here honest.
     *
     * @param  \Visnsstudio\VisnsPackages\Services\Sms\SmsBulkPacing|null  $pacing
     *         Pass one shared instance when serialising a LIST. The pacing
     *         object memoises each line's daily count for its own lifetime, so
     *         one instance across twenty campaigns is one COUNT per line rather
     *         than twenty; a caller serialising a single campaign passes none
     *         and gets a fresh instance, which is the answer it wants.
     * @return array<string, mixed>
     */
    public static function campaign(SmsCampaign $campaign, ?SmsBulkPacing $pacing = null): array
    {
        $counts = $campaign->counts();
        $pacing = $pacing ?? app(SmsBulkPacing::class);

        $minutes = $pacing->minutesRemaining($campaign, $counts['pending']);

        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'status' => $campaign->status,
            'line' => $campaign->line === null ? null : [
                'id' => $campaign->line->id,
                'label' => $campaign->line->label,
                'display_number' => $campaign->line->display_number,
            ],
            // The template as it was typed, WITHOUT the footer, and the footer
            // as config had it when the campaign was created. Kept apart so the
            // screen can show somebody their own words back, and snapshotted so
            // a config change cannot rewrite what was actually sent.
            'body' => $campaign->body,
            'footer' => $campaign->footer,
            'user' => self::campaignCreator($campaign),
            // Who built it, as words, whatever kind of actor that was - a
            // member of staff (`user`) or a person signed in to a client portal,
            // who is not a row in `users` and is named by `created_by_name`
            // alone (4.19.0). Null only when neither was recorded.
            'user_name' => $campaign->user !== null
                ? self::displayName($campaign->user)
                : (self::filled($campaign->created_by_name ?? null)),
            'counts' => $counts,
            'progress' => self::progress($counts),
            'last_error' => $campaign->last_error,
            'started_at' => $campaign->started_at?->toIso8601String(),
            'completed_at' => $campaign->completed_at?->toIso8601String(),
            'created_at' => $campaign->created_at?->toIso8601String(),
            // When it was asked to start (4.24.0), and the same time ready to
            // print: `schedule` is null exactly when `scheduled_at` is. Left in
            // place once the sender has started it, as the record of what was
            // asked for - read `status` to know whether it is still waiting.
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
            'schedule' => SmsCampaignSchedule::describe($campaign->scheduled_at),
            // Kept, and kept meaning exactly what it always did, because a
            // front end is already reading it. What changed is that it now
            // knows about the interval and the daily allowance, so a campaign
            // that will take five days no longer claims twenty minutes.
            'estimated_minutes_remaining' => $minutes,
            // The same number in the two other forms a screen wants: a sentence
            // it can print without doing arithmetic of its own, and a time it
            // can put a clock against. Both null exactly when the minutes are.
            'eta' => [
                'minutes' => $minutes,
                'label' => $pacing->etaLabel($minutes),
                'at' => $minutes === null ? null : now()->addMinutes($minutes)->toIso8601String(),
            ],
            // Why this campaign is not sending AT THIS INSTANT, or null. Always
            // present, because a missing key reads to a front end exactly like
            // a null and the two must not be told apart by accident.
            'waiting' => $pacing->waitingFor($campaign),
            // Quiet hours (4.34.0): the sentence while a sending campaign is
            // held by them, else null. Beside `waiting` rather than inside it
            // because the two answer different questions - the line versus
            // the clock - and either can be true without the other.
            'waiting_label' => $campaign->status === SmsCampaign::STATUS_SENDING && SmsQuietHours::isQuiet(now())
                ? SmsQuietHours::waitingSentence(now())
                : null,
        ];
    }

    /**
     * The wire shape of one recipient.
     *
     * `message_id` and `thread_id` are plain ids and not links: what a screen
     * does with them is its business, and the thread they name is an ordinary
     * conversation reachable through the ordinary endpoints.
     *
     * @param  array<string, bool>  $flags  `replied` / `opted_out` (4.34.0),
     *         worked out for a whole page at once by SmsCampaignResults and
     *         appended as given; a caller with none passes none.
     * @return array<string, mixed>
     */
    public static function campaignRecipient(SmsCampaignRecipient $recipient, array $flags = []): array
    {
        return [
            'id' => $recipient->id,
            'name' => $recipient->name,
            'number' => $recipient->number,
            'display_number' => $recipient->display_number,
            'status' => $recipient->status,
            'error' => $recipient->error,
            'retries' => (int) $recipient->retries,
            'sent_at' => $recipient->sent_at?->toIso8601String(),
            'message_id' => $recipient->message_id === null ? null : (int) $recipient->message_id,
            'thread_id' => $recipient->thread_id === null ? null : (int) $recipient->thread_id,
        ] + $flags;
    }

    /**
     * The wire shape of one opt-out.
     *
     * @return array<string, mixed>
     */
    public static function optOut(SmsOptOut $optOut): array
    {
        return [
            'id' => $optOut->id,
            'number' => $optOut->number,
            'display_number' => $optOut->display_number,
            'source' => $optOut->source,
            'line_id' => $optOut->line_id === null ? null : (int) $optOut->line_id,
            'note' => $optOut->note,
            'user' => $optOut->user === null ? null : [
                'id' => $optOut->user->id,
                'name' => self::displayName($optOut->user),
            ],
            'created_at' => $optOut->created_at?->toIso8601String(),
        ];
    }

    /**
     * Percent done, as an integer.
     *
     * FLOORED, and it never reads 100 until it really is: a bar sitting at 100%
     * while the last few messages go out is how somebody concludes a campaign
     * has hung. Rounding would do exactly that on any list over 200.
     *
     * @param  array{total: int, pending: int, sent: int, failed: int, skipped: int}  $counts
     */
    private static function progress(array $counts): int
    {
        if ($counts['total'] <= 0) {
            return 0;
        }

        $done = $counts['sent'] + $counts['failed'] + $counts['skipped'];

        if ($done >= $counts['total']) {
            return 100;
        }

        return min(99, (int) floor($done * 100 / $counts['total']));
    }

    /**
     * The unbatched answer to "has this number opted out", for the callers that
     * are serialising exactly one thread.
     */
    private static function optedOut(SmsThread $thread): bool
    {
        if (PhoneNumber::isSenderId($thread->external_number)) {
            // No handset, so nothing to unsubscribe. Answered without a query,
            // which also keeps the broadcast path free of one.
            return false;
        }

        return app(SmsOptOuts::class)->isOptedOut((string) $thread->external_number);
    }

    /**
     * A message's `user` block.
     *
     * Staff exactly as before: `{id, name}` from the `users` relation. A message
     * sent by somebody who is not a user (a person signed in to a client
     * portal) gets `{id: null, name: <sent_by_name>}`, so the thread still says
     * who wrote it; with neither it is null, as an inbound message always is.
     * The same shape campaignCreator() gives a campaign.
     *
     * @return array{id: mixed, name: ?string}|null
     */
    private static function messageSender(SmsMessage $message): ?array
    {
        if ($message->user !== null) {
            return [
                'id' => $message->user->id,
                'name' => self::displayName($message->user),
            ];
        }

        $name = self::filled($message->sent_by_name ?? null);

        return $name === null ? null : ['id' => null, 'name' => $name];
    }

    /**
     * The campaign's `user` block.
     *
     * Staff exactly as before. A campaign created by somebody who is not a
     * user gets `{id: null, name: <created_by_name>}`, because the campaign
     * screen reads `user.name` for its "created by" line and a portal
     * campaign would otherwise say nothing at all about who sent it.
     *
     * @return array{id: mixed, name: string}|null
     */
    private static function campaignCreator(SmsCampaign $campaign): ?array
    {
        if ($campaign->user !== null) {
            return [
                'id' => $campaign->user->id,
                'name' => self::displayName($campaign->user),
            ];
        }

        $name = self::filled($campaign->created_by_name ?? null);

        return $name === null ? null : ['id' => null, 'name' => $name];
    }

    private static function filled($value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? $value : null;
    }

    /**
     * Applications disagree about where a user's display name lives; take
     * whichever of the usual shapes this one has. Same rule as the vault's.
     */
    public static function displayName($user): ?string
    {
        if ($user === null) {
            return null;
        }

        $name = trim((string) ($user->name ?? ''));

        if ($name !== '') {
            return $name;
        }

        $name = trim(
            trim((string) ($user->firstname ?? '')) . ' '
            . trim((string) ($user->surname ?? ''))
        );

        return $name !== '' ? $name : null;
    }
}
