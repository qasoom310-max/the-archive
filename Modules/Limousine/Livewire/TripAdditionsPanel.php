<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoExtra;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoTripAddition;
use Modules\Limousine\Services\CustomerDocumentEmails;
use Modules\Limousine\Services\TripAdditions;
use Modules\Limousine\Services\TripCrew;

/**
 * "Added after the trip" on the booking page: operations put on the bill
 * what the customer took once the trip had ended (a new leg, extra time, an
 * extra, anything else), and customer service marks each one seen and sends
 * the customer the updated invoice. See {@see TripAdditions}.
 */
final class TripAdditionsPanel extends Component
{
    use GuardsModelAccess;

    #[Locked]
    public int $bookingId = 0;

    /** The trip the add dialog is open for, or null when it is shut. */
    #[Locked]
    public ?int $addingTo = null;

    public string $kind = LimoTripAddition::KIND_TIME;

    public string $extraId = '';

    public string $quantity = '1';

    public string $hours = '';

    public string $description = '';

    public string $amount = '';

    public string $driverExtra = '';

    public string $note = '';

    // A new leg
    public string $legType = LimoLeg::TYPE_TRANSFER;

    public string $legFrom = '';

    public string $legTo = '';

    public string $legStart = '';

    public string $legHours = '';

    public string $legCar = '';

    public string $legDriver = '';

    /** The car type the bill names for the new leg ("GMC Yukon"). */
    public string $legCarDetails = '';

    public string $notice = '';

    protected function accessModelKey(): string
    {
        return 'limousine.booking';
    }

    public function mount(int $booking): void
    {
        $this->guardAccess(Permission::Read);
        $this->bookingId = $booking;
        $this->notice = (string) session('trip_addition_notice', '');
    }

    public function openAdd(int $legId): void
    {
        $this->guardAccess(Permission::Write);
        $leg = $this->ownLeg($legId);
        if ($leg === null) {
            return;
        }

        $refusal = TripAdditions::refusal($leg, $this->user());
        if ($refusal !== null) {
            $this->notice = $refusal;

            return;
        }

        $this->resetForm();
        $this->addingTo = $leg->id;
        // The new leg most likely ran in the same car with the same driver,
        // starting where the trip ended.
        $this->legCar = $leg->car_id !== null ? (string) $leg->car_id : '';
        $this->legDriver = $leg->driver_id !== null ? (string) $leg->driver_id : '';
        $this->legFrom = (string) ($leg->to_location ?? $leg->from_location ?? '');
        $this->legCarDetails = $leg->billedVehicle();
        $end = $leg->eta() ?? $leg->start_at;
        $this->legStart = $end !== null ? $end->format('Y-m-d\TH:i') : '';
    }

    public function closeAdd(): void
    {
        $this->addingTo = null;
        $this->resetForm();
        $this->resetErrorBag();
    }

    /** Picking an extra fills its price-list price. */
    public function updatedExtraId(): void
    {
        $this->fillExtraPrice();
    }

    public function updatedQuantity(): void
    {
        $this->fillExtraPrice();
    }

    /** Extra time on a trip sold by the hour is priced at that rate to start with. */
    public function updatedHours(): void
    {
        $leg = $this->addingTo !== null ? $this->ownLeg($this->addingTo) : null;
        $hours = (float) $this->hours;
        if ($leg !== null && $leg->rate_basis === LimoLeg::BASIS_HOUR && $hours > 0 && (float) $leg->rate > 0) {
            $this->amount = $this->plain((float) $leg->rate * $hours * max(1, (int) $leg->units));
        }
    }

    public function save(TripAdditions $additions): void
    {
        $this->guardAccess(Permission::Write);
        $user = $this->user();
        $leg = $this->addingTo !== null ? $this->ownLeg($this->addingTo) : null;
        if ($leg === null || $user === null) {
            $this->closeAdd();

            return;
        }

        $refusal = TripAdditions::refusal($leg, $user);
        if ($refusal !== null) {
            $this->addError('amount', $refusal);

            return;
        }

        $this->validate($this->rules());
        $note = trim($this->note) !== '' ? mb_substr(trim($this->note), 0, 1000) : null;
        $amount = (float) $this->amount;

        if ($this->kind === LimoTripAddition::KIND_LEG) {
            $addition = $additions->addLeg($leg, [
                'service_type' => $this->legType,
                'from' => trim($this->legFrom),
                'to' => trim($this->legTo) !== '' ? trim($this->legTo) : null,
                'start_at' => Carbon::parse($this->legStart),
                'hours' => $this->legType === LimoLeg::TYPE_CHAUFFEUR ? (float) $this->legHours : null,
                'car_id' => $this->legCar !== '' ? (int) $this->legCar : null,
                'driver_id' => $this->legDriver !== '' ? (int) $this->legDriver : null,
                'car_details' => trim($this->legCarDetails),
                'amount' => $amount,
                'driver_payment' => trim($this->driverExtra) !== '' ? (float) $this->driverExtra : null,
                'note' => $note,
            ], $user);
        } else {
            $extra = $this->kind === LimoTripAddition::KIND_EXTRA ? LimoExtra::query()->find((int) $this->extraId) : null;
            $qty = $this->kind === LimoTripAddition::KIND_EXTRA ? max(1, (int) $this->quantity) : 1;
            // An extra whose price the office may not change is charged at the list price.
            if ($extra !== null && ! $extra->price_editable) {
                $amount = round((float) $extra->price * $qty, 3);
            }
            $description = match ($this->kind) {
                LimoTripAddition::KIND_TIME => 'Extra time ' . $this->plain((float) $this->hours) . ' h',
                LimoTripAddition::KIND_EXTRA => ($extra?->billName() ?? '') . ($qty > 1 ? ' × ' . $qty : ''),
                default => trim($this->description),
            };
            $addition = $additions->addCharge($leg, [
                'kind' => $this->kind,
                'description' => $description,
                'quantity' => $this->kind === LimoTripAddition::KIND_TIME ? (float) $this->hours : (float) $qty,
                'amount' => $amount,
                'driver_extra' => trim($this->driverExtra) !== '' && $leg->driver_id !== null ? (float) $this->driverExtra : null,
                'extra_id' => $extra?->id,
                'note' => $note,
            ], $user);
        }

        $this->closeAdd();
        // The whole page reloads: the booking form above holds its own copy of
        // the trips, and saving that stale copy would take the new line off
        // the bill again (or be refused as a change to a locked trip).
        session()->flash('trip_addition_notice', (string) __('Added to trip :ref: :what. Customer service will see it.', [
            'ref' => (string) $leg->reference,
            'what' => $addition->description,
        ]));
        $this->redirect(url('/app/limousine/booking/' . $this->bookingId), navigate: true);
    }

    public function markSeen(int $id, TripAdditions $additions): void
    {
        $this->guardAccess(Permission::Write);
        $user = $this->user();
        $addition = LimoTripAddition::query()->where('booking_id', $this->bookingId)->find($id);
        if ($addition === null || $user === null) {
            return;
        }

        // Seen means somebody other than who added it knows: the point of it.
        if ($addition->added_by_id === $user->id) {
            $this->notice = (string) __('You added this yourself. Customer service marks it seen.');

            return;
        }

        $additions->markSeen($addition, $user);
        $this->notice = (string) __('Marked as seen.');
    }

    /** Customer service sends the customer the invoice as it now stands. */
    public function sendInvoice(CustomerDocumentEmails $emails, \App\Erp\Activity\ActivityLogger $log): void
    {
        $this->guardAccess(Permission::Write);
        $booking = LimoBooking::query()->with('customer')->find($this->bookingId);
        $invoice = $booking !== null ? LimoInvoice::query()->where('booking_id', $booking->id)->first() : null;
        if ($booking === null || $invoice === null) {
            return;
        }

        if ($emails->addressOf($booking->customer, $booking) === null) {
            $this->notice = (string) __('That customer has no email address on file — add one first.');

            return;
        }

        $emails->invoiceIssued((int) $invoice->id);
        LimoTripAddition::query()->where('booking_id', $booking->id)->whereNull('invoice_sent_at')
            ->update(['invoice_sent_at' => Carbon::now()]);
        $log->logFor($booking, 'emailed', 'Updated invoice ' . (string) $invoice->reference . ' sent after trip additions');
        $this->notice = (string) __('The updated invoice is on its way to the customer.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $money = ['required', 'numeric', 'gt:0', 'max:' . (int) TripAdditions::MAX_AMOUNT];
        $driver = ['nullable', 'numeric', 'min:0', 'max:' . (int) TripAdditions::MAX_AMOUNT];

        return match ($this->kind) {
            LimoTripAddition::KIND_TIME => ['hours' => ['required', 'numeric', 'gt:0', 'max:240'], 'amount' => $money, 'driverExtra' => $driver],
            LimoTripAddition::KIND_EXTRA => [
                'extraId' => ['required', 'integer', \Illuminate\Validation\Rule::exists('limo_extras', 'id')->where('active', true)],
                'quantity' => ['required', 'integer', 'min:1', 'max:99'],
                'amount' => $money,
                'driverExtra' => $driver,
            ],
            LimoTripAddition::KIND_LEG => [
                'legType' => ['required', 'in:' . LimoLeg::TYPE_TRANSFER . ',' . LimoLeg::TYPE_CHAUFFEUR],
                'legFrom' => ['required', 'string', 'max:255'],
                'legTo' => [$this->legType === LimoLeg::TYPE_TRANSFER ? 'required' : 'nullable', 'string', 'max:255'],
                // Not in the future (it already happened), and not before the
                // trip it followed (that would move it into another month's figures).
                'legStart' => ['required', 'date', 'before_or_equal:' . Carbon::now()->addHour()->format('Y-m-d H:i'),
                    ...($this->addingTo !== null && ($from = $this->ownLeg($this->addingTo)?->start_at) !== null
                        ? ['after_or_equal:' . $from->copy()->startOfDay()->format('Y-m-d H:i')] : [])],
                'legHours' => [$this->legType === LimoLeg::TYPE_CHAUFFEUR ? 'required' : 'nullable', 'numeric', 'gt:0', 'max:24'],
                'legCar' => ['nullable', 'integer', 'exists:' . \Modules\Rental\Models\Vehicle::class . ',id'],
                'legDriver' => ['nullable', 'integer', 'exists:rental_drivers,id'],
                'legCarDetails' => ['required', 'string', 'max:255'],
                'amount' => $money,
                'driverExtra' => $driver,
            ],
            LimoTripAddition::KIND_OTHER => ['description' => ['required', 'string', 'max:100'], 'amount' => $money, 'driverExtra' => $driver],
            default => ['kind' => ['in:' . implode(',', LimoTripAddition::KINDS)]],
        };
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'hours' => (string) __('Hours'),
            'amount' => (string) __('Amount'),
            'driverExtra' => (string) __('Extra for the driver'),
            'extraId' => (string) __('Extra'),
            'quantity' => (string) __('Quantity'),
            'description' => (string) __('What was it?'),
            'legFrom' => (string) __('From'),
            'legTo' => (string) __('To'),
            'legStart' => (string) __('Started at'),
            'legHours' => (string) __('Hours'),
            'legCarDetails' => (string) __('Car details'),
        ];
    }

    public function render(): View
    {
        $ready = Schema::hasTable('limo_trip_additions');
        $legs = LimoLeg::query()->whereMorphedTo('legable', LimoBooking::class)->where('legable_id', $this->bookingId)
            ->orderBy('sequence')->get();
        $user = $this->user();
        $mayWrite = $this->mayAccess(Permission::Write);

        $addable = [];
        foreach ($legs as $leg) {
            if (TripAdditions::isAddable($leg)) {
                $addable[] = ['leg' => $leg, 'refusal' => TripAdditions::refusal($leg, $user)];
            }
        }

        $additions = $ready
            ? LimoTripAddition::query()->with(['leg:id,reference', 'newLeg:id,reference'])->where('booking_id', $this->bookingId)->orderBy('id')->get()
            : collect();

        // An addition taken off the bill again (a correction on the form, or
        // its new trip cancelled or deleted) is flagged, not hidden.
        $onBill = [];
        foreach ($additions as $a) {
            if ($a->kind === LimoTripAddition::KIND_LEG) {
                $onBill[$a->id] = $a->newLeg !== null && $legs->firstWhere('id', $a->new_leg_id)?->status !== LimoLeg::STATUS_CANCELLED;
            } else {
                $extras = (array) ($legs->firstWhere('id', $a->leg_id)->extras ?? []);
                $onBill[$a->id] = collect($extras)->contains(static fn ($e): bool => is_array($e) && (int) ($e['addition_id'] ?? 0) === $a->id);
            }
        }

        $adding = $this->addingTo !== null ? $legs->firstWhere('id', $this->addingTo) : null;
        $crew = app(TripCrew::class);

        return view('limousine::trip-additions-panel', [
            'ready' => $ready,
            'addable' => $addable,
            'additions' => $additions,
            'onBill' => $onBill,
            'mayWrite' => $mayWrite,
            'userId' => $user?->id,
            'adding' => $adding,
            'unsent' => $additions->whereNull('invoice_sent_at')->isNotEmpty(),
            'extras' => $adding !== null ? LimoExtra::query()->where('active', true)->orderBy('sequence')->orderBy('id')->get() : collect(),
            'carOptions' => $adding !== null ? $this->carOptions() : [],
            'driverOptions' => $adding !== null ? $crew->driverOptions($this->legDriver !== '' ? (int) $this->legDriver : null) : [],
            'days' => TripAdditions::ADD_DAYS,
        ]);
    }

    /**
     * Every active car (a past trip may have run in one now out on hire), plus
     * the one picked.
     *
     * @return list<array{value: int, label: string}>
     */
    private function carOptions(): array
    {
        return \Modules\Rental\Models\Vehicle::query()
            ->where(fn ($q) => $q->where('active', true)->orWhere('id', $this->legCar !== '' ? (int) $this->legCar : 0))
            ->orderBy('name')->get()
            ->map(static fn (\Modules\Rental\Models\Vehicle $v): array => ['value' => (int) $v->id, 'label' => $v->displayName()])
            ->values()->all();
    }

    private function fillExtraPrice(): void
    {
        if ($this->kind !== LimoTripAddition::KIND_EXTRA || ! ctype_digit($this->extraId)) {
            return;
        }
        $extra = LimoExtra::query()->find((int) $this->extraId);
        if ($extra !== null) {
            $this->amount = $this->plain((float) $extra->price * max(1, (int) $this->quantity));
        }
    }

    private function resetForm(): void
    {
        $this->kind = LimoTripAddition::KIND_TIME;
        $this->extraId = '';
        $this->quantity = '1';
        $this->hours = '';
        $this->description = '';
        $this->amount = '';
        $this->driverExtra = '';
        $this->note = '';
        $this->legType = LimoLeg::TYPE_TRANSFER;
        $this->legFrom = '';
        $this->legTo = '';
        $this->legStart = '';
        $this->legHours = '';
        $this->legCar = '';
        $this->legDriver = '';
        $this->legCarDetails = '';
    }

    private function ownLeg(int $legId): ?LimoLeg
    {
        return LimoLeg::query()->whereMorphedTo('legable', LimoBooking::class)
            ->where('legable_id', $this->bookingId)->find($legId);
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    private function plain(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
