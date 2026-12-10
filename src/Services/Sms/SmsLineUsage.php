<?php

namespace Visnsstudio\VisnsPackages\Services\Sms;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Visnsstudio\VisnsPackages\Support\ModuleConfig;
use Visnsstudio\VisnsPackages\Support\SchemaColumns;

/**
 * How many texts each line has sent today (4.33.0).
 *
 * Zoom caps every Zoom Phone user at about a thousand texts a day and does not
 * say how close a user is; the first sign is a refusal. So the module counts
 * for itself, one row per line per day, and SmsLinePool reads the count to keep
 * the numbers in a pool level and to stop offering one that is near its cap.
 *
 * Counted where Zoom is known to have ACCEPTED a send (ZoomSmsClient::sendSms),
 * where the dev transports pretend to, and for a text somebody sent from the
 * Zoom app (SmsWebhookHandler) - that one never passed through here but used up
 * the same user's allowance. A refused send is not counted: it did not use the
 * allowance, and counting it would retire a number for a problem it does not
 * have.
 *
 * "Today" is the date in the application's timezone, the one the person
 * reading the numbers lives in; a pool that rolled over at UTC midnight would
 * level itself at ten in the morning in Perth.
 *
 * NOTHING here throws. The counter rides the send path, and a counter that
 * cannot be written is a number that is slightly less balanced, not a login
 * code that does not arrive. Until the 4.33.0 migration has run the table is
 * absent, `record()` does nothing and the readers answer 0.
 */
final class SmsLineUsage
{
    /**
     * Add `$count` to this line's count for today.
     *
     * An UPDATE first, because after the first send of the day the row exists
     * and the increment is one statement the database makes atomic. When it
     * touches nothing the row is inserted; a second sender that inserted in
     * between trips the unique key, and the update is simply run again. Plain
     * statements both MySQL and SQLite understand, rather than an upsert whose
     * spelling differs between them.
     */
    public static function record(int $lineId, int $count = 1): void
    {
        if ($lineId <= 0 || $count < 1 || ! self::available()) {
            return;
        }

        try {
            $day = self::day();

            if (self::increment($lineId, $day, $count) > 0) {
                return;
            }

            try {
                $now = Carbon::now();

                DB::table(self::table())->insert([
                    'line_id' => $lineId,
                    'day' => $day,
                    'sent' => $count,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (QueryException $e) {
                // Somebody else made today's row first.
                self::increment($lineId, $day, $count);
            }
        } catch (\Throwable $e) {
            Log::warning('sms.usage could not be recorded', [
                'line_id' => $lineId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** This line's count for today. 0 when nothing was sent or nothing can be read. */
    public static function today(int $lineId): int
    {
        return self::todayFor([$lineId])[$lineId] ?? 0;
    }

    /**
     * Today's count for each line, in one query.
     *
     * @param  array<int, int>  $lineIds
     * @return array<int, int>  line id => count, 0 for a line with no row
     */
    public static function todayFor(array $lineIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $lineIds),
            static fn (int $id): bool => $id > 0
        )));

        $counts = array_fill_keys($ids, 0);

        if ($ids === [] || ! self::available()) {
            return $counts;
        }

        try {
            $rows = DB::table(self::table())
                ->whereIn('line_id', $ids)
                ->where('day', self::day())
                ->pluck('sent', 'line_id');

            foreach ($rows as $lineId => $sent) {
                $counts[(int) $lineId] = (int) $sent;
            }
        } catch (\Throwable $e) {
            Log::warning('sms.usage could not be read', ['error' => $e->getMessage()]);
        }

        return $counts;
    }

    /** Today, as the `day` column holds it. */
    public static function day(): string
    {
        $zone = (string) (config('app.timezone') ?: 'UTC');

        try {
            return Carbon::now($zone)->toDateString();
        } catch (\Throwable $e) {
            return Carbon::now('UTC')->toDateString();
        }
    }

    public static function table(): string
    {
        return (string) ModuleConfig::get('messaging.tables.line_usage', 'sms_line_usage');
    }

    private static function available(): bool
    {
        return SchemaColumns::hasTable(self::table());
    }

    private static function increment(int $lineId, string $day, int $count): int
    {
        return DB::table(self::table())
            ->where('line_id', $lineId)
            ->where('day', $day)
            ->update([
                // An int, so nothing user-supplied is in the raw expression.
                'sent' => DB::raw('sent + ' . (int) $count),
                'updated_at' => Carbon::now(),
            ]);
    }
}
