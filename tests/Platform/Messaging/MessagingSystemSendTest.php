<?php

namespace Visnsstudio\VisnsPackages\Tests\Platform\Messaging;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Visnsstudio\VisnsPackages\Auth\ZoomSmsTwoFactorCodeSender;
use Visnsstudio\VisnsPackages\Models\OAuthConnection;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Models\SmsMessage;
use Visnsstudio\VisnsPackages\Models\SmsSystemMessage;
use Visnsstudio\VisnsPackages\Models\SmsThread;
use Visnsstudio\VisnsPackages\Services\Sms\SmsBulkPacing;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLinePool;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLineUsage;
use Visnsstudio\VisnsPackages\Services\Sms\SmsService;
use Visnsstudio\VisnsPackages\Services\Sms\SmsSystemResult;
use Visnsstudio\VisnsPackages\Services\Sms\SmsSystemSender;
use Visnsstudio\VisnsPackages\Services\Sms\SmsWebhookHandler;
use Visnsstudio\VisnsPackages\Services\Zoom\ZoomSmsClient;
use Visnsstudio\VisnsPackages\Support\ZoomSmsErrors;
use Visnsstudio\VisnsPackages\Tests\Fixtures\Messaging\FakeZoomSmsClient;

/**
 * Application-originated texts: login codes and portal OTPs go out on the same
 * Zoom line as everything else and are NEVER visible in the shared inbox.
 *
 * That last clause is the security property this whole file exists to pin. Any
 * change that puts a system send into a thread - directly, or by letting the
 * `phone.sms_sent` webhook thread its confirmation - hands one staff member
 * another's second factor, and should break here.
 */
class MessagingSystemSendTest extends MessagingTestCase
{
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

    private function sender(): SmsSystemSender
    {
        return $this->app->make(SmsSystemSender::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Sending
    |--------------------------------------------------------------------------
    */

    public function test_a_system_send_goes_to_zoom_on_the_line_and_keeps_its_text_out_of_the_inbox(): void
    {
        $this->useZoom();

        $line = $this->line([], [
            'phone_number' => '+61893752549',
            'zoom_user_id' => 'zoom-user-9',
        ]);

        $result = $this->sender()->send('0412 345 678', 'Your code is 123456', 'two_factor');

        $this->assertTrue($result->ok);
        $this->assertSame('zoom-message-1', $result->providerMessageId);

        // The line's own number and the Zoom user it hangs off - Zoom refuses a
        // send without the second.
        $this->assertCount(1, FakeZoomSmsClient::$sends);
        $this->assertSame('+61893752549', FakeZoomSmsClient::$sends[0]['from']);
        $this->assertSame('+61412345678', FakeZoomSmsClient::$sends[0]['to']);
        $this->assertSame('Your code is 123456', FakeZoomSmsClient::$sends[0]['body']);
        $this->assertSame('zoom-user-9', FakeZoomSmsClient::$sends[0]['user_id']);

        $record = SmsSystemMessage::query()->first();

        $this->assertNotNull($record);
        $this->assertSame($line->id, (int) $record->line_id);
        $this->assertSame('two_factor', $record->purpose);
        $this->assertSame('+61412345678', $record->to_number);
        $this->assertSame(SmsSystemMessage::STATUS_SENT, $record->status);
        $this->assertSame('zoom-message-1', $record->provider_message_id);
        $this->assertNotNull($record->sent_at);
        $this->assertNull($record->error);

        // The text lives on this row, for the codes archive (4.35.0), and
        // nothing landed in the inbox.
        $this->assertSame('Your code is 123456', $record->body);
        $this->assertSame(0, SmsThread::query()->count());
        $this->assertSame(0, SmsMessage::query()->count());
    }

    public function test_the_configured_system_line_is_the_one_used(): void
    {
        $this->useZoom();

        // Both usable; only the second is named in config.
        $this->line([], ['phone_number' => '+61893752541', 'zoom_user_id' => 'zoom-user-1']);
        $chosen = $this->line([], ['phone_number' => '+61893752542', 'zoom_user_id' => 'zoom-user-2']);

        $this->app['config']->set('visns-packages.messaging.system_line', '+61893752542');

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertTrue($result->ok);
        $this->assertSame('+61893752542', FakeZoomSmsClient::$sends[0]['from']);
        $this->assertSame('zoom-user-2', FakeZoomSmsClient::$sends[0]['user_id']);
        $this->assertSame($chosen->id, (int) $result->record->line_id);
    }

    public function test_a_line_with_a_zoom_user_is_preferred_over_one_without(): void
    {
        $this->useZoom();

        // Lower id, but unusable for a real send.
        $this->line([], ['phone_number' => '+61893752541']);
        $usable = $this->line([], ['phone_number' => '+61893752542', 'zoom_user_id' => 'zoom-user-2']);

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertTrue($result->ok);
        $this->assertSame($usable->id, (int) $result->record->line_id);
    }

    public function test_the_log_transport_marks_a_system_message_sent(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'log');

        $this->line();

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'portal_otp');

        $this->assertTrue($result->ok);

        $record = SmsSystemMessage::query()->first();

        $this->assertSame(SmsSystemMessage::STATUS_SENT, $record->status);
        $this->assertSame('log-' . $record->id, $record->provider_message_id);
        $this->assertSame('portal_otp', $record->purpose);

        // The dev transport's auto-reply is an inbox behaviour; a system send
        // never goes near it.
        $this->assertSame(0, SmsThread::query()->count());
    }

    public function test_with_no_transport_a_system_message_is_recorded_as_not_connected(): void
    {
        // The module default, restated for the reader.
        $this->app['config']->set('visns-packages.messaging.transport', 'null');

        $this->line();

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertFalse($result->ok);
        $this->assertSame('SMS is not connected', $result->error);

        $record = SmsSystemMessage::query()->first();

        $this->assertSame(SmsSystemMessage::STATUS_NOT_CONNECTED, $record->status);
        $this->assertNull($record->sent_at);
        $this->assertNull($record->provider_message_id);
    }

    public function test_an_unreadable_number_fails_without_writing_a_row(): void
    {
        $this->useZoom();
        $this->line([], ['zoom_user_id' => 'zoom-user-9']);

        $result = $this->sender()->send('not a phone number', 'Your code is 123456', 'two_factor');

        $this->assertFalse($result->ok);
        $this->assertSame('unusable number', $result->error);
        $this->assertNull($result->record);
        $this->assertSame(0, SmsSystemMessage::query()->count());
        $this->assertSame([], FakeZoomSmsClient::$sends);
    }

    public function test_no_line_at_all_fails_rather_than_throwing(): void
    {
        $this->useZoom();

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertFalse($result->ok);
        $this->assertSame('No SMS line is configured', $result->error);
        $this->assertSame(0, SmsSystemMessage::query()->count());
    }

    public function test_a_throwing_provider_is_recorded_as_failed(): void
    {
        $this->useZoom();
        $this->line([], ['zoom_user_id' => 'zoom-user-9']);

        FakeZoomSmsClient::$shouldThrow = true;

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('zoom is on fire', (string) $result->error);
        $this->assertSame(
            SmsSystemMessage::STATUS_FAILED,
            SmsSystemMessage::query()->first()->status
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The webhook guard
    |--------------------------------------------------------------------------
    */

    private function handle(string $event, array $object): string
    {
        return $this->app->make(SmsWebhookHandler::class)
            ->handle($event, ['payload' => ['object' => $object]]);
    }

    public function test_a_sent_event_for_a_system_message_updates_it_and_creates_no_thread(): void
    {
        $line = $this->line([], [
            'phone_number' => '+61893752549',
            'zoom_user_id' => 'zoom-user-9',
        ]);

        $record = SmsSystemMessage::create([
            'line_id' => $line->id,
            'purpose' => 'two_factor',
            'to_number' => '+61412345678',
            'status' => SmsSystemMessage::STATUS_QUEUED,
            'provider_message_id' => 'zoom-message-1',
        ]);

        // Exactly the payload that, for any other message, would have the
        // handler record "an outbound sent from the Zoom app" - body and all.
        $outcome = $this->handle('phone.sms_sent', [
            'session_id' => 'session-1',
            'message_id' => 'zoom-message-1',
            'message' => 'Your code is 123456',
            'sender' => ['phone_number' => '+61893752549'],
            'to_members' => [['phone_number' => '+61412345678']],
            'date_time' => '2026-08-21T02:00:00Z',
        ]);

        $this->assertSame('ok', $outcome);

        $record->refresh();

        $this->assertSame(SmsSystemMessage::STATUS_SENT, $record->status);
        $this->assertNotNull($record->sent_at);

        // The point of the guard.
        $this->assertSame(0, SmsThread::query()->count());
        $this->assertSame(0, SmsMessage::query()->count());
    }

    /**
     * 4.35.0: a send our side gave up on (the HTTP call timed out, the row says
     * failed, no provider id) still left Zoom. Its phone.sms_sent must find the
     * row, mark it sent and fill its text, and never become a thread message.
     */
    public function test_a_sent_event_for_a_send_we_gave_up_on_is_still_ours(): void
    {
        $line = $this->line([], [
            'phone_number' => '+61893752549',
            'zoom_user_id' => 'zoom-user-9',
        ]);

        $record = SmsSystemMessage::create([
            'line_id' => $line->id,
            'purpose' => 'entra_otp',
            'to_number' => '+61412345678',
            'status' => SmsSystemMessage::STATUS_FAILED,
            'error' => 'timed out',
        ]);

        $outcome = $this->handle('phone.sms_sent', [
            'session_id' => 'session-1',
            'message_id' => 'zoom-message-7',
            'message' => 'Use verification code 921381 for Microsoft authentication.',
            'sender' => ['phone_number' => '+61893752549'],
            'to_members' => [['phone_number' => '+61412345678']],
            'date_time' => '2026-12-10T22:34:29Z',
        ]);

        $this->assertSame('ok', $outcome);

        $record->refresh();

        $this->assertSame(SmsSystemMessage::STATUS_SENT, $record->status);
        $this->assertNull($record->error);
        $this->assertSame('zoom-message-7', $record->provider_message_id);
        $this->assertSame('Use verification code 921381 for Microsoft authentication.', $record->body);
        $this->assertSame(0, SmsThread::query()->count());
        $this->assertSame(0, SmsMessage::query()->count());
    }

    public function test_a_sent_event_never_claims_an_old_or_already_matched_system_row(): void
    {
        $line = $this->line([], ['phone_number' => '+61893752549', 'zoom_user_id' => 'zoom-user-9']);

        $old = SmsSystemMessage::create([
            'line_id' => $line->id, 'purpose' => 'two_factor', 'to_number' => '+61412345678',
            'status' => SmsSystemMessage::STATUS_FAILED,
        ]);
        $old->forceFill(['created_at' => now()->subMinutes(10)])->save();

        SmsSystemMessage::create([
            'line_id' => $line->id, 'purpose' => 'two_factor', 'to_number' => '+61412345678',
            'status' => SmsSystemMessage::STATUS_FAILED, 'provider_message_id' => 'another-message',
        ]);

        // Neither is this text: it is a person's own text from the Zoom app.
        $this->handle('phone.sms_sent', [
            'session_id' => 'session-2',
            'message_id' => 'zoom-message-8',
            'message' => 'Running late, see you at 3',
            'sender' => ['phone_number' => '+61893752549'],
            'to_members' => [['phone_number' => '+61412345678']],
            'date_time' => '2026-12-10T22:34:29Z',
        ]);

        $this->assertSame(1, SmsMessage::query()->count());
        $this->assertNull($old->fresh()->body);
    }

    public function test_a_failed_event_for_a_system_message_marks_it_failed(): void
    {
        $line = $this->line([], ['phone_number' => '+61893752549']);

        $record = SmsSystemMessage::create([
            'line_id' => $line->id,
            'purpose' => 'two_factor',
            'to_number' => '+61412345678',
            'status' => SmsSystemMessage::STATUS_SENT,
            'provider_message_id' => 'zoom-message-1',
        ]);

        $outcome = $this->handle('phone.sms_sent_failed', [
            'message_id' => 'zoom-message-1',
            'sender' => ['phone_number' => '+61893752549'],
            'to_members' => [['phone_number' => '+61412345678']],
            'reason' => 'Carrier rejected the message.',
        ]);

        $this->assertSame('ok', $outcome);

        $record->refresh();

        $this->assertSame(SmsSystemMessage::STATUS_FAILED, $record->status);
        $this->assertSame('Carrier rejected the message.', $record->error);
        $this->assertSame(0, SmsThread::query()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | sendToNumber - the client-facing counterpart, which DOES thread
    |--------------------------------------------------------------------------
    */

    public function test_send_to_number_threads_the_message_into_the_inbox(): void
    {
        $this->useZoom();

        $member = $this->member();
        $line = $this->line([$member], [
            'phone_number' => '+61893752549',
            'zoom_user_id' => 'zoom-user-9',
        ]);

        $message = $this->app->make(SmsService::class)->sendToNumber(
            '0412 345 678',
            'Your review is booked for Thursday.',
            $member
        );

        $this->assertNotNull($message);
        $this->assertSame(SmsMessage::STATUS_SENT, $message->status);
        $this->assertSame($member->id, (int) $message->user_id);

        $thread = SmsThread::query()->first();

        $this->assertNotNull($thread);
        $this->assertSame($line->id, (int) $thread->line_id);
        $this->assertSame('+61412345678', $thread->external_number);
        $this->assertSame('Your review is booked for Thursday.', $thread->last_message_preview);

        // A client-facing message is a normal message: it has a body, and it is
        // NOT in the system table.
        $this->assertSame(0, SmsSystemMessage::query()->count());
    }

    public function test_send_to_number_reuses_an_existing_thread(): void
    {
        $this->useZoom();

        $line = $this->line([], ['zoom_user_id' => 'zoom-user-9']);
        $existing = $this->thread($line, '+61412345678');

        $message = $this->app->make(SmsService::class)
            ->sendToNumber('+61412345678', 'Hello again.');

        $this->assertSame($existing->id, (int) $message->thread_id);
        $this->assertSame(1, SmsThread::query()->count());
    }

    public function test_send_to_number_returns_null_rather_than_throwing_when_it_cannot_send(): void
    {
        $this->useZoom();

        $service = $this->app->make(SmsService::class);

        // No line at all.
        $this->assertNull($service->sendToNumber('+61412345678', 'Hello.'));

        $this->line([], ['zoom_user_id' => 'zoom-user-9']);

        // A number nothing can be made of.
        $this->assertNull($service->sendToNumber('n/a', 'Hello.'));

        $this->assertSame(0, SmsThread::query()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | The two-factor sender
    |--------------------------------------------------------------------------
    */

    private function twoFactorSender(): ZoomSmsTwoFactorCodeSender
    {
        return $this->app->make(ZoomSmsTwoFactorCodeSender::class);
    }

    public function test_the_two_factor_sender_texts_the_code_on_the_line(): void
    {
        $this->useZoom();

        $this->line([], [
            'phone_number' => '+61893752549',
            'zoom_user_id' => 'zoom-user-9',
        ]);

        $user = $this->member();
        $user->forceFill(['mobile' => '0412 345 678'])->save();

        $this->twoFactorSender()->send($user, '123456', 'Your verification code is: 123456');

        $this->assertCount(1, FakeZoomSmsClient::$sends);
        $this->assertSame('+61412345678', FakeZoomSmsClient::$sends[0]['to']);
        $this->assertSame('Your verification code is: 123456', FakeZoomSmsClient::$sends[0]['body']);

        $record = SmsSystemMessage::query()->first();

        $this->assertSame(SmsSystemMessage::PURPOSE_TWO_FACTOR, $record->purpose);
        $this->assertSame(SmsSystemMessage::STATUS_SENT, $record->status);

        // A login code is never a thread.
        $this->assertSame(0, SmsThread::query()->count());
    }

    public function test_the_two_factor_sender_throws_when_no_transport_is_connected(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'null');

        $this->line();

        $user = $this->member();
        $user->forceFill(['mobile' => '0412 345 678'])->save();

        // Throwing is the contract: TwoFactorCodeManager lets it propagate and
        // the login is refused rather than allowed through unchallenged.
        $this->expectException(\RuntimeException::class);

        $this->twoFactorSender()->send($user, '123456', 'Your verification code is: 123456');
    }

    public function test_the_two_factor_sender_throws_when_the_user_has_no_mobile(): void
    {
        $this->useZoom();

        $this->line([], ['zoom_user_id' => 'zoom-user-9']);

        $user = $this->member();

        try {
            $this->twoFactorSender()->send($user, '123456', 'Your verification code is: 123456');
            $this->fail('Expected the sender to refuse a user with no mobile.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no mobile number on file', $e->getMessage());
        }

        $this->assertSame([], FakeZoomSmsClient::$sends);
        $this->assertSame(0, SmsSystemMessage::query()->count());
    }

    public function test_the_two_factor_sender_reads_the_configured_mobile_column(): void
    {
        $this->useZoom();
        $this->app['config']->set('visns-packages.auth.two_factor.mobile_column', 'username');

        $this->line([], ['zoom_user_id' => 'zoom-user-9']);

        $user = $this->member();
        $user->forceFill(['username' => '0412 345 678'])->save();

        $this->twoFactorSender()->send($user, '123456', 'Your verification code is: 123456');

        $this->assertSame('+61412345678', FakeZoomSmsClient::$sends[0]['to']);
    }

    public function test_a_sent_receipt_that_beats_the_provider_id_still_never_threads_the_code(): void
    {
        $this->useZoom();
        $line = $this->line([], ['phone_number' => '+61893752549', 'zoom_user_id' => 'zoom-user-1']);

        // A row as SmsSystemSender leaves it between the create and the Zoom
        // response: queued, no provider id yet.
        $record = SmsSystemMessage::create([
            'line_id' => $line->id,
            'purpose' => SmsSystemMessage::PURPOSE_TWO_FACTOR,
            'to_number' => '+61412345678',
            'status' => SmsSystemMessage::STATUS_QUEUED,
        ]);

        $outcome = app(SmsWebhookHandler::class)->handle('phone.sms_sent', [
            'payload' => ['object' => [
                'message_id' => 'early-receipt-1',
                'sender' => ['phone_number' => '+61893752549'],
                'to_members' => [['phone_number' => '+61412345678']],
                'message' => 'Your code is 123456',
                'date_time' => '2026-08-21T06:00:00Z',
            ]],
        ]);

        $this->assertSame('ok', $outcome);
        $this->assertSame(SmsSystemMessage::STATUS_SENT, $record->fresh()->status);
        $this->assertSame('early-receipt-1', $record->fresh()->provider_message_id);
        $this->assertSame(0, SmsThread::query()->count());
        $this->assertSame(0, SmsMessage::query()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | 4.33.0: the outcome, the pool, the timeout
    |--------------------------------------------------------------------------
    */

    /** What Zoom answers a send on each user's token; `ok` when unset. */
    private array $zoomAnswers = [];

    /** @var array<int, array> The options each faked request was sent with. */
    private array $zoomOptions = [];

    /**
     * The real client on faked HTTP, with one house connection per Zoom user
     * (`tok-<user>`), so a test can make one number refuse and another accept.
     */
    private function useRealZoomUsers(string ...$users): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'zoom');
        $this->app->forgetInstance(ZoomSmsClient::class);

        foreach ($users as $user) {
            OAuthConnection::storeUserConnection('zoom_sms', ['access_token' => 'tok-' . $user, 'expires_in' => 3600], ['id' => $user]);
        }

        Http::fake(function (HttpRequest $request, array $options) {
            $token = substr($request->header('Authorization')[0] ?? '', strlen('Bearer '));
            $user = substr($token, strlen('tok-'));

            if (str_ends_with($request->url(), '/users/me')) {
                return Http::response(['id' => $user]);
            }

            $this->zoomOptions[] = ['user' => $user, 'timeout' => $options['timeout'] ?? null];

            $answer = $this->zoomAnswers[$user] ?? 'ok';

            if ($answer instanceof \Closure) {
                return $answer($request);
            }

            return match ($answer) {
                '429' => Http::response(['code' => 429, 'message' => 'Too many requests'], 429, ['Retry-After' => '120']),
                '7037' => Http::response(['code' => 7037, 'message' => '61412345678'], 400),
                default => Http::response(['message_id' => 'msg-' . $user], 201),
            };
        });
    }

    private function codesLine(string $user, array $attributes = []): SmsLine
    {
        static $seq = 0;
        $seq++;

        $line = $this->line([], array_merge([
            'phone_number' => '+6189375270' . ($seq % 10),
            'zoom_user_id' => $user,
        ], $attributes));

        return app(SmsLinePool::class)->configure($line, ['pool_codes' => true]);
    }

    private function sentBy(): array
    {
        return array_column($this->zoomOptions, 'user');
    }

    public function test_a_plain_send_reports_its_outcome_and_line(): void
    {
        $this->useZoom();
        $line = $this->line([], ['zoom_user_id' => 'zoom-user-9']);

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertSame(SmsSystemResult::OUTCOME_SENT, $result->outcome);
        $this->assertSame($line->id, $result->lineId);
        $this->assertSame(201, $result->httpCode);

        // Construction from before 4.33.0 still works and reads sensibly.
        $this->assertSame(SmsSystemResult::OUTCOME_UNAVAILABLE, (new SmsSystemResult(false, 'x'))->outcome);
        $this->assertSame(SmsSystemResult::OUTCOME_SENT, (new SmsSystemResult(true))->outcome);
        $this->assertSame(
            SmsSystemResult::OUTCOME_INVALID_NUMBER,
            $this->sender()->send('n/a', 'x', 'two_factor')->outcome
        );
    }

    public function test_with_a_pool_codes_rotate_across_its_numbers(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'log');

        $a = $this->codesLine('a');
        $b = $this->codesLine('b');
        $c = $this->codesLine('c');
        $outside = $this->line(); // not in the pool: never used

        $used = [];

        foreach (['+61412000001', '+61412000002', '+61412000003', '+61412000004'] as $to) {
            $result = $this->sender()->send($to, 'Your code is 123456', 'two_factor');
            $this->assertTrue($result->ok);
            $used[] = $result->lineId;
        }

        $this->assertSame([$a->id, $b->id, $c->id, $a->id], $used);
        $this->assertSame(0, SmsSystemMessage::query()->where('line_id', $outside->id)->count());
    }

    public function test_an_exhausted_pool_is_throttled_and_writes_nothing(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'log');

        $line = $this->codesLine('a');
        app(SmsLinePool::class)->configure($line, ['daily_cap' => 2]);
        $this->line(); // the resolver's line: NOT a fallback once a pool exists

        SmsLineUsage::record($line->id, 2);

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertFalse($result->ok);
        $this->assertSame(SmsSystemResult::OUTCOME_THROTTLED, $result->outcome);
        $this->assertSame('No sending number has capacity left today', $result->error);
        $this->assertNull($result->record);
        $this->assertSame(0, SmsSystemMessage::query()->count());
    }

    public function test_a_429_cools_the_number_and_the_code_goes_out_on_another(): void
    {
        $this->useRealZoomUsers('alice', 'bob');
        $a = $this->codesLine('alice');
        $b = $this->codesLine('bob');

        $this->zoomAnswers['alice'] = '429';

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertTrue($result->ok);
        $this->assertSame(SmsSystemResult::OUTCOME_SENT, $result->outcome);
        $this->assertSame($b->id, $result->lineId);
        $this->assertSame(['alice', 'bob'], $this->sentBy());

        $rows = SmsSystemMessage::query()->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([$a->id, $b->id], $rows->map(fn ($r) => (int) $r->line_id)->all());
        $this->assertSame(SmsSystemMessage::STATUS_FAILED, $rows[0]->status);
        $this->assertNotNull($rows[0]->error);
        $this->assertSame(SmsSystemMessage::STATUS_SENT, $rows[1]->status);

        // Cooled for as long as Zoom's Retry-After asked.
        $until = app(SmsBulkPacing::class)->cooldownUntil($a->id);
        $this->assertNotNull($until);
        $this->assertEqualsWithDelta(120, now()->diffInSeconds($until), 2);

        // Usage counted only on the number that sent.
        $this->assertSame([$a->id => 0, $b->id => 1], SmsLineUsage::todayFor([$a->id, $b->id]));
    }

    public function test_a_configured_limit_code_is_throttled_and_cools_the_number(): void
    {
        $this->app['config']->set('visns-packages.messaging.zoom.limit_codes', [7020]);
        $this->useRealZoomUsers('alice', 'bob');
        $a = $this->codesLine('alice');
        $b = $this->codesLine('bob');

        $this->zoomAnswers['alice'] = fn () => Http::response(['code' => 7020, 'message' => 'Daily limit'], 400);

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor', ['retry' => false]);

        $this->assertSame(SmsSystemResult::OUTCOME_THROTTLED, $result->outcome);
        $this->assertSame(400, $result->httpCode);
        $this->assertSame($a->id, $result->lineId);
        $this->assertSame(['alice'], $this->sentBy());
        $this->assertNotNull(app(SmsBulkPacing::class)->cooldownUntil($a->id));
        $this->assertNull(app(SmsBulkPacing::class)->cooldownUntil($b->id));
    }

    public function test_a_timeout_is_reported_and_never_retried(): void
    {
        $this->useRealZoomUsers('alice', 'bob');
        $this->codesLine('alice');
        $this->codesLine('bob');

        $this->zoomAnswers['alice'] = Http::failedConnection('cURL error 28: Operation timed out after 3000 milliseconds');

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor', ['timeout' => 3]);

        $this->assertFalse($result->ok);
        $this->assertSame(SmsSystemResult::OUTCOME_TIMEOUT, $result->outcome);
        $this->assertSame(['alice'], $this->sentBy());
        $this->assertSame(1, SmsSystemMessage::query()->count());

        // The caller's limit reached the HTTP client.
        $this->assertSame(3.0, (float) $this->zoomOptions[0]['timeout']);
    }

    public function test_without_a_timeout_option_the_default_applies(): void
    {
        $this->useRealZoomUsers('alice');
        $this->codesLine('alice');

        $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertSame(20, (int) $this->zoomOptions[0]['timeout']);
    }

    public function test_the_timeout_option_reaches_the_client(): void
    {
        $this->useZoom();
        $this->line([], ['zoom_user_id' => 'zoom-user-9']);

        $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor', ['timeout' => 4.5]);
        $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertSame(4.5, FakeZoomSmsClient::$sends[0]['timeout']);
        // Never carried into the next send.
        $this->assertNull(FakeZoomSmsClient::$sends[1]['timeout']);
    }

    public function test_an_opted_out_recipient_is_blocked_and_not_retried(): void
    {
        $this->useRealZoomUsers('alice', 'bob');
        $this->codesLine('alice');
        $this->codesLine('bob');

        $this->zoomAnswers['alice'] = '7037';

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertSame(SmsSystemResult::OUTCOME_BLOCKED, $result->outcome);
        $this->assertSame(400, $result->httpCode);
        $this->assertSame(['alice'], $this->sentBy());
        $this->assertSame(1, SmsSystemMessage::query()->count());
    }

    public function test_an_expired_connection_is_retried_on_another_number(): void
    {
        $this->useRealZoomUsers('bob');

        // Alice's token is past its expiry and there is no refresh token.
        OAuthConnection::storeUserConnection('zoom_sms', ['access_token' => 'tok-alice', 'expires_in' => -60], ['id' => 'alice']);

        $a = $this->codesLine('alice');
        $b = $this->codesLine('bob');

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertTrue($result->ok);
        $this->assertSame($b->id, $result->lineId);
        $this->assertSame(['bob'], $this->sentBy());

        $rows = SmsSystemMessage::query()->orderBy('id')->get();
        $this->assertSame([$a->id, $b->id], $rows->map(fn ($r) => (int) $r->line_id)->all());
        $this->assertSame(SmsSystemMessage::STATUS_FAILED, $rows[0]->status);
    }

    public function test_retry_false_stops_after_the_first_number(): void
    {
        $this->useRealZoomUsers('alice', 'bob');
        $this->codesLine('alice');
        $this->codesLine('bob');

        $this->zoomAnswers['alice'] = '429';

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor', ['retry' => false]);

        $this->assertSame(SmsSystemResult::OUTCOME_THROTTLED, $result->outcome);
        $this->assertSame(429, $result->httpCode);
        $this->assertSame(['alice'], $this->sentBy());
    }

    public function test_a_named_line_is_used_and_never_retried_elsewhere(): void
    {
        $this->useRealZoomUsers('alice', 'bob');
        $this->codesLine('alice');
        $b = $this->codesLine('bob');

        $this->zoomAnswers['bob'] = '429';

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor', ['line' => $b]);

        $this->assertSame(SmsSystemResult::OUTCOME_THROTTLED, $result->outcome);
        $this->assertSame($b->id, $result->lineId);
        $this->assertSame(['bob'], $this->sentBy());
        $this->assertSame(1, SmsSystemMessage::query()->count());
    }

    public function test_a_named_client_line_is_refused_and_nothing_is_written(): void
    {
        $this->useZoom();

        $client = SmsLine::create([
            'label' => 'Acme',
            'phone_number' => '+61893752547',
            'active' => true,
            'client_id' => 7,
            'zoom_user_id' => 'client-user',
        ]);

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor', ['line' => $client]);

        $this->assertFalse($result->ok);
        $this->assertSame(SmsSystemResult::OUTCOME_REJECTED, $result->outcome);
        $this->assertSame('Not a house line', $result->error);
        $this->assertSame(0, SmsSystemMessage::query()->count());
        $this->assertSame([], FakeZoomSmsClient::$sends);
    }

    public function test_no_transport_is_not_connected_and_a_pool_does_not_retry_it(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'null');

        $this->codesLine('a');
        $this->codesLine('b');

        $result = $this->sender()->send('+61412345678', 'Your code is 123456', 'two_factor');

        $this->assertSame(SmsSystemResult::OUTCOME_NOT_CONNECTED, $result->outcome);
        $this->assertSame(1, SmsSystemMessage::query()->count());
    }

    /**
     * The classifier, case by case.
     */
    public function test_outcome_of_reads_every_shape(): void
    {
        $this->app['config']->set('visns-packages.messaging.zoom.limit_codes', ['7020']);

        $cases = [
            [['success' => true, 'http_code' => 201], SmsSystemResult::OUTCOME_SENT],
            [['success' => false, 'http_code' => 0, 'not_connected' => true], SmsSystemResult::OUTCOME_NOT_CONNECTED],
            [['success' => false, 'http_code' => 400, 'data' => ['code' => 7037]], SmsSystemResult::OUTCOME_BLOCKED],
            [['success' => false, 'http_code' => 429], SmsSystemResult::OUTCOME_THROTTLED],
            [['success' => false, 'http_code' => 400, 'data' => ['code' => 7020]], SmsSystemResult::OUTCOME_THROTTLED],
            [['success' => false, 'http_code' => 0, 'timed_out' => true], SmsSystemResult::OUTCOME_TIMEOUT],
            [['success' => false, 'http_code' => 401], SmsSystemResult::OUTCOME_NOT_CONNECTED],
            [['success' => false, 'http_code' => 0], SmsSystemResult::OUTCOME_UNAVAILABLE],
            [['success' => false, 'http_code' => 503], SmsSystemResult::OUTCOME_UNAVAILABLE],
            [['success' => false, 'http_code' => 404, 'data' => ['code' => 7639]], SmsSystemResult::OUTCOME_REJECTED],
            [['success' => false, 'http_code' => 302], SmsSystemResult::OUTCOME_UNAVAILABLE],
        ];

        foreach ($cases as [$result, $expected]) {
            $this->assertSame($expected, ZoomSmsErrors::outcomeOf($result), json_encode($result));
        }
    }
}
