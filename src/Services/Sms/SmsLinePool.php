<?php

namespace Visnsstudio\VisnsPackages\Services\Sms;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Models\SmsSystemMessage;
use Visnsstudio\VisnsPackages\Support\ModuleConfig;
use Visnsstudio\VisnsPackages\Support\SchemaColumns;

/**
 * Several numbers sharing the sending (4.33.0).
 *
 * Zoom sends a text only on the token of the Zoom user who holds the number,
 * and caps each user at about a thousand texts a day. One number is therefore
 * one ceiling: a busy morning of login codes, or a campaign, can use a line up
 * by lunchtime and every code after that is refused. A POOL is a set of lines,
 * each on its own Zoom user, that a kind of sending rotates across so that no
 * one of them reaches the cap while another sits idle.
 *
 * Two roles, flagged per line:
 *
 *   codes   login codes and other texts the application sends for itself
 *           (SmsSystemSender)
 *   bulk    campaigns: a campaign whose own line is a member rotates across
 *           its owner's bulk pool (Services\Sms\SmsCampaignRotation, which
 *           reads the cap and the eligibility rule from here)
 *
 * A line may be in both. It then serves campaigns only up to its cap less
 * `messaging.pool.codes_reserve`, so a campaign can never use the headroom a
 * person waiting for a login code needs.
 *
 * Every pool is ONE OWNER's: the house's (client null) or one client's. A
 * client's number never sends the house's codes and the reverse - the same
 * fence SmsLineResolver and ZoomSmsClient keep.
 *
 * `configure()` is the one writer of the three pool columns; SmsLine refuses
 * them through mass assignment.
 */
class SmsLinePool
{
    public const ROLE_CODES = 'codes';

    public const ROLE_BULK = 'bulk';

    /** The flag column for each role. */
    private const FLAGS = [
        self::ROLE_CODES => 'pool_codes',
        self::ROLE_BULK => 'pool_bulk',
    ];

    /** The largest `daily_cap` a line may be given; well past any Zoom cap. */
    public const MAX_CAP = 100000;

    public function __construct(private SmsBulkPacing $pacing)
    {
    }

    /**
     * Every line in this role's pool for this owner: active, not deleted, and
     * - when the real Zoom transport sends - carrying the Zoom user that the
     * send must name. Ordered by id.
     *
     * Empty until the 4.33.0 migration has run.
     *
     * @return Collection<int, SmsLine>
     */
    public function members(string $role, ?int $clientId): Collection
    {
        $flag = self::FLAGS[$role] ?? null;

        if ($flag === null || ! $this->migrated()) {
            return new Collection();
        }

        try {
            $query = SmsLine::query();

            $clientId === null ? $query->house() : $query->forClient($clientId);

            $query->where('active', true)->where($flag, true);

            if ($this->sendsThroughZoom()) {
                // Zoom refuses a send that does not name the number's user, so
                // a line without one cannot be a member however it is flagged.
                $query->whereNotNull('zoom_user_id')->where('zoom_user_id', '!=', '');
            }

            return $query->orderBy('id')->get();
        } catch (\Throwable $e) {
            Log::warning('sms.pool members could not be read', ['error' => $e->getMessage()]);

            return new Collection();
        }
    }

    public function hasMembers(string $role, ?int $clientId): bool
    {
        return $this->members($role, $clientId)->isNotEmpty();
    }

    /**
     * How many texts this line may send today in this role.
     *
     * The line's own `daily_cap`, else `messaging.pool.daily_cap` (900: Zoom's
     * cap is about a thousand, and the last hundred are left for texts sent
     * from the Zoom app itself). A campaign on a line that also sends codes
     * stops `messaging.pool.codes_reserve` short of that.
     */
    public function capFor(SmsLine $line, string $role): int
    {
        $base = $line->daily_cap !== null
            ? (int) $line->daily_cap
            : (int) ModuleConfig::get('messaging.pool.daily_cap', 900);

        if ($role === self::ROLE_BULK && (bool) $line->pool_codes) {
            return max(0, $base - (int) ModuleConfig::get('messaging.pool.codes_reserve', 300));
        }

        return max(0, $base);
    }

    /**
     * The members that may send right now, least used first.
     *
     * Leaves out anything excluded, any line Zoom has asked to slow down (the
     * same per-line cooldown campaigns honour), and any line that has reached
     * its cap for this role. Sorted by today's count, then by id so a tie is
     * always broken the same way.
     *
     * @param  array<int, int>  $excludeLineIds
     * @return Collection<int, SmsLine>
     */
    public function eligible(string $role, ?int $clientId, array $excludeLineIds = []): Collection
    {
        return $this->ranked($role, $clientId, $excludeLineIds)[0];
    }

    /**
     * The line the next text in this role should go out on, or null when no
     * member has room.
     *
     * The least used eligible line - except that a person's login codes stick
     * to the number that sent them their last one while that number is within
     * `messaging.pool.sticky_margin` of the least used. Somebody who has just
     * saved "the code number" in their phone gets the next code from it, and
     * the pool still levels itself: a sticky number that runs ahead by more
     * than the margin is passed over.
     *
     * @param  array<int, int>  $excludeLineIds
     */
    public function pick(string $role, ?int $clientId, string $recipientE164, array $excludeLineIds = []): ?SmsLine
    {
        [$eligible, $usage] = $this->ranked($role, $clientId, $excludeLineIds);

        $least = $eligible->first();

        if ($least === null) {
            return null;
        }

        if ($role !== self::ROLE_CODES || trim($recipientE164) === '') {
            return $least;
        }

        try {
            $lastLineId = SmsSystemMessage::query()
                ->where('to_number', $recipientE164)
                ->where('status', SmsSystemMessage::STATUS_SENT)
                ->orderByDesc('id')
                ->value('line_id');
        } catch (\Throwable $e) {
            $lastLineId = null;
        }

        if ($lastLineId === null) {
            return $least;
        }

        $sticky = $eligible->first(static fn (SmsLine $line): bool => (int) $line->id === (int) $lastLineId);

        if ($sticky === null) {
            return $least;
        }

        $margin = max(0, (int) ModuleConfig::get('messaging.pool.sticky_margin', 25));

        return ($usage[(int) $sticky->id] ?? 0) - ($usage[(int) $least->id] ?? 0) <= $margin
            ? $sticky
            : $least;
    }

    /**
     * The ONE writer of a line's pool columns.
     *
     * Takes `pool_codes`, `pool_bulk` and `daily_cap` and nothing else;
     * `daily_cap` is null (use the default) or a whole number from 1 to
     * MAX_CAP. Anything else is refused with an exception naming it - this is
     * called by an administrator's command or screen, where a loud refusal is
     * the right answer, never by a send.
     *
     * @param  array<string, mixed>  $changes
     */
    public function configure(SmsLine $line, array $changes): SmsLine
    {
        if (! $this->migrated()) {
            throw new \RuntimeException(
                'The SMS lines table has no pool columns; run the visns-packages 4.33.0 migration.'
            );
        }

        $unknown = array_diff(array_keys($changes), SmsLine::POOL_COLUMNS);

        if ($unknown !== []) {
            throw new \InvalidArgumentException('Not a pool setting: ' . implode(', ', $unknown) . '.');
        }

        $write = [];

        foreach (['pool_codes', 'pool_bulk'] as $flag) {
            if (array_key_exists($flag, $changes)) {
                $write[$flag] = (bool) $changes[$flag];
            }
        }

        if (array_key_exists('daily_cap', $changes)) {
            $write['daily_cap'] = self::cap($changes['daily_cap']);
        }

        $line->forceFill($write)->save();

        Log::info('sms.pool line configured', [
            'line_id' => $line->id,
            'pool_codes' => (bool) $line->pool_codes,
            'pool_bulk' => (bool) $line->pool_bulk,
            'daily_cap' => $line->daily_cap,
        ]);

        return $line;
    }

    /**
     * A `daily_cap` as configure() would store it: null, or a whole number
     * from 1 to MAX_CAP. Throws on anything else. Public so a command can
     * refuse a bad value before it prints what it would change.
     *
     * @param  mixed  $value
     */
    public static function cap($value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) trim($value);
        }

        if (! is_int($value) || $value < 1 || $value > self::MAX_CAP) {
            throw new \InvalidArgumentException(
                'A daily cap is a whole number from 1 to ' . self::MAX_CAP . ', or none.'
            );
        }

        return $value;
    }

    /**
     * Eligible members and today's count for each, from one count query.
     *
     * @param  array<int, int>  $excludeLineIds
     * @return array{0: Collection<int, SmsLine>, 1: array<int, int>}
     */
    private function ranked(string $role, ?int $clientId, array $excludeLineIds): array
    {
        $exclude = array_map('intval', $excludeLineIds);

        $members = $this->members($role, $clientId)
            ->reject(static fn (SmsLine $line): bool => in_array((int) $line->id, $exclude, true))
            ->values();

        if ($members->isEmpty()) {
            return [new Collection(), []];
        }

        $usage = SmsLineUsage::todayFor($members->map(fn (SmsLine $line) => (int) $line->id)->all());

        $eligible = $members
            ->reject(fn (SmsLine $line): bool => $this->pacing->cooldownUntil((int) $line->id) !== null)
            ->reject(fn (SmsLine $line): bool => ($usage[(int) $line->id] ?? 0) >= $this->capFor($line, $role))
            ->sort(static fn (SmsLine $a, SmsLine $b): int => [($usage[(int) $a->id] ?? 0), (int) $a->id]
                <=> [($usage[(int) $b->id] ?? 0), (int) $b->id])
            ->values();

        return [$eligible, $usage];
    }

    private function migrated(): bool
    {
        $table = (new SmsLine())->getTable();

        return SchemaColumns::has($table, 'pool_codes')
            && SchemaColumns::has($table, 'pool_bulk')
            && SchemaColumns::has($table, 'daily_cap');
    }

    private function sendsThroughZoom(): bool
    {
        try {
            return app(SmsService::class)->transportName() === 'zoom';
        } catch (\Throwable $e) {
            return false;
        }
    }
}
