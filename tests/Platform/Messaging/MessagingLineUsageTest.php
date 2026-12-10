<?php

namespace Visnsstudio\VisnsPackages\Tests\Platform\Messaging;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Visnsstudio\VisnsPackages\Models\OAuthConnection;
use Visnsstudio\VisnsPackages\Models\SmsMessage;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLineUsage;
use Visnsstudio\VisnsPackages\Services\Sms\SmsService;
use Visnsstudio\VisnsPackages\Services\Sms\SmsWebhookHandler;
use Visnsstudio\VisnsPackages\Services\Zoom\ZoomSmsClient;
use Visnsstudio\VisnsPackages\Support\SchemaColumns;

/**
 * The per-line daily counter (4.33.0).
 *
 * Counted once for every send Zoom accepted, never for one it refused, per day
 * in the application's timezone, and a silent no-op before the migration has
 * run - the counter rides the send path and must never take it down.
 */
class MessagingLineUsageTest extends MessagingTestCase
{
    /** Zoom's answer to the next send; a test flips it to a refusal. */
    private bool $refuse = false;

    private function useRealZoom(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'zoom');
        $this->app->forgetInstance(ZoomSmsClient::class);

        OAuthConnection::storeUserConnection('zoom_sms', ['access_token' => 'tok-alice', 'expires_in' => 3600], ['id' => 'alice']);

        Http::fake(fn (HttpRequest $request) => match (true) {
            str_ends_with($request->url(), '/users/me') => Http::response(['id' => 'alice']),
            $this->refuse => Http::response(['code' => 300, 'message' => 'Invalid parameter'], 400),
            default => Http::response(['message_id' => 'zoom-msg-' . uniqid()], 201),
        });
    }

    public function test_an_accepted_send_counts_once_and_a_refused_one_not_at_all(): void
    {
        $this->useRealZoom();
        $line = $this->line([], ['zoom_user_id' => 'alice']);

        $message = app(SmsService::class)->sendToNumber('0412 345 678', 'Hello', null, $line);

        $this->assertSame(SmsMessage::STATUS_SENT, $message->status);
        $this->assertSame(1, SmsLineUsage::today($line->id));

        // Zoom refuses the next one.
        $this->refuse = true;

        $refused = app(SmsService::class)->sendToNumber('0412 345 679', 'Hello', null, $line);

        $this->assertSame(SmsMessage::STATUS_FAILED, $refused->status);
        $this->assertSame(1, SmsLineUsage::today($line->id));
    }

    public function test_the_count_is_one_row_per_line_per_day_in_the_app_timezone(): void
    {
        $this->app['config']->set('app.timezone', 'Australia/Perth');

        $line = $this->line();

        // 23:00 on the 10th in Perth.
        Carbon::setTestNow(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        SmsLineUsage::record($line->id);
        SmsLineUsage::record($line->id, 2);

        $this->assertSame(3, SmsLineUsage::today($line->id));

        // 01:00 on the 11th in Perth, still the 10th in UTC: a new day.
        Carbon::setTestNow(Carbon::parse('2026-12-10 17:00:00', 'UTC'));
        SmsLineUsage::record($line->id);

        $this->assertSame(1, SmsLineUsage::today($line->id));
        $this->assertSame(
            ['2026-12-10' => 3, '2026-12-11' => 1],
            DB::table('sms_line_usage')->where('line_id', $line->id)->orderBy('day')->pluck('sent', 'day')
                ->map(fn ($sent) => (int) $sent)->all()
        );

        Carbon::setTestNow();
    }

    public function test_today_for_answers_every_line_asked_about(): void
    {
        $a = $this->line();
        $b = $this->line();

        SmsLineUsage::record($a->id, 4);

        $this->assertSame([$a->id => 4, $b->id => 0], SmsLineUsage::todayFor([$a->id, $b->id]));
        $this->assertSame([], SmsLineUsage::todayFor([]));
    }

    public function test_without_the_table_recording_is_a_no_op_and_reading_answers_zero(): void
    {
        $migration = require __DIR__ . '/../../../database/migrations/2026_12_10_100000_create_sms_line_usage_table.php';
        $migration->down();
        SchemaColumns::flush();

        $line = $this->line();

        SmsLineUsage::record($line->id);

        $this->assertSame(0, SmsLineUsage::today($line->id));
        $this->assertSame([$line->id => 0], SmsLineUsage::todayFor([$line->id]));

        // And a real send still goes out.
        $this->useRealZoom();
        $line->forceFill(['zoom_user_id' => 'alice'])->save();

        $message = app(SmsService::class)->sendToNumber('0412 345 678', 'Hello', null, $line);
        $this->assertSame(SmsMessage::STATUS_SENT, $message->status);
    }

    public function test_the_log_transport_counts_its_pretend_sends(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'log');

        $line = $this->line();

        app(SmsService::class)->sendToNumber('0412 345 678', 'Hello', null, $line);

        $this->assertSame(1, SmsLineUsage::today($line->id));
    }

    public function test_a_text_sent_from_the_zoom_app_counts_and_our_own_confirmation_does_not(): void
    {
        $line = $this->line([], ['phone_number' => '+61893752549']);
        $handler = app(SmsWebhookHandler::class);

        // Somebody texted from the Zoom app: Zoom's cap saw it, so do we.
        $object = [
            'message_id' => 'from-the-app-1',
            'message' => 'Running late',
            'sender' => ['phone_number' => '+61893752549'],
            'to_members' => [['phone_number' => '+61412345678']],
            'date_time' => '2026-12-10T02:00:00Z',
        ];

        $this->assertSame('ok', $handler->handle('phone.sms_sent', ['payload' => ['object' => $object]]));
        $this->assertSame(1, SmsLineUsage::today($line->id));

        // A redelivery of the same event finds the message it recorded and
        // counts nothing more.
        $this->assertSame('ok', $handler->handle('phone.sms_sent', ['payload' => ['object' => $object]]));
        $this->assertSame(1, SmsLineUsage::today($line->id));

        // A confirmation of one of OUR sends was counted when Zoom took it.
        $ours = SmsMessage::query()->first();
        $ours->forceFill(['provider_message_id' => 'ours-1'])->save();

        $handler->handle('phone.sms_sent', ['payload' => ['object' => ['message_id' => 'ours-1'] + $object]]);
        $this->assertSame(1, SmsLineUsage::today($line->id));
    }
}
