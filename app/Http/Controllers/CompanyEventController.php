<?php

namespace App\Http\Controllers;

use App\Enums\RsvpStatus;
use App\Models\Company;
use App\Models\CompanyEvent;
use App\Models\EventRsvp;
use App\Models\User;
use App\Notifications\HubNotice;
use App\Support\DiscordWebhook;
use App\Support\EventCalendar;
use App\Support\LinkPreview;
use App\Support\TruckersMpEvents;
use App\Support\TruckersMpException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Company events and convoys (#4648). Owners and managers create, edit and cancel them;
 * members answer (going / maybe / not going), and anyone signed in can when the event is open.
 */
class CompanyEventController extends Controller
{
    /** Every company's upcoming events. */
    public function index(): Response
    {
        $events = CompanyEvent::query()
            ->upcoming()
            ->with('company')
            ->withCount(['rsvps as going_count' => fn (Builder $q) => $q->where('status', RsvpStatus::Going)])
            ->paginate(20)
            ->withQueryString()
            ->through(fn (CompanyEvent $e) => $e->summary());

        return Inertia::render('events/Index', ['events' => $events]);
    }

    public function show(Request $request, CompanyEvent $event): Response
    {
        $viewer = $request->user();
        $event->load('company');

        $rsvps = $event->rsvps()->with('user.membership.company')->oldest()->oldest('id')->get()
            ->filter(fn (EventRsvp $r) => ! $r->user->isSuspended());
        $people = fn (RsvpStatus $status) => $rsvps
            ->filter(fn (EventRsvp $r) => $r->status === $status)
            ->map(fn (EventRsvp $r) => $r->user->isVisibleTo($viewer)
                ? $r->user->publicSummary()
                : ['name' => __('Private driver'), 'username' => null, 'avatar' => null])
            ->values()
            ->all();

        $mine = $viewer === null ? null : $rsvps->first(fn (EventRsvp $r) => $r->user_id === $viewer->id);

        return Inertia::render('events/Show', [
            'event' => [
                ...$event->summary(),
                'start_company' => $event->start_company,
                'dest_company' => $event->dest_company,
                'route_notes' => $event->route_notes,
                ...$event->truckersMp(),
                'over' => $event->isOver(),
                'full' => $event->isFull(),
            ],
            'attendees' => [
                'going' => $people(RsvpStatus::Going),
                'maybe' => $people(RsvpStatus::Maybe),
                'not_going' => count($people(RsvpStatus::NotGoing)),
            ],
            'viewer' => [
                'signedIn' => $viewer !== null,
                'canAnswer' => $event->canAnswer($viewer),
                'canManage' => $event->company->roleOf($viewer)?->canManage() ?? false,
                'rsvp' => $mine?->status->value,
            ],
        ])->withViewData('preview', fn () => LinkPreview::meta('event', $event->id));
    }

    public function create(Request $request, Company $company): Response
    {
        $this->authorizeManage($request, $company);

        return Inertia::render('events/Edit', [
            'company' => $company->summary(),
            'event' => null,
            'games' => CompanyEvent::GAMES,
        ]);
    }

    public function store(Request $request, Company $company): RedirectResponse
    {
        $this->authorizeManage($request, $company);

        $event = new CompanyEvent($this->validated($request, null));
        $event->company_id = $company->id;
        $event->created_by = $request->user()?->id;
        $event->save();
        DiscordWebhook::eventCreated($event);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Event created.')]);

        return redirect()->route('events.show', $event);
    }

    public function edit(Request $request, CompanyEvent $event): Response
    {
        $this->authorizeManage($request, $event->company);
        abort_if($event->isCancelled(), 404);

        return Inertia::render('events/Edit', [
            'company' => $event->company->summary(),
            'event' => [
                ...$event->summary(),
                'start_company' => $event->start_company,
                'dest_company' => $event->dest_company,
                'route_notes' => $event->route_notes,
                ...$event->truckersMp(),
            ],
            'games' => CompanyEvent::GAMES,
        ]);
    }

    /**
     * "Fill from TruckersMP" on the event form (#5228): the form's fields for a TruckersMP
     * event link, as JSON. A bad link or a TruckersMP outage answers 200 with `fields: null` and
     * a message (a 4xx would log a console error in the browser).
     */
    public function truckersmp(Request $request, Company $company): JsonResponse
    {
        $this->authorizeManage($request, $company);

        $url = $request->query('url');
        $id = TruckersMpEvents::parseId(is_string($url) ? $url : null);
        if ($id === null) {
            return response()->json(['message' => __('That isn’t a TruckersMP event link. Copy it from the event’s page, like https://truckersmp.com/events/12345.'), 'fields' => null]);
        }

        try {
            return response()->json(['fields' => TruckersMpEvents::fields($id)]);
        } catch (TruckersMpException $e) {
            return response()->json(['message' => $e->getMessage(), 'fields' => null]);
        }
    }

    public function update(Request $request, CompanyEvent $event): RedirectResponse
    {
        $this->authorizeManage($request, $event->company);
        abort_if($event->isCancelled(), 404);

        $event->update($this->validated($request, $event));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Event saved.')]);

        return redirect()->route('events.show', $event);
    }

    public function cancel(Request $request, CompanyEvent $event): RedirectResponse
    {
        $this->authorizeManage($request, $event->company);

        if (! $event->isCancelled()) {
            $event->forceFill(['cancelled_at' => now()])->save();

            // Everyone who said going or maybe hears about it on the bell.
            $event->rsvps()->with('user')
                ->whereIn('status', [RsvpStatus::Going, RsvpStatus::Maybe])
                ->get()
                ->each(fn (EventRsvp $r) => $r->user->notify(HubNotice::eventCancelled($event)));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Event cancelled.')]);

        return redirect()->route('events.show', $event);
    }

    public function rsvp(Request $request, CompanyEvent $event): RedirectResponse
    {
        $viewer = $request->user();
        abort_unless($viewer instanceof User && $event->canAnswer($viewer), 403);

        $data = $request->validate(['status' => ['required', Rule::enum(RsvpStatus::class)]]);
        $status = RsvpStatus::from($data['status']);

        // One answer at a time per event (#7440): two drivers can't both take the last place.
        $refusal = DB::transaction(function () use ($event, $viewer, $status): ?string {
            $event = CompanyEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            if ($event->isCancelled() || $event->isOver()) {
                return __('This event is no longer taking answers.');
            }

            $current = $event->rsvps()->where('user_id', $viewer->id)->first();
            if ($status === RsvpStatus::Going && $current?->status !== RsvpStatus::Going && $event->isFull()) {
                return __('This event is full.');
            }

            $event->rsvps()->updateOrCreate(['user_id' => $viewer->id], ['status' => $status]);

            return null;
        });

        return $refusal === null ? back() : $this->refuse($refusal);
    }

    public function calendar(CompanyEvent $event): HttpResponse
    {
        return response(EventCalendar::ics($event), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="event-'.$event->id.'.ics"',
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?CompanyEvent $event): array
    {
        $startsAt = $request->input('starts_at');
        $unchanged = $event !== null && is_string($startsAt) && strtotime($startsAt) === $event->starts_at->getTimestamp();

        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'starts_at' => ['required', 'date', ...($unchanged ? [] : ['after:now'])],
            'game' => ['required', Rule::in(array_keys(CompanyEvent::GAMES))],
            'server' => ['nullable', 'string', 'max:80'],
            'start_city' => ['required', 'string', 'max:80'],
            'start_company' => ['nullable', 'string', 'max:80'],
            'dest_city' => ['required', 'string', 'max:80'],
            'dest_company' => ['nullable', 'string', 'max:80'],
            'route_notes' => ['nullable', 'string', 'max:2000'],
            'max_drivers' => ['nullable', 'integer', 'min:1', 'max:500'],
            'open' => ['nullable', 'boolean'],
            'truckersmp_url' => ['nullable', 'string', 'max:200', function (string $attribute, mixed $value, Closure $fail): void {
                if (TruckersMpEvents::parseId(is_string($value) ? $value : null) === null) {
                    $fail(__('Use the link to a TruckersMP event, like https://truckersmp.com/events/12345.'));
                }
            }],
            'route_image_url' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                if (! TruckersMpEvents::isImageUrl(is_string($value) ? $value : null)) {
                    $fail(__('Use a route image from TruckersMP (static.truckersmp.com).'));
                }
            }],
        ], ['starts_at.after' => __('The start time must be in the future.')], ['starts_at' => 'start time', 'truckersmp_url' => 'TruckersMP link', 'route_image_url' => 'route map image']);

        $data['starts_at'] = Carbon::parse((string) $data['starts_at'])->utc();
        $data['open'] = (bool) ($data['open'] ?? false);
        // A cleared box unlinks the event (#5228).
        $data['truckersmp_event_id'] = TruckersMpEvents::parseId($data['truckersmp_url'] ?? null);
        $data['route_image_url'] ??= null;
        unset($data['truckersmp_url']);

        return $data;
    }

    private function refuse(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back();
    }

    private function authorizeManage(Request $request, Company $company): void
    {
        abort_unless($company->roleOf($request->user())?->canManage() ?? false, 403);
    }
}
