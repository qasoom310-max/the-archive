<?php

declare(strict_types=1);

namespace App\Livewire\Pages;

use App\Erp\Rules\CompanyRules;
use App\Erp\Team\TeamAccess;
use App\Models\RuleAcceptance;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * "Wanaan rules" (/rules): the company rules for everyone signed in, with an
 * "I have read and agree" button that records who agreed to which version.
 * The owner also sees who has agreed to the current version and who has not.
 */
#[Layout('components.layouts.app')]
#[Title('Wanaan rules')]
final class CompanyRulesPage extends Component
{
    public bool $confirmRead = false;

    public function accept(): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $this->validate(['confirmRead' => ['accepted']], [
            'confirmRead.accepted' => __('Tick the box to confirm you have read every section.'),
        ]);

        // firstOrCreate falls back to createOrFirst, so a double click racing
        // the unique key keeps the first row. Any other database error is
        // left to surface: "Saved." must never show when nothing was written.
        RuleAcceptance::query()->firstOrCreate(
            ['user_id' => $user->id, 'version' => CompanyRules::VERSION],
            [
                'accepted_at' => Carbon::now(),
                'ip_address' => request()->ip(),
                'user_agent' => Str::limit((string) request()->userAgent(), 250, ''),
            ],
        );

        $this->confirmRead = false;
        $this->dispatch('record-saved');
    }

    public function render(): View
    {
        $user = Auth::user();
        $me = $user instanceof User ? $user : null;

        $mine = $me === null ? null : RuleAcceptance::query()
            ->where('user_id', $me->id)
            ->where('version', CompanyRules::VERSION)
            ->first();

        $isOwner = TeamAccess::isOwner($me);
        $roster = [];
        if ($isOwner) {
            $accepted = RuleAcceptance::query()
                ->where('version', CompanyRules::VERSION)
                ->pluck('accepted_at', 'user_id');

            $roster = User::query()->orderBy('name')->get()
                ->reject(static fn (User $u): bool => $u->isPaused())
                ->map(static fn (User $u): array => [
                    'name' => (string) $u->name,
                    'accepted_at' => $accepted[$u->id] ?? null,
                ])
                ->sortBy(static fn (array $row): int => $row['accepted_at'] === null ? 0 : 1)
                ->values()
                ->all();
        }

        return view('livewire.pages.company-rules', [
            'version' => CompanyRules::VERSION,
            'sections' => CompanyRules::sections(),
            'fines' => CompanyRules::vehicleFines(),
            'rates' => CompanyRules::lossOfUseRates(),
            'mine' => $mine,
            'isOwner' => $isOwner,
            'roster' => $roster,
        ]);
    }
}
