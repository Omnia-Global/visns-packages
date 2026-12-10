<?php

namespace Visnsstudio\VisnsPackages\Tests\Platform\Messaging;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Visnsstudio\VisnsPackages\Contracts\OAuthProvider;
use Visnsstudio\VisnsPackages\Models\OAuthConnection;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Models\SmsMessage;
use Visnsstudio\VisnsPackages\Services\OAuthManager;
use Visnsstudio\VisnsPackages\Services\Sms\SmsService;
use Visnsstudio\VisnsPackages\Services\Zoom\ZoomSmsClient;

/**
 * Several Zoom users connected for the house (4.33.0).
 *
 * Zoom sends a text only on the token of the user who holds the number, so a
 * house with several numbers on several Zoom users needs a connection per user
 * and each house line has to find ITS user's. These pin: storing a second user
 * leaves the first alone, reconnecting a user replaces only that user, the
 * callback behaves exactly as before with the switch off, a line sends on its
 * own user's token, and the client branch is untouched.
 */
class MessagingHouseConnectionsTest extends MessagingTestCase
{
    private const CLIENT = 7;

    private function useRealZoom(): void
    {
        $this->app['config']->set('visns-packages.messaging.transport', 'zoom');
        $this->app->forgetInstance(ZoomSmsClient::class);
    }

    /** A house connection already knowing its Zoom user, as storeHouseConnection leaves one. */
    private function houseConnection(string $token, string $zoomUser, ?string $email = null): OAuthConnection
    {
        return OAuthConnection::storeUserConnection(
            ZoomSmsClient::USER_PROVIDER,
            ['access_token' => $token, 'expires_in' => 3600],
            ['id' => $zoomUser, 'email' => $email ?? $zoomUser . '@example.test']
        );
    }

    /**
     * Zoom, faked: `/users/me` names the user a token belongs to (token
     * `tok-<user>` belongs to `<user>`, `tok-nobody` to nobody), and a send
     * is accepted.
     */
    private function fakeZoom(): void
    {
        Http::fake(function (HttpRequest $request) {
            if (str_ends_with($request->url(), '/users/me')) {
                $auth = $request->header('Authorization')[0] ?? '';
                $token = substr($auth, strlen('Bearer '));

                if ($token === 'tok-nobody') {
                    return Http::response(['message' => 'Invalid access token.'], 401);
                }

                $user = substr($token, strlen('tok-'));

                return Http::response(['id' => $user, 'email' => $user . '@example.test']);
            }

            return Http::response(['message_id' => 'zoom-msg-1'], 201);
        });
    }

    /** Registers a provider whose code exchange answers `$token`, and returns a valid state. */
    private function startConnect(string $token): string
    {
        $provider = new class ($token) implements OAuthProvider {
            public function __construct(public string $token)
            {
            }

            public function getName(): string
            {
                return 'zoom_sms';
            }

            public function getDisplayName(): string
            {
                return 'Zoom SMS';
            }

            public function getAuthorizationUrl(string $state): string
            {
                return 'https://zoom.test/oauth/authorize?state=' . $state;
            }

            public function exchangeCodeForTokens(string $code): ?array
            {
                return ['access_token' => $this->token, 'refresh_token' => 'r-' . $this->token, 'expires_in' => 3600];
            }

            public function refreshToken(string $refreshToken): ?array
            {
                return null;
            }

            public function testConnection(): bool
            {
                return true;
            }

            public function getScopes(): array
            {
                return [];
            }

            public function getSyncableDataTypes(): array
            {
                return [];
            }

            public function syncData(string $dataType, array $options = []): array
            {
                return [];
            }

            public function getConfigRequirements(): array
            {
                return [];
            }
        };

        $manager = app(OAuthManager::class);
        $manager->registerProvider('zoom_sms', $provider);

        parse_str((string) parse_url((string) $manager->getAuthorizationUrl('zoom_sms'), PHP_URL_QUERY), $query);

        return (string) $query['state'];
    }

    private function connect(string $token): array
    {
        $state = $this->startConnect($token);

        return app(OAuthManager::class)->handleCallback('zoom_sms', 'code-1', $state);
    }

    private function activeHouseTokens(): array
    {
        return OAuthConnection::query()
            ->forClient(null)
            ->where('provider', 'zoom_sms')
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(fn (OAuthConnection $c) => $c->access_token)
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | storeUserConnection
    |--------------------------------------------------------------------------
    */

    public function test_store_user_connection_keeps_another_users_connection_and_replaces_the_same_users(): void
    {
        $alice = $this->houseConnection('tok-alice-1', 'alice');
        $bob = $this->houseConnection('tok-bob', 'bob');

        $this->assertTrue($alice->fresh()->is_active);
        $this->assertTrue($bob->fresh()->is_active);

        // Alice reconnects: her old row goes, Bob's stays. Whitespace in the
        // stored id does not make her somebody else.
        $alice->forceFill(['metadata' => ['token_user' => ['id' => ' alice ']]])->save();
        $again = $this->houseConnection('tok-alice-2', 'alice');

        $this->assertFalse($alice->fresh()->is_active);
        $this->assertTrue($bob->fresh()->is_active);
        $this->assertTrue($again->fresh()->is_active);
        $this->assertSame('alice', $again->metadata['token_user']['id']);
        $this->assertSame('alice@example.test', $again->metadata['token_user']['email']);
        $this->assertNotEmpty($again->metadata['token_user']['fetched_at']);

        // A client's connection of the same Zoom user is another owner's row.
        $client = OAuthConnection::storeUserConnection('zoom_sms', ['access_token' => 'client'], ['id' => 'alice'], [], self::CLIENT);
        $this->assertTrue($again->fresh()->is_active);
        $this->assertTrue($client->fresh()->is_active);
    }

    /*
    |--------------------------------------------------------------------------
    | The OAuth callback
    |--------------------------------------------------------------------------
    */

    public function test_with_multi_user_off_the_callback_replaces_the_house_connection_as_before(): void
    {
        $this->fakeZoom();
        $this->actingAs($this->admin());

        $this->assertTrue($this->connect('tok-alice')['success']);
        $this->assertTrue($this->connect('tok-bob')['success']);

        // One active house row, the newest, and no identity was asked for.
        $this->assertSame(['tok-bob'], $this->activeHouseTokens());
        Http::assertNothingSent();
    }

    public function test_with_multi_user_on_a_second_user_is_added_beside_the_first(): void
    {
        $this->app['config']->set('visns-packages.messaging.zoom.multi_user', true);
        $this->fakeZoom();
        $this->actingAs($this->admin());

        $this->assertTrue($this->connect('tok-alice')['success']);
        $this->assertTrue($this->connect('tok-bob')['success']);

        $this->assertSame(['tok-alice', 'tok-bob'], $this->activeHouseTokens());

        // Alice again: replaces Alice only.
        $this->assertTrue($this->connect('tok-alice')['success']);

        $active = OAuthConnection::query()->where('is_active', true)->orderBy('id')->get();
        $this->assertSame(['bob', 'alice'], $active->map(fn ($c) => $c->metadata['token_user']['id'])->all());
        $this->assertSame('Zoom SMS', $active->last()->metadata['provider_name']);
    }

    public function test_with_multi_user_on_a_token_zoom_will_not_identify_changes_nothing(): void
    {
        $this->app['config']->set('visns-packages.messaging.zoom.multi_user', true);
        $this->fakeZoom();
        $this->actingAs($this->admin());

        $this->connect('tok-alice');

        $result = $this->connect('tok-nobody');

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Zoom did not say which user this is, so nothing was changed. Try connecting again.',
            $result['message']
        );
        $this->assertSame(['tok-alice'], $this->activeHouseTokens());
        $this->assertSame(1, OAuthConnection::query()->count());
    }

    public function test_a_connection_from_before_multi_user_is_identified_and_replaced_by_the_same_user(): void
    {
        $this->app['config']->set('visns-packages.messaging.zoom.multi_user', true);
        $this->fakeZoom();

        // Stored the old way: no token_user in its metadata.
        $old = OAuthConnection::storeConnection('zoom_sms', ['access_token' => 'tok-alice', 'expires_in' => 3600]);
        $other = OAuthConnection::storeUserConnection('zoom_sms', ['access_token' => 'tok-bob'], ['id' => 'bob']);

        $new = app(ZoomSmsClient::class)->storeHouseConnection(['access_token' => 'tok-alice', 'expires_in' => 3600]);

        $this->assertNotNull($new);
        $this->assertFalse($old->fresh()->is_active);
        $this->assertSame('alice', $old->fresh()->metadata['token_user']['id']);
        $this->assertTrue($other->fresh()->is_active);
        $this->assertTrue($new->fresh()->is_active);
    }

    /*
    |--------------------------------------------------------------------------
    | Which connection a house line sends on
    |--------------------------------------------------------------------------
    */

    public function test_a_house_line_sends_on_its_own_users_token(): void
    {
        $this->useRealZoom();
        $this->fakeZoom();

        $this->houseConnection('tok-alice', 'alice');
        $this->houseConnection('tok-bob', 'bob');

        $aliceLine = $this->line([], ['phone_number' => '+61893752541', 'zoom_user_id' => 'alice']);

        $message = app(SmsService::class)->sendToNumber('0412 345 678', 'Hello', null, $aliceLine);

        $this->assertSame(SmsMessage::STATUS_SENT, $message->status);

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/phone/sms/messages')
            && $request->hasHeader('Authorization', 'Bearer tok-alice')
            && $request['sender']['user_id'] === 'alice');
        Http::assertNotSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer tok-bob'));
    }

    public function test_with_one_house_connection_a_line_with_no_matching_user_still_falls_back_to_it(): void
    {
        $this->useRealZoom();
        $this->fakeZoom();

        // A single-user install: the line's user is not the token's, and the
        // legacy fallback stands exactly as it was.
        $this->houseConnection('tok-alice', 'alice');

        $line = $this->line([], ['phone_number' => '+61893752542', 'zoom_user_id' => 'carol']);

        $message = app(SmsService::class)->sendToNumber('0412 345 678', 'Hello', null, $line);

        $this->assertSame(SmsMessage::STATUS_SENT, $message->status);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/phone/sms/messages')
            && $request->hasHeader('Authorization', 'Bearer tok-alice'));
        $this->assertSame('tok-alice', app(ZoomSmsClient::class)->sendingConnectionFor($line)?->access_token);
    }

    public function test_with_several_house_users_a_line_with_no_matching_user_is_not_connected(): void
    {
        $this->useRealZoom();
        $this->fakeZoom();

        $this->houseConnection('tok-alice', 'alice');
        $this->travel(1)->seconds();
        $this->houseConnection('tok-bob', 'bob');

        $line = $this->line([], ['phone_number' => '+61893752542', 'zoom_user_id' => 'carol']);

        $message = app(SmsService::class)->sendToNumber('0412 345 678', 'Hello', null, $line);

        // The newest connection is Bob's, and Bob does not hold this number:
        // sending as him is a 7639. Nothing is attempted, on any token.
        $this->assertSame(SmsMessage::STATUS_NOT_CONNECTED, $message->status);
        $this->assertSame(ZoomSmsClient::HOUSE_USER_NOT_CONNECTED, $message->error);
        Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/phone/sms/messages'));
        $this->assertNull(app(ZoomSmsClient::class)->sendingConnectionFor($line));

        // The flag does not leak to the next send: a line of Alice's still
        // sends on her token.
        $alice = $this->line([], ['phone_number' => '+61893752543', 'zoom_user_id' => 'alice']);
        $this->assertSame(SmsMessage::STATUS_SENT, app(SmsService::class)->sendToNumber('0412 345 679', 'Hi', null, $alice)->status);
    }

    public function test_a_house_lines_pointer_wins_but_never_to_a_client_or_inactive_row(): void
    {
        $this->useRealZoom();
        $this->fakeZoom();

        $alice = $this->houseConnection('tok-alice', 'alice');
        $this->houseConnection('tok-bob', 'bob');
        $client = OAuthConnection::storeUserConnection('zoom_sms', ['access_token' => 'tok-client'], ['id' => 'client'], [], self::CLIENT);

        $client2 = app(ZoomSmsClient::class);

        $pointed = $this->line([], ['zoom_user_id' => 'bob', 'oauth_connection_id' => $alice->id]);
        $this->assertSame($alice->id, $client2->sendingConnectionFor($pointed)?->id);

        // A pointer to a client's row is ignored: the user match takes over.
        $stray = $this->line([], ['zoom_user_id' => 'bob', 'oauth_connection_id' => $client->id]);
        $this->assertSame('tok-bob', $client2->sendingConnectionFor($stray)?->access_token);

        // A pointer to a deactivated row likewise.
        $alice->deactivate();
        $this->assertSame('tok-bob', $client2->sendingConnectionFor($pointed->fresh())?->access_token);
    }

    public function test_the_client_branch_is_unchanged_by_several_house_users(): void
    {
        $this->useRealZoom();
        Http::fake();

        $this->houseConnection('tok-alice', 'alice');
        $this->houseConnection('tok-bob', 'bob');

        // A client line naming a house user still never borrows the house's
        // connection: with none of its own it is not connected.
        $client = SmsLine::create([
            'label' => 'Acme',
            'phone_number' => '+61893752547',
            'active' => true,
            'client_id' => self::CLIENT,
            'zoom_user_id' => 'alice',
        ]);

        $message = app(SmsService::class)->sendToNumber('0412 345 678', 'Hello', null, $client);

        $this->assertSame(SmsMessage::STATUS_NOT_CONNECTED, $message->status);
        Http::assertNothingSent();
    }

    /*
    |--------------------------------------------------------------------------
    | The failed-send log
    |--------------------------------------------------------------------------
    */

    public function test_a_refused_send_logs_zooms_code_and_not_its_body(): void
    {
        $this->useRealZoom();
        Log::spy();

        Http::fake(fn (HttpRequest $request) => str_ends_with($request->url(), '/users/me')
            ? Http::response(['id' => 'alice'])
            : Http::response(['code' => 7037, 'message' => '61412345678'], 400));

        $this->houseConnection('tok-alice', 'alice');
        $line = $this->line([], ['zoom_user_id' => 'alice']);

        app(SmsService::class)->sendToNumber('0412 345 678', 'Hello', null, $line);

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            return $message === 'Zoom SMS send failed on the user token'
                && ($context['code'] ?? null) === 7037
                && ($context['http_code'] ?? null) === 400
                && ! array_key_exists('response', $context);
        })->once();

        // The recipient's number is in no log line's context at all.
        Log::shouldNotHaveReceived('error', [\Mockery::any(), \Mockery::on(
            fn ($context) => str_contains(json_encode($context), '61412345678')
        )]);
    }

    /*
    |--------------------------------------------------------------------------
    | sms:connections
    |--------------------------------------------------------------------------
    */

    public function test_sms_connections_lists_the_users_and_the_lines_on_each(): void
    {
        $this->houseConnection('tok-alice', 'alice', 'alice@acme.test');
        $this->travel(1)->seconds();
        $this->houseConnection('tok-bob', 'bob', 'bob@acme.test');
        OAuthConnection::storeConnection('zoom_sms', ['access_token' => 'tok-client'], [], self::CLIENT);

        $this->line([], ['phone_number' => '+61893752541', 'zoom_user_id' => 'alice']);
        $this->line([], ['phone_number' => '+61893752542', 'zoom_user_id' => 'bob']);
        // No user of its own: the newest house connection (Bob's).
        $this->line([], ['phone_number' => '+61893752543']);

        $this->assertSame(0, Artisan::call('sms:connections'));
        $house = Artisan::output();

        $this->assertMatchesRegularExpression('/alice@acme\.test\s*\|\s*alice\s*\|\s*yes.*\+61893752541\s*\|/', $house);
        $this->assertMatchesRegularExpression('/bob@acme\.test\s*\|\s*bob\s*\|\s*yes.*\+61893752542, \+61893752543/', $house);
        $this->assertStringNotContainsString('tok-', $house);

        $this->assertSame(0, Artisan::call('sms:connections', ['--client' => (string) self::CLIENT]));
        $client = Artisan::output();

        $this->assertStringContainsString('unknown', $client);
        $this->assertStringNotContainsString('alice@acme.test', $client);
        $this->assertStringNotContainsString('tok-', $client);
    }

    public function test_sms_connections_deactivates_one_connection(): void
    {
        $alice = $this->houseConnection('tok-alice', 'alice');
        $bob = $this->houseConnection('tok-bob', 'bob');
        $client = OAuthConnection::storeConnection('zoom_sms', ['access_token' => 'tok-client'], [], self::CLIENT);

        // Declined: nothing changes.
        $this->artisan('sms:connections', ['--deactivate' => (string) $alice->id])
            ->expectsConfirmation('Deactivate connection ' . $alice->id . ' (alice@example.test)? Lines sending on it will move to another connection.', 'no')
            ->assertSuccessful();
        $this->assertTrue($alice->fresh()->is_active);

        $this->artisan('sms:connections', ['--deactivate' => (string) $alice->id, '--force' => true])
            ->assertSuccessful();
        $this->assertFalse($alice->fresh()->is_active);
        $this->assertTrue($bob->fresh()->is_active);

        // A client's id is not the house's to switch off.
        $this->artisan('sms:connections', ['--deactivate' => (string) $client->id, '--force' => true])
            ->assertFailed();
        $this->assertTrue($client->fresh()->is_active);
    }
}
