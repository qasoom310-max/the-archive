<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoTripRun;
use Modules\Limousine\Services\DriverTrip;
use Modules\Limousine\Services\TripPhotoReview;
use Modules\Rental\Models\Vehicle;

/**
 * "Trip photo checks": every ended trip's start and end dashboard photos next
 * to the KM and fuel saved from them, the car's previous KM and what did not
 * add up. The checker approves, corrects a number, or rejects the photos as
 * the wrong car / a fake. A daily duty (Team page) for the people given it.
 */
#[Layout('components.layouts.app')]
#[Title('Trip photo checks')]
final class TripPhotoChecks extends Component
{
    use GuardsModelAccess;

    /** waiting | checked | rejected */
    #[Url(as: 'show')]
    public string $tab = 'waiting';

    /** Opened from a My tasks line: that trip first. */
    #[Url(as: 'run')]
    public ?int $focus = null;

    /** @var array<int, array{start_km: string, end_km: string, start_fuel: string, end_fuel: string, note: string}> */
    public array $fix = [];

    /** @var array<int, string> */
    public array $reason = [];

    /** Which card has its correct / reject form open: "fix-<id>" or "reject-<id>". */
    public string $open = '';

    protected function accessModelKey(): string
    {
        return 'limousine.booking';
    }

    public function mount(): void
    {
        $this->guardAccess(Permission::Read);
    }

    public function approve(int $runId, TripPhotoReview $review): void
    {
        $this->finish($runId, fn (LimoTripRun $run, User $me): ?string => $review->approve($run, $me));
    }

    public function correct(int $runId, TripPhotoReview $review): void
    {
        $this->validate([
            "fix.{$runId}.start_km" => ['nullable', 'integer', 'min:1', 'max:9999999'],
            "fix.{$runId}.end_km" => ['nullable', 'integer', 'min:1', 'max:9999999'],
            "fix.{$runId}.start_fuel" => ['nullable', 'integer', 'min:0', 'max:8'],
            "fix.{$runId}.end_fuel" => ['nullable', 'integer', 'min:0', 'max:8'],
            "fix.{$runId}.note" => ['required', 'string', 'max:500'],
        ], [], [
            "fix.{$runId}.note" => __('what was wrong'),
        ]);

        $form = $this->fix[$runId] ?? [];
        $values = [];
        foreach (['start_km', 'end_km', 'start_fuel', 'end_fuel'] as $field) {
            $raw = trim((string) ($form[$field] ?? ''));
            $values[$field] = $raw === '' ? null : (int) $raw;
        }

        $this->finish($runId, fn (LimoTripRun $run, User $me): ?string => $review->correct($run, $me, $values, (string) ($form['note'] ?? '')));
    }

    public function reject(int $runId, TripPhotoReview $review): void
    {
        $this->validate(["reason.{$runId}" => ['required', 'string', 'max:500']], [], ["reason.{$runId}" => __('the reason')]);

        $this->finish($runId, fn (LimoTripRun $run, User $me): ?string => $review->reject($run, $me, (string) $this->reason[$runId]));
    }

    public function openForm(string $which, int $runId): void
    {
        $this->open = in_array($which, ['fix', 'reject'], true) ? $which . '-' . $runId : '';
        if ($which === 'fix' && ! isset($this->fix[$runId])) {
            $run = LimoTripRun::query()->find($runId);
            if ($run === null) {
                $this->open = '';

                return;
            }
            $this->fix[$runId] = [
                'start_km' => (string) ($run->start_km ?? ''), 'end_km' => (string) ($run->end_km ?? ''),
                'start_fuel' => (string) ($run->start_fuel ?? ''), 'end_fuel' => (string) ($run->end_fuel ?? ''),
                'note' => '',
            ];
        }
    }

    /**
     * @param  callable(LimoTripRun, User): ?string  $action
     */
    private function finish(int $runId, callable $action): void
    {
        $this->guardAccess(Permission::Write);
        $me = Auth::user();
        abort_unless($me instanceof User, 403);

        $run = LimoTripRun::query()->findOrFail($runId);
        $error = $action($run, $me);
        if ($error !== null) {
            $this->addError("card.{$runId}", $error);

            return;
        }

        unset($this->fix[$runId], $this->reason[$runId]);
        $this->open = '';
        $this->dispatch('record-saved');
    }

    public function render(): View
    {
        $runs = collect();
        $counts = ['waiting' => 0];

        if (DriverTrip::ready()) {
            $counts['waiting'] = LimoTripRun::query()->whereNotNull('ended_at')->whereNull('review_state')->count();

            $query = LimoTripRun::query()->with('leg')->whereNotNull('ended_at');
            $query = match ($this->tab) {
                'checked' => $query->whereIn('review_state', [LimoTripRun::REVIEW_APPROVED, LimoTripRun::REVIEW_CORRECTED])
                    ->where('reviewed_at', '>=', Carbon::now()->subDays(14))->orderByDesc('reviewed_at'),
                'rejected' => $query->where('review_state', LimoTripRun::REVIEW_REJECTED)->orderByDesc('reviewed_at'),
                default => $query->whereNull('review_state')->orderBy('ended_at'),
            };
            $runs = $query->limit(50)->get();
            // The task link's trip, even when it is past the first 50.
            if ($this->focus !== null && ! $runs->contains('id', $this->focus)) {
                $extra = LimoTripRun::query()->with('leg')->whereNotNull('ended_at')->find($this->focus);
                if ($extra !== null) {
                    $runs->prepend($extra);
                }
            }

            // The task link's trip first, when it is on this tab.
            if ($this->focus !== null) {
                $runs = $runs->sortBy(fn (LimoTripRun $r): int => $r->id === $this->focus ? 0 : 1)->values();
            }
        }

        return view('limousine::trip-photo-checks', [
            'runs' => $runs,
            'counts' => $counts,
            'drivers' => LimoDriver::query()->whereIn('id', $runs->pluck('driver_id'))->pluck('name', 'id'),
            'cars' => Vehicle::query()->whereIn('id', $runs->pluck('car_id')->filter())->get()->keyBy('id'),
            'previous' => $runs->mapWithKeys(static fn (LimoTripRun $r): array => [$r->id => TripPhotoReview::previousKm($r)]),
            'mayDecide' => $this->mayAccess(Permission::Write),
        ]);
    }
}
