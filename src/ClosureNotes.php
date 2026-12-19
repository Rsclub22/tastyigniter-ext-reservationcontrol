<?php

declare(strict_types=1);

namespace Wagnersnetz\ReservationControl;

use Carbon\Carbon;
use Igniter\Local\Models\Location;
use Igniter\Reservation\Models\DiningTable;
use Igniter\Reservation\Models\Reservation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Closure notes: pseudo reservations that lock time against online booking by
 * occupying every table.
 *
 * How much time depends on the note. A Christmas note over lunchtime takes up
 * the whole day - nothing is accepted alongside it there. A storytelling
 * evening at 17:00 does not: the house is regularly open at midday, and the
 * lunch service is to stay bookable. The dividing line is therefore the opening
 * hours of that weekday, see isAllDay().
 *
 * This is deliberately not a blocked day (BlockedDates): "blocked" reads like
 * "closed" to a guest, and that is not true - the house is open, the tables are
 * merely fully planned. "Fully booked" is imprecise, but closer to the truth.
 * As long as there is no table plan of our own, it stays this way.
 *
 * They are recognised by carrying more guests than fit into the house at all.
 * That is neither a name comparison nor a flag in the database, but a property
 * a real party cannot have.
 */
class ClosureNotes
{
    /**
     * Times in the text of a note: "11 Uhr", "11:30 Uhr", "11.30 Uhr". The
     * number must not be part of a longer number, otherwise "Buchung Nummer
     * 1611 Uhr" would turn into nonsense.
     *
     * The German word "Uhr" (o'clock) stays: this is matched against free-text
     * comments as the staff of a German restaurant actually writes them.
     */
    private const string TIME_PATTERN = '/(?<![\d:.])(\d{1,2})(?:[:.](\d{2}))?\s*Uhr\b/iu';

    /**
     * Upper limit per time slot in the text: "max 60", "max. 60 Personen",
     * "maximal 60 Gaeste", or "60 PAX" for short.
     *
     * Deliberately narrow: either a "max" precedes it, or the unit is PAX.
     * Otherwise a passing "Tisch 5 Personen" in prose would cap the intake at
     * five guests.
     *
     * The German words stay for the same reason as in TIME_PATTERN: they are
     * what gets written into the comment field.
     */
    private const string PAX_PATTERN = '/(?:max(?:imal)?\.?\s*(\d{1,4})\s*(?:pax|personen|pers\.?|g[\x{00e4}a]ste|pl[\x{00e4}a]tze)?|(\d{1,4})\s*pax)\b/iu';

    /**
     * Wordings with which a note claims the whole day, even when it lies
     * outside the opening hours in time. Deliberately narrow: whatever is not
     * listed here is decided by the clock.
     *
     * German wordings again - this is matched against what the staff writes.
     */
    private const string ALL_DAY_PATTERN = '/ganzt[\x{00e4}a]gig|ganze[rn]\s+tag|online[^.!]{0,40}nicht\s*(?:mehr\s*)?(?:verf[\x{00fc}u]gbar|m[\x{00f6}o]glich|buchbar)|keine\s+online/iu';

    /**
     * Opt-in: the note's time window stays open for online booking ("Märchenabend,
     * online buchbar"). Everything else about the note stays as it is.
     *
     * A bare "online buchbar" also sits inside "nicht online buchbar" and "nicht
     * mehr online buchbar", which mean the opposite. So this pattern alone is
     * never enough: isOnlineOpen() asks ALL_DAY_PATTERN first (a note that
     * closes online booking always wins), and then refuses any occurrence with
     * a negation earlier in the same clause (NEGATION_PATTERN).
     *
     * German only, like every pattern here: this free-text parser is German by
     * design and is to be replaced by real fields. Do not internationalise the
     * regexes.
     */
    private const string ONLINE_OPEN_PATTERN = '/\bonline\s+(?:wieder\s+)?buchbar\b/iu';

    /**
     * The keyword with an optional guest text: "online buchbar: Märchenabend mit
     * Menü ab 18 Uhr". The text starts after the colon (on the same line - only
     * blanks may sit between keyword, colon and text) and runs to the end of
     * the line, so a clause on the next line is never swallowed.
     */
    private const string GUEST_TEXT_PATTERN = '/\bonline\s+(?:wieder\s+)?buchbar\b[ \t]*:[ \t]*((?:(?!\bg(?:\x{00e4}|ae)stehinweis[ \t]*:)[^\r\n])*)/iu';

    /**
     * Text for guests that is advertised but opens nothing: "GÄSTEHINWEIS: Märchenabend,
     * Reservierung nur telefonisch". It reads to the end of the line like the
     * guest text above, but stops in front of an "online buchbar:" later on
     * the same line, and the guest text above stops in front of "gästehinweis:" -
     * so neither swallows the other, whichever comes first.
     *
     * The whole match (keyword and text) is guest prose and nothing else:
     * operative() cuts it out before any keyword, time, cap or all-day wording
     * is read, so "GÄSTEHINWEIS: ... online buchbar ..." cannot open a window.
     *
     * Deliberately a word nobody writes by accident ("Hinweis" is an ordinary
     * word in internal notes, and this keyword PUBLISHES staff text to guests).
     * "GAESTEHINWEIS" is accepted for keyboards without umlauts. Case-insensitive
     * like its neighbours.
     *
     * German only, like every pattern here.
     */
    private const string HINWEIS_PATTERN = '/\bg(?:\x{00e4}|ae)stehinweis[ \t]*:[ \t]*((?:(?!\bonline\s+(?:wieder\s+)?buchbar\b[ \t]*:)[^\r\n])*)/iu';

    /**
     * Times that name an event slot in an opted-in note: "17 Uhr", "17:30 Uhr"
     * (as TIME_PATTERN) and also a bare "17:30" with a colon. Dots are not
     * accepted without "Uhr", "10.12" would read as a date. "MAX 30 PAX" and
     * "2 Gänge" carry neither "Uhr" nor a colon time and therefore yield nothing.
     *
     * German only like the patterns above: the free text is German by design.
     */
    private const string EVENT_TIME_PATTERN = '/(?<![\d:.])(\d{1,2})(?:[:.](\d{2}))?\s*Uhr\b|(?<![\d:.])(\d{1,2}):(\d{2})(?![\d:.])/iu';

    /** A negation word; looked for in the clause in front of an ONLINE_OPEN_PATTERN match. */
    private const string NEGATION_PATTERN = '/\b(?:nicht|kein\w*)\b/iu';

    /** Opening hours per weekday, fetched once per request. */
    private static ?array $openingHours = null;

    /** Seats of the whole house. Combinations do not count, those would be the same seats twice. */
    /** Once per request is enough - table sizes do not change in the middle of a request. */
    private static ?int $houseCapacity = null;

    public static function houseCapacity(): int
    {
        return self::$houseCapacity ??= (int) DiningTable::query()
            ->where('is_combo', 0)
            ->sum(DB::raw('max_capacity + extra_capacity'));
    }

    public static function isNote(Reservation $reservation, ?int $houseCapacity = null): bool
    {
        $houseCapacity ??= self::houseCapacity();

        return $houseCapacity > 0 && (int) $reservation->guest_num > $houseCapacity;
    }

    /**
     * Opening hours of the weekday as ['HH:MM', 'HH:MM'] - null when the house
     * is closed that day or no schedule has been set up.
     */
    public static function openingHours(Carbon $date): ?array
    {
        if (self::$openingHours === null) {
            self::$openingHours = [];

            if ($location = Location::query()->whereIsEnabled()->first()) {
                foreach ($location->getWorkingHours() as $hour) {
                    if ($hour->type !== 'opening' || ! $hour->status) {
                        continue;
                    }

                    self::$openingHours[Carbon::parse($hour->day)->dayOfWeek] = [
                        Carbon::parse($hour->opening_time)->format('H:i'),
                        Carbon::parse($hour->closing_time)->format('H:i'),
                    ];
                }
            }
        }

        return self::$openingHours[$date->dayOfWeek] ?? null;
    }

    /**
     * Does this note claim the whole day?
     *
     * Yes, when its time window reaches into the opening hours - then the party
     * sits on the seats that would otherwise go to regular business, and
     * nothing runs alongside it any more. Yes as well when the text says so
     * explicitly.
     *
     * No for a note that lies outside: an evening at 17:00 does not close the
     * lunch service. It then locks only its own time, and the occupied tables
     * take care of that anyway.
     */
    public static function isAllDay(Reservation $note, Carbon $date): bool
    {
        if (preg_match(self::ALL_DAY_PATTERN, self::operative($note))) {
            return true;
        }

        if (! $openingHours = self::openingHours($date)) {
            return false;
        }

        $start = Carbon::parse($note->reserve_time)->format('H:i');
        $end = Carbon::parse($note->reserve_time)
            ->addMinutes(max(0, (int) $note->duration))
            ->format('H:i');

        // Past midnight: count up to the end of the day, otherwise the end
        // would be smaller than the start and the check would yield nonsense.
        if ($end <= $start) {
            $end = '23:59';
        }

        return $start < $openingHours[1] && $end > $openingHours[0];
    }

    /**
     * Does this moment fall into the time window of a note?
     *
     * Meant is the window of the pseudo reservation itself, not the one its
     * text names: the storytelling evening runs from 16:00 to 20:00, even when
     * the text names "17 Uhr" as the start of the programme.
     */
    public static function isTakenAt(iterable $notes, Carbon $at): bool
    {
        foreach ($notes as $note) {
            $start = $at->copy()->setTimeFromTimeString(
                Carbon::parse($note->reserve_time)->format('H:i'),
            );
            $end = $start->copy()->addMinutes(max(0, (int) $note->duration));

            if ($at < $start || $at >= $end) {
                continue;
            }

            // An opted-in note: its event times are the one hole in the
            // envelope, everything else inside stays closed - "17 Uhr" is
            // 17:00 and not the evening. An opted-in note that names no time
            // keeps its window open as a whole, as it always did.
            if (self::isOnlineOpen($note)
                && ($eventTimes = self::eventTimes([$note], true)) !== []
                && in_array($at->format('H:i'), $eventTimes, true)) {
                continue;
            }

            if (self::isOnlineOpen($note) && self::eventTimes([$note], true) === []) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Does the text explicitly keep this note's window open for online booking?
     *
     * Errs towards closed: a note that closes online booking by its wording
     * wins over the keyword, and so does a single negated occurrence.
     */
    public static function isOnlineOpen(Reservation $note): bool
    {
        $text = self::operative($note);

        if (preg_match(self::ALL_DAY_PATTERN, $text)) {
            return false;
        }

        if (! preg_match_all(self::ONLINE_OPEN_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        foreach ($matches[0] as [, $offset]) {
            // The clause in front of the keyword: back to the last separator.
            $before = substr($text, 0, (int) $offset);
            $clause = preg_split('/[.!?;,\n]/u', $before);
            $clause = $clause === false ? $before : (string) end($clause);

            if (preg_match(self::NEGATION_PATTERN, $clause)) {
                return false;
            }
        }

        return true;
    }

    /** The note's comment without its "GÄSTEHINWEIS:" text: the part every rule reads. */
    private static function operative(Reservation $note): string
    {
        return (string) preg_replace(self::HINWEIS_PATTERN, '', (string) $note->comment);
    }

    /**
     * The text the counting rules read: operative(), and for an opted-in note
     * without its guest text after "online buchbar:" too. That text describes
     * the evening for guests ("von 17 bis maximal 21 Uhr geöffnet"); a time or
     * a "maximal 21" in it must neither offer a time nor cap the guests.
     *
     * Only for an opted-in note: when the keyword is negated, nothing after it
     * is shown to guests, so it stays an ordinary part of the internal note.
     */
    private static function ruleText(Reservation $note): string
    {
        return self::isOnlineOpen($note)
            ? (string) preg_replace(self::GUEST_TEXT_PATTERN, '', self::operative($note))
            : self::operative($note);
    }

    /**
     * The guest text after "GÄSTEHINWEIS:", trimmed - advertised, never bookable and
     * never a reason to open anything. '' without a colon or without text; the
     * first occurrence that carries a text wins. Independent of the online
     * opt-in: it needs none.
     */
    public static function hinweisText(Reservation $note): string
    {
        if (! preg_match_all(self::HINWEIS_PATTERN, (string) $note->comment, $matches)) {
            return '';
        }

        foreach ($matches[1] as $text) {
            if (($text = trim($text)) !== '') {
                return $text;
            }
        }

        return '';
    }

    /**
     * The text for guests that follows "online buchbar:" in an opted-in note,
     * trimmed - '' when the note is not opted in, has no colon, or nothing
     * after it. The first occurrence that carries a text wins.
     */
    public static function guestText(Reservation $note): string
    {
        if (! self::isOnlineOpen($note)) {
            return '';
        }

        if (! preg_match_all(self::GUEST_TEXT_PATTERN, (string) $note->comment, $matches)) {
            return '';
        }

        foreach ($matches[1] as $text) {
            if (($text = trim($text)) !== '') {
                return $text;
            }
        }

        return '';
    }

    /** The notes that claim the whole day. */
    public static function allDay(iterable $notes, Carbon $date): Collection
    {
        return collect($notes)
            ->filter(fn (Reservation $n): bool => self::isAllDay($n, $date))
            ->values();
    }

    /**
     * The notes that apply to a particular time: all-day ones always, the rest
     * only at the times their text names.
     */
    public static function forTime(iterable $notes, Carbon $date, string $time): Collection
    {
        return collect($notes)
            ->filter(fn (Reservation $n): bool => self::isAllDay($n, $date)
                || in_array($time, self::times([$n]), true)
                || in_array($time, self::eventTimes([$n]), true))
            ->values();
    }

    /** Notes of one day. Cancelled ones no longer count. */
    public static function onDate(Carbon $date): Collection
    {
        $houseCapacity = self::houseCapacity();

        if ($houseCapacity <= 0) {
            return collect();
        }

        return Reservation::query()
            ->with('tables')
            ->whereDate('reserve_date', $date->toDateString())
            ->where('status_id', '!=', (int) setting('canceled_reservation_status'))
            ->where('guest_num', '>', $houseCapacity)
            ->orderBy('reserve_time')
            ->get();
    }

    /**
     * Times named in the notes of a day - for instance the two sittings at
     * Christmas.
     *
     * The text is a free comment field, not a form. Whatever is not recognised
     * here is therefore not an error case: phone intake then falls back to the
     * usual time slots. Better to offer too many times than to make a day
     * accidentally unbookable.
     *
     * @return array<int, string> times as HH:MM, ascending
     */
    public static function times(iterable $notes): array
    {
        $times = [];

        foreach ($notes as $note) {
            if (! $text = trim(self::ruleText($note))) {
                continue;
            }

            if (! preg_match_all(self::TIME_PATTERN, $text, $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $m) {
                $hour = (int) $m[1];
                $minute = isset($m[2]) ? (int) $m[2] : 0;

                if ($hour > 23 || $minute > 59) {
                    continue;
                }

                $times[] = sprintf('%02d:%02d', $hour, $minute);
            }
        }

        $times = array_values(array_unique($times));
        sort($times);

        return $times;
    }

    /**
     * Maximum number of guests per time slot as it stands in the text of a
     * note - null when none is named.
     *
     * Several figures: the smallest wins. Whoever writes two numbers into the
     * same text means the stricter one in case of doubt, and accepting too few
     * can be sorted out on the phone - accepting too many cannot.
     */
    public static function maxPax(iterable $notes): ?int
    {
        $values = [];

        foreach ($notes as $note) {
            if (! $text = trim(self::ruleText($note))) {
                continue;
            }

            if (! preg_match_all(self::PAX_PATTERN, $text, $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $m) {
                $number = (int) ($m[1] !== '' ? $m[1] : ($m[2] ?? 0));

                if ($number >= 1) {
                    $values[] = $number;
                }
            }
        }

        return $values === [] ? null : min($values);
    }

    /**
     * Seats already taken per time on a day.
     *
     * The notes themselves do not count - they deliberately carry a nonsensical
     * guest count. Everything else counts, rooms included: the kitchen does not
     * distinguish whether a party sits in the hall or at table 3.
     *
     * @return array<string, int> time (HH:MM) => persons
     */
    public static function occupancyPerTime(Carbon $date): array
    {
        $houseCapacity = self::houseCapacity();

        $reservations = Reservation::query()
            ->whereDate('reserve_date', $date->toDateString())
            ->where('status_id', '!=', (int) setting('canceled_reservation_status'))
            ->when($houseCapacity > 0, fn ($q) => $q->where('guest_num', '<=', $houseCapacity))
            ->get(['reserve_time', 'guest_num']);

        $taken = [];
        foreach ($reservations as $r) {
            $time = Carbon::parse($r->reserve_time)->format('H:i');
            $taken[$time] = ($taken[$time] ?? 0) + (int) $r->guest_num;
        }

        return $taken;
    }

    /**
     * Maximum numbers per time when the text names them individually:
     * "11 Uhr max 60 PAX, 13 Uhr max 80 PAX".
     *
     * The assignment runs over the order in the text: a number belongs to the
     * time that stands before it. So that this does not guess, it has to add
     * up - exactly one number behind every time. Otherwise nothing is assigned
     * at all and the single number for all sittings stands (maxPax).
     *
     * Because of that, "11 Uhr und 13 Uhr. MAX 60 PAX" still means 60 for both
     * and not 60 for the second sitting only.
     *
     * @return array<string, int> time (HH:MM) => maximum; empty when it does not add up
     */
    public static function maxPaxPerTime(iterable $notes): array
    {
        $plan = [];

        foreach ($notes as $note) {
            if (! $text = trim(self::ruleText($note))) {
                continue;
            }

            preg_match_all(self::TIME_PATTERN, $text, $timeMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            preg_match_all(self::PAX_PATTERN, $text, $paxMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            if ($timeMatches === [] || $paxMatches === []) {
                continue;
            }

            $times = [];
            foreach ($timeMatches as $m) {
                $hour = (int) $m[1][0];
                $minute = isset($m[2]) && $m[2][0] !== '' ? (int) $m[2][0] : 0;

                if ($hour <= 23 && $minute <= 59) {
                    $times[] = [sprintf('%02d:%02d', $hour, $minute), (int) $m[0][1]];
                }
            }

            $pairs = [];
            foreach ($paxMatches as $m) {
                $number = (int) ($m[1][0] !== '' ? $m[1][0] : ($m[2][0] ?? 0));
                $pos = (int) $m[0][1];

                if ($number < 1) {
                    continue;
                }

                $before = null;
                foreach ($times as [$time, $timePos]) {
                    if ($timePos < $pos) {
                        $before = $time;
                    }
                }

                // Number before the first time, or two numbers at the same one:
                // not assignable, so it applies to all sittings.
                if ($before === null || isset($pairs[$before])) {
                    return [];
                }

                $pairs[$before] = $number;
            }

            // There has to be a number for every time named, otherwise we guess.
            if (count($pairs) !== count(array_unique(array_column($times, 0)))) {
                return [];
            }

            foreach ($pairs as $time => $number) {
                $plan[$time] = isset($plan[$time]) ? min($plan[$time], $number) : $number;
            }
        }

        ksort($plan);

        return $plan;
    }

    /**
     * Notes from today on, for building the schedule. Empty on any failure:
     * this runs inside every public booking page, so a broken query must not
     * take the page down.
     */
    public static function upcoming(): Collection
    {
        try {
            $houseCapacity = self::houseCapacity();

            if ($houseCapacity <= 0) {
                return collect();
            }

            return Reservation::query()
                ->whereDate('reserve_date', '>=', Carbon::today()->toDateString())
                ->where('status_id', '!=', (int) setting('canceled_reservation_status'))
                ->where('guest_num', '>', $houseCapacity)
                ->orderBy('reserve_time')
                ->get();
        } catch (Throwable) {
            return collect();
        }
    }

    /**
     * Width of the range handed to the schedule for one event time. The
     * platform builds time slots from ranges and never emits a slot at a
     * range's end, so a single time needs a range of its own; five minutes is
     * the platform's smallest slot interval, hence no second slot can fit in.
     */
    public const int EVENT_SLOT_MINUTES = 5;

    /**
     * What a note states as times inside its stored window, regardless of the
     * online opt-in.
     *
     * @return array{valid: bool, start: int, end: int, stated: array<int, string>, invalid: array<int, array{time: string, reason: string}>}
     */
    private static function reading(Reservation $note): array
    {
        $invalid = [];
        $stated = [];

        // What a note says to guests ("online buchbar: Märchenabend mit Menü ab
        // 18 Uhr") describes the evening, it does not name a booking time: it
        // is left out, so that a time in it never opens a slot of its own.
        $text = self::ruleText($note);

        if (preg_match_all(self::EVENT_TIME_PATTERN, $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                // First alternative ("17 Uhr") fills groups 1-2, the bare colon form groups 3-4.
                [$hour, $minute] = ($m[1] ?? '') !== ''
                    ? [(int) $m[1], (int) ($m[2] ?? 0)]
                    : [(int) ($m[3] ?? 0), (int) ($m[4] ?? 0)];
                $time = sprintf('%02d:%02d', $hour, $minute);

                if ($hour > 23 || $minute > 59) {
                    $invalid[] = ['time' => $time, 'reason' => EventPlan::INVALID_TIME];

                    continue;
                }

                $stated[] = $time;
            }
        }

        $stated = array_values(array_unique($stated));
        sort($stated);

        $start = self::minutes(Carbon::parse($note->reserve_time)->format('H:i'));
        $end = $start + max(0, (int) $note->duration);

        // Empty, or running into the next day: no slot is derived from it.
        return ['valid' => $end > $start && $end < 1440, 'start' => $start, 'end' => $end, 'stated' => $stated, 'invalid' => $invalid];
    }

    /**
     * The event times of the notes: exactly the times written in the text that
     * lie inside the note's stored window, as HH:MM, ascending. Nothing else
     * inside the window is an event time.
     *
     * Phone intake asks for all of them (the default); online booking only
     * for those of notes that opt in with "online buchbar".
     *
     * @return array<int, string>
     */
    public static function eventTimes(iterable $notes, bool $onlineOnly = false): array
    {
        $times = [];

        foreach ($notes as $note) {
            if ($onlineOnly && ! self::isOnlineOpen($note)) {
                continue;
            }

            $reading = self::reading($note);
            if (! $reading['valid']) {
                continue;
            }

            foreach ($reading['stated'] as $time) {
                $t = self::minutes($time);
                if ($t >= $reading['start'] && $t < $reading['end']) {
                    $times[] = $time;
                }
            }
        }

        $times = array_values(array_unique($times));
        sort($times);

        return $times;
    }

    /**
     * Is this reservation booked at an event time of a closure note that day?
     * Never throws: asked while saving, where a wrong answer is better than
     * a lost booking.
     */
    public static function isEventBooking(Reservation $reservation): bool
    {
        try {
            if (self::isNote($reservation) || ! $reservation->reserve_date || ! $reservation->reserve_time) {
                return false;
            }

            $date = Carbon::parse($reservation->reserve_date);

            return in_array(
                Carbon::parse($reservation->reserve_time)->format('H:i'),
                self::eventTimes(self::onDate($date)),
                true,
            );
        } catch (Throwable) {
            return false;
        }
    }

    /** Is this moment an event time of an opted-in note? (Online booking.) */
    public static function isOnlineEventTime(iterable $notes, Carbon $at): bool
    {
        return in_array($at->format('H:i'), self::eventTimes($notes, true), true);
    }

    /**
     * What a note offers as event slots, given the normal opening ranges of its
     * day (pairs of HH:MM, several allowed, may be empty on a closed day).
     *
     * The stored window is the envelope and stays blocked; the times in the
     * text are the only slots inside it - each one single time, not a window
     * up to the next. A time outside the envelope, or that is no clock time,
     * opens nothing. The slots replace the day's hours when the envelope
     * overlaps them, and are added when it does not.
     *
     * @param  array<int, array{0: string, 1: string}>  $normalRanges
     */
    public static function eventPlan(Reservation $note, array $normalRanges = []): EventPlan
    {
        $reading = self::reading($note);
        $stated = $reading['stated'];

        if (! self::isOnlineOpen($note)) {
            return new EventPlan(EventPlan::NOT_OPTED_IN, null, $stated, [], null, []);
        }

        $dropped = $reading['invalid'];

        if (! $reading['valid']) {
            return new EventPlan(EventPlan::NO_ENVELOPE, null, $stated, [], null, $dropped);
        }

        $startMinutes = $reading['start'];
        $endMinutes = $reading['end'];
        $envelope = [self::clock($startMinutes), self::clock($endMinutes)];

        $inside = [];
        foreach ($stated as $time) {
            $t = self::minutes($time);
            if ($t >= $startMinutes && $t < $endMinutes) {
                $inside[] = $t;
            } else {
                $dropped[] = ['time' => $time, 'reason' => EventPlan::OUTSIDE_ENVELOPE];
            }
        }

        if ($inside === []) {
            return new EventPlan(EventPlan::NO_TIME, $envelope, $stated, [], null, $dropped);
        }

        $busy = self::busySpans($normalRanges);
        $replace = self::overlapsAny([$startMinutes, $endMinutes], $busy);

        $windows = [];
        foreach ($inside as $i => $from) {
            // Never reaching the next stated time or the end of the envelope.
            $to = min($from + self::EVENT_SLOT_MINUTES, $inside[$i + 1] ?? $endMinutes, $endMinutes);

            $windows[] = [self::clock($from), self::clock($to)];
        }

        return new EventPlan(EventPlan::ACTIVE, $envelope, $stated, $windows, $replace ? EventPlan::REPLACE : EventPlan::ADD, $dropped);
    }

    /**
     * Minute spans a range list occupies. An overnight range (18:00-01:00)
     * occupies the evening and, as seen from this day, the early morning too.
     *
     * @param  array<int, array{0: string, 1: string}>  $ranges
     * @return array<int, array{0: int, 1: int}>
     */
    public static function busySpans(array $ranges): array
    {
        $spans = [];
        foreach ($ranges as [$from, $to]) {
            $a = self::minutes($from);
            $b = self::minutes($to);

            if ($b > $a) {
                $spans[] = [$a, $b];
            } else {
                $spans[] = [$a, 1440];
                $spans[] = [0, $b];
            }
        }

        return $spans;
    }

    /**
     * @param  array{0: int, 1: int}  $span
     * @param  array<int, array{0: int, 1: int}>  $others
     */
    public static function overlapsAny(array $span, array $others): bool
    {
        foreach ($others as [$a, $b]) {
            if ($span[0] < $b && $span[1] > $a) {
                return true;
            }
        }

        return false;
    }

    private static function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    private static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
