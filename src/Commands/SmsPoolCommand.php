<?php

namespace Visnsstudio\VisnsPackages\Commands;

use Illuminate\Console\Command;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Services\Sms\SmsBulkPacing;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLinePool;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLineUsage;
use Visnsstudio\VisnsPackages\Support\SchemaColumns;

/**
 * Which numbers share the sending, and how far each has got today (4.33.0).
 *
 *     php artisan sms:pool                                   list every pool line
 *     php artisan sms:pool add +61893752541 --codes [--cap=600]
 *     php artisan sms:pool add +61893752541 --bulk
 *     php artisan sms:pool remove +61893752541 [--codes] [--bulk]
 *
 * `remove` with neither flag takes the number out of both pools. `--dry-run`
 * says what would change and changes nothing. Every write goes through
 * SmsLinePool::configure(), the one writer of the pool columns.
 */
class SmsPoolCommand extends Command
{
    protected $signature = 'sms:pool
        {action? : add or remove; leave out to list}
        {number? : The line\'s number, in any spelling}
        {--codes : The login-code pool}
        {--bulk : The campaign pool}
        {--cap= : This line\'s own daily cap (add only)}
        {--dry-run : Report what would change and change nothing}';

    protected $description = 'List the SMS line pools, or add or remove a number';

    public function handle(SmsLinePool $pool, SmsBulkPacing $pacing): int
    {
        $table = (new SmsLine())->getTable();

        if (! SchemaColumns::has($table, 'pool_codes')) {
            $this->error('The SMS lines table has no pool columns yet; run the migrations.');

            return self::FAILURE;
        }

        $action = $this->argument('action');

        if ($action === null) {
            return $this->list($pool, $pacing);
        }

        if (! in_array($action, ['add', 'remove'], true)) {
            $this->error('Unknown action "' . $action . '". Use add or remove, or nothing to list.');

            return self::FAILURE;
        }

        $number = trim((string) $this->argument('number'));
        $line = $number !== '' ? SmsLine::findByNumber($number) : null;

        if ($line === null) {
            $this->error($number === '' ? 'Name the line\'s number.' : 'No line has the number ' . $number . '.');

            return self::FAILURE;
        }

        $codes = (bool) $this->option('codes');
        $bulk = (bool) $this->option('bulk');

        if ($action === 'add') {
            if (! $codes && ! $bulk) {
                $this->error('Choose the pool: --codes (login codes), --bulk (campaigns), or both.');

                return self::FAILURE;
            }

            $changes = [];

            if ($codes) {
                $changes['pool_codes'] = true;
            }

            if ($bulk) {
                $changes['pool_bulk'] = true;
            }

            if ($this->option('cap') !== null) {
                try {
                    $changes['daily_cap'] = SmsLinePool::cap((string) $this->option('cap'));
                } catch (\InvalidArgumentException $e) {
                    $this->error($e->getMessage());

                    return self::FAILURE;
                }
            }
        } else {
            // Neither flag: out of both.
            $changes = [];

            if ($codes || ! $bulk) {
                $changes['pool_codes'] = false;
            }

            if ($bulk || ! $codes) {
                $changes['pool_bulk'] = false;
            }
        }

        $this->line(sprintf(
            '%s %s (%s): %s',
            $this->option('dry-run') ? 'Would set' : 'Setting',
            $line->phone_number,
            $line->label,
            $this->describe($changes)
        ));

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $pool->configure($line, $changes);

        $this->info('Done.');

        return self::SUCCESS;
    }

    private function list(SmsLinePool $pool, SmsBulkPacing $pacing): int
    {
        $lines = SmsLine::query()
            ->where(fn ($q) => $q->where('pool_codes', true)->orWhere('pool_bulk', true))
            ->orderBy('client_id')
            ->orderBy('id')
            ->get();

        if ($lines->isEmpty()) {
            $this->info('No line is in a pool.');

            return self::SUCCESS;
        }

        $usage = SmsLineUsage::todayFor($lines->map(fn (SmsLine $line) => (int) $line->id)->all());

        $this->table(
            ['Number', 'Label', 'Owner', 'Codes', 'Campaigns', 'Codes cap', 'Campaigns cap', 'Sent today', 'Cooling until'],
            $lines->map(function (SmsLine $line) use ($pool, $pacing, $usage) {
                $cooling = $pacing->cooldownUntil((int) $line->id);

                return [
                    $line->phone_number,
                    $line->label,
                    $line->isHouse() ? 'House' : 'Client ' . $line->client_id,
                    $line->pool_codes ? 'yes' : 'no',
                    $line->pool_bulk ? 'yes' : 'no',
                    $pool->capFor($line, SmsLinePool::ROLE_CODES),
                    $pool->capFor($line, SmsLinePool::ROLE_BULK),
                    $usage[(int) $line->id] ?? 0,
                    $cooling?->toDateTimeString() ?? '-',
                ];
            })->all()
        );

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function describe(array $changes): string
    {
        $parts = [];

        foreach ($changes as $key => $value) {
            $parts[] = $key . ' = ' . ($value === null ? 'default' : (is_bool($value) ? ($value ? 'yes' : 'no') : $value));
        }

        return implode(', ', $parts);
    }
}
