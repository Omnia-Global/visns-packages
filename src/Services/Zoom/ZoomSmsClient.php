<?php

namespace Visnsstudio\VisnsPackages\Services\Zoom;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Visnsstudio\VisnsPackages\Models\OAuthConnection;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Services\OAuthManager;
use Visnsstudio\VisnsPackages\Services\Sms\SmsLineUsage;
use Visnsstudio\VisnsPackages\Support\ModuleConfig;
use Visnsstudio\VisnsPackages\Support\ZoomSmsErrors;

/**
 * The Zoom Phone SMS endpoints, and the phone-user list the settings page needs.
 *
 * Split out of ZoomSmsTransport so there is one seam to substitute: the
 * transport asks the container for THIS class, so an application with its own
 * Zoom client - or a test that must be certain no send reaches the live tenant -
 * binds a replacement for it and nothing else changes.
 *
 * Credentials come from `messaging.zoom.api` when set, and otherwise from the
 * call queue's `call_queue.api`, because in every deployment so far both
 * features live in the same Zoom Server-to-Server app. Setting `messaging.zoom.api`
 * is for the case where they do not.
 *
 * ## Why sending has a second token
 *
 * Zoom checks `POST /phone/sms/messages` against the IDENTITY of the token, not
 * against the account: the token's own user must BE `sender.user_id`. A
 * Server-to-Server token acts as the account owner, so a send from the owner's
 * own number succeeds and a send from any other user's number is refused with
 *
 *     code 7639 — "You do not have permission to send SMS for this user"
 *
 * which is why the shared "Omnia Global" line could never send while the owner
 * could. There is no account-level SMS scope that lifts this; the fix is a
 * USER-managed OAuth app, authorised once while signed in to Zoom as the line's
 * user, whose token IS that user.
 *
 * So: when an active `zoom_sms` OAuth connection exists, **the send path and
 * only the send path** uses its bearer token. `listPhoneUsers()`, the call
 * queue and the webhooks keep the Server-to-Server token, because those are
 * account-wide reads that a single user's token cannot answer. With no
 * connection, sending behaves exactly as it did before this existed.
 *
 * ## A client's own line (4.19.0)
 *
 * A line a client owns (SmsLine::client_id set) sends on THAT CLIENT's own
 * user-level connection - the line's `oauth_connection_id` while it is active,
 * otherwise the client's active `zoom_sms` connection - and on nothing else.
 * It never falls back to the house's connection and never to the
 * Server-to-Server app: either would send the client's campaign out of OUR
 * Zoom tenant, from a number the recipients have never heard of, or be refused
 * with 7639 at best. With no usable connection the answer is a `not_connected`
 * result - nothing goes to Zoom - which the transport stores as a
 * `not_connected` message and the campaign sender pauses on, exactly as it does
 * for the dev transport. A house line (or no line at all) behaves precisely as
 * it did before.
 *
 * ## Sender substitution
 *
 * The connection is made by a human clicking Connect, so nothing guarantees
 * they were signed in to Zoom as the user that holds the line's number. When
 * `SmsLine::zoom_user_id` and the token's own user id differ, the send goes out
 * with the TOKEN's user id and logs that it substituted — because that is the
 * only id Zoom will accept from this token, and failing the send instead would
 * trade a message that arrives from a slightly unexpected number for no message
 * at all. The probe on Settings -> Integrations names the connected user for
 * exactly this reason: connecting as the wrong person is silent otherwise.
 *
 * ## Several house users (4.33.0)
 *
 * Zoom caps every user at about a thousand texts a day, so the house may
 * connect SEVERAL Zoom users (`messaging.zoom.multi_user`, off by default:
 * storeHouseConnection() keeps one row per Zoom user instead of one in all).
 * A house line then sends on ITS OWN user's connection - the line's
 * `oauth_connection_id` while that is an active house `zoom_sms` row, else the
 * active house connection whose token user is the line's `zoom_user_id` -
 * and only failing both on the newest house connection, exactly as before.
 * With one house connection, every house line resolves to it as it always did.
 *
 * Exercised against the live tenant on 21 Aug 2026 with a Server-to-Server
 * OAuth app: `POST /phone/sms/messages` answered 201 with
 * `{session_id, message_id, date_time}` when the sender carried both the Zoom
 * user id and the number - as the account owner. Every response read is still
 * defensive: Zoom's shapes drift and a wrong guess must degrade to a logged
 * failure, not an exception.
 */
class ZoomSmsClient extends ZoomApiClient
{
    /** Zoom's maximum page size for the phone user list. */
    private const PAGE_SIZE = 100;

    /** Runaway guard for the pagination loop. */
    private const MAX_PAGES = 20;

    /**
     * The integration whose user-level token sends.
     *
     * Deliberately NOT `zoom`: that one is the Server-to-Server app and stays
     * an api_key integration. Two Zoom apps, two cards, two jobs.
     */
    public const USER_PROVIDER = 'zoom_sms';

    /**
     * Refresh this many seconds before Zoom says the token dies.
     *
     * A send that starts inside the window would otherwise 401 halfway and pay
     * for the retry.
     */
    private const REFRESH_SKEW_SECONDS = 120;

    /** Set once a refresh has been attempted, so one send cannot loop. */
    private bool $refreshed = false;

    /**
     * The line the send in progress is for, so the one-retry path in
     * sendAsUser() refreshes the SAME connection it sent on - a client's,
     * never the house's.
     */
    private ?SmsLine $sendingLine = null;

    /** What a client line's send answers when it has no connection to send on. */
    public const CLIENT_NOT_CONNECTED = "This line's Zoom connection is not set up. Connect Zoom in the portal.";

    /** What it answers when its connection can no longer produce a token. */
    public const CLIENT_EXPIRED = "This line's Zoom connection has expired. Reconnect Zoom in the portal.";

    /**
     * What a house line answers when several house Zoom users are connected
     * and none of them holds its number (4.33.0).
     */
    public const HOUSE_USER_NOT_CONNECTED = "No Zoom SMS connection is signed in as the Zoom user who holds this line's number. Connect that user under Settings > Integrations.";

    /** Set by houseConnection() when it answered null for that reason. */
    private bool $houseUserUnmatched = false;

    public function __construct()
    {
        parent::__construct();

        // A messaging-specific Zoom app, when one is configured. Read key by
        // key rather than swapped wholesale so a partial override (a different
        // client secret, the same account) behaves the way it reads.
        $api = ModuleConfig::get('messaging.zoom.api');

        if (! is_array($api)) {
            return;
        }

        $this->accountId = (string) ($api['account_id'] ?? $this->accountId);
        $this->clientId = (string) ($api['client_id'] ?? $this->clientId);
        $this->clientSecret = (string) ($api['client_secret'] ?? $this->clientSecret);
        $this->baseUrl = (string) ($api['base_url'] ?? $this->baseUrl);
        $this->tokenUrl = (string) ($api['token_url'] ?? $this->tokenUrl);
    }

    /**
     * Send one SMS.
     *
     * @param  string       $from    The line's number, E.164.
     * @param  string       $to      The recipient, E.164.
     * @param  string|null  $userId  The Zoom user the line's number is assigned to
     *                               (SmsLine::zoom_user_id). Zoom rejects a send
     *                               without it ("User does not exist due to
     *                               missing required params").
     * @param  SmsLine|null $line    The line it goes out on. Decides WHOSE
     *                               connection sends - see the class docblock.
     *                               Null reads as the house, as every caller
     *                               written before 4.19.0 meant it.
     * @return array{success: bool, http_code: int, data: mixed, not_connected?: bool}
     */
    public function sendSms(string $from, string $to, string $body, ?string $userId = null, ?SmsLine $line = null): array
    {
        $result = $this->dispatchSend($from, $to, $body, $userId, $line);

        // The one place a real send is known to have been accepted, whichever
        // of the three paths took it - counted against the line's daily cap
        // (Services\Sms\SmsLineUsage, never throws).
        if ($line !== null && ($result['success'] ?? false) === true) {
            SmsLineUsage::record((int) $line->id);
        }

        return $result;
    }

    /**
     * A whole-request time limit for the next sends, in seconds; null = the
     * default (20 s on a user token, curl's own on the Server-to-Server path).
     *
     * For a login code: the person is looking at a spinner, and a provider that
     * has not answered in a few seconds is better reported than waited on.
     */
    public function withTimeout(?float $seconds): static
    {
        $this->timeout = $seconds !== null && $seconds > 0 ? $seconds : null;

        return $this;
    }

    /**
     * The `zoom_sms` connection a send on this line would go out on - the
     * rule sendSms() follows, for `sms:connections` to report. Null for a house
     * line means the Server-to-Server app - or, when several house users are
     * connected and none holds the line's number, not connected; for a client
     * line, not connected.
     */
    public function sendingConnectionFor(SmsLine $line): ?OAuthConnection
    {
        return $this->userConnection($line);
    }

    /**
     * Store a house `zoom_sms` connection for the Zoom user whose token this
     * is, beside the house's other users' connections (4.33.0).
     *
     * Asks Zoom who the token belongs to FIRST: a connection that cannot say
     * whose it is could not be matched to a line, and storing it anyway would
     * be a row that replaces nothing and sends for nobody. So an unanswered
     * `/users/me` returns null and changes nothing at all.
     *
     * Every other active house connection that does not yet know its own user
     * is asked too (lazily, as a send would), so that reconnecting a user who
     * connected before 4.33.0 replaces their old row rather than sitting
     * beside it. A row that cannot answer is left as it is.
     *
     * Except one whose sign-in Zoom has refused for good (4.33.1): a row that
     * still does not know its user after asking, and carries the refusal stamp
     * (OAuthConnection::markRefreshRefused(), set by the attempt just made or
     * by an earlier one), is retired. It can never send again and can never
     * learn whose it was, so left alone it would sit beside the new connection
     * as an unnamed, dead row for ever. A refused row whose user IS known stays
     * active: the screen tells the owner which Zoom user to reconnect, and
     * reconnecting as that user replaces it through storeUserConnection(). A
     * row that merely could not be reached is not refused, and stays too.
     *
     * @param  array<string, mixed>  $tokens    The provider's token answer.
     * @param  array<string, mixed>  $metadata  Stored on the new row.
     */
    public function storeHouseConnection(array $tokens, array $metadata = []): ?OAuthConnection
    {
        $access = (string) ($tokens['access_token'] ?? '');

        if ($access === '') {
            return null;
        }

        $user = $this->identify($access);

        if ($user === null) {
            return null;
        }

        $replaced = 0;
        $retired = 0;

        try {
            $others = OAuthConnection::query()
                ->forClient(null)
                ->where('provider', self::USER_PROVIDER)
                ->where('is_active', true)
                ->get();
        } catch (\Throwable $e) {
            $others = collect();
        }

        foreach ($others as $other) {
            $known = trim((string) Arr::get((array) ($other->metadata ?? []), 'token_user.id', ''));

            if ($known === '') {
                try {
                    $token = $this->userAccessToken($other);
                    $known = $token !== null ? trim((string) ($this->tokenUser($other, $token)['id'] ?? '')) : '';
                } catch (\Throwable $e) {
                    $known = '';
                }
            }

            if ($known !== '' && $known === $user['id']) {
                $replaced++;
            }

            if ($known === '' && $other->refreshRefusedAt() !== null) {
                // Unnamed and refused for good: see the docblock.
                try {
                    $other->forceFill(['is_active' => false])->save();
                    $retired++;
                } catch (\Throwable $e) {
                    Log::warning('sms.zoom could not retire a refused connection', [
                        'connection_id' => $other->id,
                    ]);
                }
            }
        }

        $connection = OAuthConnection::storeUserConnection(self::USER_PROVIDER, $tokens, $user, $metadata);

        Log::info('sms.zoom house connection stored', [
            'connection_id' => $connection->id,
            'zoom_user_id' => $user['id'],
            'replaced' => $replaced,
            'retired' => $retired,
        ]);

        return $connection;
    }

    /**
     * Who this access token belongs to, asked of Zoom (`GET /users/me`).
     *
     * Null on ANY failure - unreachable, refused, or an answer with no id.
     *
     * @return array{id: string, email: ?string}|null
     */
    public function identify(string $accessToken): ?array
    {
        $user = $this->fetchMe($accessToken);

        if ($user === null || $user['id'] === '') {
            return null;
        }

        return [
            'id' => $user['id'],
            'email' => $user['email'] !== '' ? $user['email'] : null,
        ];
    }

    /**
     * The send itself, on whichever path the line calls for. sendSms() wraps
     * it only to count what Zoom accepted.
     *
     * @return array{success: bool, http_code: int, data: mixed, not_connected?: bool}
     */
    private function dispatchSend(string $from, string $to, string $body, ?string $userId, ?SmsLine $line): array
    {
        $this->sendingLine = $line;

        $connection = $this->userConnection($line);

        if ($line !== null && ! $line->isHouse()) {
            return $this->sendForClient($connection, $from, $to, $body, $userId);
        }

        if ($connection === null && $this->houseUserUnmatched) {
            // Several house users connected, none of them this number's - see
            // houseConnection(). Nothing is attempted, on the S2S token least
            // of all (it is not this number's user either).
            $this->houseUserUnmatched = false;

            return [
                'success' => false,
                'http_code' => 0,
                'not_connected' => true,
                'data' => ['message' => self::HOUSE_USER_NOT_CONNECTED],
            ];
        }

        // No user-level connection: the original Server-to-Server path,
        // unchanged. Every deployment that has not connected the SMS app keeps
        // behaving exactly as it did.
        if ($connection === null) {
            return $this->request('POST', $this->sendPath(), $this->sendBody($from, $to, $body, $userId));
        }

        $token = $this->userAccessToken($connection);

        if ($token === null) {
            // The connection exists but cannot produce a token (refresh
            // refused, or consent revoked at Zoom). Falling back to the S2S
            // token would send from the wrong identity and be refused with
            // 7639 anyway, so say what is actually wrong.
            Log::warning('sms.zoom user token unusable; not falling back to the account token', [
                'provider' => self::USER_PROVIDER,
                'connection_id' => $connection->id,
            ]);

            return [
                'success' => false,
                'http_code' => 401,
                'data' => [
                    'message' => 'The Zoom SMS connection has expired. Reconnect it under Settings > Integrations.',
                ],
            ];
        }

        return $this->sendAsUser(
            $token,
            $this->sendBody($from, $to, $body, $this->senderUserId($connection, $token, $userId))
        );
    }

    /**
     * A client line's send: its own connection or nothing.
     *
     * @return array{success: bool, http_code: int, data: mixed, not_connected?: bool}
     */
    private function sendForClient(?OAuthConnection $connection, string $from, string $to, string $body, ?string $userId): array
    {
        if ($connection === null) {
            // http_code 0 and `not_connected`: nothing was attempted, so this
            // is neither a refusal to report nor a failure to retry. The
            // transport turns it into a `not_connected` message.
            return [
                'success' => false,
                'http_code' => 0,
                'not_connected' => true,
                'data' => ['message' => self::CLIENT_NOT_CONNECTED],
            ];
        }

        $token = $this->userAccessToken($connection);

        if ($token === null) {
            Log::warning('sms.zoom client line token unusable; not falling back to any other token', [
                'provider' => self::USER_PROVIDER,
                'connection_id' => $connection->id,
                'line_id' => $this->sendingLine?->id,
            ]);

            return [
                'success' => false,
                'http_code' => 0,
                'not_connected' => true,
                'data' => ['message' => self::CLIENT_EXPIRED],
            ];
        }

        return $this->sendAsUser(
            $token,
            $this->sendBody($from, $to, $body, $this->senderUserId($connection, $token, $userId))
        );
    }

    /**
     * The user id to put in `sender.user_id`.
     *
     * The token's own user, whenever it is known - see the class docblock. The
     * line's id is kept when the token's user cannot be read, so a temporarily
     * unreachable `/users/me` degrades to the previous behaviour rather than to
     * a send with no sender at all.
     */
    private function senderUserId(OAuthConnection $connection, string $token, ?string $lineUserId): ?string
    {
        $tokenUser = $this->tokenUser($connection, $token);
        $tokenUserId = trim((string) ($tokenUser['id'] ?? ''));

        if ($tokenUserId === '') {
            return $lineUserId;
        }

        $lineUserId = $lineUserId === null ? '' : trim($lineUserId);

        if ($lineUserId !== '' && $lineUserId !== $tokenUserId) {
            Log::info('sms.zoom sender substituted with the connected Zoom user', [
                'line_zoom_user_id' => $lineUserId,
                'token_zoom_user_id' => $tokenUserId,
                'token_zoom_email' => $tokenUser['email'] ?? null,
                // Said plainly, because the fix is a human action: reconnect
                // while signed in to Zoom as the line's own user.
                'reason' => 'Zoom only accepts sender.user_id equal to the token owner (error 7639).',
            ]);
        }

        return $tokenUserId;
    }

    /**
     * The request body for Zoom's "Send SMS" endpoint.
     *
     * Kept in its own method with nothing else in it so that the day the live
     * account is connected and a field name turns out to be wrong, the fix is
     * one function and the tests that pin this shape say so plainly.
     *
     * Confirmed against the live tenant on 21 Aug 2026: POST /phone/sms/messages
     * takes
     *
     *   {
     *     "sender":     {"user_id": "<zoom user id>", "phone_number": "+61812345678"},
     *     "to_members": [{"phone_number": "+61412345678"}],
     *     "message":    "..."
     *   }
     *
     * `sender.user_id` is the Zoom user the number is assigned to - it is what
     * `sms:sync-lines` (or the settings page) stamps on SmsLine::zoom_user_id.
     * It is left out of the body when unknown so Zoom's own error says what is
     * missing, rather than an empty string being sent as an id.
     *
     * `to_members` is a list because Zoom models an SMS as a session with
     * members; this module always sends to exactly one, because a thread is one
     * conversation with one number and a group send would have nowhere to land.
     *
     * @return array<string, mixed>
     */
    public function sendBody(string $from, string $to, string $body, ?string $userId = null): array
    {
        $sender = ['phone_number' => $from];

        if ($userId !== null && trim($userId) !== '') {
            $sender = ['user_id' => trim($userId)] + $sender;
        }

        return [
            'sender' => $sender,
            'to_members' => [['phone_number' => $to]],
            'message' => $body,
        ];
    }

    /**
     * Every Zoom Phone user, with the numbers assigned to them.
     *
     * Used by the settings page (to offer real numbers rather than a free-text
     * box) and by `sms:sync-lines`. Failure is reported, never thrown: the
     * settings page has to keep working when Zoom is down.
     *
     * @return array{success: bool, users: array<int, array<string, mixed>>, error?: string}
     */
    public function listPhoneUsers(): array
    {
        $users = [];
        $token = '';
        $pages = 0;

        do {
            $result = $this->request(
                'GET',
                '/phone/users?page_size=' . self::PAGE_SIZE .
                    ($token !== '' ? '&next_page_token=' . urlencode($token) : '')
            );

            if (! $result['success']) {
                return [
                    'success' => false,
                    'users' => [],
                    'error' => $this->errorMessage($result),
                ];
            }

            foreach ((array) Arr::get($result, 'data.users', []) as $user) {
                $users[] = [
                    'id' => (string) Arr::get($user, 'id', ''),
                    'email' => (string) Arr::get($user, 'email', ''),
                    'display_name' => trim(
                        (string) (Arr::get($user, 'name')
                            ?? trim(
                                (string) Arr::get($user, 'first_name', '') . ' '
                                . (string) Arr::get($user, 'last_name', '')
                            ))
                    ),
                    'phone_numbers' => array_values(array_filter(array_map(
                        static fn ($number) => trim((string) Arr::get($number, 'number', '')),
                        (array) Arr::get($user, 'phone_numbers', [])
                    ))),
                ];
            }

            $token = (string) Arr::get($result, 'data.next_page_token', '');
            $pages++;
        } while ($token !== '' && $pages < self::MAX_PAGES);

        return ['success' => true, 'users' => $users];
    }

    /**
     * What went wrong, in words somebody can act on.
     *
     * A code we recognise WINS over Zoom's own text, because Zoom's own text is
     * not always text: a 7037 arrives as `{"code": 7037, "message":
     * "61415033181"}` - the recipient's number, and nothing else - and putting
     * that in a message row's `error` draws **Failed - 61415033181** in the
     * inbox over a refusal that is working exactly as designed.
     * Support\ZoomSmsErrors holds the table and the reasoning.
     *
     * An unrecognised code falls through to `data.message` exactly as it always
     * did: Zoom's own sentence beats a guess of ours, and the whole body is
     * kept verbatim on the result's `raw` either way.
     *
     * @param  array{success: bool, http_code: int, data: mixed}  $result
     */
    public function errorMessage(array $result): string
    {
        $known = ZoomSmsErrors::sentence(ZoomSmsErrors::codeIn($result));

        if ($known !== null) {
            return $known;
        }

        $message = Arr::get($result, 'data.message');

        if (is_string($message) && trim($message) !== '') {
            return trim($message);
        }

        return 'Zoom refused the request (HTTP ' . (int) ($result['http_code'] ?? 0) . ').';
    }

    /**
     * Who the SMS app is connected as, for Settings -> Integrations.
     *
     * The whole point of the probe: an admin who connected while signed in to
     * Zoom as themselves gets a working-looking integration that sends from the
     * wrong number, and nothing else in the UI would ever say so.
     *
     * @param  bool  $fresh  Ignore the cached identity and ask Zoom again.
     * @return array{success: bool, id: ?string, email: ?string, message: string}
     */
    public function userTokenIdentity(bool $fresh = false): array
    {
        $connection = $this->userConnection();

        if ($connection === null) {
            return [
                'success' => false,
                'id' => null,
                'email' => null,
                'message' => 'Not connected. Press Connect while signed in to Zoom as the user who holds the SMS number.',
            ];
        }

        $token = $this->userAccessToken($connection);

        if ($token === null) {
            return [
                'success' => false,
                'id' => null,
                'email' => null,
                'message' => 'The stored authorisation could not be refreshed. Press Connect to authorise again.',
            ];
        }

        $user = $this->tokenUser($connection, $token, $fresh);

        if (($user['id'] ?? '') === '') {
            return [
                'success' => false,
                'id' => null,
                'email' => null,
                'message' => 'Zoom accepted the token but would not say who it belongs to. Check the user:read:user scope is granted.',
            ];
        }

        $email = (string) ($user['email'] ?? '');

        return [
            'success' => true,
            'id' => (string) $user['id'],
            'email' => $email !== '' ? $email : null,
            'message' => 'Connected as ' . ($email !== '' ? $email : $user['id'])
                . ' - every SMS will go out as this Zoom user. If that is not the user who holds the line\'s number,'
                . ' sign out of Zoom, sign in as that user, and press Connect again.',
        ];
    }

    /** True when a user-level token is in play, i.e. sends bypass the S2S app. */
    public function hasUserConnection(): bool
    {
        return $this->userConnection() !== null;
    }

    /**
     * The `zoom_sms` connection a send on this line goes out on, or null.
     *
     *   no line                  the house's newest active connection (null =
     *                            the Server-to-Server path, unchanged)
     *   house line               the line's `oauth_connection_id` while it is
     *                            an active house `zoom_sms` row; else the active
     *                            house connection whose token user is the
     *                            line's `zoom_user_id` (newest first); else,
     *                            with ONE active house connection, that one;
     *                            with two or more and no match, null and the
     *                            send is NOT CONNECTED (4.33.0)
     *   client line              the line's own connection while it is active,
     *                            this client's and a `zoom_sms` one; otherwise
     *                            the client's active `zoom_sms` connection;
     *                            otherwise null, which for a client line means
     *                            NOT CONNECTED and never "use the S2S app"
     *
     * Never throws. This is called on the send path of an app whose
     * `oauth_connections` table may not have been migrated yet, and a missing
     * table must degrade to "no user connection" rather than take the send
     * down with it.
     */
    private function userConnection(?SmsLine $line = null): ?OAuthConnection
    {
        try {
            if ($line === null) {
                return OAuthConnection::getActiveConnection(self::USER_PROVIDER);
            }

            if ($line->isHouse()) {
                return $this->houseConnection($line);
            }

            $clientId = (int) $line->client_id;
            $own = $line->oauth_connection_id !== null ? $line->connection : null;

            // Checked rather than trusted: a pointer is a column somebody could
            // set to another client's row, and a deactivated row is a token the
            // client has already replaced or revoked.
            if ($own instanceof OAuthConnection
                && (bool) $own->is_active
                && $own->provider === self::USER_PROVIDER
                && (int) $own->client_id === $clientId
            ) {
                return $own;
            }

            return OAuthConnection::getActiveConnection(self::USER_PROVIDER, $clientId);
        } catch (\Throwable $e) {
            Log::warning('sms.zoom could not read the user OAuth connection', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * A house line's connection - see userConnection().
     *
     * The pointer is checked rather than trusted, exactly as a client's is: a
     * house line must never send on a client's token, nor on a deactivated
     * row. The user match reads `metadata.token_user.id` in PHP; the house
     * holds a handful of rows.
     */
    private function houseConnection(SmsLine $line): ?OAuthConnection
    {
        $this->houseUserUnmatched = false;

        if ($line->oauth_connection_id !== null) {
            $own = $line->connection;

            if ($own instanceof OAuthConnection
                && (bool) $own->is_active
                && $own->provider === self::USER_PROVIDER
                && $own->client_id === null
            ) {
                return $own;
            }
        }

        $zoomUserId = trim((string) ($line->zoom_user_id ?? ''));

        if ($zoomUserId !== '') {
            $rows = OAuthConnection::query()
                ->forClient(null)
                ->where('provider', self::USER_PROVIDER)
                ->where('is_active', true)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();

            $match = $rows->first(static fn (OAuthConnection $row): bool => trim((string) Arr::get(
                (array) ($row->metadata ?? []),
                'token_user.id',
                ''
            )) === $zoomUserId);

            if ($match !== null) {
                return $match;
            }

            if ($rows->count() >= 2) {
                // Several house users and none of them is this number's: the
                // newest would send as the wrong Zoom user, which Zoom refuses
                // (7639). Not connected instead, so a pool tries another
                // number. With ONE house connection the legacy fallback below
                // stands: that install has only ever had the one user.
                $this->houseUserUnmatched = true;

                return null;
            }
        }

        return OAuthConnection::getActiveConnection(self::USER_PROVIDER);
    }

    /**
     * A usable bearer token for the connection, refreshing first if it is due.
     *
     * The framework has a refresh, but only behind OAuthManager's PROTECTED
     * `ensureValidConnection()` - reachable from `testConnection()` and
     * `syncData()` and from nothing else. Rather than widen that, the same two
     * public pieces it is built from are used here: the provider's
     * `refreshToken()` (which knows the token URL and the client auth) and the
     * model's `updateTokens()` (which persists the result).
     */
    private function userAccessToken(OAuthConnection $connection): ?string
    {
        $due = $connection->expires_at === null
            ? false
            : $connection->expires_at->lte(now()->addSeconds(self::REFRESH_SKEW_SECONDS));

        if ($due && ! $this->refreshUserToken($connection)) {
            return null;
        }

        $token = (string) ($connection->access_token ?? '');

        return $token !== '' ? $token : null;
    }

    /**
     * Swap the refresh token for a new pair, and store BOTH.
     *
     * Zoom rotates the refresh token on every refresh and invalidates the old
     * one immediately, so persisting only the access token would work once and
     * then lock the integration out until somebody re-consented.
     * `OAuthConnection::updateTokens()` writes both.
     */
    private function refreshUserToken(OAuthConnection $connection): bool
    {
        $this->refreshed = true;

        if (! $connection->refresh_token) {
            return false;
        }

        try {
            $provider = app(OAuthManager::class)->getProvider(self::USER_PROVIDER);

            if ($provider === null) {
                Log::warning('sms.zoom has a connection but no registered provider', [
                    'provider' => self::USER_PROVIDER,
                ]);

                return false;
            }

            $tokens = $provider->refreshToken((string) $connection->refresh_token);
        } catch (\Throwable $e) {
            Log::error('sms.zoom token refresh threw', ['error' => $e->getMessage()]);

            return false;
        }

        if (! is_array($tokens) || empty($tokens['access_token'])) {
            $error = null;

            try {
                $error = method_exists($provider, 'lastTokenError') ? $provider->lastTokenError() : null;

                // `invalid_grant` is the stored sign-in dead for good (revoked,
                // rotated away, or expired at Zoom): only a new consent
                // replaces it, so it is recorded on the row for the screens to
                // say "reconnect". Anything else (`invalid_client` is OUR app
                // secret, a network failure is nobody's) is not the
                // connection's fault and stamps nothing.
                if ($error === 'invalid_grant') {
                    $connection->markRefreshRefused();
                }
            } catch (\Throwable $e) {
                Log::warning('sms.zoom could not record a refused refresh', [
                    'connection_id' => $connection->id,
                ]);
            }

            Log::error('sms.zoom token refresh was refused', [
                'connection_id' => $connection->id,
                'error' => is_string($error) ? $error : null,
            ]);

            return false;
        }

        $connection->updateTokens($tokens);
        $connection->refresh();

        Log::info('sms.zoom user token refreshed', [
            'connection_id' => $connection->id,
            'expires_at' => $connection->expires_at?->toIso8601String(),
        ]);

        return true;
    }

    /**
     * The Zoom user the token belongs to, cached on the connection.
     *
     * `GET /users/me` on every send would double the outbound calls for an
     * answer that cannot change while the connection lives, so the id and email
     * are written into the connection's metadata the first time and read from
     * there afterwards. A reconnect makes a new row, so the cache cannot
     * outlive the token it describes.
     *
     * @return array{id: string, email: string}
     */
    private function tokenUser(OAuthConnection $connection, string $token, bool $fresh = false): array
    {
        $cached = (array) Arr::get($connection->metadata ?? [], 'token_user', []);

        if (! $fresh && ($cached['id'] ?? '') !== '') {
            return ['id' => (string) $cached['id'], 'email' => (string) ($cached['email'] ?? '')];
        }

        $user = $this->fetchMe($token) ?? ['id' => '', 'email' => ''];

        if ($user['id'] !== '') {
            $connection->update([
                'metadata' => array_merge($connection->metadata ?? [], [
                    'token_user' => $user + ['fetched_at' => now()->toIso8601String()],
                ]),
            ]);
        }

        return $user;
    }

    /**
     * `GET /users/me` on this token: the id and email, or null when Zoom could
     * not be asked or refused. Shared by tokenUser() and identify().
     *
     * @return array{id: string, email: string}|null
     */
    private function fetchMe(string $token): ?array
    {
        try {
            $response = Http::withToken($token)
                ->timeout(10)
                ->acceptJson()
                ->get(rtrim($this->baseUrl, '/') . '/users/me');
        } catch (\Throwable $e) {
            Log::warning('sms.zoom could not read /users/me', ['error' => $e->getMessage()]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('sms.zoom /users/me was refused', [
                'status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            return null;
        }

        return [
            'id' => (string) ($response->json('id') ?? ''),
            'email' => (string) ($response->json('email') ?? ''),
        ];
    }

    /**
     * The send itself, on the user's token.
     *
     * Http rather than the inherited curl `request()`: that one hard-wires the
     * Server-to-Server token, and this is the one call that must not use it.
     * The return shape is identical, because ZoomSmsTransport, SmsSystemSender
     * and `errorMessage()` all read it.
     *
     * @param  array<string, mixed>  $body
     * @return array{success: bool, http_code: int, data: mixed}
     */
    private function sendAsUser(string $token, array $body): array
    {
        try {
            $response = Http::withToken($token)
                ->timeout($this->timeout ?? 20)
                ->acceptJson()
                ->post(rtrim($this->baseUrl, '/') . $this->sendPath(), $body);
        } catch (\Throwable $e) {
            Log::error('sms.zoom user-token send threw', ['error' => $e->getMessage()]);

            $failure = [
                'success' => false,
                'http_code' => 0,
                'data' => ['message' => 'Could not reach Zoom: ' . $e->getMessage()],
            ];

            // A timeout is not "Zoom is down": the text may already be on its
            // way, which is why the system sender never retries one elsewhere.
            if ($e instanceof ConnectionException
                && (str_contains($e->getMessage(), 'timed out') || str_contains($e->getMessage(), 'cURL error 28'))
            ) {
                $failure['timed_out'] = true;
            }

            return $failure;
        }

        // A 401 means the token died between the expiry check and the call.
        // One refresh, one retry, then give up - `$this->refreshed` makes that
        // true even if the expiry check already refreshed.
        if ($response->status() === 401 && ! $this->refreshed) {
            $connection = $this->userConnection($this->sendingLine);

            if ($connection !== null && $this->refreshUserToken($connection)) {
                $retry = (string) ($connection->access_token ?? '');

                if ($retry !== '') {
                    return $this->sendAsUser($retry, $body);
                }
            }
        }

        if (! $response->successful()) {
            // The code, never the body: a 7037 refusal's body is the
            // recipient's phone number and nothing else.
            Log::error('Zoom SMS send failed on the user token', [
                'http_code' => $response->status(),
                'code' => ZoomSmsErrors::codeIn(['data' => $response->json()]),
            ]);
        }

        return [
            'success' => $response->successful(),
            'http_code' => $response->status(),
            'data' => $response->json() ?? null,
            // Carried so ZoomSmsTransport can read `Retry-After` off a 429 and
            // cool the line for as long as Zoom actually asked for rather than
            // for a number we invented. An EXTRA key: every existing reader of
            // this shape takes `success`, `http_code` and `data` by name.
            'headers' => $response->headers(),
        ];
    }

    /** The SMS send's refusal body can be a phone number - see ZoomApiClient. */
    protected function redactsFailureBody(string $method, string $endpoint): bool
    {
        return strtoupper($method) === 'POST' && $endpoint === $this->sendPath();
    }

    private function sendPath(): string
    {
        $path = (string) ModuleConfig::get('messaging.zoom.send_path', '/phone/sms/messages');

        return $path === '' ? '/phone/sms/messages' : $path;
    }
}
