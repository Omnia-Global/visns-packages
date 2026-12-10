<?php

namespace Visnsstudio\VisnsPackages\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Visnsstudio\VisnsPackages\Models\SmsCampaign;
use Visnsstudio\VisnsPackages\Models\SmsCampaignRecipient;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Services\Sms\SmsBulkPacing;
use Visnsstudio\VisnsPackages\Services\Sms\SmsCampaignRenderer;
use Visnsstudio\VisnsPackages\Services\Sms\SmsCampaignResults;
use Visnsstudio\VisnsPackages\Services\Sms\SmsCampaignSender;
use Visnsstudio\VisnsPackages\Services\Sms\SmsOptOuts;
use Visnsstudio\VisnsPackages\Services\Sms\SmsSystemResult;
use Visnsstudio\VisnsPackages\Services\Sms\SmsSystemSender;
use Visnsstudio\VisnsPackages\Support\ModuleConfig;
use Visnsstudio\VisnsPackages\Support\PhoneNumber;
use Visnsstudio\VisnsPackages\Support\SchemaColumns;
use Visnsstudio\VisnsPackages\Support\SmsCampaignSchedule;
use Visnsstudio\VisnsPackages\Support\SmsPayload;
use Visnsstudio\VisnsPackages\Support\SmsQuietHours;
use Visnsstudio\VisnsPackages\Support\ZoomSmsErrors;

/**
 * Bulk campaigns: import a list, write one message, watch it go out.
 *
 * Registered ONLY when `messaging.bulk.enabled` is true, and gated in the route
 * on `messaging.bulk.permission` (falling back to the manage permission). An
 * application that leaves the sub-module off has none of these endpoints and
 * none of its tables read.
 *
 * Four rules run through every method here.
 *
 * **Nothing is written until the whole list has been judged.** The create
 * endpoint parses, normalises, de-duplicates and checks the opt-out register
 * for every row BEFORE it inserts anything, and returns a report naming every
 * row it refused. A partial import is the worst available outcome: somebody
 * presses start on a campaign they believe is 400 people and it is 340, and
 * they find out from the ones who complain they were missed.
 *
 * **A campaign is created as a draft and nothing sends itself.** Creating and
 * starting are separate presses, because the gap between them is where the
 * preview is read.
 *
 * **Illegal transitions are refused with a sentence, never ignored.** A
 * campaign that answered 200 to "start" and did not start would be the worst
 * possible behaviour on a screen whose entire job is to say what is happening.
 *
 * **The opt-out register is consulted twice.** Here, so somebody is told before
 * they press start; and again in the sender, per recipient, which is the rule -
 * an opt-out that arrives while a campaign is half sent has to be honoured for
 * the other half.
 *
 * ## Whose campaigns (4.19.0)
 *
 * Every action reaches its lines and campaigns through four protected hooks,
 * and nothing in here reaches either any other way:
 *
 *   lineQuery()       the lines a campaign may be created on (the house's)
 *   campaignQuery()   the campaigns this controller may see and act on -
 *                     those on lineQuery()'s lines, soft-deleted lines included
 *   optOutClientId()  whose opt-out register the import is checked against
 *   actor()           who to record as having created one
 *
 * So a host application that gives one of its clients a line of their own
 * extends this class, overrides the hooks to that client, and mounts it behind
 * its own client-facing guard: the client gets the whole of this screen for
 * their own number, and another client's campaign - or the house's - is the
 * same 404 as one that never existed. The house's routes keep exactly what they
 * had. Permissions stay the ROUTE's business (middleware), which is why no
 * action here asks whether the caller "manages" anything.
 *
 * ## Test, duplicate, results (4.34.0)
 *
 * test() texts one number the campaign's first message, from the campaign's own
 * line, through SmsSystemSender - so it is a real text that counts against the
 * line's day and is recorded in the system-message ledger, and it never makes a
 * thread or touches the campaign. duplicate() builds a new draft from an old
 * campaign through the same judging a new list gets. show() carries the results
 * card and export() the whole list as CSV, both from SmsCampaignResults. All of
 * them reach the campaign through campaign() and its line through lineQuery(),
 * so a host's subclass narrows them with no further work.
 */
class SmsCampaignController extends \App\Http\Controllers\Controller
{
    /** Recipients per page on the drill-down. */
    private const RECIPIENTS_PER_PAGE = 50;

    /** How many rendered messages the preview endpoint returns. */
    private const PREVIEW_LIMIT = 3;

    /** Tests one person may send of one campaign per window (4.34.0). */
    private const TESTS_PER_WINDOW = 5;

    /** That window, in seconds. */
    private const TEST_WINDOW_SECONDS = 600;

    /** The ledger's `purpose` for a test send. */
    public const TEST_PURPOSE = 'campaign_test';

    public function __construct(
        private SmsOptOuts $optOuts,
        private SmsCampaignRenderer $renderer
    ) {
    }

    /* ---------------------------------------------------------------------
     | Scoping hooks - see the class docblock
     | ------------------------------------------------------------------- */

    /**
     * The lines a campaign may be created on: the house's.
     */
    protected function lineQuery(Request $request): Builder
    {
        return SmsLine::query()->house();
    }

    /**
     * The campaigns this controller may list and act on: those on a line
     * lineQuery() answers for.
     *
     * Soft-deleted lines included. A campaign outlives the number it went out
     * from - its recipients are the record of who was texted - so deleting a
     * line must not make its campaigns vanish from the screen that reports them.
     * Derived from lineQuery() rather than restated, so a subclass that narrows
     * the lines narrows the campaigns with them even if it forgets this hook.
     */
    protected function campaignQuery(Request $request): Builder
    {
        $lines = $this->lineQuery($request)->withTrashed()->select('id');

        return SmsCampaign::query()->whereIn('line_id', $lines);
    }

    /**
     * Whose opt-out register an import is judged against. 0 is the house's.
     */
    protected function optOutClientId(Request $request): int
    {
        return 0;
    }

    /**
     * Who is creating a campaign.
     *
     * `user_id` is a row in `users` or null; `created_by_name` is the words the
     * screen shows, kept for an actor who is NOT a user - a person signed in to
     * a client portal - so a campaign is never anonymous; `user` is what the
     * sender attributes each message to (SmsService::sendToNumber), and null
     * there reads as "the system sent this".
     *
     * @return array{user_id: mixed, created_by_name: ?string, user: mixed}
     */
    protected function actor(Request $request): array
    {
        $user = $request->user();

        return [
            'user_id' => $user?->getKey(),
            'created_by_name' => $user?->name,
            'user' => $user,
        ];
    }

    /**
     * Every campaign, newest first, plus the settings a composer needs.
     *
     * The settings block rides the list rather than living on a second endpoint
     * because the screen cannot draw a character counter without it, and a
     * second request for four integers is a second thing to get wrong.
     *
     * `max_body_length` is the MODULE's cap, the same number every other
     * messaging screen uses. The cap on a campaign body is that minus the
     * footer and the newline before it, which the client can compute from
     * `footer` and `footer_required` in the same block - and which this
     * controller enforces regardless.
     */
    public function index(Request $request)
    {
        $campaigns = $this->campaignQuery($request)
            ->with(['line', 'user'])
            ->orderByDesc('id')
            ->get();

        // ONE pacing instance for the whole list: it memoises each line's daily
        // send count, so three campaigns on one number cost one COUNT rather
        // than three. Built here rather than injected, because a memo about
        // what has been sent today must not outlive the request that made it.
        $pacing = app(SmsBulkPacing::class);

        return response()->json([
            'campaigns' => $campaigns
                ->map(fn (SmsCampaign $campaign) => SmsPayload::campaign($campaign, $pacing))
                ->values(),
            'settings' => [
                'per_minute' => $this->perMinute(),
                // What a run may ACTUALLY attempt once the interval is taken
                // into account, and the number a screen should quote: at 2000ms
                // a configured 30 is 25, and a composer promising 30 a minute
                // would be wrong from the first campaign.
                'per_run' => $pacing->effectiveBudget($this->perMinute()),
                'send_interval_ms' => $pacing->intervalMs(),
                // 0 = unlimited, said plainly rather than as a large number.
                'per_day' => $pacing->perDay(),
                'max_recipients' => $this->maxRecipients(),
                'footer' => $this->footer(),
                'footer_required' => (bool) ModuleConfig::get('messaging.bulk.footer_required', true),
                'max_body_length' => $this->maxBodyLength(),
                // What a "send later" picker may offer (4.24.0): the zone the
                // times are in and the earliest/latest values, already in
                // `Y-m-d\TH:i`, so a browser never does date arithmetic.
                'schedule' => SmsCampaignSchedule::window(),
                // Quiet hours (4.34.0): `{enabled, start, end, label}`, so the
                // picker can say which times it will refuse and why.
                'quiet_hours' => SmsQuietHours::describe(),
            ],
        ]);
    }

    /**
     * Create a campaign from an imported list.
     *
     * The response's `report` is the whole point of the endpoint, and it is
     * returned on SUCCESS rather than being an error shape: a list of four
     * hundred rows out of a spreadsheet will contain a landline, a blank and a
     * client who unsubscribed last month, and none of those should stop the
     * other 397 - but every one of them has to be named, or somebody quietly
     * texts 397 people believing they texted 400.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'line_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:191'],
            'body' => ['required', 'string', 'max:' . $this->maxCampaignBodyLength()],
            'recipients' => ['required', 'array', 'min:1'],
            'recipients.*.name' => ['nullable', 'string', 'max:191'],
            'recipients.*.number' => ['required', 'string', 'max:32'],
            'recipients.*.extra' => ['nullable', 'array'],
        ]);

        $line = $this->lineQuery($request)->find((int) $data['line_id']);

        if ($line === null) {
            // One sentence for a line that was deleted and a line that belongs
            // to somebody else: saying which would confirm that the other one
            // exists.
            return $this->refuse('line_id', 'That line is not available.');
        }

        if (! (bool) $line->active) {
            // Refused rather than quietly sent from somewhere else. An inactive
            // line is a number that has been handed back; a campaign going out
            // from it would reach people from a number that answers nobody.
            return $this->refuse('line_id', 'That line is not active, so nothing can be sent from it.');
        }

        $sorted = $this->sortRecipients($this->recipientRows($request), $this->optOutClientId($request));

        if ($sorted['accepted'] === []) {
            return $this->refuse(
                'recipients',
                'None of those rows can be texted — every number was unreadable, a duplicate, or already opted out.'
            );
        }

        $cap = $this->maxRecipients();

        if (count($sorted['accepted']) > $cap) {
            return $this->refuse('recipients', sprintf(
                'That list has %d usable numbers on it and a campaign takes at most %d. Split it.',
                count($sorted['accepted']),
                $cap
            ));
        }

        $actor = $this->actor($request);

        $campaign = SmsCampaign::create([
            'line_id' => $line->id,
            'user_id' => $actor['user_id'] ?? null,
            'name' => $data['name'],
            'body' => $data['body'],
            // Snapshotted, so a config change next month cannot rewrite what
            // this campaign said it would append.
            'footer' => $this->footer(),
            'status' => SmsCampaign::STATUS_DRAFT,
            'total' => count($sorted['accepted']),
        ] + $this->createdByName($actor));

        $this->insertRecipients($campaign, $sorted['accepted']);

        return response()->json([
            'campaign' => SmsPayload::campaign($campaign->fresh(['line', 'user'])),
            'report' => [
                'accepted' => count($sorted['accepted']),
                'invalid' => $sorted['invalid'],
                'duplicates' => $sorted['duplicates'],
                'opted_out' => $sorted['opted_out'],
            ],
        ], 201);
    }

    /**
     * The first few messages, rendered exactly as the sender will render them.
     *
     * Takes a body and rows rather than a campaign id, because it is called
     * while somebody is still typing - which is the only moment a preview is
     * worth anything. It goes through the SAME renderer the sender uses, so a
     * preview that looks right is a promise rather than a rehearsal.
     *
     * The footer comes from config here, exactly as create will snapshot it a
     * moment later, so the preview and the campaign about to be created agree.
     */
    public function preview(Request $request)
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:' . $this->maxCampaignBodyLength()],
            'recipients' => ['required', 'array', 'min:1'],
            'recipients.*.name' => ['nullable', 'string', 'max:191'],
            'recipients.*.number' => ['required', 'string', 'max:32'],
            'recipients.*.extra' => ['nullable', 'array'],
        ]);

        return response()->json([
            'previews' => $this->renderer->preview(
                (string) $data['body'],
                $this->footer(),
                $this->recipientRows($request),
                self::PREVIEW_LIMIT
            ),
        ]);
    }

    /**
     * One campaign, with its results card (4.34.0): `results` in a fixed order
     * and `results_note` saying what Replied counts.
     */
    public function show(Request $request, $id)
    {
        return response()->json($this->showPayload($this->campaign($request, $id)));
    }

    /**
     * A page of one campaign's recipients, optionally one status at a time.
     *
     * Paginated where the campaign list is not, because this is the list
     * somebody works through: "show me the 12 that failed" is the question, and
     * it is answered by `?status=failed` rather than by scrolling four hundred
     * rows looking for red ones.
     */
    public function recipients(Request $request, $id)
    {
        $campaign = $this->campaign($request, $id);

        $query = $campaign->recipients()->orderBy('id');

        $status = trim((string) $request->input('status', ''));

        if ($status !== '') {
            // An unknown status matches nothing, which is the right answer for
            // a filter: "no such status" and "none in that status" read the
            // same on screen, and a 422 here would break a bookmarked link the
            // day a status was renamed.
            $query->where('status', $status);
        }

        $page = $query->paginate(self::RECIPIENTS_PER_PAGE);

        // `replied` and `opted_out` for the page served (4.34.0): two queries
        // for the whole page, the same definitions the results card counts.
        $flags = app(SmsCampaignResults::class)->flagsFor(
            $campaign,
            $page->getCollection()->map(fn (SmsCampaignRecipient $r) => (int) $r->id)->all()
        );

        return response()->json([
            'recipients' => $page
                ->getCollection()
                ->map(fn (SmsCampaignRecipient $r) => SmsPayload::campaignRecipient($r, [
                    'replied' => isset($flags['replied'][(int) $r->id]),
                    'opted_out' => isset($flags['opted_out'][(int) $r->id]),
                ]))
                ->values(),
            'meta' => [
                'total' => $page->total(),
                'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * Start, resume, send a scheduled campaign now - or, with `send_at`,
     * schedule it.
     *
     * `started_at` is stamped ONCE. A resume after a pause keeps the original,
     * because "when did this campaign begin" has one answer and a screen showing
     * the time somebody pressed resume would be answering a question nobody
     * asked.
     *
     * `send_at` (4.24.0) is the wall clock `Y-m-d\TH:i` in the app's timezone -
     * what an `<input type="datetime-local">` posts. Only a draft or an
     * already-scheduled campaign takes one: a paused campaign has sent part of
     * its list, and holding the rest until a later time is a resume somebody
     * has not pressed yet. See Support\SmsCampaignSchedule for the rules.
     */
    public function start(Request $request, $id)
    {
        $campaign = $this->campaign($request, $id);

        $sendAt = $request->input('send_at');

        if ($sendAt !== null && ! (is_string($sendAt) && trim($sendAt) === '')) {
            return $this->schedule($campaign, $sendAt);
        }

        if (! in_array($campaign->status, [
            SmsCampaign::STATUS_DRAFT,
            SmsCampaign::STATUS_SCHEDULED,
            SmsCampaign::STATUS_PAUSED,
        ], true)) {
            return $this->refuseTransition($campaign, 'started');
        }

        $campaign->forceFill([
            'status' => SmsCampaign::STATUS_SENDING,
            'started_at' => $campaign->started_at ?? now(),
            // Cleared: whatever stopped it last time is being overruled by
            // somebody who has looked at it, and leaving the sentence up would
            // make a running campaign read as a broken one.
            'last_error' => null,
        ] + $this->clearSchedule())->save();

        return response()->json(['campaign' => SmsPayload::campaign($campaign->fresh(['line', 'user']))]);
    }

    /**
     * Put a scheduled campaign back to a draft, keeping everything else.
     *
     * The way to delete one, too: delete stays drafts-only, so a campaign
     * somebody is waiting on cannot vanish with one press.
     */
    public function unschedule(Request $request, $id)
    {
        $campaign = $this->campaign($request, $id);

        if ($campaign->status !== SmsCampaign::STATUS_SCHEDULED) {
            return $this->refuseTransition($campaign, 'unscheduled');
        }

        $campaign->forceFill([
            'status' => SmsCampaign::STATUS_DRAFT,
            'scheduled_at' => null,
        ])->save();

        return response()->json(['campaign' => SmsPayload::campaign($campaign->fresh(['line', 'user']))]);
    }

    /**
     * Stop sending, keep everything.
     *
     * Nothing is in flight - the sender does one recipient at a time and holds a
     * lock for the length of a run - so pausing is exact: the message being sent
     * at this instant finishes, and the next one never starts.
     */
    public function pause(Request $request, $id)
    {
        $campaign = $this->campaign($request, $id);

        if ($campaign->status !== SmsCampaign::STATUS_SENDING) {
            return $this->refuseTransition($campaign, 'paused');
        }

        $campaign->forceFill(['status' => SmsCampaign::STATUS_PAUSED])->save();

        return response()->json(['campaign' => SmsPayload::campaign($campaign->fresh(['line', 'user']))]);
    }

    /**
     * Abandon it.
     *
     * The pending recipients become `skipped` rather than being deleted, so the
     * campaign still says who was on the list and what happened to each of them.
     * "We cancelled before these 180 went out" is a fact somebody will need, and
     * a row that vanished cannot state it.
     */
    public function cancel(Request $request, $id)
    {
        $campaign = $this->campaign($request, $id);

        if (! $campaign->isActive()) {
            return $this->refuseTransition($campaign, 'cancelled');
        }

        $campaign->recipients()
            ->where('status', SmsCampaignRecipient::STATUS_PENDING)
            ->update([
                'status' => SmsCampaignRecipient::STATUS_SKIPPED,
                'error' => SmsCampaignRecipient::ERROR_CANCELLED,
                'updated_at' => now(),
            ]);

        $campaign->forceFill([
            'status' => SmsCampaign::STATUS_CANCELLED,
            'completed_at' => now(),
        ])->save();

        $campaign->syncCounts();

        return response()->json(['campaign' => SmsPayload::campaign($campaign->fresh(['line', 'user']))]);
    }

    /**
     * Put the failures back in the queue.
     *
     * `retries` is reset, because a retry budget is spent against one episode of
     * trouble and this is a person deciding the trouble is over. A COMPLETED
     * campaign goes back to `sending`: there is now something pending on it
     * again, and a campaign that held pending rows while claiming to be finished
     * would simply never be picked up.
     *
     * Deliberately does NOT touch `skipped` rows. Those are the opted-out and
     * the cancelled, and neither is a failure to retry - re-queueing an opted-out
     * number because somebody pressed "retry failed" is exactly the accident the
     * register exists to prevent.
     */
    public function retryFailed(Request $request, $id)
    {
        $campaign = $this->campaign($request, $id);

        $requeued = (int) $campaign->recipients()
            ->where('status', SmsCampaignRecipient::STATUS_FAILED)
            ->update([
                'status' => SmsCampaignRecipient::STATUS_PENDING,
                'error' => null,
                'retries' => 0,
                'updated_at' => now(),
            ]);

        if ($requeued > 0 && $campaign->status === SmsCampaign::STATUS_COMPLETED) {
            $campaign->forceFill([
                'status' => SmsCampaign::STATUS_SENDING,
                'completed_at' => null,
                'last_error' => null,
            ])->save();
        }

        $campaign->syncCounts();

        return response()->json([
            'campaign' => SmsPayload::campaign($campaign->fresh(['line', 'user'])),
            // Said out loud, because "retry failed" on a campaign with nothing
            // failed is a press that correctly does nothing, and silence there
            // reads as a broken button.
            'requeued' => $requeued,
        ]);
    }

    /**
     * Text one number the campaign's first message (4.34.0).
     *
     * Exactly what the first recipient (lowest id) would receive: the same
     * renderer, their merge values, the campaign's footer. With nobody on the
     * list yet the merge fields render blank, which is itself worth seeing.
     *
     * From the campaign's OWN line and no other - a test from a pool number
     * would prove nothing about how the campaign will look on a phone - via
     * SmsSystemSender, so it is a real text: it counts against the line's day
     * and is recorded in the system-message ledger as `campaign_test`. It makes
     * no thread, touches no recipient, counter or status, and is never held by
     * quiet hours: the person pressing it is looking at their phone.
     *
     * Refusals: a cancelled campaign 409; an unreadable, non-mobile or
     * opted-out number 422 on `to`; more than five tests of one campaign by
     * one person in ten minutes 429. A send that failed is `200 {ok: false,
     * reason}`, the house contract for a transport that is down.
     */
    public function test(Request $request, $id)
    {
        $campaign = $this->campaign($request, $id);

        if ($campaign->status === SmsCampaign::STATUS_CANCELLED) {
            $message = 'A cancelled campaign cannot be tested. Duplicate it to build it again.';

            return response()->json(['message' => $message, 'errors' => ['status' => [$message]]], 409);
        }

        $data = $request->validate([
            'to' => ['required', 'string', 'max:32'],
        ], [
            'to.required' => 'Type the mobile number to send the test to.',
        ]);

        $line = $campaign->line;

        if ($line === null) {
            return $this->refuse('line_id', 'The line this campaign sends from no longer exists.');
        }

        if (! (bool) $line->active) {
            return $this->refuse('line_id', 'That line is not active, so nothing can be sent from it.');
        }

        $to = $this->optOuts->normalise(trim((string) $data['to']));

        if ($to === null) {
            return $this->refuse('to', 'That number could not be read. Type a mobile number, like 0412 345 678.');
        }

        if (! PhoneNumber::isMobile($to)) {
            return $this->refuse('to', 'That is not a mobile number, so it cannot take a text.');
        }

        // The register the real send checks: the line owner's.
        if ($this->optOuts->isOptedOut($to, (int) ($line->client_id ?? 0))) {
            return $this->refuse(
                'to',
                'That number has opted out of texts from this number, so a test cannot be sent to it.'
            );
        }

        $key = $this->testLimitKey($request, $campaign);

        if (RateLimiter::tooManyAttempts($key, self::TESTS_PER_WINDOW)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

            return response()->json([
                'message' => sprintf(
                    'That is %d tests of this campaign in ten minutes. Try again in %d %s.',
                    self::TESTS_PER_WINDOW,
                    $minutes,
                    $minutes === 1 ? 'minute' : 'minutes'
                ),
            ], 429);
        }

        RateLimiter::hit($key, self::TEST_WINDOW_SECONDS);

        $first = $campaign->recipients()->orderBy('id')->first();

        $recipient = $first ?? (new SmsCampaignRecipient())->forceFill(['name' => null, 'extra' => []]);

        $result = app(SmsSystemSender::class)->send(
            $to,
            $this->renderer->render($campaign, $recipient),
            self::TEST_PURPOSE,
            // Pinned: this line, never another, and no retry elsewhere.
            ['line' => $line, 'any_owner' => true, 'retry' => false]
        );

        Log::info('sms.campaign test', [
            'campaign_id' => $campaign->id,
            'line_id' => $line->id,
            'outcome' => $result->outcome,
            'system_message_id' => $result->record?->id,
        ]);

        if (! $result->ok) {
            return response()->json([
                'ok' => false,
                'reason' => $this->testFailure($result, $line),
            ]);
        }

        $name = $first !== null && trim((string) $first->name) !== '' ? trim((string) $first->name) : null;

        return response()->json([
            'ok' => true,
            'message' => sprintf('Test sent to ••• %s from %s.', substr($to, -3), (string) $line->label),
            'used_recipient' => $name,
            'used_label' => match (true) {
                $first === null => 'No recipients yet, so merge fields are blank.',
                $name !== null => sprintf("Filled in with %s's details.", $name),
                default => "Filled in with the first recipient's details.",
            },
        ]);
    }

    /**
     * A new draft built from this campaign (4.34.0).
     *
     * Any status may be copied - the usual reason is "send that again next
     * month". The copy takes the name with " (copy)", the body, the line (only
     * while lineQuery() still answers for it) and the recipients, judged again
     * exactly as a newly imported list is: today's opt-out register, duplicates,
     * unreadable numbers. Today's footer, not the old campaign's, because the
     * copy is a new campaign and create snapshots the footer as config has it.
     * Nothing else carries over: no schedule, no stamps, no counters.
     *
     * 201 with show()'s payload for the new campaign, plus the `report` a
     * create answers with, so a screen can say who was left out.
     */
    public function duplicate(Request $request, $id)
    {
        $source = $this->campaign($request, $id);

        $line = $this->lineQuery($request)->find($source->line_id);

        if ($line === null) {
            return $this->refuse(
                'line_id',
                'The line this campaign sent from is no longer available, so it cannot be copied.'
            );
        }

        if (! (bool) $line->active) {
            return $this->refuse('line_id', 'That line is not active, so nothing can be sent from it.');
        }

        $rows = $source->recipients()
            ->orderBy('id')
            ->get(['name', 'number', 'extra'])
            ->map(fn (SmsCampaignRecipient $r) => [
                'name' => $r->name,
                'number' => (string) $r->number,
                'extra' => is_array($r->extra) ? $r->extra : null,
            ])
            ->all();

        $sorted = $this->sortRecipients($rows, $this->optOutClientId($request));

        if ($sorted['accepted'] === []) {
            return $this->refuse(
                'recipients',
                'None of this campaign\'s recipients can be texted now: every number is unreadable or has opted out.'
            );
        }

        if (count($sorted['accepted']) > $this->maxRecipients()) {
            return $this->refuse('recipients', sprintf(
                'This campaign has %d usable numbers and a campaign now takes at most %d, so it cannot be copied whole.',
                count($sorted['accepted']),
                $this->maxRecipients()
            ));
        }

        $suffix = ' (copy)';
        $name = rtrim(mb_substr((string) $source->name, 0, 191 - mb_strlen($suffix))) . $suffix;

        $actor = $this->actor($request);

        $campaign = SmsCampaign::create([
            'line_id' => $line->id,
            'user_id' => $actor['user_id'] ?? null,
            'name' => $name,
            'body' => $source->body,
            'footer' => $this->footer(),
            'status' => SmsCampaign::STATUS_DRAFT,
            'total' => count($sorted['accepted']),
        ] + $this->createdByName($actor));

        $this->insertRecipients($campaign, $sorted['accepted']);

        Log::info('sms.campaign duplicated', [
            'campaign_id' => $campaign->id,
            'from_campaign_id' => $source->id,
            'recipients' => count($sorted['accepted']),
        ]);

        return response()->json($this->showPayload($campaign->fresh(['line', 'user'])) + [
            'report' => [
                'accepted' => count($sorted['accepted']),
                'invalid' => $sorted['invalid'],
                'duplicates' => $sorted['duplicates'],
                'opted_out' => $sorted['opted_out'],
            ],
        ], 201);
    }

    /**
     * Every recipient as a CSV file (4.34.0).
     *
     * Streamed, a chunk at a time, so a big campaign never sits in memory. A
     * UTF-8 byte order mark first, because without it Excel reads the file as
     * the system code page and a name with an accent arrives mangled. Columns
     * and cell guarding are SmsCampaignResults::writeCsv()'s.
     */
    public function export(Request $request, $id)
    {
        $campaign = $this->campaign($request, $id);

        $slug = Str::slug((string) $campaign->name);
        $filename = ($slug !== '' ? $slug : 'campaign') . '-recipients.csv';

        $results = app(SmsCampaignResults::class);

        return response()->stream(function () use ($campaign, $results): void {
            $out = fopen('php://output', 'w');

            fwrite($out, "\xEF\xBB\xBF");

            $rows = $results->writeCsv($campaign, $out);

            fclose($out);

            Log::info('sms.campaign exported', ['campaign_id' => $campaign->id, 'rows' => $rows]);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Delete a draft.
     *
     * DRAFTS ONLY. Once a campaign has started, its recipients are the record of
     * who the practice texted and when - a client communication, which nothing
     * in this module deletes. Cancel is what stops one; delete is for a list
     * that was imported wrongly and never sent.
     */
    public function destroy(Request $request, $id)
    {
        $campaign = $this->campaign($request, $id);

        if ($campaign->status === SmsCampaign::STATUS_SCHEDULED) {
            // Nothing has been sent, so "what it has already sent is a record"
            // would be untrue; the way out is one press away.
            return $this->refuse(
                'status',
                'Only a draft can be deleted. Unschedule this campaign first, then delete it.'
            );
        }

        if ($campaign->status !== SmsCampaign::STATUS_DRAFT) {
            return $this->refuse(
                'status',
                'Only a draft can be deleted. Cancel this campaign instead — what it has already sent is a record.'
            );
        }

        // The recipients go too - a draft has sent nothing, so there is nothing
        // to keep. Deleted explicitly rather than left to the cascade: the
        // migration only adds that foreign key when the campaigns table is
        // there to point at, and SQLite cannot add one to an existing table at
        // all. A cascade that exists on one database and not another is not a
        // rule, it is a coincidence.
        $campaign->recipients()->delete();

        $campaign->delete();

        return response()->noContent();
    }

    /* ---------------------------------------------------------------------
     | Internals
     | ------------------------------------------------------------------- */

    /**
     * The `send_at` half of start(): validate, then mark it scheduled.
     *
     * `started_at` stays null - nothing has started - and `last_error` is
     * cleared like any other press that overrules what came before.
     */
    private function schedule(SmsCampaign $campaign, $sendAt)
    {
        if ($campaign->status === SmsCampaign::STATUS_PAUSED) {
            return $this->refuse(
                'send_at',
                'A paused campaign is already part sent: resume it instead of scheduling it.'
            );
        }

        if (! in_array($campaign->status, [SmsCampaign::STATUS_DRAFT, SmsCampaign::STATUS_SCHEDULED], true)) {
            return $this->refuseTransition($campaign, 'scheduled');
        }

        if (! SmsCampaignSchedule::available()) {
            // The package is newer than the database: 4.24.0's migration has
            // not run, so there is nowhere to keep the time.
            return $this->refuse('send_at', 'Scheduling is not available yet. Send it now, or try again later.');
        }

        $at = SmsCampaignSchedule::parse($sendAt);

        if ($at === null) {
            return $this->refuse('send_at', SmsCampaignSchedule::BAD_FORMAT);
        }

        $problem = SmsCampaignSchedule::problem($at) ?? SmsQuietHours::scheduleProblem($at);

        if ($problem !== null) {
            return $this->refuse('send_at', $problem);
        }

        $campaign->forceFill([
            'status' => SmsCampaign::STATUS_SCHEDULED,
            'scheduled_at' => $at,
            'last_error' => null,
        ])->save();

        return response()->json(['campaign' => SmsPayload::campaign($campaign->fresh(['line', 'user']))]);
    }

    /**
     * `scheduled_at => null` for a start, when the column exists - so a start
     * on a database that has not run 4.24.0's migration writes exactly what it
     * always did.
     *
     * @return array<string, null>
     */
    private function clearSchedule(): array
    {
        return SmsCampaignSchedule::available() ? ['scheduled_at' => null] : [];
    }

    /**
     * The imported rows, IN THE ORDER THEY WERE SENT.
     *
     * Read off the request rather than out of `validate()`'s return value, and
     * that is not a style preference. Laravel reconstructs the validated array
     * rule by rule, so a row missing an OPTIONAL key - here, a bare number with
     * no name, which is most of a pasted column - is appended after the rows
     * that have one. The list comes back re-ordered:
     *
     *     [Cleo, Solo, <no name>, Fourth]  ->  [Cleo, Solo, Fourth, <no name>]
     *
     * Which would make the preview show the wrong three messages and, far
     * worse, make the report's `row` numbers point at the wrong lines of
     * somebody's spreadsheet - the one thing that report exists to get right.
     *
     * The validation still runs and still refuses; only the ORDER comes from
     * here. Anything that is not an array is dropped, though the rules would
     * already have refused it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recipientRows(Request $request): array
    {
        return array_values(array_filter(
            (array) $request->input('recipients', []),
            fn ($row) => is_array($row)
        ));
    }

    /**
     * Judge every imported row, and write nothing.
     *
     * Returns the four halves of the report. The order of the tests is the rule
     * and is worth stating: unreadable, then not-a-mobile, then duplicate, then
     * opted out. A number that cannot be read is not also a duplicate, and
     * calling it one would send somebody looking for the other copy.
     *
     * The opt-out check is ONE query for the whole list, after the numbers have
     * been normalised - four hundred existence checks would make a big import
     * feel broken.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{
     *     accepted: array<int, array<string, mixed>>,
     *     invalid: array<int, array<string, mixed>>,
     *     duplicates: int,
     *     opted_out: array<int, array<string, mixed>>
     * }
     */
    private function sortRecipients(array $rows, int $optOutClientId = 0): array
    {
        $candidates = [];
        $invalid = [];
        $duplicates = 0;
        $seen = [];

        foreach (array_values($rows) as $index => $row) {
            // 1-based, so it names the row a person is looking at in their
            // spreadsheet rather than an array offset.
            $number = $index + 1;

            $name = isset($row['name']) && trim((string) $row['name']) !== ''
                ? trim((string) $row['name'])
                : null;

            $typed = trim((string) ($row['number'] ?? ''));

            $e164 = $this->optOuts->normalise($typed);

            if ($e164 === null) {
                $invalid[] = $this->invalidRow($number, $name, $typed, 'could not be read');

                continue;
            }

            if (! PhoneNumber::isMobile($e164)) {
                // A landline parses perfectly and is still the wrong number:
                // the message is billed, recorded against the client, and never
                // read.
                $invalid[] = $this->invalidRow($number, $name, $typed, 'not a mobile number');

                continue;
            }

            if (isset($seen[$e164])) {
                $duplicates++;

                continue;
            }

            $seen[$e164] = true;

            $candidates[] = [
                'name' => $name,
                'number' => $e164,
                'extra' => isset($row['extra']) && is_array($row['extra']) ? $row['extra'] : null,
            ];
        }

        $optedOut = $this->optOuts->optedOutAmong(array_column($candidates, 'number'), $optOutClientId);

        $accepted = [];
        $refused = [];

        foreach ($candidates as $candidate) {
            if (isset($optedOut[$candidate['number']])) {
                // NOT stored as a recipient at all. A skipped row on the list
                // would look, on the campaign screen, exactly like somebody the
                // practice intended to text - and the whole point is that it did
                // not.
                $refused[] = ['name' => $candidate['name'], 'number' => $candidate['number']];

                continue;
            }

            $accepted[] = $candidate;
        }

        return [
            'accepted' => $accepted,
            'invalid' => $invalid,
            'duplicates' => $duplicates,
            'opted_out' => $refused,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invalidRow(int $row, ?string $name, string $number, string $reason): array
    {
        return [
            'row' => $row,
            'name' => $name,
            // The number AS TYPED, not normalised - it could not be normalised,
            // and echoing a cleaned-up version of something we refused to read
            // would make it impossible to find in the spreadsheet.
            'number' => $number,
            'reason' => $reason,
        ];
    }

    /**
     * Write the accepted rows.
     *
     * Chunked `insert()` rather than a create() each: five hundred models is
     * five hundred round trips and five hundred sets of events for rows nothing
     * observes. The timestamps are set by hand because a bulk insert does not
     * get them, and a recipient with no `created_at` would sort unpredictably on
     * every screen that shows one.
     *
     * @param  array<int, array<string, mixed>>  $accepted
     */
    private function insertRecipients(SmsCampaign $campaign, array $accepted): void
    {
        $now = now();

        $rows = array_map(fn (array $candidate) => [
            'campaign_id' => $campaign->id,
            'name' => $candidate['name'],
            'number' => $candidate['number'],
            'extra' => $candidate['extra'] === null ? null : json_encode($candidate['extra']),
            'status' => SmsCampaignRecipient::STATUS_PENDING,
            'error' => null,
            'retries' => 0,
            'message_id' => null,
            'thread_id' => null,
            'sent_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $accepted);

        foreach (array_chunk($rows, 100) as $chunk) {
            SmsCampaignRecipient::query()->insert($chunk);
        }
    }

    /**
     * The `created_by_name` column, when it has been migrated.
     *
     * Asked rather than assumed: an application that has updated the package
     * and not yet run 4.19.0's migration would otherwise fail every campaign
     * create on a column it does not have.
     *
     * @param  array<string, mixed>  $actor
     * @return array<string, mixed>
     */
    private function createdByName(array $actor): array
    {
        if (! SchemaColumns::has((new SmsCampaign())->getTable(), 'created_by_name')) {
            return [];
        }

        $name = trim((string) ($actor['created_by_name'] ?? ''));

        return ['created_by_name' => $name !== '' ? mb_substr($name, 0, 191) : null];
    }

    /**
     * show()'s answer: the campaign, its results card and what Replied means.
     *
     * @return array<string, mixed>
     */
    private function showPayload(SmsCampaign $campaign): array
    {
        $summary = app(SmsCampaignResults::class)->summary($campaign);

        return [
            'campaign' => SmsPayload::campaign($campaign) + $summary,
        ];
    }

    /**
     * The rate limiter's key for one person testing one campaign. A portal
     * actor who is not a row in `users` is keyed by name, which is what the
     * hooks give us to tell one from another.
     */
    private function testLimitKey(Request $request, SmsCampaign $campaign): string
    {
        $actor = $this->actor($request);

        $who = $actor['user_id'] !== null && $actor['user_id'] !== ''
            ? 'user:' . $actor['user_id']
            : 'name:' . sha1((string) ($actor['created_by_name'] ?? '') . '|' . (string) $request->ip());

        return 'sms-campaign-test:' . $campaign->id . ':' . $who;
    }

    /**
     * The sentence for a test that did not go, by outcome. The same words the
     * campaign sender and the inbox use where they have them; the provider's
     * own refusal where it said something we have no better words for.
     */
    private function testFailure(SmsSystemResult $result, SmsLine $line): string
    {
        $error = trim((string) $result->error);

        return match ($result->outcome) {
            SmsSystemResult::OUTCOME_NOT_CONNECTED => ! $line->isHouse() && $error !== ''
                && $error !== 'SMS is not connected'
                ? $error
                : SmsCampaignSender::NOT_CONNECTED,
            SmsSystemResult::OUTCOME_BLOCKED => (string) ZoomSmsErrors::sentence(ZoomSmsErrors::OPTED_OUT),
            SmsSystemResult::OUTCOME_THROTTLED => 'Zoom asked us to slow down. Try the test again in a minute.',
            SmsSystemResult::OUTCOME_TIMEOUT => 'Zoom did not answer in time. The test may still arrive, so wait a minute before sending another.',
            SmsSystemResult::OUTCOME_INVALID_NUMBER => 'That number could not be read. Type a mobile number, like 0412 345 678.',
            SmsSystemResult::OUTCOME_REJECTED => $error !== '' ? $error : 'Zoom refused the test.',
            default => 'The test could not be sent: Zoom could not be reached. Try again in a minute.',
        };
    }

    /**
     * A campaign this controller may act on, or a 404 - including for one that
     * exists outside campaignQuery(), which must read exactly like one that
     * never did.
     */
    private function campaign(Request $request, $id): SmsCampaign
    {
        $campaign = $this->campaignQuery($request)->with(['line', 'user'])->find($id);

        if ($campaign === null) {
            abort(404, 'Not found.');
        }

        return $campaign;
    }

    /**
     * The house refusal shape: 422, one sentence, in both `message` and
     * `errors` so a form and a toast each find it where they look.
     */
    private function refuse(string $field, string $message)
    {
        return response()->json([
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }

    /**
     * A transition that does not exist, named in terms of what the campaign IS
     * rather than of what was refused - "a completed campaign cannot be started"
     * tells somebody what to do next, and "invalid transition" does not.
     */
    private function refuseTransition(SmsCampaign $campaign, string $verb)
    {
        return $this->refuse('status', sprintf(
            'A %s campaign cannot be %s.',
            $campaign->status,
            $verb
        ));
    }

    private function footer(): string
    {
        $footer = ModuleConfig::get('messaging.bulk.footer', '');

        return is_string($footer) ? trim($footer) : '';
    }

    private function perMinute(): int
    {
        $value = (int) ModuleConfig::get('messaging.bulk.per_minute', 30);

        return $value > 0 ? $value : 1;
    }

    private function maxRecipients(): int
    {
        $value = (int) ModuleConfig::get('messaging.bulk.max_recipients', 500);

        return $value > 0 ? $value : 500;
    }

    private function maxBodyLength(): int
    {
        $max = (int) ModuleConfig::get('messaging.max_body_length', 1600);

        return $max > 0 ? $max : 1600;
    }

    /**
     * The cap on a campaign body: the module's, less whatever the server is
     * going to append.
     *
     * Enforced rather than advisory. Without it a body typed right up to the
     * module's limit would be over it the moment the footer went on, and the
     * refusal would arrive from the transport, one recipient at a time, after
     * the campaign had started.
     */
    private function maxCampaignBodyLength(): int
    {
        $max = $this->maxBodyLength();

        $footer = $this->footer();

        if ($footer === '' || ! (bool) ModuleConfig::get('messaging.bulk.footer_required', true)) {
            return $max;
        }

        // +1 for the newline the renderer puts between them.
        return max(1, $max - (mb_strlen($footer) + 1));
    }
}
