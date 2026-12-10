<?php

namespace Visnsstudio\VisnsPackages\Tests\Platform\Messaging;

use Illuminate\Support\Facades\Artisan;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Models\SmsSystemMessage;
use Visnsstudio\VisnsPackages\Services\Sms\SmsBulkPacing;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLinePool;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLineUsage;

/**
 * The pool (4.33.0): which lines may send in a role, how much each may send
 * today, and which one the next text goes out on.
 */
class MessagingLinePoolTest extends MessagingTestCase
{
    private const CLIENT = 7;

    private function pool(): SmsLinePool
    {
        return app(SmsLinePool::class);
    }

    private function poolLine(array $pool = ['pool_codes' => true], array $attributes = []): SmsLine
    {
        static $seq = 0;
        $seq++;

        $line = $this->line([], array_merge([
            'phone_number' => '+6189375260' . ($seq % 10),
            'zoom_user_id' => 'zoom-user-' . $seq,
        ], $attributes));

        return $this->pool()->configure($line, $pool);
    }

    private function ids($lines): array
    {
        return collect($lines)->map(fn (SmsLine $line) => (int) $line->id)->values()->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Members and eligibility
    |--------------------------------------------------------------------------
    */

    public function test_members_are_the_owners_active_flagged_lines(): void
    {
        $codes = $this->poolLine(['pool_codes' => true]);
        $bulk = $this->poolLine(['pool_bulk' => true]);
        $both = $this->poolLine(['pool_codes' => true, 'pool_bulk' => true]);
        $inactive = $this->poolLine(['pool_codes' => true], ['active' => false]);
        $deleted = $this->poolLine(['pool_codes' => true]);
        $deleted->delete();
        $this->line();

        $this->assertSame([$codes->id, $both->id], $this->ids($this->pool()->members(SmsLinePool::ROLE_CODES, null)));
        $this->assertSame([$bulk->id, $both->id], $this->ids($this->pool()->members(SmsLinePool::ROLE_BULK, null)));
        $this->assertTrue($this->pool()->hasMembers(SmsLinePool::ROLE_CODES, null));
        $this->assertSame([], $this->ids($this->pool()->members('nonsense', null)));
    }

    public function test_on_zoom_a_member_needs_its_zoom_user(): void
    {
        $withUser = $this->poolLine();
        $without = $this->poolLine(['pool_codes' => true], ['zoom_user_id' => null]);

        // The dev transport sends from anything.
        $this->app['config']->set('visns-packages.messaging.transport', 'log');
        $this->assertSame([$withUser->id, $without->id], $this->ids($this->pool()->members(SmsLinePool::ROLE_CODES, null)));

        $this->app['config']->set('visns-packages.messaging.transport', 'zoom');
        $this->assertSame([$withUser->id], $this->ids($this->pool()->members(SmsLinePool::ROLE_CODES, null)));
    }

    public function test_a_clients_pool_and_the_houses_never_meet(): void
    {
        $house = $this->poolLine();
        $client = $this->poolLine(['pool_codes' => true], ['client_id' => self::CLIENT]);

        $this->assertSame([$house->id], $this->ids($this->pool()->eligible(SmsLinePool::ROLE_CODES, null)));
        $this->assertSame([$client->id], $this->ids($this->pool()->eligible(SmsLinePool::ROLE_CODES, self::CLIENT)));

        $this->assertSame($house->id, $this->pool()->pick(SmsLinePool::ROLE_CODES, null, '+61412345678')?->id);
        $this->assertSame($client->id, $this->pool()->pick(SmsLinePool::ROLE_CODES, self::CLIENT, '+61412345678')?->id);

        // The house's line at its cap does not send the house's codes from the
        // client's number.
        SmsLineUsage::record($house->id, 900);
        $this->assertNull($this->pool()->pick(SmsLinePool::ROLE_CODES, null, '+61412345678'));
        $this->assertNull($this->pool()->pick(SmsLinePool::ROLE_CODES, 99, '+61412345678'));
    }

    public function test_eligible_drops_capped_and_cooling_lines_and_orders_by_usage(): void
    {
        $a = $this->poolLine();
        $b = $this->poolLine();
        $c = $this->poolLine(['pool_codes' => true, 'daily_cap' => 5]);
        $d = $this->poolLine();

        SmsLineUsage::record($a->id, 3);
        SmsLineUsage::record($b->id, 1);
        SmsLineUsage::record($c->id, 5); // at its own cap
        app(SmsBulkPacing::class)->cool($d->id, 60);

        $this->assertSame([$b->id, $a->id], $this->ids($this->pool()->eligible(SmsLinePool::ROLE_CODES, null)));
        $this->assertSame([$a->id], $this->ids($this->pool()->eligible(SmsLinePool::ROLE_CODES, null, [$b->id])));

        // A tie is broken by id.
        SmsLineUsage::record($b->id, 2);
        $this->assertSame([$a->id, $b->id], $this->ids($this->pool()->eligible(SmsLinePool::ROLE_CODES, null)));
    }

    public function test_cap_for_leaves_the_codes_reserve_only_for_bulk_on_a_shared_line(): void
    {
        $this->app['config']->set('visns-packages.messaging.pool.daily_cap', 900);
        $this->app['config']->set('visns-packages.messaging.pool.codes_reserve', 300);

        $shared = $this->poolLine(['pool_codes' => true, 'pool_bulk' => true]);
        $bulkOnly = $this->poolLine(['pool_bulk' => true]);
        $own = $this->poolLine(['pool_codes' => true, 'pool_bulk' => true, 'daily_cap' => 200]);

        $this->assertSame(900, $this->pool()->capFor($shared, SmsLinePool::ROLE_CODES));
        $this->assertSame(600, $this->pool()->capFor($shared, SmsLinePool::ROLE_BULK));
        $this->assertSame(900, $this->pool()->capFor($bulkOnly, SmsLinePool::ROLE_BULK));
        $this->assertSame(200, $this->pool()->capFor($own, SmsLinePool::ROLE_CODES));
        $this->assertSame(0, $this->pool()->capFor($own, SmsLinePool::ROLE_BULK));
    }

    /*
    |--------------------------------------------------------------------------
    | Picking
    |--------------------------------------------------------------------------
    */

    public function test_pick_keeps_the_pool_level(): void
    {
        $lines = [$this->poolLine(), $this->poolLine(), $this->poolLine()];

        for ($i = 0; $i < 31; $i++) {
            $picked = $this->pool()->pick(SmsLinePool::ROLE_CODES, null, '+6141234' . str_pad((string) $i, 4, '0', STR_PAD_LEFT));
            SmsLineUsage::record($picked->id);
        }

        $counts = SmsLineUsage::todayFor($this->ids($lines));

        $this->assertSame(31, array_sum($counts));
        $this->assertLessThanOrEqual(1, max($counts) - min($counts));
    }

    public function test_a_persons_codes_stick_to_their_last_number_within_the_margin(): void
    {
        $this->app['config']->set('visns-packages.messaging.pool.sticky_margin', 5);

        $a = $this->poolLine();
        $b = $this->poolLine();

        SmsSystemMessage::create([
            'line_id' => $b->id,
            'purpose' => 'two_factor',
            'to_number' => '+61412345678',
            'status' => SmsSystemMessage::STATUS_SENT,
        ]);

        // B is ahead by 5: within the margin, so the person stays on B.
        SmsLineUsage::record($b->id, 5);
        $this->assertSame($b->id, $this->pool()->pick(SmsLinePool::ROLE_CODES, null, '+61412345678')?->id);

        // Somebody else gets the least used.
        $this->assertSame($a->id, $this->pool()->pick(SmsLinePool::ROLE_CODES, null, '+61499999999')?->id);

        // One more and B yields.
        SmsLineUsage::record($b->id);
        $this->assertSame($a->id, $this->pool()->pick(SmsLinePool::ROLE_CODES, null, '+61412345678')?->id);

        // Campaigns never stick.
        $this->pool()->configure($a, ['pool_bulk' => true]);
        $this->pool()->configure($b, ['pool_bulk' => true]);
        SmsLineUsage::record($a->id, 7); // a 7, b 6
        $this->assertSame($b->id, $this->pool()->pick(SmsLinePool::ROLE_BULK, null, '+61412345678')?->id);
    }

    public function test_a_failed_last_code_does_not_make_its_number_sticky(): void
    {
        $this->app['config']->set('visns-packages.messaging.pool.sticky_margin', 50);

        $a = $this->poolLine();
        $b = $this->poolLine();

        SmsSystemMessage::create([
            'line_id' => $b->id,
            'purpose' => 'two_factor',
            'to_number' => '+61412345678',
            'status' => SmsSystemMessage::STATUS_FAILED,
        ]);
        SmsLineUsage::record($b->id, 1);

        $this->assertSame($a->id, $this->pool()->pick(SmsLinePool::ROLE_CODES, null, '+61412345678')?->id);
    }

    /*
    |--------------------------------------------------------------------------
    | configure() is the one writer
    |--------------------------------------------------------------------------
    */

    public function test_the_pool_columns_cannot_be_mass_assigned(): void
    {
        $line = SmsLine::create([
            'label' => 'Front desk',
            'phone_number' => '+61893752611',
            'active' => true,
            'pool_codes' => true,
            'pool_bulk' => true,
            'daily_cap' => 5,
        ]);

        $line->refresh();

        $this->assertFalse($line->pool_codes);
        $this->assertFalse($line->pool_bulk);
        $this->assertNull($line->daily_cap);

        $line->update(['pool_codes' => true, 'label' => 'Renamed']);
        $line->refresh();

        $this->assertSame('Renamed', $line->label);
        $this->assertFalse($line->pool_codes);
    }

    public function test_the_settings_screen_cannot_put_a_line_in_a_pool(): void
    {
        $line = $this->line();

        $this->actingAs($this->admin())
            ->putJson(self::BASE . '/settings/lines/' . $line->id, [
                'label' => 'Reception',
                'pool_codes' => true,
                'pool_bulk' => true,
                'daily_cap' => 5,
            ])
            ->assertOk();

        $line->refresh();

        $this->assertSame('Reception', $line->label);
        $this->assertFalse($line->pool_codes);
        $this->assertFalse($line->pool_bulk);
        $this->assertNull($line->daily_cap);
    }

    public function test_configure_writes_only_the_pool_columns_and_checks_the_cap(): void
    {
        $line = $this->line();

        $this->pool()->configure($line, ['pool_codes' => true, 'daily_cap' => '600']);
        $line->refresh();
        $this->assertTrue($line->pool_codes);
        $this->assertSame(600, $line->daily_cap);

        $this->pool()->configure($line, ['daily_cap' => null]);
        $this->assertNull($line->fresh()->daily_cap);

        foreach ([['label' => 'x'], ['daily_cap' => 0], ['daily_cap' => 100001], ['daily_cap' => 'lots']] as $bad) {
            try {
                $this->pool()->configure($line, $bad);
                $this->fail('Expected configure() to refuse ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->assertSame($line->label, $line->fresh()->label);
    }

    /*
    |--------------------------------------------------------------------------
    | sms:pool
    |--------------------------------------------------------------------------
    */

    public function test_sms_pool_adds_lists_and_removes(): void
    {
        $line = $this->line([], ['phone_number' => '+61893752621', 'label' => 'Codes one']);

        // Dry run: says, writes nothing.
        $this->assertSame(0, Artisan::call('sms:pool', ['action' => 'add', 'number' => '08 9375 2621', '--codes' => true, '--cap' => '500', '--dry-run' => true]));
        $this->assertStringContainsString('Would set +61893752621', Artisan::output());
        $this->assertFalse($line->fresh()->pool_codes);

        $this->assertSame(0, Artisan::call('sms:pool', ['action' => 'add', 'number' => '08 9375 2621', '--codes' => true, '--bulk' => true, '--cap' => '500']));
        $line->refresh();
        $this->assertTrue($line->pool_codes);
        $this->assertTrue($line->pool_bulk);
        $this->assertSame(500, $line->daily_cap);

        SmsLineUsage::record($line->id, 7);

        $this->assertSame(0, Artisan::call('sms:pool'));
        $list = Artisan::output();
        $this->assertMatchesRegularExpression('/\+61893752621\s*\|\s*Codes one\s*\|\s*House\s*\|\s*yes\s*\|\s*yes\s*\|\s*500\s*\|\s*200\s*\|\s*7\s*\|/', $list);

        // Remove from one pool, then from both.
        $this->assertSame(0, Artisan::call('sms:pool', ['action' => 'remove', 'number' => '+61893752621', '--bulk' => true]));
        $line->refresh();
        $this->assertTrue($line->pool_codes);
        $this->assertFalse($line->pool_bulk);

        $this->assertSame(0, Artisan::call('sms:pool', ['action' => 'remove', 'number' => '+61893752621']));
        $line->refresh();
        $this->assertFalse($line->pool_codes);
        $this->assertFalse($line->pool_bulk);

        Artisan::call('sms:pool');
        $this->assertStringContainsString('No line is in a pool.', Artisan::output());
    }

    public function test_sms_pool_refuses_an_unknown_number_a_missing_role_and_a_bad_cap(): void
    {
        $line = $this->line([], ['phone_number' => '+61893752631']);

        $this->assertSame(1, Artisan::call('sms:pool', ['action' => 'add', 'number' => '+61400000000', '--codes' => true]));
        $this->assertStringContainsString('No line has the number', Artisan::output());

        $this->assertSame(1, Artisan::call('sms:pool', ['action' => 'add', 'number' => '+61893752631']));
        $this->assertStringContainsString('Choose the pool', Artisan::output());

        $this->assertSame(1, Artisan::call('sms:pool', ['action' => 'add', 'number' => '+61893752631', '--codes' => true, '--cap' => '0']));

        $this->assertSame(1, Artisan::call('sms:pool', ['action' => 'shuffle']));

        $this->assertFalse($line->fresh()->pool_codes);
    }
}
