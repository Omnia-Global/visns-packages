<?php

namespace Visnsstudio\VisnsPackages\Tests\Platform\Messaging;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Visnsstudio\VisnsPackages\Models\SmsCampaign;
use Visnsstudio\VisnsPackages\Models\SmsCampaignRecipient;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Models\SmsMessage;
use Visnsstudio\VisnsPackages\Models\SmsThread;
use Visnsstudio\VisnsPackages\Services\Sms\SmsBulkPacing;
use Visnsstudio\VisnsPackages\Services\Sms\SmsCampaignRenderer;
use Visnsstudio\VisnsPackages\Services\Sms\SmsCampaignSender;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLinePool;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLineUsage;
use Visnsstudio\VisnsPackages\Services\Sms\SmsOptOuts;
use Visnsstudio\VisnsPackages\Services\Sms\SmsService;
use Visnsstudio\VisnsPackages\Services\Zoom\ZoomSmsClient;
use Visnsstudio\VisnsPackages\Tests\Fixtures\Messaging\FakeZoomSmsClient;

/**
 * A campaign rotating across its owner's bulk pool (4.33.0).
 *
 * Most of these run on the log transport, which counts every send in
 * `sms_line_usage` exactly as an accepted Zoom send is counted, so the
 * levelling can be watched. The 429 and not-connected cases need answers per
 * number and run on the fake Zoom client, which does not count usage - every
 * number there is level, and the tie goes to the lowest id.
 */
class MessagingCampaignRotationTest extends MessagingTestCase
{
    private const CLIENT = 7;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        $app['config']->set('visns-packages.messaging.bulk.enabled', true);
        $app['config']->set('visns-packages.messaging.bulk.send_interval_ms', 0);
        $app['config']->set('visns-packages.messaging.bulk.per_day', 100);
        $app['config']->set('visns-packages.messaging.transport', 'log');
    }

    protected function setUp(): void
    {
        parent::setUp();

        FakeZoomSmsClient::reset();
    }

    private function useZoom(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'zoom');
        $this->app->instance(ZoomSmsClient::class, new FakeZoomSmsClient());
    }

    private function sender(): SmsCampaignSender
    {
        return new RotationSender(
            app(SmsService::class),
            app(SmsOptOuts::class),
            app(SmsCampaignRenderer::class),
            app(SmsBulkPacing::class)
        );
    }

    private function pacing(): SmsBulkPacing
    {
        return app(SmsBulkPacing::class);
    }

    /** A line in its owner's bulk pool (or not, with `$pool` = []). */
    private function poolLine(?int $clientId = null, array $pool = ['pool_bulk' => true]): SmsLine
    {
        static $seq = 0;
        $seq++;

        $line = $this->line([], [
            'phone_number' => '+618937' . str_pad((string) (60000 + $seq), 5, '0', STR_PAD_LEFT),
            'zoom_user_id' => 'zoom-bulk-' . $seq,
            'client_id' => $clientId,
        ]);

        return $pool === [] ? $line : app(SmsLinePool::class)->configure($line, $pool);
    }

    /**
     * A campaign already sending, built directly: the rotation does not care
     * how it was made, and a client's campaign is not made on the staff API.
     *
     * @param  int|array<int, string>  $people  A count, or the numbers.
     */
    private function campaign(SmsLine $line, $people, string $offset = '0'): SmsCampaign
    {
        $campaign = SmsCampaign::create([
            'line_id' => $line->id,
            'user_id' => $this->admin()->id,
            'name' => 'Rotation ' . $offset,
            'body' => 'Hi {first_name}, your review is due.',
            'status' => SmsCampaign::STATUS_SENDING,
            'started_at' => now(),
        ]);

        $numbers = is_array($people) ? $people : $this->numbers($people, $offset);

        foreach ($numbers as $i => $number) {
            $campaign->recipients()->create([
                'name' => 'Person ' . $i,
                'number' => $number,
                'status' => SmsCampaignRecipient::STATUS_PENDING,
            ]);
        }

        $campaign->forceFill(['total' => count($numbers)])->save();

        return $campaign;
    }

    /** @return array<int, string> */
    private function numbers(int $count, string $offset = '0'): array
    {
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows[] = '+614' . $offset . str_pad((string) $i, 7, '0', STR_PAD_LEFT);
        }

        return $rows;
    }

    /** The line a recipient was sent from, read off their thread. */
    private function sentFrom(SmsCampaignRecipient $recipient): ?int
    {
        $recipient->refresh();

        if ($recipient->thread_id === null) {
            return null;
        }

        return (int) SmsThread::query()->whereKey($recipient->thread_id)->value('line_id');
    }

    /** @return array<int, int> line id => recipients sent from it */
    private function perLine(SmsCampaign $campaign): array
    {
        $out = [];

        foreach ($campaign->recipients()->orderBy('id')->get() as $recipient) {
            $line = $this->sentFrom($recipient);

            if ($line !== null) {
                $out[$line] = ($out[$line] ?? 0) + 1;
            }
        }

        ksort($out);

        return $out;
    }

    private function recipientFor(SmsCampaign $campaign, string $number): SmsCampaignRecipient
    {
        return $campaign->recipients()->where('number', $number)->firstOrFail();
    }

    /** A thread with one message of the given kind, as history. */
    private function history(SmsLine $line, string $number, string $direction, string $status): SmsThread
    {
        $thread = $this->thread($line, $number);

        SmsMessage::create([
            'thread_id' => $thread->id,
            'direction' => $direction,
            'body' => 'Earlier',
            'status' => $status,
        ]);

        return $thread;
    }

    private function response429(int $retryAfter = 120): array
    {
        return [
            'success' => false,
            'http_code' => 429,
            'data' => ['message' => 'Too many requests'],
            'headers' => ['Retry-After' => [(string) $retryAfter]],
        ];
    }

    private function notConnected(): array
    {
        return [
            'success' => false,
            'http_code' => 0,
            'not_connected' => true,
            'data' => ['message' => 'Not connected.'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Rule 0: a line outside the pool sends as it always did
    |--------------------------------------------------------------------------
    */

    public function test_a_campaign_on_a_line_outside_the_pool_sends_only_from_its_own_line(): void
    {
        $own = $this->poolLine(null, []);
        $this->poolLine();
        $this->poolLine();

        $campaign = $this->campaign($own, 4);

        $this->assertSame(4, $this->sender()->run(10)['sent']);
        $this->assertSame([(int) $own->id => 4], $this->perLine($campaign));
    }

    public function test_a_line_flagged_codes_only_does_not_rotate(): void
    {
        $own = $this->poolLine(null, ['pool_codes' => true]);
        $this->poolLine();

        $campaign = $this->campaign($own, 3);

        $this->sender()->run(10);

        $this->assertSame([(int) $own->id => 3], $this->perLine($campaign));
    }

    /*
    |--------------------------------------------------------------------------
    | Rule 3: the least used number
    |--------------------------------------------------------------------------
    */

    public function test_nine_people_on_three_numbers_go_out_three_each(): void
    {
        $a = $this->poolLine();
        $b = $this->poolLine();
        $c = $this->poolLine();

        $campaign = $this->campaign($a, 9);

        $counts = $this->sender()->run(20);

        $this->assertSame(9, $counts['sent']);
        $this->assertSame([(int) $a->id => 3, (int) $b->id => 3, (int) $c->id => 3], $this->perLine($campaign));
        $this->assertSame(
            [(int) $a->id => 3, (int) $b->id => 3, (int) $c->id => 3],
            SmsLineUsage::todayFor([$a->id, $b->id, $c->id])
        );

        // Each recipient's thread is on the line the message went out on.
        foreach ($campaign->recipients()->get() as $recipient) {
            $message = SmsMessage::query()->findOrFail($recipient->message_id);

            $this->assertSame((int) $recipient->thread_id, (int) $message->thread_id);
        }

        $this->assertSame(SmsCampaign::STATUS_COMPLETED, $campaign->fresh()->status);
    }

    public function test_an_uneven_start_lets_the_others_catch_up_first(): void
    {
        $a = $this->poolLine();
        $b = $this->poolLine();
        $c = $this->poolLine();

        SmsLineUsage::record($a->id, 5);

        $campaign = $this->campaign($a, 9);

        $this->sender()->run(20);

        // B and C climb to A's five before A sends anything: nine texts end
        // B 5, C 4, and nothing from A.
        $this->assertSame([(int) $b->id => 5, (int) $c->id => 4], $this->perLine($campaign));
    }

    /*
    |--------------------------------------------------------------------------
    | Rule 2: a conversation keeps its number
    |--------------------------------------------------------------------------
    */

    public function test_an_established_conversation_keeps_its_number(): void
    {
        $a = $this->poolLine();
        $b = $this->poolLine();
        $c = $this->poolLine();

        // B is far the most used.
        SmsLineUsage::record($b->id, 10);

        $talking = '+61410000001';   // had a text from B
        $failedOnly = '+61410000002'; // B tried and failed: not a conversation
        $wroteIn = '+61410000003';   // wrote to C, never answered

        $this->history($b, $talking, SmsMessage::DIRECTION_OUT, SmsMessage::STATUS_SENT);
        $this->history($b, $failedOnly, SmsMessage::DIRECTION_OUT, SmsMessage::STATUS_FAILED);
        $this->history($c, $wroteIn, SmsMessage::DIRECTION_IN, SmsMessage::STATUS_RECEIVED);

        $campaign = $this->campaign($a, [$talking, $failedOnly, $wroteIn]);

        $this->assertSame(3, $this->sender()->run(10)['sent']);

        $this->assertSame((int) $b->id, $this->sentFrom($this->recipientFor($campaign, $talking)));
        $this->assertSame((int) $a->id, $this->sentFrom($this->recipientFor($campaign, $failedOnly)));
        $this->assertSame((int) $c->id, $this->sentFrom($this->recipientFor($campaign, $wroteIn)));
    }

    public function test_the_most_recent_conversation_wins_when_there_are_two(): void
    {
        $a = $this->poolLine();
        $b = $this->poolLine();

        $number = '+61410000009';

        $this->history($b, $number, SmsMessage::DIRECTION_OUT, SmsMessage::STATUS_SENT);
        $this->history($a, $number, SmsMessage::DIRECTION_IN, SmsMessage::STATUS_RECEIVED);

        SmsLineUsage::record($a->id, 50);

        $campaign = $this->campaign($b, [$number]);

        $this->sender()->run(10);

        $this->assertSame((int) $a->id, $this->sentFrom($this->recipientFor($campaign, $number)));
    }

    public function test_a_recipient_whose_number_is_cooling_waits_while_the_others_go(): void
    {
        Log::spy();

        $a = $this->poolLine();
        $b = $this->poolLine();
        $c = $this->poolLine();

        $tied = '+61410000001';
        $this->history($b, $tied, SmsMessage::DIRECTION_OUT, SmsMessage::STATUS_DELIVERED);

        $this->pacing()->cool((int) $b->id, 120);

        $campaign = $this->campaign($a, [$tied, '+61410000002', '+61410000003', '+61410000004']);

        $counts = $this->sender()->run(10);

        $this->assertSame(3, $counts['sent']);
        $this->assertSame(1, $counts['retry_wait']);

        $waiting = $this->recipientFor($campaign, $tied);
        $this->assertSame(SmsCampaignRecipient::STATUS_PENDING, $waiting->status);
        $this->assertSame(0, (int) $waiting->retries);
        $this->assertNull($waiting->error);
        $this->assertSame(SmsCampaign::STATUS_SENDING, $campaign->fresh()->status);

        // Nobody else waits on B: the three went out on A and C.
        $this->assertArrayNotHasKey((int) $b->id, $this->perLine($campaign));

        // Not the campaign waiting - other numbers are free.
        $this->assertNull($this->pacing()->waitingFor($campaign->fresh()));

        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context = []) => $message === 'sms.campaign recipients waiting for their number'
            && ($context['campaign_id'] ?? null) === $campaign->id
            && ($context['count'] ?? null) === 1)->once();

        // A run before the cooldown ends still leaves them alone.
        $this->sender()->run(10);
        $this->assertSame(0, (int) $waiting->fresh()->retries);

        // After it, B sends them.
        $this->travel(3)->minutes();

        $this->assertSame(1, $this->sender()->run(10)['sent']);
        $this->assertSame((int) $b->id, $this->sentFrom($waiting));
        $this->assertSame(SmsCampaign::STATUS_COMPLETED, $campaign->fresh()->status);

        $this->travelBack();
    }

    /*
    |--------------------------------------------------------------------------
    | Rule 3: caps and the allowance
    |--------------------------------------------------------------------------
    */

    public function test_a_number_at_its_bulk_cap_is_passed_over(): void
    {
        $this->app['config']->set('visns-packages.messaging.pool.daily_cap', 10);
        $this->app['config']->set('visns-packages.messaging.pool.codes_reserve', 8);

        // A: its own cap of 2, reached.
        $a = $this->poolLine(null, ['pool_bulk' => true, 'daily_cap' => 2]);
        // B: shares codes, so its bulk cap is 10 - 8 = 2, reached.
        $b = $this->poolLine(null, ['pool_bulk' => true, 'pool_codes' => true]);
        $c = $this->poolLine();

        SmsLineUsage::record($a->id, 2);
        SmsLineUsage::record($b->id, 2);

        $campaign = $this->campaign($a, 4);

        $this->assertSame(4, $this->sender()->run(10)['sent']);
        $this->assertSame([(int) $c->id => 4], $this->perLine($campaign));
    }

    public function test_a_number_with_no_allowance_left_is_passed_over_and_a_spent_pool_waits(): void
    {
        $this->app['config']->set('visns-packages.messaging.bulk.per_day', 2);

        $a = $this->poolLine();
        $b = $this->poolLine();

        $campaign = $this->campaign($a, 5);

        $counts = $this->sender()->run(10);

        $this->assertSame(4, $counts['sent']);
        $this->assertSame([(int) $a->id => 2, (int) $b->id => 2], $this->perLine($campaign));
        $this->assertSame(1, $campaign->pendingCount());
        $this->assertSame(SmsCampaign::STATUS_SENDING, $campaign->fresh()->status);

        // The next run sends nothing, and says why.
        $counts = $this->sender()->run(10);

        $this->assertSame(0, $counts['sent']);
        $this->assertSame(1, $counts['retry_wait']);

        $waiting = $this->pacing()->waitingFor($campaign->fresh());

        $this->assertSame('daily_allowance', $waiting['reason']);
        $this->assertSame(Carbon::now()->addDay()->startOfDay()->toIso8601String(), $waiting['until']);
        $this->assertStringContainsString('sending resumes after midnight', $waiting['message']);
        $this->assertSame(SmsCampaign::STATUS_SENDING, $campaign->fresh()->status);
    }

    public function test_a_pool_that_is_all_cooling_names_the_first_cooldown_to_end(): void
    {
        $a = $this->poolLine();
        $b = $this->poolLine();

        $this->pacing()->cool((int) $a->id, 600);
        $soonest = $this->pacing()->cool((int) $b->id, 120);

        $campaign = $this->campaign($a, 2);

        $waiting = $this->pacing()->waitingFor($campaign);

        $this->assertSame('cooldown', $waiting['reason']);
        $this->assertSame($soonest->toIso8601String(), $waiting['until']);

        $this->assertSame(0, $this->sender()->run(10)['sent']);
        $this->assertSame(2, $campaign->pendingCount());
    }

    public function test_the_estimate_reads_the_whole_pools_day(): void
    {
        $this->app['config']->set('visns-packages.messaging.bulk.per_day', 2);

        $a = $this->poolLine();
        $this->poolLine();

        $campaign = $this->campaign($a, 4);

        // Two numbers at two a day is four today: minutes, not days.
        $this->assertSame(1, $this->pacing()->minutesRemaining($campaign, 4));

        // One more than the pool has today waits for midnight.
        $this->assertGreaterThan(1, $this->pacing()->minutesRemaining($campaign, 5));
    }

    /*
    |--------------------------------------------------------------------------
    | Rule 4: the allowance is the sending line's
    |--------------------------------------------------------------------------
    */

    public function test_used_today_counts_by_the_line_that_sent(): void
    {
        $a = $this->poolLine();
        $b = $this->poolLine();
        $c = $this->poolLine();

        $this->campaign($a, 6);

        $this->sender()->run(10);

        $fresh = new SmsBulkPacing();

        $this->assertSame(2, $fresh->usedToday((int) $a->id));
        $this->assertSame(2, $fresh->usedToday((int) $b->id));
        $this->assertSame(2, $fresh->usedToday((int) $c->id));
    }

    public function test_two_campaigns_on_one_pool_share_each_numbers_allowance(): void
    {
        $this->app['config']->set('visns-packages.messaging.bulk.per_day', 2);

        $a = $this->poolLine();
        $b = $this->poolLine();

        $first = $this->campaign($a, 3, '1');
        $second = $this->campaign($b, 3, '2');

        $counts = $this->sender()->run(20);

        $this->assertSame(4, $counts['sent']);
        $this->assertSame(3, (int) $first->fresh()->sent);
        $this->assertSame(1, (int) $second->fresh()->sent);

        $fresh = new SmsBulkPacing();
        $this->assertSame(2, $fresh->usedToday((int) $a->id));
        $this->assertSame(2, $fresh->usedToday((int) $b->id));
    }

    /*
    |--------------------------------------------------------------------------
    | Rule 5: a 429 cools the number that met it
    |--------------------------------------------------------------------------
    */

    public function test_a_429_cools_the_number_it_met_and_the_next_run_uses_another(): void
    {
        $this->useZoom();

        $a = $this->poolLine();
        $b = $this->poolLine();

        // The campaign is on B; A, the lowest id, is chosen first and meets
        // the 429.
        FakeZoomSmsClient::$responsesByLine[(int) $a->id] = $this->response429(120);

        $campaign = $this->campaign($b, 2);

        $counts = $this->sender()->run(10);

        $this->assertSame(0, $counts['sent']);
        $this->assertSame(1, $counts['retry_wait']);
        $this->assertNotNull($this->pacing()->cooldownUntil((int) $a->id));
        $this->assertNull($this->pacing()->cooldownUntil((int) $b->id));

        $first = $campaign->recipients()->orderBy('id')->first();
        $this->assertSame(SmsCampaignRecipient::STATUS_PENDING, $first->status);
        $this->assertSame(1, (int) $first->retries);

        // Next minute: A is cooling, and the person goes out on B. Their
        // thread on A holds only the refused attempt, so it does not tie them.
        FakeZoomSmsClient::$sends = [];

        $this->assertSame(2, $this->sender()->run(10)['sent']);
        $this->assertSame((int) $b->id, $this->sentFrom($first));
        $this->assertSame([(int) $b->id, (int) $b->id], array_column(FakeZoomSmsClient::$sends, 'line_id'));
    }

    /*
    |--------------------------------------------------------------------------
    | Rule 6: a number that is not connected
    |--------------------------------------------------------------------------
    */

    public function test_a_pool_number_that_is_not_connected_is_set_aside_and_the_campaign_goes_on(): void
    {
        $this->useZoom();
        Log::spy();

        $a = $this->poolLine();
        $b = $this->poolLine();

        FakeZoomSmsClient::$responsesByLine[(int) $a->id] = $this->notConnected();

        $campaign = $this->campaign($a, 3);

        $counts = $this->sender()->run(10);

        $this->assertSame(3, $counts['sent']);
        $this->assertSame([(int) $b->id => 3], $this->perLine($campaign));
        $this->assertSame(SmsCampaign::STATUS_COMPLETED, $campaign->fresh()->status);

        // Tried once on A, then never again in the run.
        $this->assertSame(
            [(int) $a->id, (int) $b->id, (int) $b->id, (int) $b->id],
            array_column(FakeZoomSmsClient::$sends, 'line_id')
        );

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => $message === 'sms.campaign pool line not connected'
            && ($context['line_id'] ?? null) === $a->id)->once();
    }

    public function test_a_pool_with_no_number_connected_pauses_with_todays_sentence(): void
    {
        $this->useZoom();

        $a = $this->poolLine();
        $b = $this->poolLine();

        FakeZoomSmsClient::$responsesByLine[(int) $a->id] = $this->notConnected();
        FakeZoomSmsClient::$responsesByLine[(int) $b->id] = $this->notConnected();

        $campaign = $this->campaign($a, 2);

        $counts = $this->sender()->run(10);

        $this->assertSame(0, $counts['sent']);

        $campaign->refresh();
        $this->assertSame(SmsCampaign::STATUS_PAUSED, $campaign->status);
        $this->assertSame(SmsCampaignSender::NOT_CONNECTED, $campaign->last_error);

        foreach ($campaign->recipients()->get() as $recipient) {
            $this->assertSame(SmsCampaignRecipient::STATUS_PENDING, $recipient->status);
            $this->assertSame(0, (int) $recipient->retries);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Owners and opt-outs
    |--------------------------------------------------------------------------
    */

    public function test_a_clients_campaign_and_the_houses_never_share_numbers(): void
    {
        $house1 = $this->poolLine();
        $house2 = $this->poolLine();
        $client1 = $this->poolLine(self::CLIENT);
        $client2 = $this->poolLine(self::CLIENT);

        $house = $this->campaign($house1, 4, '1');
        $client = $this->campaign($client1, 4, '2');

        $this->sender()->run(20);

        $this->assertSame([(int) $house1->id => 2, (int) $house2->id => 2], $this->perLine($house));
        $this->assertSame([(int) $client1->id => 2, (int) $client2->id => 2], $this->perLine($client));
    }

    public function test_an_opted_out_number_is_skipped_whichever_number_it_is_tied_to(): void
    {
        $a = $this->poolLine();
        $b = $this->poolLine();

        $tied = '+61410000001';
        $this->history($b, $tied, SmsMessage::DIRECTION_OUT, SmsMessage::STATUS_SENT);
        $this->pacing()->cool((int) $b->id, 120);

        $plain = '+61410000002';

        app(SmsOptOuts::class)->record($tied, 'manual');
        app(SmsOptOuts::class)->record($plain, 'manual');

        $campaign = $this->campaign($a, [$tied, $plain, '+61410000003']);

        $counts = $this->sender()->run(10);

        $this->assertSame(2, $counts['skipped']);
        $this->assertSame(1, $counts['sent']);
        $this->assertSame(SmsCampaignRecipient::STATUS_SKIPPED, $this->recipientFor($campaign, $tied)->status);
        $this->assertSame(SmsCampaignRecipient::STATUS_SKIPPED, $this->recipientFor($campaign, $plain)->status);
        $this->assertSame(SmsCampaign::STATUS_COMPLETED, $campaign->fresh()->status);
    }

    public function test_the_author_need_not_be_a_member_of_the_number_that_sends(): void
    {
        $author = $this->admin();
        $a = $this->poolLine();
        $b = $this->poolLine();
        $a->users()->attach($author->id, ['notify' => true]);

        $campaign = $this->campaign($a, 2);
        $campaign->forceFill(['user_id' => $author->id])->save();

        $this->assertSame(2, $this->sender()->run(10)['sent']);
        $this->assertSame([(int) $a->id => 1, (int) $b->id => 1], $this->perLine($campaign));
    }
}

/** The sender without its sleep (the interval is 0 here anyway). */
class RotationSender extends SmsCampaignSender
{
    protected function sleepBetweenSends(int $ms): void
    {
    }
}
