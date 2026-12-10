# Changelog

Notable changes to `visnsstudio/visns-packages`.

Entries before 4.15.0 were not kept in a file; the git log and the README's
per-module sections are the record for those.

## 4.35.0 — 2026-12-11

System texts (login codes and every other `SmsSystemSender` send) now keep
their wording on their own row, `sms_system_messages.body` (new migration,
nullable), for an application's codes archive; the owner decided keeping it is
fine as long as it never lands in a conversation. Never logged.

The webhook's guard that keeps a code out of the inbox now also claims a
`phone.sms_sent` for a system row already marked `failed` with no provider id,
inside five minutes (was: `queued` only, two minutes). A send whose HTTP call
timed out can still leave Zoom, and its notice was being threaded as "sent from
the Zoom app", code and all. A claimed row is marked sent, takes Zoom's message
id, and takes Zoom's copy of the text when it has none. A row that already
carries another message's id is never claimed.

## 4.34.0 — 2026-12-11

Four tools for SMS campaigns and client-owned templates. No migration; two
config keys, both with defaults in code.

A campaign can be tested: `POST {base}/campaigns/{id}/test` with `{to}` texts
that number exactly what the first recipient would receive (same renderer,
their merge values, the footer), from the campaign's own line and no other. It
is a real text, counted in `SmsLineUsage` and recorded in
`sms_system_messages` as `campaign_test`, but it makes no thread and touches no
recipient, counter or status. A cancelled campaign is 409; an unreadable,
non-mobile or opted-out number is 422 on `to`; more than five tests of one
campaign by one person in ten minutes is 429. A send that did not go answers
`200 {ok: false, reason}`. To make this possible `SmsSystemSender::send()`
takes `any_owner`, which lets the `line` option name a client's line; without
it a client's line is refused as before, and a named line is never retried on
another, so every existing caller is unchanged.

A campaign can be duplicated: `POST {base}/campaigns/{id}/duplicate` makes a
draft named `<name> (copy)` on the same line (only while the actor may still
use it, else 422), with the same body, today's footer and the recipients judged
again against today's opt-out register exactly as a new list is. 201 with the
show payload plus the create endpoint's `report`.

Quiet hours: `messaging.campaigns.quiet_hours` (default 20:00 to 08:00 in
`app.timezone`, null to switch off). A sending campaign sends nothing inside the
window, stays `sending`, and resumes by itself; nothing is paused, retried or
cooled, and the scheduling grace does not apply to the wait. The sender's run
reports `quiet`, and the command prints a line saying so. Scheduling a time
inside the window is 422 on `send_at`. Campaign payloads carry `waiting_label`
and the list's settings carry `quiet_hours`. `Support\SmsQuietHours` holds the
rule and every sentence. Only campaigns are held.

Results: show() carries `campaign.results` (sent, failed, skipped, replied,
opted out, each with a formatted `value_label`) and `campaign.results_note`.
Replied counts texts back on the same conversation within
`messaging.campaigns.reply_window_days` (default 7) of each send; opted out
counts opt-outs in the line owner's register made after the send. Both are
counted in SQL by the new `Services\Sms\SmsCampaignResults`, and recipient rows
carry the same facts as `replied` and `opted_out`. `GET
{base}/campaigns/{id}/export` streams every recipient as CSV with a byte order
mark, merge fields as columns and spreadsheet formulas neutralised.

`SmsTemplateController` has `templateQuery()`, `templateOwner()` and
`mayManageTemplates()` hooks, so a host can give a client its own templates the
way it gives one its own campaigns; the defaults keep the house's behaviour.
Template rows gain `segments_label`.

## 4.33.1 — 2026-12-11

A Zoom SMS sign-in that Zoom has refused for good is now recorded on the
connection, so the screens can say "reconnect" instead of "Connected". In
production a connection's refresh token came back `invalid_grant` (the stored
sign-in is dead and only a new consent replaces it), and the package only
logged it. No migration.

`GenericOAuthProvider::lastTokenError()` answers the OAuth `error` code of the
instance's last refused token request, and null after a success, a request
that threw, or none at all. When a `zoom_sms` refresh is refused with
`invalid_grant`, `OAuthConnection::markRefreshRefused()` stamps
`metadata.refresh_refused_at` (the first refusal's time is kept) and
`refreshRefusedAt()` reads it back. Any other refusal, such as `invalid_client`
(our app secret) or Zoom not answering, stamps nothing, because it is not the
connection's fault. The `sms.zoom token refresh was refused` log line now
carries the `error` code. A renewal that works (`updateTokens()`) removes the
stamp, and a new row never carries one. Tokens, `is_active` and the line a
send goes out on are unchanged.

`IntegrationRegistry::status()` answers `expired` with the label "Sign-in
refused: reconnect" while any active house connection of an oauth2
integration is stamped; a client's rows and inactive rows do not count.

Connecting a house Zoom user (`storeHouseConnection()`) now retires another
active house row that still cannot say whose it is and carries the stamp: it
could never send again nor learn its user, so it would otherwise sit beside the
new connection for ever. A refused row whose user is known stays active until
that user reconnects. The `sms.zoom house connection stored` log line counts
them as `retired`.

## 4.33.0 — 2026-12-10

Several Zoom users can send for the house, every line counts what it sent
today, and login codes rotate across a pool of numbers so no one Zoom user
reaches its daily cap (about a thousand texts) while another sits idle. An
installation that changes nothing sends exactly as before: the multi-user
switch is off, and with no line in a pool a code goes out on the same line it
always did. Run the two new migrations.

### Added

- **`2026_12_10_100000_create_sms_line_usage_table`** (`sms_line_usage`,
  `messaging.tables.line_usage`): one row per line per day, unique
  `(line_id, day)`, `day` in the application's timezone.
- **`2026_12_10_100010_add_pool_to_sms_lines_table`**: `pool_codes`,
  `pool_bulk` (both default false) and `daily_cap` (nullable) on `sms_lines`.
  Not mass assignable (`SmsLine::POOL_COLUMNS`); written only by
  `SmsLinePool::configure()`.
- **Several house Zoom users** behind `messaging.zoom.multi_user` (default
  **off**). With it on, the `zoom_sms` OAuth callback goes through
  `ZoomSmsClient::storeHouseConnection()`: Zoom is asked who the token
  belongs to first (`identify()`, `GET /users/me`), an unanswered question
  changes nothing and fails the connect, and only that Zoom user's earlier
  connection is replaced (`OAuthConnection::storeUserConnection()`). A house
  line sends on its `oauth_connection_id` when that is an active house
  `zoom_sms` row, else on the house connection whose token user is the line's
  `zoom_user_id`, else (with ONE house connection) on that connection as
  before; with two or more and no match the send is not connected (see
  Changed). With one house connection nothing changes. The deauthorization webhook already
  matched by Zoom user and is unchanged.
- **`Services\Sms\SmsLineUsage`**: `record()`, `today()`, `todayFor()`.
  Counted where Zoom accepted a send (all three `sendSms()` paths), on the log
  transport and the system sender's log path, and for a text sent from the
  Zoom app that the webhook records. Never for a refusal, never twice for a
  confirmation of our own send. A no-op until migrated; never throws.
- **`Services\Sms\SmsLinePool`**: roles `codes` and `bulk`; `members()`,
  `eligible()` (drops cooling lines and lines at their cap, least used first),
  `pick()` (least used, except a person's codes stay on the number that sent
  their last one within `messaging.pool.sticky_margin`, 25), `capFor()`
  (`daily_cap` else `messaging.pool.daily_cap`, 900; campaigns on a line that
  also sends codes stop `messaging.pool.codes_reserve`, 300, short), and
  `configure()`. A client's pool and the house's never share a number.
- **`sms:pool`** (list; `add <number> --codes|--bulk [--cap=]`;
  `remove <number> [--codes] [--bulk]`; `--dry-run`) and **`sms:connections`**
  (the house's or `--client=`'s Zoom SMS connections, the Zoom user each is,
  and the numbers that send on each; `--deactivate=<id> [--force]`). Neither
  prints a token.
- **`SmsSystemSender::send()` options**: `line` (a house line to send on, and
  only that one; a client's line is refused, nothing written), `timeout`
  (seconds) and `retry` (default true). With any house line in the codes pool
  the text rotates across the pool, and an exhausted pool answers `throttled`
  without writing a row. After a send that cannot have left the building
  (throttled, not connected) it is tried ONCE more on another pool number,
  with a row of its own; never after a timeout, a refusal or a block. A 429
  cools the line for `Retry-After`; a code listed in
  `messaging.zoom.limit_codes` (empty by default) cools it for 15 minutes.
- **`SmsSystemResult::$outcome`** (`sent`, `blocked`, `throttled`,
  `rejected`, `unavailable`, `timeout`, `not_connected`, `invalid_number`),
  `$httpCode` and `$lineId`; existing construction keeps working.
  `ZoomSmsErrors::outcomeOf()` is the one reading of a send result.
- **`ZoomSmsClient::withTimeout()`**: the user-token send uses it instead of
  20 s; the Server-to-Server path sets `CURLOPT_TIMEOUT_MS` only when it is
  set. A timed-out send carries `timed_out: true`.
- `ZoomSmsTransport::retryAfterFrom()`, `SchemaColumns::hasTable()`,
  `ZoomSmsClient::sendingConnectionFor()`.

- **Campaign rotation** (`Services\Sms\SmsCampaignRotation`, the one
  reading the sender, `SmsBulkPacing::waitingFor()` and the ETA share). A
  campaign whose own line is in its owner's bulk pool sends across that pool:
  somebody with an established conversation on one of the pool's numbers (an
  inbound message, or an outbound one that was sent or delivered) is texted
  from that number only, and WAITS (pending, retries untouched) while it
  cannot send; everybody else goes out on the least used number that is not
  cooling, is under its bulk cap and has campaign allowance left. A pool
  number found not connected is set aside for the rest of the run (logged
  `sms.campaign pool line not connected`); the campaign pauses only when every
  number has been. A 429 cools the number that met it. A campaign on a line
  outside the bulk pool sends exactly as before.

### Changed

- **`SmsBulkPacing::usedToday()`** counts a line's sent campaign recipients
  by the line their thread is on (the SENDING line), falling back to the
  campaign's line for a recipient with no thread. For a campaign that does not
  rotate the number is the same as before. `waitingFor()` answers for a
  rotating campaign only when no pool number can send (the first cooldown to
  end, else "after midnight"); `minutesRemaining()` reads the whole pool's
  day.
- **A house line whose Zoom user matches none of two or more active house
  connections is not connected** (`ZoomSmsClient::HOUSE_USER_NOT_CONNECTED`)
  instead of sending on the newest connection, which would be the wrong Zoom
  user (7639). With one house connection the fallback is unchanged.
- A refused SMS send is logged with its HTTP status and Zoom's code only,
  never Zoom's body (a 7037 refusal's body is the recipient's number), on the
  user-token path and on the Server-to-Server path for the send endpoint.

## 4.21.0 — unreleased

### Added

- **Billing module (`billing`, Stripe subscriptions), off by default.** A CRM
  catalogue of features (`billing_features`) pushed to Stripe as one Product
  with a monthly and an optional annual Price each; hosted Checkout in
  `mode: subscription` with no `payment_method_types`; the hosted Customer
  Portal; and a signed webhook (`POST api/billing/stripe/webhook`,
  `billing.stripe-signature`) that mirrors each subscription
  (`billing_subscriptions`) from a fresh retrieve, so delivery order does not
  matter. Event ledger `billing_events` (ids, never payloads; redeliveries
  answer 200 `duplicate`; a failed handler answers 500 and reruns on retry),
  `billing_checkouts`, `billing_customers` (per Stripe mode), append-only
  `billing_comps` and `billing_entitlement_log`. Migration
  `2026_10_31_100000_create_billing_tables.php`.
- **The entitlement rule** in `Services\Billing\Entitlements::has()`: an
  active, trialing or past_due subscription whose period has not ended and
  whose first payment settled, or a current comp. Access is kept through
  `past_due`, withdrawn at `canceled` or `unpaid`.
- **`Contracts\BillableResolver`** (`billing.hooks.billable`): the host names
  the billable party and who may commit it to a charge.
- **`Controllers\BillingPortalController`**, for the host to extend and mount
  behind its own client guard (features, checkout, checkout poll, Customer
  Portal). The staff API under `ajax/billing/*` behind
  `billing.permissions.manage` (default `Settings`).
- **The `stripe` integration** (restricted key, webhook secret, mode, GST tax
  rate id, portal configuration id), declared by the package when the host
  has none, with `Services\Billing\Probes::stripe`. API version pinned in
  `StripeClientFactory::API_VERSION` (`2026-10-28.endive`, stripe-php 22.1.0).
- **`Tests\FakesStripe` / `Tests\FakeStripe`**: a scripted Stripe under the
  SDK (`ApiRequestor::setHttpClient()`) that throws on any unscripted request
  and enforces Stripe's rules, `payment_method_types` refused first.
- **`Events\BillingAttention`** (refund, dispute, early fraud warning, and
  `handler_failed` when a webhook handler throws; ids and the event type only)
  and **`Events\BillingEntitlementChanged`**.
- **Subscribe over a dated comp.** A comp ending 48 hours or more away is sent
  as `subscription_data.trial_end`; the trial's fulfilment stretches the comp
  to 7 days past the trial end, and the first settled payment ends it
  (`billing_comps.end_reason = first_payment`). Open-ended comps still refuse.
  The portal's feature list gains `can_subscribe`, `included_until` and
  `billing_starts_at`.
- **Integrations: a `validate` hook.** An integration definition may name a
  static callable that receives the credentials as they would be saved and
  answers null or a refusal sentence (422). Stripe uses it to refuse `sk_`.

### Requires

- `stripe/stripe-php` ^22.

## 4.20.1 — 2026-10-28

### Fixed

- **An archived SMS thread no longer counts as unread for anybody.**
  `SmsThread::unreadCountsFor()` (the header badge's `status.unread_total`,
  `/unread`, the per-line counts) and `unreadCountFor()` skip threads with an
  `archived_at`. The inbox's All and Unread views already hid archived
  threads, so a thread archived with a reply still unread left a number on
  the badge that no list could show or clear — four people carried a stuck
  "1" for weeks over one thread. Read marks are untouched: un-archiving
  restores the count, and a reply un-archives the thread as before.

## 4.19.2 — 2026-10-17

### Changed

- **`app_deauthorized` deletes the Zoom user's data, not only the tokens.**
  The flow, end to end: Zoom posts `app_deauthorized` to `api/zoom/webhook`
  (signature checked as for every event) → every `zoom*` connection whose
  `metadata.token_user.id` is that user is deactivated, `access_token` emptied,
  `refresh_token` and `expires_at` nulled → **`metadata.token_user` (the user's
  id, name and email) and `metadata.phone_numbers` are now removed**, other keys
  kept, `deauthorized_at` / `deauthorized_by_zoom` added → one
  `OAuthConnectionDeauthorized` event per row → answered 200 and ledgered as
  before. A second delivery for the same user matches nothing (the profile it
  matched on is gone) and answers `connections: 0`.

### Added

- **`Events\OAuthConnectionDeauthorized`** `(connectionId, provider, clientId,
  providerUserId)`, ids only, dispatched after each row is saved, so a host
  application can remove what it holds about the connection (e.g. detach the
  client's `sms_lines`). The package itself still never deletes the row or
  touches a line.

## 4.19.1 — Zoom App Deauthorized

### Added

- **`app_deauthorized` on the Zoom webhook.** When a Zoom user removes the
  Marketplace app, every `oauth_connections` row with a `zoom*` provider whose
  `metadata.token_user.id` is that user (house and client rows alike) is
  deactivated: `is_active` false, `access_token` emptied (NOT NULL column),
  `refresh_token` and `expires_at` nulled, and `deauthorized_at` /
  `deauthorized_by_zoom` added to `metadata` with its other keys kept. Rows are
  never deleted (`sms_lines.oauth_connection_id` references them). Handled
  regardless of `messaging.enabled`, always 200, ledgered as outcome
  `deauthorized` with meta `{user_id, connections}`, one
  `zoom.webhook app deauthorized` log line. Subscribe the Marketplace app to
  the App Deauthorized event. No migration.
- **`WebhookLedger::meta(array)`**, merging identifiers and counts into a
  delivery's meta.

## 4.19.0 — client-owned SMS lines

A host application can give one of its clients a line of their own, sending
from the client's own Zoom tenant on the client's own user-level connection,
with the campaign and opt-out screens scoped to that client. Every existing
caller keeps the house's behaviour. Run the new migration.

### Added

- **`2026_10_14_100000_add_client_scope_to_sms_tables`.** `client_id` on
  `sms_lines`, `sms_templates` and `oauth_connections` (NULL = the house),
  `oauth_connection_id` on `sms_lines`, `created_by_name` on `sms_campaigns`,
  and `client_id` (NOT NULL, `0` = the house) on `sms_opt_outs`, whose unique
  key moves from `number` to `(client_id, number)` —
  `sms_opt_outs_client_number_unique`. Idempotent, guarded per column and
  index, runs on SQLite and MySQL; `down()` reverses it, but keeps the
  composite key where a number is by then opted out of two registers. Until it
  has run, every read treats every row as the house's (`Support\SchemaColumns`),
  so updating the package before migrating changes nothing.
- **Scopes.** `SmsLine::house()` / `forClient()` / `isHouse()` /
  `connection()`, `SmsTemplate::house()` / `forClient()`,
  `SmsOptOut::forClient()`, `OAuthConnection::forClient()`.
- **`OAuthConnection::getActiveConnection($provider, ?int $clientId = null)`
  and `storeConnection(…, ?int $clientId = null)`.** Null is the house;
  storing a client's connection deactivates only that client's previous one,
  and is refused (throws) before the migration has run rather than being
  stored as the house's.
- **Controller hooks.** `SmsCampaignController::lineQuery()`,
  `campaignQuery()`, `optOutClientId()`, `actor()`;
  `SmsOptOutController::optOutClientId()`, `actor()`. Every action goes
  through them; a campaign or opt-out row outside the scope is a 404, a
  `line_id` outside `lineQuery()` a 422 *"That line is not available."*
- **Campaign payload `user_name`**, and `user: {id: null, name}` for a
  campaign created by an actor who is not a user.
- **`ZoomWebhookSecret::candidates()`** and **`messaging.zoom.webhook_secrets`**
  (default `[]`): the signature middleware accepts a delivery signed with any
  candidate — the call queue's own first, then a `zoom_sms` integration's
  `webhook_secret` field when the host declares one, then the config list —
  and the URL-validation answer is signed with the one that matched.

### Changed

- **Staff surfaces are house-only, manage permission or not.**
  `SmsLine::scopeVisibleTo` and `SmsThread::scopeVisibleTo` exclude client
  lines; `GET {base}/lines`, the line settings and template screens, the
  house campaign and opt-out endpoints and the broadcast channel follow. The
  channel now also requires the line to exist for a manager (it admitted any
  id).
- **`SmsCampaignController::store()`** answers *"That line is not available."*
  where it said *"That line no longer exists."* — one sentence for a deleted
  line and somebody else's.
- **`SmsLineResolver::resolve()` answers a house line only**, including when
  `messaging.system_line` names a client's number; **`sms:sync-lines`** skips
  client lines.
- **`ZoomSmsClient::sendSms()` takes the line** (fifth argument, optional). A
  client line sends on its own active connection or the client's active
  `zoom_sms` connection, never the house's or the Server-to-Server app; with
  neither it answers `not_connected`, `ZoomSmsTransport` stores the message
  `not_connected`, and a campaign on that line pauses with
  `ZoomSmsClient::CLIENT_NOT_CONNECTED`. A house line is unchanged.
- **Opt-outs are per client.** `SmsOptOuts::isOptedOut()`, `optedOutAmong()`,
  `record()` and `release()` take a client id last (default `0`); a keyword on
  a client's line and a client's campaign use the line's owner.

Tests: `Messaging\MessagingClientLinesTest` (21). The messaging harness now
also builds `oauth_connections` and runs the new migration.

## 4.18.0 — a page-size ceiling, and `{slug}` in record URLs

### Added

- **`{slug}` in the two configured record URLs.** `universal_search.sources[].url`
  and `vault.client.url` accept `{slug}` beside `{id}`: the row's (or the
  client's) `slug` attribute. **`{slug}` falls back to the id** where the slug
  is empty or the model has no such attribute, because an id URL always
  resolves in a host that accepts slugs and a blank segment never does. `{id}`
  is unchanged. The vault looks the clients' slugs up once per page
  (`primeClientSlugs()`), not once per entry, and only when the pattern names
  `{slug}`. One implementation: `Support\RecordUrl`.
- **`max_page_size`** (default 200, `VISNS_MAX_PAGE_SIZE`).

### Fixed

- **A list endpoint's page size is capped.** `DynamicController::table()` and
  `list()` paginated by whatever `take` arrived, so `take=100000` was the whole
  table in one response; so did the roles, permissions and audit tables.
  `Support\PageSize` is the one reading now: an absent `take` keeps the
  endpoint's default (10), a non-numeric or non-positive one is the default,
  and a larger one is capped to `max_page_size` — capped, never refused, so a
  grid asking for 500 still draws. `paginateAndRespond()` clamps whatever it
  is handed, so no path into it can skip the ceiling. (The vault and messaging
  lists already capped `per_page` at 100 and are unchanged.)
- **The vault test harness ran the module's later migrations.** It built
  `vault_entries` and `vault_access_logs` from their create migrations only,
  so every test reaching the `client_id` or `meta` columns answered 500 — 21
  failures that had nothing to do with the code under test. The suite is down
  to the three known `PhonePresenceTest` failures.

Tests: `Security\PageSizeCapTest` (5), `Search\RecordUrlTokenTest` (4).

## 4.17.5 — email campaign blocks survive a save

### Fixed

- **Editing an email campaign's blocks no longer blanks them.**
  `EmailCampaignController::update()` and `storeTemplate()` filled the model
  from the validated array, and with `content.*.type` among the rules
  Laravel's `validate()` returns only the validated keys — so a save stored
  `[{"type":"heading"},{"type":"text"},…]` with every heading's words, every
  paragraph and every button's label and link gone, and the editor reopened
  blank. Only the starter layout written at create survived. The type of each
  block is still checked; the blocks themselves are read off the request.
  Found on 2026-09-30 while photographing the editor for the host wiki.
  `EmailCampaignModuleTest::test_editing_the_blocks_keeps_their_words` fails
  against 4.17.4.

## 4.17.4 — security

A second pass over sign-in secrets and the dynamic entity endpoints. Existing
screens keep working; the behaviour changes are listed below.

### Fixed

- **"Remember this device" is proven by a secret.** A remembered device was
  recognised by a hash of its User-Agent and IP, which anybody who knows both
  can reproduce. Remembering a device now mints a random token, stores only its
  SHA-256 in `two_factor_remember_tokens.token` (the existing column; no
  migration), and hands the token to the browser in an HttpOnly, SameSite=Lax
  cookie (`visns_2fa_remember`, Secure on HTTPS, 30 days). A login skips the
  second factor only when that token matches an unexpired row for the same
  user; the device identifier is kept as an extra condition. The API challenge
  returns the token as `two_factor_remember_token` and `POST /api/login` accepts
  it back under the same name. `TwoFactorRememberToken::findValidTokenByDevice()`
  is deprecated and always answers null; use `findValidTokenForDevice()`.
  Disabling two-factor, and a password reset, forget every remembered device.
- **Password reset codes are hashed, expire, and go to the account.** Only the
  SHA-256 of the code is stored in `password_resets`. A code older than
  `auth.reset_expire_minutes` (new, default 60) is refused and deleted. The
  link is mailed to the resolved account's own `email`, not the typed address
  (the non-production redirect to `auth.mail_to_dev` and
  `auth.reset_key_by_resolved_email` are unchanged). A successful reset deletes
  every outstanding code for the account and cycles its `remember_token`. An
  unknown address answers exactly as before.
- **Filters and sorts cannot read hidden columns.** A dynamic-entity filter
  (plain, `relation.column`, or `whereHas` with a column, `orKey` included) or
  sort key (own column, table-qualified, JSON base, or `relation.column` in
  `HasRelationshipSorting`) naming a column the target model hides, or one
  `Support\ReportSchemaPolicy` denies by name, is skipped and logged. Shared in
  the new `Support\ColumnExposure`. The dropdown's `fields` and sort field
  follow the same rule.
- **`columns` no longer switches off `excludedFields()`.** Exclusions always
  apply; a requested column that is excluded, hidden or secret is dropped from
  the select and the rest of the request still narrows it.
- **The generic import writes only a configured model's fillable columns.**
  `ImportController::processImport` resolves the target to a model from the new
  `import.models` config (target => model class) or a `dynamic_entities` entry
  whose table it is, and answers 422 otherwise. Each row is filtered to the
  model's `$fillable` and saved through the model. The request's `model_config`
  only supplies validation hints.
- **A filter through an unknown relation matches nothing.** A `whereHas` /
  `whereDoesntHave` / `relation.column` filter naming something
  `Support\RelationGuard` rejects now adds an always-false condition instead of
  being skipped, which widened the result set. An unknown sort relation is
  still ignored.
- **Merge `field_overrides` are limited to `$fillable`**; other keys are
  ignored and logged.
- **Zoom webhook replays are skipped.** After a delivery verifies, its
  signature is remembered in the cache for the timestamp window; the same
  delivery again inside it is answered 200 `{"status":"duplicate"}` and not
  processed. Needs a cache store the web workers share.
- **The OTP request endpoint does not reveal which addresses exist.** An
  unknown address and a contact with no portal account both answer 404 with the
  `contact_not_found` message. `otp.expose_code_outside_production` now
  defaults to false.

### Behaviour changes

- Every remembered two-factor device is forgotten on upgrade: users complete
  the challenge once more. API clients must keep `two_factor_remember_token`.
- Reset links issued before the upgrade stop working (their rows hold the
  plain code); a new request works.
- Staging no longer echoes `dev_otp` unless `otp.expose_code_outside_production`
  is set to true.
- The OTP request answers 404 (was 403, `no_portal_access`) for a contact with
  no portal account.
- A grid filter through a name that is not a relation returns no rows instead
  of all rows.
- An import to a target not in `import.models` and not a dynamic entity's table
  is refused with 422; columns outside `$fillable` are no longer written.

### New config

- `auth.reset_expire_minutes` (60)
- `import.models` (`[]`)

Tests: `tests/Platform/Security/AuthSecretsTest.php` (14),
`HiddenColumnExposureTest.php` (9), `ImportHardeningTest.php` (4),
`ZoomWebhookReplayTest.php` (3), `MergeOverrideTest.php` (1); updated
`RequestInputHardeningTest`, `PasswordResetTest` and `OtpModuleTest`. The
CallQueue webhook test helpers now stamp an `event_ts` on each delivery, as
Zoom does, so two deliberate deliveries are not read as a replay. The suite's
`memory_limit` is raised to 512M in `phpunit.xml`.

## 4.17.3 — security

### Fixed

- **The OAuth leg of an integration needs a signed-in user who may manage
  integrations.** `integrations/oauth/{provider}/authorize` and `/callback`
  answered a guest, and the state they checked was a cache key tied to nobody,
  so anybody could run the consent leg with an account of their own and
  replace the organisation's connection. Both routes are now behind `auth`,
  every OAuth action checks `integrations_permission` through the new
  `Support\IntegrationsGate` (shared with `IntegrationsController`), and the
  state records the user who started the flow: the callback is accepted only
  from that user, once, within ten minutes.

## 4.17.2 — security

Request input reached three unsafe places in the dynamic entity controller.
Existing screens keep working; one behaviour changes (nested writes) and has a
switch.

### Fixed

- **A relation name from a request must be a real relation.** Eloquent
  resolves `whereHas`, `whereDoesntHave`, `with`/`load` and `$model->name()`
  by calling the method of that name, so a request could call any public
  zero-argument model method. The new `Support\RelationGuard` decides, without
  calling anything, whether a name is a relation: listed in the model's own
  `loadableRelations()`, `getSortableRelationshipFields()` or a new optional
  `$filterableRelations` property, or a public, parameterless, user-land method
  whose return type is a `Relation` (or, untyped, whose body returns one of
  Eloquent's relation builders). It guards the `whereHas` / `whereDoesntHave`
  filters (dropdowns included), the dotted `relation.column` filter, the merge
  endpoint's `relationships` (422 for an unknown name, before anything moves),
  nested objects on store/update, the file-relation fields on store, update
  and `updateGallery` (422), `dropdownWithGroups`' `fields`, the JSON
  sub-resource `key` / `dataKey` (`DynamicJsonController`, must be a column),
  and relationship sorting in `HasRelationshipSorting`. Unknown names are
  skipped and logged.
- **Nested writes respect `$fillable` and never write unrelated rows.** A
  nested BelongsTo carrying the related key now only sets the parent's foreign
  key (when that row exists); the looked-up row is never written. Writing
  attributes onto a related row is opt-in per entity with
  `entity_config.<entity>.nested_writable` (default none), goes through
  `fill()`, and only ever writes the row already related to the record (or a
  new one when there is none). A key that is not a relation is left to the
  ordinary fill.
- **No request text is interpolated into SQL.** The `contain_json` filter
  checks its column against the schema, allows only `[A-Za-z0-9_]` path
  segments and binds the path; `isValidColumn()` validates the base column and
  segments of a `column->path` instead of accepting any `->`; JSON sorting
  checks the column and segments and binds the path; the sort direction is
  normalised to `asc`/`desc` in `scopeCustomOrder` and in the controller; a
  relationship sort checks its column against the related table; and a dotted
  sort key that is neither a relation, a JSON column nor this table's own
  qualified column is ignored instead of reaching the database.

Tests: `tests/Platform/Security/RequestInputHardeningTest.php` (12) and
`tests/Platform/Security/RelationGuardTest.php` (5).

## 4.17.1 — security

### Fixed

- **The package `User` model no longer serialises a secret.** `$hidden` now
  carries the Microsoft sign-in tokens (`provider_token`,
  `provider_refresh_token`), the two-factor secret and recovery codes, the
  code-channel token, `otp_code` and `api_token`; before this every payload
  that serialised a user (profile, user grids, eager-loaded owners and
  assignees) carried the first two in plaintext.
- **The sign-in tokens are encrypted at rest** with `Casts\EncryptedOrPlain`,
  which still reads a token written before the cast and re-encrypts it on the
  next save. An application with existing rows can encrypt them in place; the
  omnia-global-app migration `2026_09_27_100000_encrypt_stored_oauth_tokens`
  is the worked example.
- **The same columns are kept out of the audit trail** (`$auditExclude`).

Tests: `tests/Platform/Security/UserSecretsTest.php` (2).

## 4.17.0 — security

A security review of the package's routes. Every change keeps existing screens
working; two defaults change, and both have a switch.

### Changed — defaults

- **Self-registration is off** (`auth.registration_enabled`,
  `VISNS_REGISTRATION_ENABLED`). `POST /register` and `POST /api/register`
  answer 404 until an application turns it on. A registered account passes
  every route gated on `auth` alone, and nothing in visns-components calls
  these routes — the stack signs people up by invitation.
- **Sign-in, password reset, two-factor and registration are rate limited**
  (`auth_throttle`, default `throttle:visns-auth`): ten a minute per address
  and IP (a two-factor post is keyed on its session), plus sixty a minute per
  IP. An application defining its own `visns-auth` limiter keeps it; null
  turns the throttle off.

### Fixed

- **The file, role, permission, PDF, notification and two-factor routes need
  a signed-in user** of their own, instead of relying on each application's
  `routes_middleware` carrying `auth`. `ajax/user/profile` still answers a
  guest with its empty payload, which the sign-in screen reads. Roles and
  permissions take `roles_middleware` (default `['auth']`; add your
  administrator permission).
- **PDF routes never evaluate PHP.** Every render forces `isPhpEnabled` off,
  PDF JavaScript and debug temp files off, and reads confined to `public/`
  unless a call site names its own root; the `options` a caller posts to
  `generate-from-html` are limited to layout keys. Remote images stay on by
  default for S3-hosted pictures (`pdf.remote_enabled`).
- **`ajax/files/downloadByPath` reaches only a path the `files` table knows**,
  refuses traversal, and always sends an attachment with a filename that
  cannot break the header. DataGrid's use (a file row without its id) is
  unchanged.
- **`DynamicController` copies only a fresh upload** (`tmp/<uuid>`, as Vapor
  issues) onto a record. A posted key naming any other object in the bucket
  used to be copied onto the record and then downloadable from it —
  `DynamicJsonController` already refused this.
- **The free-form report builder hides credential tables and secret
  columns** (`Support\ReportSchemaPolicy`): sessions, tokens, password resets,
  integration settings, the vault, jobs; and any column named like
  `password`, `*_token`, `*_secret`, `api_key`, `credentials`. They are left
  out of every listing and a query naming one — main table, join, column,
  formula, filter, sort or distinct field — is refused with a 422 before any
  SQL runs. `report_builder.denied_tables` / `denied_columns` add to it and
  `allowed_tables` narrows it to a list. The semantic (v2) builder is
  unchanged; it only names what the registry declares.

### Added

- `entity_default_middleware` (default `['auth']`): what a dynamic entity with
  no middleware of its own gets.

Tests: `tests/Platform/Security` (13).

## 4.16.0

### Added — Email campaigns (`email_campaigns`), on Resend Broadcasts

Off by default. A newsletter manager in the shape of the popular ones:

- **Lists** — built from the host's contacts through an `EmailContactSource`
  (`email_campaigns.contact_source`), or imported from a spreadsheet. Each list
  is a Resend **segment**; `email-campaigns:sync` (schedule it every minute —
  there is no queue worker assumed) pushes members at `sync.per_second` inside
  a `sync.seconds` budget, and a 429 ends the tick without failing anybody.
  A CRM list is refreshed on demand: new people added, departed people removed.
- **A block editor's renderer** — heading, text, image, button, divider,
  spacer, columns — rendered server-side to table-based email HTML with the
  brand block (`email_campaigns.brand`). Rich text is cleaned (no script, no
  handlers, no `javascript:`), and the footer with the physical address and
  `{{{RESEND_UNSUBSCRIBE_URL}}}` is always added — it is not a block anybody
  can delete. `{first_name}` style merge tags become Resend's triple-brace
  syntax with a fallback.
- **Send test, schedule, send now, cancel, duplicate, templates.** Every
  blocker is reported at once as a sentence.
- **Reports** off the Resend webhook (`api/resend/webhook`, Svix-verified):
  delivered, opened, clicked, bounced, complained, unsubscribed, per campaign.
  A `contact.updated` unsubscribe and a complaint take the person off every
  list's future sends.

Permissions `Email Campaigns Access` / `Email Campaigns Manage` are the host's
to seed. The button and link colour is `brand.button` separately from the
accent, because a brand green is rarely 4.5:1 on white.

## 4.15.4

### Fixed — Call queue: an answered call stayed on everybody else's screen for two minutes

Product owner: *"a call rang and I picked it up but the call pop on other user
browser did not dismiss for about 2 minutes"*. Read off production's ledger
(2026-09-17, call `7686398976166803828`, a direct call to one extension with two
devices):

| received | event | device | outcome |
| --- | --- | --- | --- |
| 15:13:45.000 | `callee_ringing` | A | `ringing_recorded_direct` |
| 15:13:57.000 | `callee_ringing` | B | `ringing_recorded_direct` |
| 15:13:57.000 | `callee_answered` | B | `answered` |
| 15:13:57.000 | `callee_ended` | A | **`ended_leg`** |
| 15:16:30.000 | `callee_ended` | B | `closed` |

**Zoom delivered device B's ring and its answer in the same millisecond, to two
PHP-FPM workers.** `handleClosingEvent()` DELETES the live row on an answer; the
ring, a moment behind, ran `updateOrCreate(['call_id' => …])`, found nothing and
**created the row again** — a brand new ringing call, broadcast to every browser,
for a conversation already in progress. The fourth line is the proof: device A's
`callee_ended` found a row with a leg "still ringing" and kept it, where
`closed_no_match` would have been the honest outcome. Nothing was ever going to
close that row, so the card sat there until `max_ringing_seconds` (120) expired
it. The browsers' 30-second reconcile could not help: the server agreed the call
was live.

Answering deletes the row, so the row cannot remember it was answered. **A
short-lived cache marker does** (`call_queue.answered_grace_seconds`, **10**; 0
switches it off), and the order of operations is the guarantee:

- the answer writes the marker **before** it reads or deletes the row;
- the ring looks for it **before it writes**, and **again after its row lock and
  before it broadcasts** — and a ring whose row was deleted under it (the lock
  finds nothing) is no longer broadcast from a stale model either.

Whichever way the two requests interleave, either the answer's delete removes
the ring's row or the ring's second look sees the marker and removes it itself.
Both are recorded as **`ringing_after_answer`**, which the diagnostics panel draws
in its neutral grey. The one interleaving left is a few instructions wide and
leaves a card with **no row behind it**, which the pop's own reconcile clears.

**Only an answer leaves the marker, never an `ended`.** A call that ends and rings
again under one `call_id` is something Zoom really does — a sequential ring moving
from the desk phone to the mobile, a queue re-offering a call — and that ring
must still pop. A transfer of a call somebody has just answered rings later than
ten seconds and pops as before.

The marker needs a cache store every worker shares (`database`, `redis`, `file`);
`array` is per-process and would make the guard a no-op outside a test suite.

Tests: seven in `DirectCallPopTest` — the ring after the answer, the row deleted
under the ring, the marker appearing mid-ring, the window expiring, `ended`
leaving no marker, another call unaffected, and the switch. The first three fail
against 4.15.3.

## 4.15.3

### Fixed — Call queue: the pop had no Pick up button, because Zoom never sent the queue's id

Product owner, after the first successful queue pop on production: *"can we look
into picking up the call with the call pop"*. The Test Dev queue was configured —
`queue_id = "-pi2RsyBTTmgvi128QR9Bg"`, `pickup_code = 3288` — and the card came up
with no button on it.

**Zoom's `phone.callee_ringing` for a queue-distributed leg does not identify the
queue.** The whole of the `forwarded_by` node, verified on production:

```json
{ "name": "Test Dev Call Queue", "extension_type": "callQueue", "extension_number": "805" }
```

No `id`, no `extension_id`. `ZoomWebhookController::resolveQueue()` read only
those two, so the live row stored `queue_id` null with the name resolved,
`ZoomLiveQueueCall::present()` had nothing to key the pickup-code map with, and
the card had no code to offer. `isExcludedQueue()` was blind for exactly the same
reason, so **a queue the operator had opted out of popped anyway** — the same
fault, quieter.

The queue LISTING carries the id, the name and the extension number together, so
the bridge is built where they are all in our hands:

- **`zoom_call_queue_settings.extension_number`** (string 16, nullable, indexed) —
  migration `2026_09_16_100000_add_extension_number_to_zoom_call_queue_settings_table`.
  Written by the settings page from Zoom's own listing, on the existing rows only
  (a queue nobody has configured has nothing to look up), and published on the
  settings payload — including from the stored copy when Zoom is unreachable,
  which is the one day that column has nothing else to show.
- **`ZoomCallQueueSetting::idsByExtensionAndName()`** — both maps behind a
  ten-minute cache (`call_queue.queue_id_cache_ttl`, forgotten on every settings
  save). **No Zoom API call on the webhook path**, which matters more here than
  anywhere: Zoom retries a webhook it is not answered promptly and disables the
  subscription after enough failures.
- **`resolveQueue()`** resolves an id when the node carries none — by extension
  number first, compared EXACTLY (an extension number is an identifier, and `805`
  is not `0805`), then by name, compared case-insensitively (a display name's case
  is not meaningful, and MySQL folds it while SQLite does not). The resolved id is
  the real one and feeds `queue_id`, `pickup_key` and the exclusion check alike.
  The `direct` pseudo-row is excluded from both maps: a queue genuinely called
  "Direct calls" must not inherit the account-wide direct pickup code.

A node matching neither an extension nor a name keeps today's behaviour exactly —
named, popped, no pickup key — because a queue nobody has configured has no code
to offer and one fewer button is better than no card.

Tests: `CallQueueWebhookTest` (+6 — resolution by extension, the exact-match rule,
resolution by name, neither, the exclusion, and the direct pseudo-row),
`CallQueueSettingsTest` (+4 — the stored number, the unreachable fallback, no row
for an unconfigured queue, and the cache flush that makes a newly learnt number
work on the next call rather than in ten minutes).

## 4.15.2

### Fixed — Messaging: Zoom's own STOP block, and the red bubble it drew

Production, 11 Sep 2026 15:37. A campaign recipient replied "Stop". The module
recorded the opt-out correctly and sent the configured confirmation — and Zoom
refused it with

```json
{ "code": 7037, "message": "61415033181" }
```

The `message` is the recipient's own number and nothing else, so the inbox drew
**Failed — 61415033181** with a Retry link beside it: the module doing exactly
its job, rendered as the application being broken.

**Zoom does handle STOP, and the module's note said it did not.** The one thing
it does is block: once a recipient texts STOP, Zoom refuses every further
outbound message from that Zoom number to that recipient until they text START.
There is no endpoint that lists it and nothing tells us it happened, so the
`sms_opt_outs` register is still the only thing that knows who has unsubscribed
and is still what stops bulk — Zoom's block is the backstop underneath it. The
consequence is that the confirmation we compose **in answer to** a STOP is
refused as a matter of course, on every send, for ever.

- **`Support\ZoomSmsErrors`** — a short table of Zoom Phone codes to the
  sentence each one means, consulted by `ZoomSmsClient::errorMessage()` **before**
  `data.message`. `7037` ("This number has opted out of texts from this line
  with Zoom, so nothing can be sent to it until it replies START") and `7639`
  (the identity refusal a Server-to-Server token gets for any sender but the
  account owner). An unrecognised code falls through to Zoom's own text exactly
  as before — Zoom's sentence beats a guess of ours — and the whole body is kept
  verbatim on the result's `raw` either way. The table is deliberately short: a
  register of half-remembered codes eventually contradicts the provider.
- **`SmsSendResult` gained `code` (int|null) and `optedOut` (bool)**, beside
  `retryAfter`/`rateLimited` and appended for the same reason — a transport that
  has not thought about the question keeps behaving exactly as it did.
  `optedOut` is a fact about the NUMBER, not about the request: it is the
  opposite of `retryable` (7037 arrives on a 4xx and is never retried) and is
  the one refusal a caller may want to treat as expected.
- **The STOP confirmation is the one message in the module allowed to
  disappear.** `SmsService::deliver()` — `send()`'s body, with one flag — deletes
  the row and returns null when a suppressible send comes back `optedOut`,
  **before** the thread pointer is re-stamped and before the broadcast goes out.
  Deleting it afterwards would leave every open tab holding a red bubble until
  it happened to refetch, and there is no removal event on the wire to take one
  back with. One `Log::info('sms.opt_out confirmation suppressed', …)` carries
  the code, the number and the inbound message that caused it. Any other
  refusal — a 5xx, a dead line — fails visibly as it always has, because that is
  a fault.
- **START is never suppressed**: releasing the number is what lifts Zoom's
  block, so that confirmation can be delivered and should be.
- **A staff member answering somebody who wrote in is still never blocked.** The
  inbox does not refuse a reply to an opted-out number and did not start to;
  what changed is that when Zoom refuses it, the row's `error` is a sentence
  rather than a phone number.

Tests: six added to `MessagingOptOutTest` (52 in the file, 329 in
`tests/Platform/Messaging`).

## 4.15.1

### Added — Messaging: pacing the bulk sender

Product owner: *"put in place some strategy to not cause spam with the Zoom API
and delay each send a reasonable amount of time — I assume we cannot just send
thousands of API requests at once."*

**Zoom's published rate limits are not the constraint.** Phone endpoints allow
20 requests a second (Light) or 10 (Medium) on a Pro account, and sending
anywhere near that would sit inside every published limit and still be the wrong
thing to do: Zoom applies an **unpublished per-user daily SMS cap** (community
reports put it between 20 and 100), and carriers filter on shape — a burst of
near-identical messages from one mobile number is what a spam run looks like
from the network's side, and the number gets filtered rather than the messages
refused, so there is no error anywhere to read. The strategy is therefore **to
look like a person texting**, not to use the API budget efficiently.

- `Services\Sms\SmsBulkPacing` — the one place that knows about intervals,
  cooldowns, allowances, the waiting sentence and the estimate.
- **`messaging.bulk.send_interval_ms`** (default **2000**). The sender waits
  that long between sends. A skipped recipient costs no delay — nothing reached
  Zoom. It also caps a run at `floor(50_000 / interval)` so its sends and its
  sleeps fit inside the scheduler's minute: overshooting makes
  `withoutOverlapping()` skip the next tick entirely rather than queue.
- **A per-line cooldown on a 429.** `Retry-After` is read in both RFC 9110
  forms, defaults to 60s when absent and is capped at 15 minutes; stored at
  `messaging:bulk:cooldown:{line_id}`. Later runs **skip** a campaign on a
  cooling line, counting it `retry_wait`, **without touching its recipients or
  their `retries`** — a run that never opened a socket on somebody's behalf must
  not spend their retry budget. Per LINE, so a campaign on another number
  carries on. A 5xx cools nothing: Zoom having a bad morning is not an
  instruction about our pace.
- **`messaging.bulk.per_day`** (default **100**, 0 = unlimited) — per line,
  counted across every campaign on it off the recipients' `sent_at`, in the
  application's own timezone. Reaching it **never pauses the campaign**: the
  recipients stay pending, the campaign stays `sending`, and the first run after
  local midnight carries on.
- **`waiting` on every campaign payload** — `null`, or
  `{reason: 'cooldown'|'daily_allowance', until, message}`, with the sentence
  built server-side in one method.
- **`eta`** — `{minutes, label, at}` beside the existing
  `estimated_minutes_remaining`, which now accounts for the interval and the
  allowance: a 500-recipient campaign on a 100-a-day line reads "about 4 days"
  rather than "about 20 minutes".
- The campaign list's `settings` gains `per_run`, `send_interval_ms` and
  `per_day`; the command reports the budget it was actually held to.
- `SmsSendResult` gains `retryAfter` and `rateLimited`; `ZoomSmsTransport` gains
  `lastStatus()` / `lastHeaders()` / `lastRetryAfter()`, and both Zoom client
  paths now return the response `headers` alongside `success` / `http_code` /
  `data` — an additive key, since every existing reader takes the other three by
  name.

Tests: `tests/Platform/Messaging/MessagingCampaignPacingTest.php` (25).

## 4.15.0

### Added — Messaging: opt-outs

**Always on when messaging is enabled**, because the obligation is not part of
any feature: the Spam Act 2003 requires a functional unsubscribe on a commercial
electronic message, and **Zoom performs no STOP handling for Australian
numbers** — so a client texting STOP produces a webhook payload and nothing
else.

- `sms_opt_outs` (`messaging.tables.opt_outs`): one row per number, unique on it.
  Per NUMBER rather than per line or per campaign, because that is what somebody
  who types STOP means.
- `Services\Sms\SmsOptOuts` — `normalise()`, `isOptedOut()`, `optedOutAmong()`,
  `record()`, `release()`, `keywordIn()`. The keyword rule is the whole message,
  or its first word (or first two), after trimming and stripping surrounding
  punctuation: `stop please` unsubscribes, **`Please stop sending these on a
  Sunday` does not**.
- `SmsService::recordInbound()` reads the keyword, records or releases, and sends
  the configured confirmation on the same thread. Never throws into the webhook;
  never acts on a sender ID.
- `GET` / `POST {base}/opt-outs`, `DELETE {base}/opt-outs/{id}` — manage-gated.
- `opted_out` on every thread payload. A **label**, not a gate: a staff member
  answering somebody who has written in is a conversation, and the endpoint still
  accepts it.
- `messaging.opt_out.keywords` / `opt_in_keywords` / `reply` / `opt_in_reply`.

### Added — Messaging: bulk campaigns (`messaging.bulk`, ships disabled)

Import a list, write one message with placeholders, and send it one recipient at
a time through the existing transport — each into an **ordinary thread**, so the
replies land in the inbox.

- `sms_campaigns` and `sms_campaign_recipients`, both named through
  `messaging.tables`.
- `Services\Sms\SmsCampaignSender` — a `Cache::lock`-guarded run with a budget
  per minute, driven by **`php artisan sms:send-campaigns [--budget=]`**. THE
  PACKAGE REGISTERS NO SCHEDULE; the application schedules it
  (`->everyMinute()->withoutOverlapping()`).
- `Services\Sms\SmsCampaignRenderer` — `{name}`, `{first_name}`, `{last_name}`
  and any imported column; unknown placeholders resolve to an empty string. The
  unsubscribe footer is appended by the server unless the body already contains
  it, and is snapshotted onto the campaign at create time.
- `Support\SmsSegments` — GSM-7 160/153, UCS-2 70/67, counted in UTF-16 code
  units. The GSM escape table is deliberately counted as UCS-2 (over-counting is
  the safe direction).
- `SmsCampaignController` — list, create (with a `report` naming every invalid,
  duplicate and opted-out row), preview, show, recipients, start, pause, cancel,
  retry-failed, delete-draft. Illegal transitions answer 422 with a sentence.
- `messaging.bulk.permission` — a grant of its own for the campaign endpoints,
  falling back to `messaging.permissions.manage`.
- `archive_threads`: a thread a campaign CREATES is archived until the client
  replies; an existing conversation is never archived.

### Changed

- **`SmsSendResult` carries `retryable`** (last constructor argument,
  `failed(..., bool $retryable = false)`), and `ZoomSmsTransport` sets it for a
  429, a 5xx, or a request that never completed. Default false, so every
  existing transport behaves exactly as it did. Read only by the campaign sender,
  through the new `SmsService::lastResult()`.
- **An inbound message un-archives its thread.** The other half of
  `archive_threads` — without it, archiving would be a way of losing answers.
- `SmsPayload::thread()` takes an optional pre-computed `$optedOut`, so a page of
  threads costs one query rather than fifty. `SmsController` batches it.
- `SmsPayload` gained `campaign()`, `campaignRecipient()` and `optOut()`.

### Fixed

- `SmsCampaignController` reads the imported rows from the request rather than
  from `validate()`'s return value: Laravel rebuilds that array rule by rule, so
  a row missing an optional key (a bare number with no name — most of a pasted
  column) is **appended after** the rows that have one. Reading it would have
  pointed the import report's `row` numbers at the wrong lines of somebody's
  spreadsheet.

### Upgrading

```bash
php artisan vendor:publish --tag=visns-packages-migrations
php artisan migrate
```

Nothing else changes for an application that leaves `messaging.bulk.enabled`
false: no campaign routes are registered and neither campaign table is read. The
opt-out register IS live as soon as the migration has run — and until it has, the
reads degrade to "not opted out" with a log line rather than taking the inbox
down.
