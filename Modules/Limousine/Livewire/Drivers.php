<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Erp\Settings\Setting;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Services\DriverPapers;

#[Layout('components.layouts.app')]
#[Title('Drivers')]
final class Drivers extends Component
{
    /** How long a new authorization letter is valid, in days. */
    public int $days = DriverPapers::DEFAULT_DAYS;

    /** The driver picked in "Issue to a driver". */
    public ?int $issueTo = null;

    /** What the last press did, shown in the panel. */
    public string $notice = '';

    public function mount(DriverPapers $papers): void
    {
        $this->days = $papers->days();
    }

    /** Give a driver a fresh letter: a new period he can download once. */
    public function issue(int $driverId, DriverPapers $papers): void
    {
        $user = $this->manager();
        $driver = LimoDriver::query()->findOrFail($driverId);
        $papers->issue((int) $driver->id, (string) $user->name);
        $this->issueTo = null;
        $this->notice = (string) __('New authorization ready for :name. He downloads it from his next trip link.', ['name' => $driver->name]);
    }

    public function saveDays(): void
    {
        $this->manager();
        $this->validate(['days' => ['required', 'integer', 'min:1', 'max:366']]);
        Setting::set(DriverPapers::DAYS_SETTING, $this->days);
        $this->notice = (string) __('Saved. New authorizations are valid for :days days.', ['days' => $this->days]);
    }

    public function render(DriverPapers $papers): View
    {
        $user = Auth::user();
        $ready = DriverPapers::ready();

        return view('limousine::drivers', [
            'canManage' => $user instanceof User && $user->canApproveMaintenance(),
            'board' => $ready ? $papers->board() : [],
            'papersReady' => $ready,
            'allDrivers' => $ready ? LimoDriver::query()->where('active', true)->orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    private function manager(): User
    {
        $user = Auth::user();
        app(AccessControl::class)->authorize($user, 'limousine.driver', Permission::Write);
        abort_unless($user instanceof User && $user->canApproveMaintenance(), 403);

        return $user;
    }
}
