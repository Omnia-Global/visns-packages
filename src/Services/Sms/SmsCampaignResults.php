<?php

namespace Visnsstudio\VisnsPackages\Services\Sms;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Visnsstudio\VisnsPackages\Models\SmsCampaign;
use Visnsstudio\VisnsPackages\Models\SmsCampaignRecipient;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Models\SmsMessage;
use Visnsstudio\VisnsPackages\Models\SmsOptOut;
use Visnsstudio\VisnsPackages\Support\ModuleConfig;
use Visnsstudio\VisnsPackages\Support\SchemaColumns;
use Visnsstudio\VisnsPackages\Support\SmsCampaignSchedule;

/**
 * What a campaign achieved (4.34.0): the results card, the two flags on each
 * recipient row and the CSV export, from ONE definition of each fact.
 *
 * **Replied** = a recipient who was sent the text and wrote back on the same
 * conversation (the thread the send went into, so the number that sent it)
 * after their own send and within `messaging.campaigns.reply_window_days`. A
 * text from them on another of the practice's numbers is a different
 * conversation and is not counted; nor is one from before the send, which was
 * an answer to something else.
 *
 * **Opted out** = a recipient who was sent the text and whose number is on the
 * campaign owner's opt-out register with an entry made after their send. An
 * opt-out from before the send is the reason somebody was skipped, not
 * something this campaign caused.
 *
 * Both are EXISTS subqueries counted in SQL - one query per fact per campaign,
 * or per page of rows - because a campaign of five hundred costing five hundred
 * queries is how a results card makes a list feel broken. The window is added
 * to each recipient's own send time in SQL, in the dialect of the connection.
 */
class SmsCampaignResults
{
    /** The order and the words of the results card. */
    private const LABELS = [
        'sent' => 'Sent',
        'failed' => 'Failed',
        'skipped' => 'Skipped',
        'replied' => 'Replied',
        'opted_out' => 'Opted out',
    ];

    /**
     * The `results` list and `results_note` for show().
     *
     * Sent, failed and skipped are the campaign's reconciled counters (the
     * sender syncs them at the end of every run), the same numbers the progress
     * bar reads; the last two are counted here.
     *
     * @return array{results: array<int, array{key: string, label: string, value: int, value_label: string}>, results_note: string}
     */
    public function summary(SmsCampaign $campaign): array
    {
        $counts = $campaign->counts();

        $values = [
            'sent' => $counts['sent'],
            'failed' => $counts['failed'],
            'skipped' => $counts['skipped'],
            'replied' => (int) $this->repliedQuery($campaign)->count(),
            'opted_out' => (int) $this->optedOutQuery($campaign)->count(),
        ];

        $results = [];

        foreach (self::LABELS as $key => $label) {
            $results[] = [
                'key' => $key,
                'label' => $label,
                'value' => $values[$key],
                'value_label' => number_format($values[$key]),
            ];
        }

        return [
            'results' => $results,
            'results_note' => $this->note(),
        ];
    }

    /**
     * The two flags for a set of recipient ids: two queries, whatever the
     * size of the set.
     *
     * @param  array<int, int>  $ids
     * @return array{replied: array<int, true>, opted_out: array<int, true>}
     */
    public function flagsFor(SmsCampaign $campaign, array $ids): array
    {
        if ($ids === []) {
            return ['replied' => [], 'opted_out' => []];
        }

        $table = (new SmsCampaignRecipient())->getTable();

        $pluck = fn (Builder $query) => $query
            ->whereIn($table . '.id', $ids)
            ->pluck($table . '.id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();

        return [
            'replied' => $pluck($this->repliedQuery($campaign)),
            'opted_out' => $pluck($this->optedOutQuery($campaign)),
        ];
    }

    /** The reply window in days, at least one. */
    public function replyWindowDays(): int
    {
        $days = (int) ModuleConfig::get('messaging.campaigns.reply_window_days', 7);

        return $days > 0 ? $days : 7;
    }

    /** "Replied counts texts back within 7 days; replies stay in the inbox." */
    public function note(): string
    {
        $days = $this->replyWindowDays();

        return sprintf(
            'Replied counts texts back within %d %s; replies stay in the inbox.',
            $days,
            $days === 1 ? 'day' : 'days'
        );
    }

    /**
     * Stream the recipients as CSV rows to `$out` (an open handle), in id
     * order, a chunk at a time so a big campaign never sits in memory whole.
     * Returns the number of recipient rows written.
     *
     * Two passes: the first reads only the merge data to learn the union of
     * merge field names (the header has to come first), the second writes.
     *
     * @param  resource  $out
     */
    public function writeCsv(SmsCampaign $campaign, $out): int
    {
        $keys = [];

        $campaign->recipients()->select(['id', 'extra'])
            ->chunkById(500, function ($chunk) use (&$keys): void {
                foreach ($chunk as $recipient) {
                    foreach ((array) ($recipient->extra ?? []) as $key => $value) {
                        if (is_scalar($value) || $value === null) {
                            $keys[(string) $key] = true;
                        }
                    }
                }
            });

        $keys = array_keys($keys);
        sort($keys, SORT_NATURAL | SORT_FLAG_CASE);

        $this->put($out, array_merge(
            ['Name', 'Number', 'Status', 'Sent at', 'Error', 'Replied', 'Opted out'],
            array_map(fn ($key) => $this->cell((string) $key), $keys)
        ));

        $rows = 0;
        $zone = SmsCampaignSchedule::timezone();

        $campaign->recipients()
            ->chunkById(500, function ($chunk) use ($campaign, $out, $keys, $zone, &$rows): void {
                $flags = $this->flagsFor($campaign, $chunk->pluck('id')->map(fn ($id) => (int) $id)->all());

                foreach ($chunk as $recipient) {
                    $extra = (array) ($recipient->extra ?? []);
                    $id = (int) $recipient->id;

                    $row = [
                        $this->cell((string) ($recipient->name ?? '')),
                        // Our own E.164, as stored: validated on the way in, it
                        // cannot carry a formula, and quoting its "+" would
                        // make it read as text with an apostrophe in front.
                        (string) $recipient->number,
                        ucfirst((string) $recipient->status),
                        $recipient->sent_at?->copy()->setTimezone($zone)->format('Y-m-d H:i') ?? '',
                        $this->cell((string) ($recipient->error ?? '')),
                        isset($flags['replied'][$id]) ? 'Yes' : 'No',
                        isset($flags['opted_out'][$id]) ? 'Yes' : 'No',
                    ];

                    foreach ($keys as $key) {
                        $value = $extra[$key] ?? '';
                        $row[] = $this->cell(is_scalar($value) ? (string) $value : '');
                    }

                    $this->put($out, $row);
                    $rows++;
                }
            });

        return $rows;
    }

    /* ---------------------------------------------------------------------
     | Internals
     | ------------------------------------------------------------------- */

    /**
     * The campaign's sent recipients who wrote back in the window.
     */
    private function repliedQuery(SmsCampaign $campaign): Builder
    {
        $recipients = (new SmsCampaignRecipient())->getTable();
        $messages = (new SmsMessage())->getTable();

        $sentAt = $this->wrap($recipients . '.sent_at');
        $until = $this->plusDays($sentAt, $this->replyWindowDays());
        // When it arrived: the provider's time where the webhook gave one,
        // else when we stored it.
        $received = sprintf(
            'COALESCE(%s, %s)',
            $this->wrap($messages . '.received_at'),
            $this->wrap($messages . '.created_at')
        );

        return $this->sentQuery($campaign)
            ->whereNotNull($recipients . '.thread_id')
            ->whereExists(function ($query) use ($messages, $recipients, $received, $sentAt, $until): void {
                $query->selectRaw('1')
                    ->from($messages)
                    ->whereColumn($messages . '.thread_id', $recipients . '.thread_id')
                    ->where($messages . '.direction', SmsMessage::DIRECTION_IN)
                    ->whereRaw($received . ' > ' . $sentAt)
                    ->whereRaw($received . ' <= ' . $until);
            });
    }

    /**
     * The campaign's sent recipients who opted out (in the owner's register)
     * after their send.
     */
    private function optedOutQuery(SmsCampaign $campaign): Builder
    {
        $recipients = (new SmsCampaignRecipient())->getTable();
        $optOuts = (new SmsOptOut())->getTable();
        $owner = $this->ownerOf($campaign);
        $scoped = SchemaColumns::has($optOuts, 'client_id');

        if (! $scoped && $owner !== 0) {
            // Before 4.19.0's migration there is only the house's register.
            return $this->sentQuery($campaign)->whereRaw('1 = 0');
        }

        $sentAt = $this->wrap($recipients . '.sent_at');
        $created = $this->wrap($optOuts . '.created_at');

        return $this->sentQuery($campaign)
            ->whereExists(function ($query) use ($optOuts, $recipients, $owner, $scoped, $created, $sentAt): void {
                $query->selectRaw('1')
                    ->from($optOuts)
                    ->whereColumn($optOuts . '.number', $recipients . '.number')
                    ->when($scoped, fn ($q) => $q->where($optOuts . '.client_id', $owner))
                    ->whereRaw($created . ' > ' . $sentAt);
            });
    }

    private function sentQuery(SmsCampaign $campaign): Builder
    {
        $recipients = (new SmsCampaignRecipient())->getTable();

        return SmsCampaignRecipient::query()
            ->where($recipients . '.campaign_id', $campaign->id)
            ->where($recipients . '.status', SmsCampaignRecipient::STATUS_SENT)
            ->whereNotNull($recipients . '.sent_at');
    }

    /**
     * Whose register: the client who owns the campaign's line (a deleted line
     * still answers), 0 for the house - the scope the sender itself checks.
     */
    private function ownerOf(SmsCampaign $campaign): int
    {
        $clientId = SchemaColumns::has((new SmsLine())->getTable(), 'client_id')
            ? SmsLine::withTrashed()->whereKey($campaign->line_id)->value('client_id')
            : null;

        return (int) ($clientId ?? 0);
    }

    /**
     * `$column + N days` in the connection's own dialect. N is an integer the
     * code computed, never input, so it is written into the SQL directly.
     */
    private function plusDays(string $column, int $days): string
    {
        $days = max(1, $days);

        return match (DB::connection((new SmsCampaignRecipient())->getConnectionName())->getDriverName()) {
            'sqlite' => sprintf("datetime(%s, '+%d days')", $column, $days),
            'pgsql' => sprintf("(%s + INTERVAL '%d days')", $column, $days),
            'sqlsrv' => sprintf('DATEADD(day, %d, %s)', $days, $column),
            default => sprintf('DATE_ADD(%s, INTERVAL %d DAY)', $column, $days),
        };
    }

    private function wrap(string $column): string
    {
        return DB::connection((new SmsCampaignRecipient())->getConnectionName())
            ->getQueryGrammar()
            ->wrap($column);
    }

    /**
     * Guard a cell against spreadsheet formula injection: anything a
     * spreadsheet would evaluate gets a leading apostrophe, which Excel and
     * Sheets read as "this is text". Names and merge data are whatever a
     * spreadsheet somebody imported said, so they are exactly where a
     * `=HYPERLINK(...)` would arrive from.
     */
    private function cell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * @param  resource  $out
     * @param  array<int, string>  $row
     */
    private function put($out, array $row): void
    {
        fputcsv($out, $row, ',', '"', '');
    }
}
