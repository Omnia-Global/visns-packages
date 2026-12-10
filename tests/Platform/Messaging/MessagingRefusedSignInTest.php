<?php

namespace Visnsstudio\VisnsPackages\Tests\Platform\Messaging;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Visnsstudio\VisnsPackages\Models\OAuthConnection;
use Visnsstudio\VisnsPackages\Services\IntegrationRegistry;
use Visnsstudio\VisnsPackages\Services\OAuthManager;
use Visnsstudio\VisnsPackages\Services\Providers\GenericOAuthProvider;
use Visnsstudio\VisnsPackages\Services\Zoom\ZoomSmsClient;

/**
 * A Zoom SMS sign-in refused for good (4.33.1).
 *
 * Zoom answers a dead refresh token with `invalid_grant`, and until 4.33.1 that
 * was only a log line, so every screen still said "Connected". These pin: the
 * refusal is stamped on the connection (and only `invalid_grant` stamps), the
 * first refusal's time is kept, a renewal that works clears it, reconnecting
 * retires an unnamed dead row and nothing else, and the integration's status
 * says "reconnect" while any active house row is stamped.
 */
class MessagingRefusedSignInTest extends MessagingTestCase
{
    private const TOKEN_URL = 'https://zoom.test/oauth/token';

    private const CLIENT = 7;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        $app['config']->set('visns-packages.messaging.transport', 'zoom');
        $app['config']->set('visns-packages.integrations.zoom_sms', [
            'name' => 'Zoom SMS',
            'driver' => 'oauth2',
            'fields' => [
                'client_id' => ['label' => 'Client ID', 'required' => true, 'default' => 'client-id'],
                'client_secret' => ['label' => 'Client secret', 'secret' => true, 'required' => true, 'default' => 'client-secret'],
            ],
            'oauth' => [
                'authorize_url' => 'https://zoom.test/oauth/authorize',
                'token_url' => self::TOKEN_URL,
                'api_url' => 'https://api.zoom.test/v2',
                'client_auth' => 'basic',
            ],
        ]);
    }

    protected function defineDatabaseMigrations()
    {
        parent::defineDatabaseMigrations();

        $this->runPackageMigration('2026_08_24_100000_create_integration_settings_table.php');
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(OAuthManager::class)->registerProvider('zoom_sms', new GenericOAuthProvider('zoom_sms'));
        $this->app->forgetInstance(ZoomSmsClient::class);
    }

    /**
     * Zoom, faked. The token endpoint answers by refresh token:
     *   r-dead    400 invalid_grant
     *   r-client  400 invalid_client
     *   r-down    500
     *   r-throw   the connection fails
     *   anything else  a fresh pair
     * `/users/me` names `tok-<user>` as `<user>`; `tok-nobody` is refused.
     * A send is accepted.
     */
    private function fakeZoom(): void
    {
        Http::fake(function (HttpRequest $request) {
            if ($request->url() === self::TOKEN_URL) {
                $refresh = (string) ($request->data()['refresh_token'] ?? '');

                return match ($refresh) {
                    'r-dead' => Http::response(['error' => 'invalid_grant', 'reason' => 'Invalid Token!'], 400),
                    'r-client' => Http::response(['error' => 'invalid_client', 'reason' => 'Invalid client_id or client_secret'], 401),
                    'r-down' => Http::response('Bad gateway', 500),
                    'r-throw' => throw new ConnectionException('cURL error 28: Operation timed out'),
                    default => Http::response([
                        'access_token' => 'tok-renewed',
                        'refresh_token' => 'r-renewed',
                        'expires_in' => 3600,
                    ]),
                };
            }

            if (str_ends_with($request->url(), '/users/me')) {
                $auth = $request->header('Authorization')[0] ?? '';
                $token = substr($auth, strlen('Bearer '));

                if ($token === 'tok-nobody' || $token === 'tok-renewed') {
                    return Http::response(['message' => 'Invalid access token.'], 401);
                }

                $user = substr($token, strlen('tok-'));

                return Http::response(['id' => $user, 'email' => $user . '@example.test']);
            }

            return Http::response(['message_id' => 'zoom-msg-1'], 201);
        });
    }

    /** An active house row, written directly so no other row is deactivated. */
    private function houseRow(string $refresh, ?string $zoomUser = null, array $attributes = []): OAuthConnection
    {
        $metadata = $zoomUser !== null
            ? ['token_user' => ['id' => $zoomUser, 'email' => $zoomUser . '@example.test']]
            : [];

        return OAuthConnection::create(array_merge([
            'provider' => ZoomSmsClient::USER_PROVIDER,
            'access_token' => 'tok-old-' . $refresh,
            'refresh_token' => $refresh,
            // Expired, so the next use refreshes.
            'expires_at' => now()->subMinute(),
            'scopes' => [],
            'is_active' => true,
            'metadata' => $metadata,
            'sync_status' => 'pending',
        ], $attributes));
    }

    private function send(): array
    {
        $this->app->forgetInstance(ZoomSmsClient::class);

        return app(ZoomSmsClient::class)->sendSms('+61893752540', '+61412345678', 'hello');
    }

    private function assertNothingSentToZoom(): void
    {
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/phone/sms/messages'));
    }

    /*
    |--------------------------------------------------------------------------
    | The provider says why
    |--------------------------------------------------------------------------
    */

    public function test_last_token_error_is_set_by_a_refusal_and_cleared_by_anything_else(): void
    {
        $this->fakeZoom();
        $provider = new GenericOAuthProvider('zoom_sms');

        $this->assertNull($provider->lastTokenError());

        $this->assertNull($provider->refreshToken('r-dead'));
        $this->assertSame('invalid_grant', $provider->lastTokenError());

        $this->assertSame('tok-renewed', $provider->refreshToken('r-good')['access_token'] ?? null);
        $this->assertNull($provider->lastTokenError());

        $this->assertNull($provider->refreshToken('r-client'));
        $this->assertSame('invalid_client', $provider->lastTokenError());

        $this->assertNull($provider->refreshToken('r-throw'));
        $this->assertNull($provider->lastTokenError());

        $this->assertNull($provider->refreshToken('r-dead'));
        $this->assertNull($provider->refreshToken('r-down'));
        $this->assertNull($provider->lastTokenError());
    }

    /*
    |--------------------------------------------------------------------------
    | Only invalid_grant stamps
    |--------------------------------------------------------------------------
    */

    public function test_an_invalid_grant_stamps_the_connection_and_keeps_the_first_time(): void
    {
        $this->fakeZoom();
        Carbon::setTestNow('2026-12-11 09:00:00');

        $row = $this->houseRow('r-dead', 'alice');

        $result = $this->send();

        // The send answers exactly as it did before 4.33.1.
        $this->assertFalse($result['success']);
        $this->assertSame(401, $result['http_code']);
        $this->assertStringContainsString('Reconnect it', $result['data']['message']);
        $this->assertNothingSentToZoom();

        $first = $row->fresh()->refreshRefusedAt();
        $this->assertNotNull($first);
        $this->assertTrue($first->equalTo(Carbon::parse('2026-12-11 09:00:00')));

        // Nothing else on the row moved.
        $fresh = $row->fresh();
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame('r-dead', $fresh->refresh_token);
        $this->assertSame('tok-old-r-dead', $fresh->access_token);
        $this->assertSame('pending', $fresh->sync_status);
        $this->assertSame('alice', $fresh->metadata['token_user']['id']);

        // A second refusal an hour later keeps the first refusal's time.
        Carbon::setTestNow('2026-12-11 10:00:00');
        $this->send();

        $this->assertTrue($row->fresh()->refreshRefusedAt()->equalTo($first));

        Carbon::setTestNow();
    }

    public function test_a_wrong_app_secret_does_not_stamp(): void
    {
        $this->fakeZoom();
        $row = $this->houseRow('r-client', 'alice');

        $this->assertFalse($this->send()['success']);

        $this->assertNull($row->fresh()->refreshRefusedAt());
        $this->assertArrayNotHasKey(OAuthConnection::REFRESH_REFUSED_KEY, (array) $row->fresh()->metadata);
    }

    public function test_an_unreachable_zoom_does_not_stamp(): void
    {
        $this->fakeZoom();
        $down = $this->houseRow('r-down', 'alice');

        $this->assertFalse($this->send()['success']);
        $this->assertNull($down->fresh()->refreshRefusedAt());

        $down->forceFill(['is_active' => false])->save();
        $throws = $this->houseRow('r-throw', 'bob');

        $this->assertFalse($this->send()['success']);
        $this->assertNull($throws->fresh()->refreshRefusedAt());
    }

    /*
    |--------------------------------------------------------------------------
    | The stamp on the model
    |--------------------------------------------------------------------------
    */

    public function test_a_successful_renewal_clears_the_stamp_and_keeps_the_user(): void
    {
        $row = OAuthConnection::storeUserConnection(
            ZoomSmsClient::USER_PROVIDER,
            ['access_token' => 'tok-alice', 'refresh_token' => 'r-alice', 'expires_in' => 3600],
            ['id' => 'alice', 'email' => 'alice@example.test'],
            ['connected_at' => 'then']
        );

        $this->assertTrue($row->markRefreshRefused());
        $this->assertNotNull($row->fresh()->refreshRefusedAt());

        $row->fresh()->updateTokens(['access_token' => 'tok-new', 'refresh_token' => 'r-new', 'expires_in' => 3600]);

        $fresh = $row->fresh();
        $this->assertNull($fresh->refreshRefusedAt());
        $this->assertArrayNotHasKey(OAuthConnection::REFRESH_REFUSED_KEY, $fresh->metadata);
        $this->assertSame('alice', $fresh->metadata['token_user']['id']);
        $this->assertSame('then', $fresh->metadata['connected_at']);
        $this->assertSame('tok-new', $fresh->access_token);
        $this->assertSame('r-new', $fresh->refresh_token);
    }

    public function test_an_unreadable_stamp_is_null_and_a_new_row_never_carries_one(): void
    {
        $row = $this->houseRow('r-x', 'alice');
        $row->forceFill(['metadata' => [OAuthConnection::REFRESH_REFUSED_KEY => 'not a date at all']])->save();

        $this->assertNull($row->fresh()->refreshRefusedAt());

        $stale = [OAuthConnection::REFRESH_REFUSED_KEY => '2026-12-01T00:00:00+08:00', 'connected_at' => 'now'];

        $plain = OAuthConnection::storeConnection('zoom_sms', ['access_token' => 'a'], $stale, self::CLIENT);
        $user = OAuthConnection::storeUserConnection('zoom_sms', ['access_token' => 'b'], ['id' => 'carol'], $stale);

        foreach ([$plain, $user] as $new) {
            $this->assertArrayNotHasKey(OAuthConnection::REFRESH_REFUSED_KEY, $new->fresh()->metadata);
            $this->assertSame('now', $new->fresh()->metadata['connected_at']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Reconnecting retires an unnamed dead row, and only that
    |--------------------------------------------------------------------------
    */

    public function test_storing_a_house_connection_retires_only_an_unnamed_refused_row(): void
    {
        $this->fakeZoom();

        $deadUnnamed = $this->houseRow('r-dead');
        $deadNamed = $this->houseRow('r-dead', 'bob');
        $deadNamed->markRefreshRefused();
        $unreachable = $this->houseRow('r-down');

        $new = app(ZoomSmsClient::class)->storeHouseConnection(['access_token' => 'tok-alice', 'expires_in' => 3600]);

        $this->assertNotNull($new);
        $this->assertTrue((bool) $new->fresh()->is_active);

        $this->assertFalse((bool) $deadUnnamed->fresh()->is_active);
        $this->assertNotNull($deadUnnamed->fresh()->refreshRefusedAt());

        $this->assertTrue((bool) $deadNamed->fresh()->is_active);

        $this->assertTrue((bool) $unreachable->fresh()->is_active);
        $this->assertNull($unreachable->fresh()->refreshRefusedAt());
    }

    public function test_an_unnamed_row_stamped_earlier_is_retired_without_a_new_refusal(): void
    {
        $this->fakeZoom();

        // Not due for a refresh, and its token cannot say whose it is.
        $row = $this->houseRow('r-good', null, [
            'access_token' => 'tok-nobody',
            'expires_at' => now()->addHour(),
        ]);
        $row->markRefreshRefused();

        app(ZoomSmsClient::class)->storeHouseConnection(['access_token' => 'tok-alice', 'expires_in' => 3600]);

        $this->assertFalse((bool) $row->fresh()->is_active);
    }

    /*
    |--------------------------------------------------------------------------
    | The integration's status
    |--------------------------------------------------------------------------
    */

    private function integrationStatus(): array
    {
        return (new IntegrationRegistry())->status('zoom_sms');
    }

    public function test_status_says_reconnect_while_an_active_house_row_is_stamped(): void
    {
        $healthy = $this->houseRow('r-good', 'alice', ['expires_at' => now()->addHour()]);

        $this->assertSame('connected', $this->integrationStatus()['state']);

        $dead = $this->houseRow('r-dead', 'bob');
        $dead->forceFill(['created_at' => now()->subDay()])->save();
        $dead->markRefreshRefused();

        $this->assertSame($healthy->id, OAuthConnection::getActiveConnection('zoom_sms')?->id);

        // Not the newest row, and still counted.
        $this->assertSame(
            ['state' => 'expired', 'label' => 'Sign-in refused: reconnect'],
            $this->integrationStatus()
        );

        $dead->fresh()->updateTokens(['access_token' => 'tok-bob', 'expires_in' => 3600]);

        $this->assertSame('connected', $this->integrationStatus()['state']);
        $this->assertTrue((bool) $healthy->fresh()->is_active);
    }

    public function test_status_ignores_a_stamped_row_that_is_inactive_or_a_clients(): void
    {
        $this->houseRow('r-good', 'alice', ['expires_at' => now()->addHour()]);

        $inactive = $this->houseRow('r-dead', 'bob', ['is_active' => false]);
        $inactive->markRefreshRefused();

        $client = $this->houseRow('r-dead', 'carol', ['client_id' => self::CLIENT]);
        $client->markRefreshRefused();

        $status = $this->integrationStatus();

        $this->assertSame('connected', $status['state']);
        $this->assertSame('Connected', $status['label']);
    }
}
