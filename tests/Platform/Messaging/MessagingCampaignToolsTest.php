<?php

namespace Visnsstudio\VisnsPackages\Tests\Platform\Messaging;

use Carbon\Carbon;
use Illuminate\Support\Facades\Route;
use Visnsstudio\VisnsPackages\Controllers\SmsCampaignController;
use Visnsstudio\VisnsPackages\Models\SmsCampaign;
use Visnsstudio\VisnsPackages\Models\SmsCampaignRecipient;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Models\SmsMessage;
use Visnsstudio\VisnsPackages\Models\SmsOptOut;
use Visnsstudio\VisnsPackages\Models\SmsSystemMessage;
use Visnsstudio\VisnsPackages\Models\SmsThread;
use Visnsstudio\VisnsPackages\Services\Sms\SmsCampaignSender;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLinePool;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLineUsage;
use Visnsstudio\VisnsPackages\Services\Sms\SmsOptOuts;
use Visnsstudio\VisnsPackages\Services\Sms\SmsSystemResult;
use Visnsstudio\VisnsPackages\Services\Sms\SmsSystemSender;
use Visnsstudio\VisnsPackages\Services\Zoom\ZoomSmsClient;
use Visnsstudio\VisnsPackages\Support\SmsQuietHours;
use Visnsstudio\VisnsPackages\Tests\Fixtures\Messaging\ClientCampaignController;
use Visnsstudio\VisnsPackages\Tests\Fixtures\Messaging\FakeZoomSmsClient;

/**
 * 4.34.0's campaign tools: the test send, duplicate, quiet hours, the results
 * card and the CSV export.
 *
 * The clock is pinned at 09:00 on a Monday, inside sending hours, and quiet
 * hours are switched on (the shared harness turns them off) only by the tests
 * about them.
 */
class MessagingCampaignToolsTest extends MessagingTestCase
{
    private const NOW = '2026-11-23 09:00:00';

    private const CLIENT = ClientCampaignController::CLIENT_ID;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        $app['config']->set('visns-packages.messaging.bulk.enabled', true);
        $app['config']->set('visns-packages.messaging.bulk.send_interval_ms', 0);
        $app['config']->set('visns-packages.messaging.bulk.per_day', 0);
        $app['config']->set('visns-packages.messaging.transport', 'log');
    }

    protected function setUp(): void
    {
        parent::setUp();

        FakeZoomSmsClient::reset();

        $this->travelTo(Carbon::parse(self::NOW));

        // How a host mounts the hooks for one client: its own routes, the same
        // `campaigns/{id}/...` shape.
        Route::get('client7/campaigns/{id}', [ClientCampaignController::class, 'show']);
        Route::post('client7/campaigns/{id}/test', [ClientCampaignController::class, 'test']);
        Route::post('client7/campaigns/{id}/duplicate', [ClientCampaignController::class, 'duplicate']);
        Route::get('client7/campaigns/{id}/export', [ClientCampaignController::class, 'export']);
    }

    private function useZoom(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'zoom');
        $this->app->instance(ZoomSmsClient::class, new FakeZoomSmsClient());
    }

    private function quietHours(?array $window = ['start' => '20:00', 'end' => '08:00']): void
    {
        $this->app['config']->set('visns-packages.messaging.campaigns.quiet_hours', $window);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function campaign(array $rows, ?SmsLine $line = null, array $payload = []): SmsCampaign
    {
        $admin = $this->admin();
        $line = $line ?? $this->line([$admin], ['zoom_user_id' => 'zoom-user-1']);

        $this->actingAs($admin)
            ->postJson(self::BASE . '/campaigns', array_merge([
                'line_id' => $line->id,
                'name' => 'Renewals',
                'body' => 'Hi {first_name}, due {renewal_date}.',
                'recipients' => $rows,
            ], $payload))
            ->assertStatus(201);

        return SmsCampaign::query()->orderByDesc('id')->first();
    }

    private function rows(): array
    {
        return [
            ['name' => 'Jane Citizen', 'number' => '0412 345 671', 'extra' => ['renewal_date' => '3 September']],
            ['name' => 'Bob Builder', 'number' => '0412 345 672', 'extra' => ['renewal_date' => '9 September']],
        ];
    }

    private function url(SmsCampaign $campaign, string $action = ''): string
    {
        return self::BASE . '/campaigns/' . $campaign->id . ($action === '' ? '' : '/' . $action);
    }

    private function clientLine(array $attributes = []): SmsLine
    {
        return SmsLine::create(array_merge([
            'label' => 'Acme front desk',
            'phone_number' => '+61893759911',
            'active' => true,
            'client_id' => self::CLIENT,
        ], $attributes));
    }

    private function clientCampaign(SmsLine $line): SmsCampaign
    {
        $campaign = SmsCampaign::create([
            'line_id' => $line->id,
            'name' => 'Acme renewals',
            'body' => 'Hi {first_name}.',
            'footer' => 'Reply STOP to opt out.',
            'status' => SmsCampaign::STATUS_DRAFT,
            'total' => 1,
        ]);

        SmsCampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'name' => 'Cara Client',
            'number' => '+61412345679',
            'status' => SmsCampaignRecipient::STATUS_PENDING,
        ]);

        return $campaign;
    }

    /*
    |--------------------------------------------------------------------------
    | Test send
    |--------------------------------------------------------------------------
    */

    public function test_a_test_renders_the_first_recipient_with_the_footer_from_the_campaign_line_only(): void
    {
        $this->useZoom();

        // A login-code pool on another house number: the test must not use it.
        app(SmsLinePool::class)->configure(
            $this->line([], ['phone_number' => '+61893752600', 'zoom_user_id' => 'zoom-pool']),
            ['pool_codes' => true]
        );

        $campaign = $this->campaign($this->rows());
        $line = $campaign->line;

        $this->postJson($this->url($campaign, 'test'), ['to' => '0499 000 123'])
            ->assertOk()
            ->assertExactJson([
                'ok' => true,
                'message' => 'Test sent to ••• 123 from ' . $line->label . '.',
                'used_recipient' => 'Jane Citizen',
                'used_label' => "Filled in with Jane Citizen's details.",
            ]);

        $this->assertCount(1, FakeZoomSmsClient::$sends);
        $this->assertSame((int) $line->id, FakeZoomSmsClient::$sends[0]['line_id']);
        $this->assertSame($line->phone_number, FakeZoomSmsClient::$sends[0]['from']);
        $this->assertSame('+61499000123', FakeZoomSmsClient::$sends[0]['to']);
        $this->assertSame("Hi Jane, due 3 September.\nReply STOP to opt out.", FakeZoomSmsClient::$sends[0]['body']);

        // The ledger, and nothing else.
        $ledger = SmsSystemMessage::query()->sole();
        $this->assertSame(SmsCampaignController::TEST_PURPOSE, $ledger->purpose);
        $this->assertSame((int) $line->id, (int) $ledger->line_id);
        $this->assertSame(0, SmsThread::query()->count());
        $this->assertSame(0, SmsMessage::query()->count());

        $campaign->refresh();
        $this->assertSame(SmsCampaign::STATUS_DRAFT, $campaign->status);
        $this->assertSame(['total' => 2, 'pending' => 2, 'sent' => 0, 'failed' => 0, 'skipped' => 0], $campaign->counts());
        $this->assertSame(2, $campaign->recipients()->where('status', SmsCampaignRecipient::STATUS_PENDING)->whereNull('sent_at')->count());
    }

    public function test_a_test_counts_against_the_line_like_any_send(): void
    {
        $campaign = $this->campaign($this->rows());

        $this->postJson($this->url($campaign, 'test'), ['to' => '0499 000 123'])->assertJsonPath('ok', true);

        $this->assertSame(1, SmsLineUsage::today((int) $campaign->line_id));
    }

    public function test_a_campaign_with_nobody_on_it_tests_with_blank_merge_fields(): void
    {
        $this->useZoom();

        $line = $this->line([], ['zoom_user_id' => 'zoom-user-2']);
        $campaign = SmsCampaign::create([
            'line_id' => $line->id,
            'name' => 'Empty',
            'body' => 'Hi {first_name}.',
            'footer' => 'Reply STOP to opt out.',
            'status' => SmsCampaign::STATUS_DRAFT,
            'total' => 0,
        ]);

        $this->actingAs($this->admin())
            ->postJson($this->url($campaign, 'test'), ['to' => '0499 000 123'])
            ->assertOk()
            ->assertJsonPath('used_recipient', null)
            ->assertJsonPath('used_label', 'No recipients yet, so merge fields are blank.');

        $this->assertSame("Hi .\nReply STOP to opt out.", FakeZoomSmsClient::$sends[0]['body']);
    }

    public function test_a_bad_or_opted_out_number_is_refused_on_to(): void
    {
        $campaign = $this->campaign($this->rows());

        $this->postJson($this->url($campaign, 'test'), ['to' => 'call me'])
            ->assertStatus(422)
            ->assertJsonPath('errors.to.0', 'That number could not be read. Type a mobile number, like 0412 345 678.');

        $this->postJson($this->url($campaign, 'test'), ['to' => '08 9375 2549'])
            ->assertStatus(422)
            ->assertJsonPath('errors.to.0', 'That is not a mobile number, so it cannot take a text.');

        $this->postJson($this->url($campaign, 'test'), [])->assertStatus(422)->assertJsonValidationErrors('to');

        app(SmsOptOuts::class)->record('+61499000123', SmsOptOut::SOURCE_MANUAL);

        $this->postJson($this->url($campaign, 'test'), ['to' => '0499 000 123'])
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.to.0',
                'That number has opted out of texts from this number, so a test cannot be sent to it.'
            );

        $this->assertSame(0, SmsSystemMessage::query()->count());
    }

    public function test_tests_are_limited_per_person_per_campaign(): void
    {
        $campaign = $this->campaign($this->rows());
        $other = $this->campaign($this->rows());

        for ($i = 0; $i < 5; $i++) {
            $this->postJson($this->url($campaign, 'test'), ['to' => '0499 000 123'])->assertJsonPath('ok', true);
        }

        $this->postJson($this->url($campaign, 'test'), ['to' => '0499 000 123'])
            ->assertStatus(429)
            ->assertJsonPath('message', 'That is 5 tests of this campaign in ten minutes. Try again in 10 minutes.');

        // Another campaign has its own count.
        $this->postJson($this->url($other, 'test'), ['to' => '0499 000 123'])->assertJsonPath('ok', true);

        $this->assertSame(6, SmsSystemMessage::query()->count());
    }

    public function test_a_cancelled_campaign_cannot_be_tested(): void
    {
        $campaign = $this->campaign($this->rows());
        $this->postJson($this->url($campaign, 'cancel'))->assertOk();

        $this->postJson($this->url($campaign, 'test'), ['to' => '0499 000 123'])
            ->assertStatus(409)
            ->assertJsonPath('errors.status.0', 'A cancelled campaign cannot be tested. Duplicate it to build it again.');
    }

    public function test_any_other_status_may_be_tested(): void
    {
        $campaign = $this->campaign($this->rows());
        $this->postJson($this->url($campaign, 'start'))->assertOk();

        $this->postJson($this->url($campaign, 'test'), ['to' => '0499 000 123'])->assertJsonPath('ok', true);

        $this->assertSame(SmsCampaign::STATUS_SENDING, $campaign->fresh()->status);
    }

    public function test_a_failed_test_answers_ok_false_with_a_reason(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'null');

        $campaign = $this->campaign($this->rows());

        $this->postJson($this->url($campaign, 'test'), ['to' => '0499 000 123'])
            ->assertOk()
            ->assertExactJson(['ok' => false, 'reason' => SmsCampaignSender::NOT_CONNECTED]);
    }

    public function test_a_host_tests_its_own_campaign_from_its_own_line_and_never_the_house(): void
    {
        $house = $this->campaign($this->rows());

        $this->postJson('client7/campaigns/' . $house->id . '/test', ['to' => '0499 000 123'])->assertNotFound();

        $line = $this->clientLine();
        $mine = $this->clientCampaign($line);

        $this->postJson('client7/campaigns/' . $mine->id . '/test', ['to' => '0499 000 123'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'Test sent to ••• 123 from Acme front desk.');

        $this->assertSame((int) $line->id, (int) SmsSystemMessage::query()->sole()->line_id);

        // And the house's route cannot reach the client's campaign.
        $this->actingAs($this->admin())
            ->postJson($this->url($mine, 'test'), ['to' => '0499 000 123'])
            ->assertNotFound();
    }

    public function test_the_system_sender_still_refuses_a_client_line_unless_told_otherwise(): void
    {
        $line = $this->clientLine();

        $refused = app(SmsSystemSender::class)->send('0499 000 123', 'Code 1', 'two_factor', ['line' => $line]);

        $this->assertFalse($refused->ok);
        $this->assertSame(SmsSystemResult::OUTCOME_REJECTED, $refused->outcome);
        $this->assertSame(0, SmsSystemMessage::query()->count());

        $sent = app(SmsSystemSender::class)->send('0499 000 123', 'Hello', 'campaign_test', [
            'line' => $line,
            'any_owner' => true,
        ]);

        $this->assertTrue($sent->ok);
        $this->assertSame((int) $line->id, $sent->lineId);
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicate
    |--------------------------------------------------------------------------
    */

    public function test_a_finished_campaign_is_copied_as_a_draft_and_its_list_judged_again(): void
    {
        $campaign = $this->campaign($this->rows());
        $this->postJson($this->url($campaign, 'start'))->assertOk();
        app(SmsCampaignSender::class)->run(30);
        $this->assertSame(SmsCampaign::STATUS_COMPLETED, $campaign->fresh()->status);

        // Bob has opted out since.
        app(SmsOptOuts::class)->record('+61412345672', SmsOptOut::SOURCE_MANUAL);

        $response = $this->postJson($this->url($campaign, 'duplicate'))
            ->assertStatus(201)
            ->assertJsonPath('campaign.status', SmsCampaign::STATUS_DRAFT)
            ->assertJsonPath('campaign.name', 'Renewals (copy)')
            ->assertJsonPath('campaign.line.id', (int) $campaign->line_id)
            ->assertJsonPath('campaign.body', $campaign->body)
            ->assertJsonPath('campaign.counts.total', 1)
            ->assertJsonPath('campaign.counts.sent', 0)
            ->assertJsonPath('campaign.started_at', null)
            ->assertJsonPath('campaign.completed_at', null)
            ->assertJsonPath('campaign.scheduled_at', null)
            ->assertJsonPath('campaign.results.0.key', 'sent')
            ->assertJsonPath('report.accepted', 1)
            ->assertJsonPath('report.opted_out.0.number', '+61412345672');

        $copy = SmsCampaign::query()->findOrFail($response->json('campaign.id'));

        $this->assertNotSame((int) $campaign->id, (int) $copy->id);
        $this->assertNull($copy->last_error);

        $row = $copy->recipients()->sole();
        $this->assertSame('Jane Citizen', $row->name);
        $this->assertSame('+61412345671', $row->number);
        $this->assertSame(['renewal_date' => '3 September'], $row->extra);
        $this->assertSame(SmsCampaignRecipient::STATUS_PENDING, $row->status);
        $this->assertNull($row->sent_at);
        $this->assertNull($row->thread_id);

        // The original is untouched.
        $this->assertSame(2, $campaign->recipients()->where('status', SmsCampaignRecipient::STATUS_SENT)->count());
    }

    public function test_a_long_name_is_trimmed_to_fit_the_copy_marker(): void
    {
        $campaign = $this->campaign($this->rows(), null, ['name' => str_repeat('a', 191)]);

        $name = $this->postJson($this->url($campaign, 'duplicate'))->assertStatus(201)->json('campaign.name');

        $this->assertSame(191, mb_strlen($name));
        $this->assertStringEndsWith('a (copy)', $name);
    }

    public function test_a_line_the_actor_can_no_longer_use_refuses_the_copy(): void
    {
        $campaign = $this->campaign($this->rows());

        $campaign->line->forceFill(['active' => false])->save();

        $this->postJson($this->url($campaign, 'duplicate'))
            ->assertStatus(422)
            ->assertJsonPath('errors.line_id.0', 'That line is not active, so nothing can be sent from it.');

        $campaign->line->delete();

        $this->postJson($this->url($campaign, 'duplicate'))
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.line_id.0',
                'The line this campaign sent from is no longer available, so it cannot be copied.'
            );

        $this->assertSame(1, SmsCampaign::query()->count());
    }

    public function test_another_owner_cannot_copy_a_campaign(): void
    {
        $house = $this->campaign($this->rows());

        $this->postJson('client7/campaigns/' . $house->id . '/duplicate')->assertNotFound();

        $mine = $this->clientCampaign($this->clientLine());

        $this->postJson('client7/campaigns/' . $mine->id . '/duplicate')
            ->assertStatus(201)
            ->assertJsonPath('campaign.name', 'Acme renewals (copy)')
            ->assertJsonPath('campaign.user_name', ClientCampaignController::ACTOR);
    }

    /*
    |--------------------------------------------------------------------------
    | Quiet hours
    |--------------------------------------------------------------------------
    */

    public function test_the_window_rule_crosses_midnight_and_says_when_it_opens(): void
    {
        $this->quietHours();

        $this->assertTrue(SmsQuietHours::enabled());
        $this->assertSame('Quiet hours 20:00 to 08:00', SmsQuietHours::label());

        $this->assertFalse(SmsQuietHours::isQuiet(Carbon::parse('2026-11-23 19:59:59')));
        $this->assertTrue(SmsQuietHours::isQuiet(Carbon::parse('2026-11-23 20:00:00')));
        $this->assertTrue(SmsQuietHours::isQuiet(Carbon::parse('2026-11-24 03:00:00')));
        $this->assertTrue(SmsQuietHours::isQuiet(Carbon::parse('2026-11-24 07:59:00')));
        $this->assertFalse(SmsQuietHours::isQuiet(Carbon::parse('2026-11-24 08:00:00')));

        $this->assertSame('2026-11-24 08:00:00', SmsQuietHours::nextOpen(Carbon::parse('2026-11-23 21:00:00'))->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-24 08:00:00', SmsQuietHours::nextOpen(Carbon::parse('2026-11-24 03:00:00'))->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-24 10:00:00', SmsQuietHours::nextOpen(Carbon::parse('2026-11-24 10:00:00'))->format('Y-m-d H:i:s'));
        $this->assertSame('Quiet hours: sending resumes at 08:00.', SmsQuietHours::waitingSentence(Carbon::parse('2026-11-23 21:00:00')));

        // A window inside one day.
        $this->quietHours(['start' => '12:00', 'end' => '13:00']);
        $this->assertTrue(SmsQuietHours::isQuiet(Carbon::parse('2026-11-23 12:30:00')));
        $this->assertFalse(SmsQuietHours::isQuiet(Carbon::parse('2026-11-23 13:00:00')));
        $this->assertFalse(SmsQuietHours::isQuiet(Carbon::parse('2026-11-23 21:00:00')));
        $this->assertSame('2026-11-23 13:00:00', SmsQuietHours::nextOpen(Carbon::parse('2026-11-23 12:30:00'))->format('Y-m-d H:i:s'));

        // The app's zone is the wall clock.
        $this->app['config']->set('app.timezone', 'Australia/Perth');
        $this->quietHours();
        $this->assertTrue(SmsQuietHours::isQuiet(Carbon::parse('2026-11-23 12:30:00', 'UTC')));
        $this->assertFalse(SmsQuietHours::isQuiet(Carbon::parse('2026-11-23 00:30:00', 'UTC')));
        $this->app['config']->set('app.timezone', 'UTC');
    }

    public function test_the_rule_is_off_when_unset_blank_equal_or_malformed(): void
    {
        foreach ([null, ['start' => '', 'end' => '08:00'], ['start' => '20:00', 'end' => ' '], ['start' => '08:00', 'end' => '08:00'], ['start' => '8pm', 'end' => '08:00']] as $window) {
            $this->quietHours($window);

            $this->assertFalse(SmsQuietHours::enabled());
            $this->assertFalse(SmsQuietHours::isQuiet(Carbon::parse('2026-11-23 23:00:00')));
            $this->assertNull(SmsQuietHours::label());
            $this->assertNull(SmsQuietHours::scheduleProblem(Carbon::parse('2026-11-23 23:00:00')));
        }
    }

    public function test_the_sender_holds_a_sending_campaign_and_resumes_by_itself(): void
    {
        $this->quietHours();
        $this->travelTo(Carbon::parse('2026-11-23 21:00:00'));

        $campaign = $this->campaign($this->rows());

        // Starting now is allowed, and the answer says it waits.
        $this->postJson($this->url($campaign, 'start'))
            ->assertOk()
            ->assertJsonPath('campaign.status', SmsCampaign::STATUS_SENDING)
            ->assertJsonPath('campaign.waiting_label', 'Quiet hours: sending resumes at 08:00.');

        $counts = app(SmsCampaignSender::class)->run(30);

        $this->assertTrue($counts['quiet']);
        $this->assertSame(0, $counts['sent']);
        $campaign->refresh();
        $this->assertSame(SmsCampaign::STATUS_SENDING, $campaign->status);
        $this->assertNull($campaign->last_error);
        $this->assertSame(2, $campaign->recipients()->where('status', SmsCampaignRecipient::STATUS_PENDING)->where('retries', 0)->count());

        $this->getJson(self::BASE . '/campaigns')
            ->assertJsonPath('campaigns.0.waiting_label', 'Quiet hours: sending resumes at 08:00.');

        $this->travelTo(Carbon::parse('2026-11-24 08:00:00'));

        $this->getJson($this->url($campaign))->assertJsonPath('campaign.waiting_label', null);

        $counts = app(SmsCampaignSender::class)->run(30);

        $this->assertFalse($counts['quiet']);
        $this->assertSame(2, $counts['sent']);
        $this->assertSame(SmsCampaign::STATUS_COMPLETED, $campaign->fresh()->status);
    }

    public function test_the_command_says_it_is_quiet(): void
    {
        $this->quietHours();
        $this->travelTo(Carbon::parse('2026-11-23 22:00:00'));

        $this->artisan('sms:send-campaigns')
            ->expectsOutput('Quiet hours; nothing sent. Sending campaigns carry on when the window opens.')
            ->assertSuccessful();
    }

    public function test_a_campaign_scheduled_into_the_window_starts_then_waits_and_is_never_paused_for_it(): void
    {
        $campaign = $this->campaign($this->rows());

        // An old row: scheduled before quiet hours were switched on.
        $campaign->forceFill([
            'status' => SmsCampaign::STATUS_SCHEDULED,
            'scheduled_at' => Carbon::parse('2026-11-23 21:00:00'),
        ])->save();

        $this->quietHours();
        $this->travelTo(Carbon::parse('2026-11-23 21:00:30'));

        $counts = app(SmsCampaignSender::class)->run(30);

        $this->assertTrue($counts['quiet']);
        $this->assertSame(0, $counts['sent']);
        $this->assertSame(SmsCampaign::STATUS_SENDING, $campaign->fresh()->status);

        // Eleven hours later - far past the 60-minute grace - it simply sends.
        $this->travelTo(Carbon::parse('2026-11-24 08:00:00'));

        $this->assertSame(2, app(SmsCampaignSender::class)->run(30)['sent']);

        $campaign->refresh();
        $this->assertSame(SmsCampaign::STATUS_COMPLETED, $campaign->status);
        $this->assertNull($campaign->last_error);
    }

    public function test_a_time_inside_the_window_cannot_be_scheduled(): void
    {
        $this->quietHours();

        $campaign = $this->campaign($this->rows());

        $this->postJson($this->url($campaign, 'start'), ['send_at' => '2026-11-23T21:30'])
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.send_at.0',
                'That time is inside quiet hours (20:00 to 08:00). Pick a time between 08:00 and 20:00.'
            );

        $this->postJson($this->url($campaign, 'start'), ['send_at' => '2026-11-24T07:59'])->assertStatus(422);

        $this->postJson($this->url($campaign, 'start'), ['send_at' => '2026-11-24T08:00'])
            ->assertOk()
            ->assertJsonPath('campaign.status', SmsCampaign::STATUS_SCHEDULED);
    }

    public function test_the_list_settings_carry_the_window(): void
    {
        $this->quietHours();

        $this->actingAs($this->admin())
            ->getJson(self::BASE . '/campaigns')
            ->assertOk()
            ->assertJsonPath('settings.quiet_hours', [
                'enabled' => true,
                'start' => '20:00',
                'end' => '08:00',
                'label' => 'Quiet hours 20:00 to 08:00',
            ]);

        $this->quietHours(null);

        $this->getJson(self::BASE . '/campaigns')
            ->assertJsonPath('settings.quiet_hours', ['enabled' => false, 'start' => null, 'end' => null, 'label' => null]);
    }

    public function test_only_a_sending_campaign_carries_the_waiting_label(): void
    {
        $this->quietHours();
        $this->travelTo(Carbon::parse('2026-11-23 23:00:00'));

        $campaign = $this->campaign($this->rows());

        $this->getJson($this->url($campaign))->assertJsonPath('campaign.waiting_label', null);
    }

    /*
    |--------------------------------------------------------------------------
    | Results
    |--------------------------------------------------------------------------
    */

    /**
     * A campaign of four, every one of them "sent" at 09:00 into its own
     * thread on the campaign's line, built directly so no transport is
     * involved (the log transport answers every text, which would be a reply).
     *
     * @return array{0: SmsCampaign, 1: array<string, SmsCampaignRecipient>}
     */
    private function sentCampaign(): array
    {
        $campaign = $this->campaign([
            ['name' => 'Ann', 'number' => '0412 345 601', 'extra' => ['Clinic' => 'North', 'renewal_date' => '1 Dec']],
            ['name' => 'Ben', 'number' => '0412 345 602', 'extra' => ['renewal_date' => '2 Dec']],
            ['name' => 'Cat', 'number' => '0412 345 603'],
            ['name' => '=HYPERLINK("http://x.test","Dee")', 'number' => '0412 345 604', 'extra' => ['Clinic' => '+South']],
        ]);

        $byName = [];

        foreach ($campaign->recipients()->orderBy('id')->get() as $recipient) {
            $thread = SmsThread::query()->firstOrCreate([
                'line_id' => $campaign->line_id,
                'external_number' => $recipient->number,
            ]);

            $message = SmsMessage::create([
                'thread_id' => $thread->id,
                'direction' => SmsMessage::DIRECTION_OUT,
                'body' => 'campaign text',
                'status' => SmsMessage::STATUS_SENT,
                'sent_at' => now(),
            ]);

            $recipient->forceFill([
                'status' => SmsCampaignRecipient::STATUS_SENT,
                'message_id' => $message->id,
                'thread_id' => $thread->id,
                'sent_at' => now(),
            ])->save();

            $byName[mb_substr((string) $recipient->name, 0, 1) === '=' ? 'Dee' : (string) $recipient->name] = $recipient->fresh();
        }

        $campaign->forceFill(['status' => SmsCampaign::STATUS_COMPLETED])->save();
        $campaign->syncCounts();

        return [$campaign->fresh(), $byName];
    }

    private function inbound(int $threadId, string $at): void
    {
        $this->travelTo(Carbon::parse($at));

        SmsMessage::create([
            'thread_id' => $threadId,
            'direction' => SmsMessage::DIRECTION_IN,
            'body' => 'reply',
            'status' => SmsMessage::STATUS_RECEIVED,
        ]);

        $this->travelTo(Carbon::parse(self::NOW));
    }

    private function optOut(string $number, string $at, int $clientId = 0): void
    {
        $row = app(SmsOptOuts::class)->record($number, SmsOptOut::SOURCE_KEYWORD, null, null, null, null, $clientId);

        $row->forceFill(['created_at' => Carbon::parse($at)])->save();
    }

    public function test_results_count_replies_in_the_window_on_the_same_conversation_and_later_opt_outs(): void
    {
        [$campaign, $r] = $this->sentCampaign();

        // Ann replied an hour later, and then opted out: both count.
        $this->inbound((int) $r['Ann']->thread_id, '2026-11-23 10:00:00');
        $this->optOut('+61412345601', '2026-11-23 11:00:00');

        // Ben replied eight days later: outside the window.
        $this->inbound((int) $r['Ben']->thread_id, '2026-12-01 09:00:01');

        // Cat replied, but to another of the practice's numbers.
        $other = $this->line();
        $elsewhere = SmsThread::create(['line_id' => $other->id, 'external_number' => '+61412345603']);
        $this->inbound((int) $elsewhere->id, '2026-11-23 10:00:00');

        // Dee had written before the campaign, and her opt-out predates it.
        $this->inbound((int) $r['Dee']->thread_id, '2026-11-23 08:00:00');
        $this->optOut('+61412345604', '2026-11-23 08:30:00');

        // Ben's opt-out is in another client's register.
        $this->optOut('+61412345602', '2026-11-23 12:00:00', self::CLIENT);

        $this->getJson($this->url($campaign))
            ->assertOk()
            ->assertJsonPath('campaign.results', [
                ['key' => 'sent', 'label' => 'Sent', 'value' => 4, 'value_label' => '4'],
                ['key' => 'failed', 'label' => 'Failed', 'value' => 0, 'value_label' => '0'],
                ['key' => 'skipped', 'label' => 'Skipped', 'value' => 0, 'value_label' => '0'],
                ['key' => 'replied', 'label' => 'Replied', 'value' => 1, 'value_label' => '1'],
                ['key' => 'opted_out', 'label' => 'Opted out', 'value' => 1, 'value_label' => '1'],
            ])
            ->assertJsonPath('campaign.results_note', 'Replied counts texts back within 7 days; replies stay in the inbox.');

        // A longer window takes Ben's in.
        $this->app['config']->set('visns-packages.messaging.campaigns.reply_window_days', 10);

        $this->getJson($this->url($campaign))
            ->assertJsonPath('campaign.results.3.value', 2)
            ->assertJsonPath('campaign.results_note', 'Replied counts texts back within 10 days; replies stay in the inbox.');
    }

    public function test_result_figures_carry_thousands_separators(): void
    {
        [$campaign] = $this->sentCampaign();

        $campaign->forceFill(['total' => 1234, 'sent' => 1234])->save();

        $this->getJson($this->url($campaign))
            ->assertJsonPath('campaign.results.0.value', 1234)
            ->assertJsonPath('campaign.results.0.value_label', '1,234');
    }

    public function test_recipient_rows_carry_the_two_flags(): void
    {
        [$campaign, $r] = $this->sentCampaign();

        $this->inbound((int) $r['Ann']->thread_id, '2026-11-23 10:00:00');
        $this->optOut('+61412345602', '2026-11-23 11:00:00');

        $rows = collect($this->getJson($this->url($campaign, 'recipients'))->assertOk()->json('recipients'))
            ->keyBy('number');

        $this->assertTrue($rows['+61412345601']['replied']);
        $this->assertFalse($rows['+61412345601']['opted_out']);
        $this->assertFalse($rows['+61412345602']['replied']);
        $this->assertTrue($rows['+61412345602']['opted_out']);
        $this->assertFalse($rows['+61412345603']['replied']);
        $this->assertFalse($rows['+61412345603']['opted_out']);
    }

    /*
    |--------------------------------------------------------------------------
    | Export
    |--------------------------------------------------------------------------
    */

    public function test_the_export_is_a_guarded_csv_of_every_recipient(): void
    {
        [$campaign, $r] = $this->sentCampaign();

        $this->inbound((int) $r['Ann']->thread_id, '2026-11-23 10:00:00');
        $this->optOut('+61412345601', '2026-11-23 11:00:00');

        $campaign->forceFill(['name' => 'Renewals: December!'])->save();

        $response = $this->get($this->url($campaign, 'export'));

        $response->assertOk();
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="renewals-december-recipients.csv"', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $body = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);

        $lines = array_values(array_filter(explode("\n", substr($body, 3)), fn ($l) => $l !== ''));
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), $lines);

        $this->assertSame(['Name', 'Number', 'Status', 'Sent at', 'Error', 'Replied', 'Opted out', 'Clinic', 'renewal_date'], $rows[0]);
        $this->assertCount(5, $rows);
        $this->assertSame(['Ann', '+61412345601', 'Sent', '2026-11-23 09:00', '', 'Yes', 'Yes', 'North', '1 Dec'], $rows[1]);
        $this->assertSame(['Ben', '+61412345602', 'Sent', '2026-11-23 09:00', '', 'No', 'No', '', '2 Dec'], $rows[2]);
        $this->assertSame("'=HYPERLINK(\"http://x.test\",\"Dee\")", $rows[4][0]);
        $this->assertSame("'+South", $rows[4][7]);
    }

    public function test_an_unsent_recipient_exports_a_blank_time_and_its_error(): void
    {
        $campaign = $this->campaign($this->rows());
        $this->postJson($this->url($campaign, 'cancel'))->assertOk();

        $rows = array_map(
            fn ($line) => str_getcsv($line, ',', '"', ''),
            array_values(array_filter(explode("\n", substr($this->get($this->url($campaign, 'export'))->streamedContent(), 3))))
        );

        $this->assertSame(['Jane Citizen', '+61412345671', 'Skipped', '', 'cancelled', 'No', 'No', '3 September'], $rows[1]);
    }

    public function test_another_owner_cannot_export_a_campaign(): void
    {
        $house = $this->campaign($this->rows());

        $this->get('client7/campaigns/' . $house->id . '/export')->assertNotFound();

        $this->get(self::BASE . '/campaigns/999999/export')->assertNotFound();
    }
}

