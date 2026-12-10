<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Office;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Calendar\AdPlanner;
use App\Erp\Calendar\EventWindow;
use App\Http\Middleware\OfficeApi;
use App\Models\CalendarEvent;
use App\Models\OfficeToken;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * The ad calendar for the office's Marketing Manager (owner, 2026-12-10).
 *
 * - GET   ads-calendar               what the /calendar page knows: the rules (lead days,
 *                                    markets), the selling windows ahead with the date ads
 *                                    must be live by, last year's unexplained weeks, a light
 *                                    month-by-month summary, and the events people added
 * - POST  ads-calendar/events        add a selling window. It is marked as the office's
 * - PATCH ads-calendar/events/{id}   edit one, ONLY if the office added it
 *
 * The two writes need a key switched on for them (OfficeApi:ad_calendar). What the
 * office can never do, whatever it sends: delete (there is no route), change an event
 * the owner made, add or turn an event into a closure (a closure removes days from the
 * sales history the whole calendar is built on), or change the rules.
 */
final class OfficeAdCalendarController
{
    /** The office's own events in one database: far more than a real year of seasons needs. */
    public const MAX_OFFICE_EVENTS = 100;

    /** A selling window longer than this is not a window. */
    public const MAX_DAYS = 366;

    private const OWNER_ONLY = 'The office may only add selling windows (kind "custom"). Closures and every other kind are for the owner alone: ask the owner.';

    private const NOT_YOURS = 'This event was added by the owner, so the office may not change it. The office edits only the events it added itself: ask the owner.';

    public function show(AdPlanner $planner): JsonResponse
    {
        $today = CarbonImmutable::today();
        $heatmap = $planner->heatmap($today);

        /** @var list<array<string, mixed>> $months */
        $months = $heatmap['months'];

        $events = Schema::hasTable('calendar_events')
            ? CalendarEvent::query()->orderBy('start_date')->orderBy('id')->get()
                ->map(static fn (CalendarEvent $event): array => self::present($event))->values()->all()
            : [];

        return response()->json([
            'today' => $today->toDateString(),
            'markets' => $planner->markets(),
            'leadDays' => $planner->leadDays(),
            'sources' => $planner->sources(),
            'plan' => $planner->plan($today),
            'unnamed' => $planner->unnamed($today),
            'heatmap' => [
                'from' => $heatmap['from'],
                'to' => $heatmap['to'],
                'firstRecord' => $heatmap['firstRecord'],
                'baseline' => $heatmap['baseline'],
                'total' => $heatmap['total'],
                'bySource' => $heatmap['bySource'],
                'bestMonth' => $heatmap['bestMonth'],
                'worstMonth' => $heatmap['worstMonth'],
                'months' => array_map(static fn (array $month): array => [
                    'key' => $month['key'],
                    'label' => $month['label'],
                    'total' => $month['total'],
                ], $months),
            ],
            'events' => $events,
        ]);
    }

    public function store(Request $request, ActivityLogger $activity): JsonResponse
    {
        if (! self::ready()) {
            return self::notReady();
        }

        $input = self::input($request);
        if (array_key_exists('kind', $input) && $input['kind'] !== EventWindow::KIND_CUSTOM) {
            return self::invalid(self::OWNER_ONLY);
        }

        $problem = self::problem($input);
        if ($problem !== null) {
            return self::invalid($problem);
        }

        if (CalendarEvent::query()->where('by_office', true)->count() >= self::MAX_OFFICE_EVENTS) {
            return self::invalid('The office already has ' . self::MAX_OFFICE_EVENTS . ' events in this calendar. Edit one of them, or ask the owner to remove some.');
        }

        // Named columns only: nothing else in the request is ever stored, and
        // the office's mark is set here, never read from what was sent.
        $event = new CalendarEvent(self::attributes($input));
        $event->kind = EventWindow::KIND_CUSTOM;
        $event->forceFill(['by_office' => true])->save();

        $activity->logFor($event, 'created', 'Ad-calendar event added by the AI office (' . self::keyLabel($request) . '): ' . self::describe($event) . '.');

        return response()->json(['data' => self::present($event), 'message' => 'Event added. The owner sees it on the ad calendar, marked as added by the AI office.'], 201);
    }

    public function update(Request $request, ActivityLogger $activity, string $id): JsonResponse
    {
        if (! self::ready()) {
            return self::notReady();
        }

        $event = ctype_digit($id) ? CalendarEvent::query()->find((int) $id) : null;
        if (! $event instanceof CalendarEvent) {
            return response()->json(['error' => 'There is no ad-calendar event with that id in this workspace.'], 404);
        }
        if (! $event->isByOffice()) {
            return response()->json(['error' => self::NOT_YOURS], 403);
        }
        // The owner may have turned an office event into a closure on the page.
        // From then on it shapes the sales baseline, so it is the owner's.
        if ($event->kind !== EventWindow::KIND_CUSTOM) {
            return response()->json(['error' => 'The owner changed this event into a closure, so the office may no longer change it: ask the owner.'], 403);
        }

        $input = self::input($request);
        if (array_key_exists('kind', $input) && $input['kind'] !== EventWindow::KIND_CUSTOM) {
            return self::invalid(self::OWNER_ONLY);
        }
        if (array_intersect_key($input, array_flip(['name', 'start', 'end', 'recurs', 'notes'])) === []) {
            return self::invalid('Send at least one of: name, start, end, recurs, notes.');
        }

        // What is not sent stays as it is; the whole event is then checked again.
        $merged = $input + [
            'name' => $event->name,
            'start' => $event->start_date->toDateString(),
            'end' => $event->end_date->toDateString(),
            'recurs' => $event->recurs,
            'notes' => $event->notes,
        ];

        $problem = self::problem($merged);
        if ($problem !== null) {
            return self::invalid($problem);
        }

        $before = self::describe($event);
        // An office event is always a selling window: kind and the office's
        // mark are not among the columns an edit can reach.
        $event->fill(self::attributes($merged))->save();

        $activity->logFor($event, 'updated', 'Ad-calendar event edited by the AI office (' . self::keyLabel($request) . '): ' . $before . ' → ' . self::describe($event) . '.');

        return response()->json(['data' => self::present($event), 'message' => 'Event updated.']);
    }

    /** Both columns the writes depend on exist in this database. */
    private static function ready(): bool
    {
        return Schema::hasTable('calendar_events') && Schema::hasColumn('calendar_events', 'by_office');
    }

    private static function notReady(): JsonResponse
    {
        return response()->json(['error' => 'The ad calendar in this workspace is not ready for the office yet (the ERP needs its update run).'], 503);
    }

    private static function invalid(string $message): JsonResponse
    {
        return response()->json(['error' => $message], 422);
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(Request $request): array
    {
        $input = $request->json()->all();

        return is_array($input) ? $input : [];
    }

    /**
     * The page's own rules ({@see \App\Livewire\Pages\AdCalendar::saveEvent()}),
     * with dates written one way only and a window kept to a sane length.
     *
     * @param  array<string, mixed>  $input
     */
    private static function problem(array $input): ?string
    {
        $validator = Validator::make($input, [
            // One line of plain text: it is shown on the calendar and written in the activity log.
            'name' => ['required', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'],
            'start' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'end' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:start', 'before:2100-01-01'],
            'recurs' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'name.not_regex' => 'name must be one line of plain text.',
            'start.date_format' => 'start must be a date written YYYY-MM-DD.',
            'end.date_format' => 'end must be a date written YYYY-MM-DD.',
            'end.after_or_equal' => 'end must be on or after start.',
        ]);

        if ($validator->fails()) {
            return implode(' ', $validator->errors()->all());
        }

        $days = (int) CarbonImmutable::parse((string) $input['start'])->diffInDays(CarbonImmutable::parse((string) $input['end'])) + 1;
        if ($days > self::MAX_DAYS) {
            return 'A selling window is at most ' . self::MAX_DAYS . ' days long.';
        }

        return null;
    }

    /**
     * The only columns an office write ever sets, from input that passed {@see problem()}.
     *
     * @param  array<string, mixed>  $input
     * @return array{name: string, start_date: string, end_date: string, recurs: bool, notes: string|null}
     */
    private static function attributes(array $input): array
    {
        $notes = is_string($input['notes'] ?? null) ? trim($input['notes']) : '';

        return [
            'name' => trim((string) $input['name']),
            'start_date' => (string) $input['start'],
            'end_date' => (string) $input['end'],
            'recurs' => filter_var($input['recurs'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'notes' => $notes !== '' ? $notes : null,
        ];
    }

    /**
     * @return array{id: int, name: string, start: string, end: string, kind: string, recurs: bool, notes: string|null, by_office: bool}
     */
    private static function present(CalendarEvent $event): array
    {
        return [
            'id' => (int) $event->id,
            'name' => $event->name,
            'start' => $event->start_date->toDateString(),
            'end' => $event->end_date->toDateString(),
            'kind' => $event->kind,
            'recurs' => $event->recurs,
            'notes' => $event->notes,
            'by_office' => $event->isByOffice(),
        ];
    }

    private static function describe(CalendarEvent $event): string
    {
        return '"' . $event->name . '" ' . $event->start_date->toDateString() . ' to ' . $event->end_date->toDateString()
            . ($event->recurs ? ', every year' : ', once');
    }

    private static function keyLabel(Request $request): string
    {
        $token = $request->attributes->get(OfficeApi::TOKEN);

        return $token instanceof OfficeToken ? 'key #' . $token->id . ' "' . $token->name . '"' : 'office key';
    }
}
