<?php

namespace Visnsstudio\VisnsPackages\Services\Sms;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Visnsstudio\VisnsPackages\Models\SmsCampaign;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Models\SmsMessage;
use Visnsstudio\VisnsPackages\Models\SmsThread;
use Visnsstudio\VisnsPackages\Support\ModuleConfig;
use Visnsstudio\VisnsPackages\Support\PhoneNumber;

/**
 * Which number a campaign's next text goes out on (4.33.0).
 *
 * A campaign whose own line is a member of its owner's BULK pool
 * (SmsLinePool::ROLE_BULK; owner = the line's client, null = the house) is a
 * ROTATING campaign: its texts go out across every member of that pool, so no
 * one Zoom user reaches its daily cap while another sits idle. A campaign on
 * any other line sends from its own line exactly as it always has - nothing in
 * here is asked about it beyond "do you rotate?".
 *
 * Two rules decide the number:
 *
 *  - **A conversation keeps its number.** Somebody who has already had a text
 *    from one of the pool's numbers, or has written to one, hears from that
 *    number again and from no other: a reply to a stranger's number is a reply
 *    nobody is watching for. While that number cannot send, they WAIT.
 *  - **Everybody else gets the least used available number** - not cooling,
 *    under its bulk cap for today, with campaign allowance left today, and not
 *    set aside in this run.
 *
 * This is the ONE reading of both rules: SmsCampaignSender chooses with it, and
 * SmsBulkPacing::waitingFor() / minutesRemaining() describe a rotating
 * campaign with it. It holds the pacing instance it was built with, so the
 * allowance it reads is the one the caller's run has been counting down.
 */
class SmsCampaignRotation
{
    public function __construct(
        private SmsLinePool $pool,
        private SmsBulkPacing $pacing
    ) {
    }

    /**
     * The bulk pool this campaign rotates across, or null when it does not
     * rotate (its line is not a member of its owner's bulk pool, or the pool
     * columns are not migrated yet).
     *
     * @return Collection<int, SmsLine>|null
     */
    public function poolFor(SmsCampaign $campaign): ?Collection
    {
        $line = $campaign->line;

        if ($line === null) {
            return null;
        }

        $members = $this->pool->members(SmsLinePool::ROLE_BULK, self::owner($line));

        if (! $members->contains(static fn (SmsLine $member): bool => (int) $member->id === (int) $line->id)) {
            return null;
        }

        return $members;
    }

    public function rotates(SmsCampaign $campaign): bool
    {
        return $this->poolFor($campaign) !== null;
    }

    /**
     * The pool members that may send a campaign text right now, least used
     * first (today's `sms_line_usage`, ties by id): SmsLinePool::eligible()
     * for the bulk role - not cooling, under the bulk cap - less any line with
     * no campaign allowance left today.
     *
     * @param  array<int, int>  $excludeLineIds  Lines set aside in this run.
     * @return Collection<int, SmsLine>
     */
    public function available(?int $owner, array $excludeLineIds = []): Collection
    {
        return $this->pool->eligible(SmsLinePool::ROLE_BULK, $owner, $excludeLineIds)
            ->filter(fn (SmsLine $line): bool => $this->pacing->remainingToday((int) $line->id) > 0)
            ->values();
    }

    /** Whether this one line could send a campaign text right now. */
    public function canSend(SmsLine $line, array $excludeLineIds = []): bool
    {
        return $this->available(self::owner($line), $excludeLineIds)
            ->contains(static fn (SmsLine $member): bool => (int) $member->id === (int) $line->id);
    }

    /**
     * The pool line this number already has a conversation with, or null.
     *
     * Established = a thread on one of these lines, with this number, holding
     * at least one inbound message or one outbound message that actually left
     * (sent or delivered). A thread of failed or not-connected attempts only is
     * not a conversation: nobody received anything from that number. With
     * several, the one with the most recent such message.
     *
     * One query. The number is normalised exactly as SmsService::sendToNumber
     * normalises it before SmsThread::findOrCreateFor() stores it.
     *
     * @param  array<int, int>  $lineIds
     */
    public function establishedLineId(string $number, array $lineIds): ?int
    {
        $lineIds = array_values(array_filter(array_map('intval', $lineIds), static fn (int $id): bool => $id > 0));

        $e164 = self::e164($number);

        if ($e164 === null || $lineIds === []) {
            return null;
        }

        $threads = (new SmsThread())->getTable();
        $messages = (new SmsMessage())->getTable();

        $established = static function ($q) use ($threads, $messages): void {
            $q->where(function ($q) use ($messages): void {
                $q->where($messages . '.direction', SmsMessage::DIRECTION_IN)
                    ->orWhere(function ($q) use ($messages): void {
                        $q->where($messages . '.direction', SmsMessage::DIRECTION_OUT)
                            ->whereIn($messages . '.status', [SmsMessage::STATUS_SENT, SmsMessage::STATUS_DELIVERED]);
                    });
            })->whereColumn($messages . '.thread_id', $threads . '.id');
        };

        try {
            $lineId = SmsThread::query()
                ->whereIn($threads . '.line_id', $lineIds)
                ->where($threads . '.external_number', $e164)
                ->whereExists(function ($q) use ($messages, $established): void {
                    $q->selectRaw('1')->from($messages);
                    $established($q);
                })
                ->orderByDesc(
                    SmsMessage::query()
                        ->selectRaw('MAX(' . $messages . '.id)')
                        ->where(function ($q) use ($established): void {
                            $established($q);
                        })
                )
                ->orderByDesc($threads . '.id')
                ->value($threads . '.line_id');
        } catch (\Throwable $e) {
            // An unreadable history is not a reason to send from a number the
            // person does not know - but it is not a reason to stop everybody
            // either. Logged, and treated as no conversation.
            Log::warning('sms.campaign conversation lookup failed', ['error' => get_class($e)]);

            return null;
        }

        return $lineId !== null ? (int) $lineId : null;
    }

    /**
     * Campaign texts the pool can still send today: per member, the smaller of
     * its campaign allowance and what is left of its bulk cap.
     *
     * @param  Collection<int, SmsLine>  $members
     */
    public function remainingToday(Collection $members): int
    {
        $usage = SmsLineUsage::todayFor($members->map(fn (SmsLine $line) => (int) $line->id)->all());

        $total = 0;

        foreach ($members as $line) {
            $capLeft = max(0, $this->pool->capFor($line, SmsLinePool::ROLE_BULK) - ($usage[(int) $line->id] ?? 0));
            $total += min($capLeft, $this->pacing->remainingToday((int) $line->id));
        }

        return $total;
    }

    /**
     * What the pool can send in a whole fresh day: per member, the smaller of
     * `per_day` (0 = unlimited) and its bulk cap.
     *
     * @param  Collection<int, SmsLine>  $members
     */
    public function perDay(Collection $members): int
    {
        $perDay = $this->pacing->perDay();
        $total = 0;

        foreach ($members as $line) {
            $cap = $this->pool->capFor($line, SmsLinePool::ROLE_BULK);
            $total += $perDay === 0 ? $cap : min($perDay, $cap);
        }

        return $total;
    }

    /**
     * When the first pool line frees up, for a pool with none available: the
     * earliest end of a cooldown on a line that would otherwise be able to send
     * (under its cap, allowance left), else null - which means "after
     * midnight".
     *
     * @param  Collection<int, SmsLine>  $members
     */
    public function firstCooldownEnd(Collection $members): ?Carbon
    {
        $usage = SmsLineUsage::todayFor($members->map(fn (SmsLine $line) => (int) $line->id)->all());

        $first = null;

        foreach ($members as $line) {
            $until = $this->pacing->cooldownUntil((int) $line->id);

            if ($until === null) {
                continue;
            }

            if (($usage[(int) $line->id] ?? 0) >= $this->pool->capFor($line, SmsLinePool::ROLE_BULK)) {
                continue;
            }

            if ($this->pacing->remainingToday((int) $line->id) <= 0) {
                continue;
            }

            if ($first === null || $until->lt($first)) {
                $first = $until;
            }
        }

        return $first;
    }

    /** The pool owner a line belongs to: null = the house. */
    public static function owner(SmsLine $line): ?int
    {
        return $line->client_id !== null ? (int) $line->client_id : null;
    }

    /** The number as sendToNumber would store it, or null if it is not one. */
    public static function e164(string $number): ?string
    {
        return PhoneNumber::toE164(
            $number,
            (string) ModuleConfig::get('messaging.default_country', 'AU')
        );
    }
}
