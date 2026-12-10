<?php

namespace Visnsstudio\VisnsPackages\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Quiet hours for bulk campaigns (4.34.0): the one rule and every sentence.
 *
 * A campaign that is `sending` sends nothing between `start` and `end`
 * (wall clock in `config('app.timezone')`), stays `sending`, and carries on by
 * itself when the window opens. A marketing text at ten past nine at night is
 * the one people remember and complain about, and the sender is the only place
 * that can stop it without somebody remembering to press Pause.
 *
 * Read in four places - the sender holding a run, the start endpoint refusing a
 * scheduled time inside the window, the campaign payload saying why nothing is
 * moving, and the composer's settings - and four copies of "which zone, which
 * end is exclusive" is how a window ends up an hour out on one screen.
 *
 * ONLY campaigns. A one-to-one text is a person answering a person, a login
 * code is somebody waiting at a login screen, and a test is somebody looking at
 * their own phone: none of them is held.
 *
 * ## The window
 *
 * `start` is inside the window and `end` is not, so 20:00 to 08:00 holds a
 * text at 20:00 and sends one at 08:00. A start later than the end crosses
 * midnight (the shipped default). A start equal to the end is no window at all
 * rather than a whole day, because "never send" is what Pause is for. A blank,
 * missing or malformed time switches the rule off: a typo in config must not
 * stop every campaign in the building.
 */
final class SmsQuietHours
{
    /** What an unset key means: the shipped window. */
    public const DEFAULT = ['start' => '20:00', 'end' => '08:00'];

    private const TIME = '/^([01]\d|2[0-3]):([0-5]\d)$/';

    /**
     * The configured window as `['start' => 'HH:MM', 'end' => 'HH:MM']`, or
     * null when the rule is off.
     *
     * @return array{start: string, end: string}|null
     */
    public static function window(): ?array
    {
        $config = ModuleConfig::get('messaging.campaigns.quiet_hours', self::DEFAULT);

        if (! is_array($config)) {
            return null;
        }

        $start = trim((string) ($config['start'] ?? ''));
        $end = trim((string) ($config['end'] ?? ''));

        if (! preg_match(self::TIME, $start) || ! preg_match(self::TIME, $end) || $start === $end) {
            return null;
        }

        return ['start' => $start, 'end' => $end];
    }

    public static function enabled(): bool
    {
        return self::window() !== null;
    }

    /**
     * Is this instant inside the window? False whenever the rule is off.
     */
    public static function isQuiet(CarbonInterface $at): bool
    {
        $window = self::window();

        if ($window === null) {
            return false;
        }

        $minute = self::minuteOfDay($at->copy()->setTimezone(self::timezone())->format('H:i'));
        $start = self::minuteOfDay($window['start']);
        $end = self::minuteOfDay($window['end']);

        if ($start < $end) {
            return $minute >= $start && $minute < $end;
        }

        // Crossing midnight: the evening half or the morning half.
        return $minute >= $start || $minute < $end;
    }

    /**
     * When sending may next happen: `$at` itself when it is not quiet, else
     * the window's end - today's when the morning half has not reached it
     * yet, tomorrow's when we are in the evening half of a window that
     * crosses midnight. Answered in the zone `$at` was given in.
     */
    public static function nextOpen(CarbonInterface $at): Carbon
    {
        $given = Carbon::instance($at);

        if (! self::isQuiet($given)) {
            return $given->copy();
        }

        $window = (array) self::window();
        [$hour, $minute] = array_map('intval', explode(':', (string) $window['end']));

        $local = $given->copy()->setTimezone(self::timezone());
        $open = $local->copy()->setTime($hour, $minute);

        if ($open->lte($local)) {
            $open->addDay()->setTime($hour, $minute);
        }

        return $open->setTimezone($given->getTimezone());
    }

    /** "Quiet hours 20:00 to 08:00", or null when the rule is off. */
    public static function label(): ?string
    {
        $window = self::window();

        return $window === null ? null : sprintf('Quiet hours %s to %s', $window['start'], $window['end']);
    }

    /** "Quiet hours: sending resumes at 08:00." */
    public static function waitingSentence(CarbonInterface $now): string
    {
        return sprintf(
            'Quiet hours: sending resumes at %s.',
            self::nextOpen($now)->setTimezone(self::timezone())->format('H:i')
        );
    }

    /**
     * Why a scheduled time cannot be used, or null when it can.
     */
    public static function scheduleProblem(CarbonInterface $at): ?string
    {
        $window = self::window();

        if ($window === null || ! self::isQuiet($at)) {
            return null;
        }

        return sprintf(
            'That time is inside quiet hours (%s to %s). Pick a time between %s and %s.',
            $window['start'],
            $window['end'],
            $window['end'],
            $window['start']
        );
    }

    /**
     * The composer's `settings.quiet_hours` block.
     *
     * @return array{enabled: bool, start: ?string, end: ?string, label: ?string}
     */
    public static function describe(): array
    {
        $window = self::window();

        return [
            'enabled' => $window !== null,
            'start' => $window['start'] ?? null,
            'end' => $window['end'] ?? null,
            'label' => self::label(),
        ];
    }

    private static function timezone(): string
    {
        return SmsCampaignSchedule::timezone();
    }

    private static function minuteOfDay(string $hhmm): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $hhmm));

        return $hour * 60 + $minute;
    }
}
