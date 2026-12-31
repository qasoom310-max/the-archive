@php
    $m = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $holds = $account['holds'];
    $room = max(0.0, round($account['limit'] - max(0.0, $holds), 3));
    $menuItem = 'flex w-full items-center gap-2 px-3 py-2 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
    $kinds = [
        'opening' => [__('Opening balance'), 'border-amber-400 text-amber-600'],
        'given' => [__('Cash given'), 'border-emerald-400 text-emerald-600'],
        'bill' => [__('Bill'), 'border-chrome-300 text-chrome-600'],
        'returned' => [__('Cash returned'), 'border-sky-400 text-sky-600'],
        'written_off' => [__('Not collected'), 'border-red-400 text-red-600'],
    ];
    $withPaper = $waiting->filter(fn ($e) => $e->original_received_at !== null)->count();
    // The one next step: decide his waiting bills, else close what is open, else give cash.
    $next = $waiting->isNotEmpty() ? 'bills' : ($plan['items'] > 0 ? 'close' : 'give');
    // What he carried in from before his last closing, without an opening balance still open: that one is its own row.
    $carriedIn = round($plan['opening'] - $plan['opening_entry'], 3);
    // One opening balance per driver: the button is offered until it is entered.
    $offerOpening = $canOpening && $openingEntry === null;
    $dialogs = [
        'opening' => [__('Opening balance of :driver', ['driver' => $driver->name]), __('Save')],
        'give' => [__('Give cash to :driver', ['driver' => $driver->name]), __('Give cash')],
        'returned' => [__('Cash returned by :driver', ['driver' => $driver->name]), __('Save')],
        'written_off' => [__('Not collected from :driver', ['driver' => $driver->name]), __('Save')],
        'limit' => [__('How much :driver may hold', ['driver' => $driver->name]), __('Save')],
        'close' => [__('Close :driver’s petty cash', ['driver' => $driver->name]), __('Close')],
    ];
@endphp
<div class="mx-auto max-w-5xl p-4 sm:p-6" data-driver-account>
    <x-form-breadcrumb :parent="__('Petty Cash')" :parent-url="url('/app/limousine/petty_cash')" :current="$driver->name" />

    @if (session('toast'))
        <p class="mb-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-account-toast>{{ session('toast') }}</p>
    @endif
    @if ($notice !== '')
        <p class="mb-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-account-notice>{{ $notice }}</p>
    @endif

    {{-- 1. The one figure, and the buttons. --}}
    <div class="mb-4 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5" data-account-holds>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <div class="text-sm font-semibold text-chrome-500">{{ $driver->name }}</div>
                @if ($holds > 0.0005)
                    <div class="mt-1 text-3xl font-black text-chrome-900">{{ __('He holds :amount', ['amount' => $m($holds)]) }}</div>
                    <p class="mt-1 text-sm text-chrome-500">{{ __('Our cash with him that no bill covers yet.') }}</p>
                @elseif ($holds < -0.0005)
                    <div class="mt-1 text-3xl font-black text-red-600">{{ __('We owe him :amount', ['amount' => $m(-$holds)]) }}</div>
                    <p class="mt-1 text-sm text-chrome-500">{{ __('His bills are more than the cash he was given. It is not paid out: it comes off the next cash he is given.') }}</p>
                @else
                    <div class="mt-1 text-3xl font-black text-emerald-600">{{ __('Clear: nothing either way') }}</div>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if ($canGive)
                    <button type="button" wire:click="open('give')" class="{{ $next === 'give' ? 'o-btn-primary' : 'o-btn-ghost' }} text-sm" data-give-cash>{{ __('Give cash') }}</button>
                @endif
                {{-- Beside "Give cash" until his first closing; after that it waits under the three dots. --}}
                @if ($offerOpening && ! $lastClosingId)
                    <button type="button" wire:click="open('opening')" class="o-btn-ghost text-sm" data-opening-balance>{{ __('Opening balance') }}</button>
                @endif
                @if ($canBills && $plan['items'] > 0)
                    <button type="button" wire:click="open('close')" class="{{ $next === 'close' ? 'o-btn-primary' : 'o-btn-ghost' }} text-sm" data-close-account>{{ __('Close') }}</button>
                @endif
                @if ($canBills || $canGive || $isOwner || $offerOpening)
                    <x-dots-menu>
                        @if ($offerOpening && $lastClosingId)
                            <button type="button" @click="open = false" wire:click="open('opening')" class="{{ $menuItem }}" data-opening-balance>{{ __('Opening balance: from before we started here') }}</button>
                        @endif
                        @if ($canBills && $holds > 0.0005)
                            <button type="button" @click="open = false" wire:click="open('returned')" class="{{ $menuItem }}" data-cash-returned>{{ __('Cash returned: he handed cash back') }}</button>
                        @endif
                        @if ($canGive)
                            <button type="button" @click="open = false" wire:click="open('limit')" class="{{ $menuItem }}" data-change-limit>{{ __('Change his limit') }}</button>
                        @endif
                        @if ($isOwner && $holds > 0.0005)
                            <button type="button" @click="open = false" wire:click="open('written_off')" class="{{ $menuItem }} text-red-600" data-not-collected>{{ __('Not collected (owner)') }}</button>
                        @endif
                        <a href="{{ url('/app/limousine/petty_cash') }}?tab=driver&driver={{ $driver->id }}&smonth=all" wire:navigate @click="open = false" class="{{ $menuItem }}">{{ __('Statement by month, Excel and PDF') }}</a>
                    </x-dots-menu>
                @endif
            </div>
        </div>

        <div class="mt-4 grid grid-cols-2 gap-3 text-sm {{ $openingEntry ? 'sm:grid-cols-6' : 'sm:grid-cols-5' }}">
            @if ($openingEntry)
                <div data-account-opening><div class="text-xs text-chrome-500">{{ __('Opening balance') }}</div><div class="font-bold {{ $account['opening'] < 0 ? 'text-red-600' : 'text-chrome-900' }}" dir="ltr">{{ $account['opening'] < 0 ? '−' : '+' }} {{ $m(abs($account['opening'])) }}</div><div class="text-[11px] text-chrome-500">{{ $account['opening'] < 0 ? __('We owed him') : __('He held our cash') }}</div></div>
            @endif
            <div><div class="text-xs text-chrome-500">{{ __('Cash given') }}</div><div class="font-bold text-chrome-900">{{ $m($account['given']) }}</div></div>
            <div><div class="text-xs text-chrome-500">{{ __('His bills') }}</div><div class="font-bold text-chrome-900">{{ $m($account['bills']) }}</div></div>
            <div><div class="text-xs text-chrome-500">{{ __('Cash returned') }}</div><div class="font-bold text-chrome-900">{{ $m($account['returned']) }}</div></div>
            <div><div class="text-xs text-chrome-500">{{ __('Not collected') }}</div><div class="font-bold text-chrome-900">{{ $m($account['written_off']) }}</div></div>
            <div data-account-limit><div class="text-xs text-chrome-500">{{ __('May hold') }}</div><div class="font-bold text-chrome-900">{{ $m($account['limit']) }}</div><div class="text-[11px] text-chrome-500">{{ __('Can be given :amount more', ['amount' => $m($room)]) }}</div></div>
        </div>

        @if ($account['old_short'] > 0.0005 || $account['old_over'] > 0.0005)
            <p class="mt-3 rounded-lg border border-amber-400 px-3 py-2 text-xs text-amber-600" data-account-old>{{ __('Before this page his petty cash was settled one by one: :short was recorded as short and :over as over. Neither was paid or taken. The figure above counts all his cash against all his bills, so both are already inside it.', ['short' => $m($account['old_short']), 'over' => $m($account['old_over'])]) }}</p>
        @endif
    </div>

    {{-- 1b. Bills on his cash twice: the same paper entered on two different days. --}}
    @if ($doubles !== [])
        @php
            $sureDoubles = count(array_filter($doubles, static fn (array $p): bool => $p['kind'] === 'sure' && $p['blocked'] === null));
            $doubleSum = (float) array_sum(array_map(static fn (array $p): float => $p['extra']['amount'], $doubles));
            $day = static fn (string $ymd): string => $ymd !== '' ? \Illuminate\Support\Carbon::parse($ymd)->isoFormat('DD-MMM-YYYY') : '';
            $pill = 'whitespace-nowrap rounded border px-1.5 py-0.5 text-[11px] font-semibold';
        @endphp
        <div class="mb-4 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-red-400/70" data-account-doubles>
            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-chrome-100 px-5 py-3">
                <div class="min-w-0 flex-1 basis-72">
                    <div class="text-sm font-semibold text-red-600">{{ trans_choice('{1} :count bill looks entered twice|[2,*] :count bills look entered twice', count($doubles), ['count' => count($doubles)]) }} · {{ $m($doubleSum) }}</div>
                    <p class="text-xs text-chrome-500">{{ __('The same paper was entered on two different days, so it comes off what he holds twice. The first entry stays. Compare the two, then delete the second: it goes from his cash and from Expenses.') }}</p>
                </div>
                @if ($canDeleteBill && $sureDoubles > 1)
                    <button type="button" wire:click="deleteAllDoubles" wire:loading.attr="disabled" wire:confirm="{{ __('Delete all :count second entries marked "Entered twice"? They go from his cash AND from Expenses. This cannot be undone.', ['count' => $sureDoubles]) }}" class="o-btn-primary shrink-0 text-xs" data-delete-all-doubles>{{ __('Delete all :count marked "Entered twice"', ['count' => $sureDoubles]) }}</button>
                @endif
            </div>
            <ul class="max-h-[34rem] divide-y divide-chrome-50 overflow-auto">
                @foreach ($doubles as $p)
                    @php
                        $sure = $p['kind'] === 'sure';
                        $offCash = $p['why'] === 'off_cash';
                    @endphp
                    <li wire:key="double-{{ $p['extra']['line_id'] }}" class="flex flex-col gap-2 px-5 py-3 sm:flex-row sm:items-center sm:gap-4" data-double="{{ $p['extra']['line_id'] }}" data-double-kind="{{ $p['kind'] }}">
                        <div class="min-w-0 flex-1 space-y-1 text-sm">
                            @foreach ([[$p['keep'], __('First entry'), 'border-emerald-400 text-emerald-600'], [$p['extra'], __('Second entry'), 'border-red-400 text-red-600']] as [$b, $label, $tone])
                                <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                                    <span class="{{ $pill }} {{ $tone }}">{{ $label }}</span>
                                    <a href="{{ url('/app/limousine/expense/' . $b['expense_id']) }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $b['reference'] }}</a>
                                    <span class="font-semibold text-chrome-900">{{ $m($b['amount']) }}</span>
                                    <span class="text-chrome-600">{{ __('bill of') }} <bdi class="whitespace-nowrap">{{ $day($b['date']) }}</bdi> · {{ $b['payee'] }}</span>
                                    <span class="text-xs text-chrome-500">{{ __('entered') }} <bdi class="whitespace-nowrap">{{ $day($b['day']) }}</bdi></span>
                                </div>
                            @endforeach
                            <div class="text-xs {{ $sure ? 'font-semibold text-red-600' : 'text-amber-600' }}">{{ $sure ? __('Entered twice.') : __('Maybe entered twice: compare the two first.') }} <span class="font-normal text-chrome-500">{{ \Modules\Limousine\Services\PettyDoubleBills::reason($p['why']) }}</span></div>
                        </div>
                        <div class="flex shrink-0 items-center gap-2 self-end sm:self-auto">
                            @if ($p['blocked'] !== null)
                                <span class="text-xs text-chrome-500" data-double-blocked>{{ \Modules\Limousine\Services\PettyDoubleBills::blockedReason($p['blocked']) }}</span>
                            @elseif ($offCash)
                                <span class="max-w-56 text-xs text-chrome-500" data-double-off-cash>{{ __('Open both and decide which one stays.') }}</span>
                            @elseif ($canDeleteBill)
                                <button type="button" wire:click="deleteDouble({{ $p['extra']['line_id'] }})" wire:loading.attr="disabled" wire:confirm="{{ __('Delete the second entry :ref? It goes from his cash AND from Expenses. This cannot be undone.', ['ref' => $p['extra']['reference']]) }}" class="{{ $sure ? 'o-btn-primary' : 'o-btn-ghost' }} text-xs" data-delete-double>{{ __('Delete the second entry') }}</button>
                            @endif
                            @if ($canRemoveBill)
                                <x-dots-menu>
                                    <button type="button" @click="open = false" wire:click="notDouble({{ $p['extra']['line_id'] }})" class="{{ $menuItem }}" data-not-double>{{ __('They are two different bills') }}</button>
                                </x-dots-menu>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- 2. Bills in Expenses nobody decided yet. --}}
    @if ($waiting->isNotEmpty())
        <div class="mb-4 overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-account-waiting>
            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-chrome-100 px-5 py-3">
                <div class="min-w-0 flex-1 basis-72">
                    <div class="text-sm font-semibold text-chrome-800">{{ trans_choice('{1} :count bill to decide|[2,*] :count bills to decide', $waiting->count(), ['count' => $waiting->count()]) }} · {{ $m((float) $waiting->sum('amount')) }}</div>
                    <p class="text-xs text-chrome-500">{{ __('These bills are in Expenses under his name. Say for each one: was it paid from the cash we gave him, or did the office pay it? A bill counts only when the office holds its original paper.') }}</p>
                </div>
                @if ($canBills && $withPaper > 1)
                    <button type="button" wire:click="addAllBills" wire:loading.attr="disabled" wire:confirm="{{ __('All :count bills with their paper were paid from the cash we gave him?', ['count' => $withPaper]) }}" class="o-btn-primary shrink-0 text-xs" data-add-all-bills>{{ __('All :count with paper: paid from the cash we gave him', ['count' => $withPaper]) }}</button>
                @endif
            </div>
            <table class="w-full min-w-[640px] text-sm">
                <tbody class="divide-y divide-chrome-50">
                    @foreach ($waiting as $e)
                        @php $paper = $e->original_received_at !== null; @endphp
                        <tr wire:key="wait-{{ $e->id }}" data-waiting-bill="{{ $e->id }}">
                            <td class="whitespace-nowrap px-5 py-2.5 text-chrome-600">{{ $e->date?->isoFormat('DD-MMM-YYYY') }}</td>
                            <td class="px-3 py-2.5"><a href="{{ url('/app/limousine/expense/' . $e->id) }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $e->reference }}</a> <span class="text-chrome-600">{{ $e->payee }}</span></td>
                            <td class="px-3 py-2.5 text-xs font-semibold {{ $paper ? 'text-emerald-600' : 'text-amber-600' }}">{{ $paper ? __('Paper received') : __('Paper not received') }}</td>
                            <td class="px-3 py-2.5 text-end font-semibold text-chrome-900">{{ $m((float) $e->amount) }}</td>
                            <td class="px-5 py-2.5 text-end">
                                @if ($canBills)
                                    <div class="flex items-center justify-end gap-2">
                                        @if ($paper)
                                            <button type="button" wire:click="countBill({{ $e->id }}, false)" wire:loading.attr="disabled" class="o-btn-primary text-xs" data-count-bill>{{ __('Paid from the cash we gave him') }}</button>
                                        @else
                                            <button type="button" wire:click="countBill({{ $e->id }}, true)" wire:loading.attr="disabled" wire:confirm="{{ __('You hold the original paper of this bill in your hand? It is recorded under your name.') }}" class="o-btn-primary text-xs" data-count-bill-paper>{{ __('I hold the paper: paid from the cash we gave him') }}</button>
                                        @endif
                                        <x-dots-menu>
                                            <button type="button" @click="open = false" wire:click="excludeBill({{ $e->id }})" class="{{ $menuItem }}" data-exclude-bill>{{ __('Not from the cash we gave him (the office paid it)') }}</button>
                                        </x-dots-menu>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- 2b. Bills answered "not from the cash we gave him", and the way back from that answer. --}}
    @if ($marked->isNotEmpty())
        <div class="mb-4 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-account-marked>
            <div class="border-b border-chrome-100 px-5 py-3">
                <div class="text-sm font-semibold text-chrome-800">{{ trans_choice('{1} :count bill marked: not from the cash we gave him|[2,*] :count bills marked: not from the cash we gave him', $marked->count(), ['count' => $marked->count()]) }} · {{ $m((float) $marked->sum('amount')) }}</div>
                <p class="text-xs text-chrome-500">{{ __('The office paid these, so they do not come off what he holds. Marked by mistake? Press Put back: the bill returns to the bills to decide.') }}</p>
            </div>
            <div class="max-h-96 overflow-auto">
                <table class="w-full min-w-[640px] text-sm">
                    <tbody class="divide-y divide-chrome-50">
                        @foreach ($marked as $e)
                            @php
                                $by = (string) $e->getAttribute('petty_excluded_by');
                                $at = \Illuminate\Support\Carbon::parse((string) $e->getAttribute('petty_excluded_at'));
                            @endphp
                            <tr wire:key="marked-{{ $e->id }}" data-marked-bill="{{ $e->id }}">
                                <td class="whitespace-nowrap px-5 py-2.5 text-chrome-600">{{ $e->date?->isoFormat('DD-MMM-YYYY') }}</td>
                                <td class="px-3 py-2.5"><a href="{{ url('/app/limousine/expense/' . $e->id) }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $e->reference }}</a> <span class="text-chrome-600">{{ $e->payee }}</span></td>
                                <td class="px-3 py-2.5 text-xs text-chrome-500">{{ $by !== '' ? __('Marked by :name', ['name' => $by]) : __('Marked') }} · <bdi class="whitespace-nowrap">{{ $at->isoFormat('DD-MMM-YYYY') }}</bdi></td>
                                <td class="px-3 py-2.5 text-end font-semibold text-chrome-900">{{ $m((float) $e->amount) }}</td>
                                <td class="px-5 py-2.5 text-end">
                                    @if (in_array($e->id, $putBack, true))
                                        <button type="button" wire:click="putBackBill({{ $e->id }})" wire:loading.attr="disabled" class="o-btn-ghost text-xs" data-put-back>{{ __('Put back') }}</button>
                                    @elseif ($canBills)
                                        <span class="text-xs text-chrome-500" data-marked-not-yours>{{ $by !== '' ? __('Only :name or the owner can put it back', ['name' => $by]) : __('Only the owner can put it back') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- 3. Since his last closing: every cash and bill with what he holds after each. --}}
    <div class="mb-4 overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-account-open>
        <div class="border-b border-chrome-100 px-5 py-3 text-sm font-semibold text-chrome-800">{{ $lastClosingId ? __('Since his last closing') : __('His cash and bills') }}</div>
        <table class="w-full min-w-[640px] text-sm">
            <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                <tr>
                    <th class="px-5 py-2 text-start">{{ __('Date') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('Movement') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('Details') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('Given') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('Off his cash') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('He holds') }}</th>
                    <th class="px-5 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-chrome-50">
                @if (abs($carriedIn) > 0.0005)
                    <tr><td class="px-5 py-2 text-chrome-500" colspan="5">{{ __('Carried from before') }}</td><td class="px-3 py-2 text-end font-semibold {{ $carriedIn < 0 ? 'text-red-600' : 'text-chrome-900' }}">{{ $m($carriedIn) }}</td><td></td></tr>
                @endif
                @forelse ($open as $r)
                    <tr wire:key="open-{{ $r['kind'] }}-{{ $r['line_id'] ?? $r['move_id'] ?? $r['advance_id'] }}-{{ $loop->index }}" data-account-row="{{ $r['kind'] }}">
                        <td class="whitespace-nowrap px-5 py-2 text-chrome-600">{{ $r['date'] !== '' ? \Illuminate\Support\Carbon::parse($r['date'])->isoFormat('DD-MMM-YYYY') : '' }}</td>
                        <td class="px-3 py-2"><span class="whitespace-nowrap rounded border px-1.5 py-0.5 text-[11px] font-semibold {{ $kinds[$r['kind']][1] }}">{{ $kinds[$r['kind']][0] }}</span></td>
                        <td class="px-3 py-2 text-chrome-700">
                            @if ($r['kind'] === 'given')
                                <a href="{{ url('/app/limousine/petty_cash/' . $r['advance_id']) }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $r['reference'] }}</a> ·
                            @elseif ($r['expense_id'])
                                <a href="{{ url('/app/limousine/expense/' . $r['expense_id']) }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $r['reference'] }}</a> ·
                            @endif
                            {{ $r['detail'] }}
                        </td>
                        <td class="px-3 py-2 text-end text-emerald-600">{{ $r['in'] > 0 ? $m($r['in']) : '' }}</td>
                        <td class="px-3 py-2 text-end text-chrome-800">{{ $r['out'] > 0 ? $m($r['out']) : '' }}</td>
                        <td class="px-3 py-2 text-end font-semibold {{ $r['balance'] < 0 ? 'text-red-600' : 'text-chrome-900' }}">{{ $m($r['balance']) }}</td>
                        <td class="px-5 py-2 text-end">
                            {{-- Deleting a cash given and taking a bill off his cash: the
                                 owner and the accountant. Deleting the bill from Expenses:
                                 the owner, and for now the accountant. Cancelling an entry
                                 stays the owner's alone, except an opening balance:
                                 whoever may enter one may cancel it. --}}
                            @php
                                $rowDelete = $canDeleteCash && $r['kind'] === 'given' && $r['advance_id'];
                                $rowCancel = $r['move_id'] && ($r['kind'] === 'opening' ? $canOpening : $isOwner);
                            @endphp
                            @if ($rowDelete || ($canRemoveBill && $r['line_id']) || $rowCancel)
                                <x-dots-menu>
                                    @if ($rowDelete)
                                        <a href="{{ url('/app/limousine/petty_cash/' . $r['advance_id']) }}?delete=1" wire:navigate class="{{ $menuItem }} text-red-600" data-account-delete-cash>{{ __('Delete this cash given') }}</a>
                                    @elseif ($r['line_id'])
                                        <button type="button" @click="open = false" wire:click="removeBill({{ $r['line_id'] }}, false)" wire:confirm="{{ $r['expense_id'] ? __('Take this bill off his cash? The expense itself stays in Expenses.') : __('Remove this bill? It was typed here and is not in Expenses, so it is removed for good.') }}" class="{{ $menuItem }}" data-remove-bill>{{ __('Take it off his cash') }}</button>
                                        @if ($r['expense_id'] && $canDeleteBill)
                                            <button type="button" @click="open = false" wire:click="removeBill({{ $r['line_id'] }}, true)" wire:confirm="{{ __('Delete this bill? It comes off his cash AND is deleted from Expenses. This cannot be undone.') }}" class="{{ $menuItem }} text-red-600" data-delete-bill>{{ __('Delete the bill') }}</button>
                                        @endif
                                    @elseif ($rowCancel)
                                        <button type="button" @click="open = false" wire:click="voidMove({{ $r['move_id'] }})" wire:confirm="{{ __('Cancel this entry? It stays on record but no longer counts.') }}" class="{{ $menuItem }} text-red-600" data-void-move>{{ __('Cancel this entry') }}</button>
                                    @endif
                                </x-dots-menu>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-5 py-8 text-center text-sm text-chrome-400">{{ $lastClosingId ? __('Nothing since his last closing.') : __('No cash given to this driver yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- 4. His closings. --}}
    @if ($closings->isNotEmpty())
        <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-account-closings>
            <div class="border-b border-chrome-100 px-5 py-3 text-sm font-semibold text-chrome-800">{{ __('Closings') }}</div>
            <table class="w-full min-w-[640px] text-sm">
                <tbody class="divide-y divide-chrome-50">
                    @foreach ($closings as $c)
                        <tr wire:key="closing-{{ $c->id }}" class="{{ $c->reversed_at ? 'text-chrome-400 line-through' : '' }}" data-closing="{{ $c->id }}">
                            <td class="px-5 py-2.5 font-medium">{{ $c->number() }}</td>
                            <td class="px-3 py-2.5">{{ $c->closed_at?->isoFormat('DD-MMM-YYYY') }} · {{ $c->closed_by }}</td>
                            <td class="px-3 py-2.5 text-end">
                                @if ($c->carried > 0.0005) {{ __('He held :amount', ['amount' => $m($c->carried)]) }}
                                @elseif ($c->carried < -0.0005) {{ __('We owed him :amount', ['amount' => $m(-$c->carried)]) }}
                                @else {{ __('Clear') }} @endif
                            </td>
                            <td class="px-5 py-2.5 text-end">
                                @if (! $c->reversed_at)
                                    <div class="flex items-center justify-end gap-2">
                                        <a href="{{ url('/app/limousine/petty_cash/closing/' . $c->id) }}" target="_blank" rel="noopener" class="o-btn-ghost text-xs" data-closing-slip>{{ __('Slip') }}</a>
                                        @if ($isOwner && $c->id === $lastClosingId)
                                            <x-dots-menu>
                                                <button type="button" @click="open = false" wire:click="undoClosing({{ $c->id }})" wire:confirm="{{ __('Undo this closing? Its cash and bills open again.') }}" class="{{ $menuItem }} text-red-600" data-undo-closing>{{ __('Undo this closing') }}</button>
                                            </x-dots-menu>
                                        @endif
                                    </div>
                                @else
                                    <span class="text-xs no-underline">{{ __('Undone by :name', ['name' => $c->reversed_by]) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- One dialog for every action; what it will do is spelled out before it is done. --}}
    @if ($dialog !== '' && isset($dialogs[$dialog]))
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeDialog()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeDialog()" data-account-dialog="{{ $dialog }}">
                <h2 class="text-sm font-semibold text-chrome-800">{{ $dialogs[$dialog][0] }}</h2>

                @if ($dialog === 'opening')
                    <p class="mt-1 text-xs text-chrome-500">{{ __('What stood between you and him on the day before we started using this system. Take it from your old record. It changes what he holds. It does not take money from the office cash.') }}</p>
                    <div class="mt-3 grid grid-cols-2 gap-2" data-opening-way>
                        {{-- Plus or minus, said both ways: the sign and the words. --}}
                        @foreach (['held' => ['+', __('He held our cash')], 'owed' => ['−', __('We owed him')]] as $value => [$sign, $label])
                            <label class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm font-medium {{ $way === $value ? 'border-primary-500 text-chrome-900' : 'border-chrome-200 text-chrome-600' }}">
                                <input type="radio" wire:model.live="way" value="{{ $value }}" class="text-primary-500" data-opening-way-{{ $value }}>
                                <span class="text-base font-black" dir="ltr" data-opening-sign>{{ $sign }}</span>
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-2 text-xs text-chrome-500" data-opening-effect>{{ $way === 'held' ? __('It is added to what he holds.') : __('It comes off what he holds.') }}</p>
                @elseif ($dialog === 'give')
                    <p class="mt-1 text-xs text-chrome-500">{{ __('Office cash: :cash. He can be given up to :room.', ['cash' => $m($officeCash), 'room' => $m(min($room, max(0.0, $officeCash)))]) }}</p>
                    @if ($holds < -0.0005)
                        <p class="mt-2 rounded-lg border border-amber-400 px-3 py-2 text-xs text-amber-600">{{ __('We owe him :amount. It comes off this cash: after giving, his account shows the rest.', ['amount' => $m(-$holds)]) }}</p>
                    @endif
                @elseif ($dialog === 'returned')
                    <p class="mt-1 text-xs text-chrome-500">{{ __('Count the cash he hands you. It goes into the office cash. He holds :amount now.', ['amount' => $m(max(0.0, $holds))]) }}</p>
                @elseif ($dialog === 'written_off')
                    <p class="mt-1 text-xs text-chrome-500">{{ __('This amount comes off what he holds and is never collected. It is not deducted from his salary. He holds :amount now.', ['amount' => $m(max(0.0, $holds))]) }}</p>
                @elseif ($dialog === 'limit')
                    <p class="mt-1 text-xs text-chrome-500">{{ __('The most company cash he may hold at one time. He cannot be given more than this.') }}</p>
                @elseif ($dialog === 'close')
                    <dl class="mt-3 divide-y divide-chrome-100 text-sm" data-closing-plan>
                        <div class="flex justify-between py-1.5"><dt class="text-chrome-600">{{ __('Carried from before') }}</dt><dd class="font-medium text-chrome-900">{{ $m($carriedIn) }}</dd></div>
                        @if (abs($plan['opening_entry']) > 0.0005)<div class="flex justify-between py-1.5" data-closing-opening><dt class="text-chrome-600">{{ __('Opening balance') }}</dt><dd class="font-medium text-chrome-900">{{ $plan['opening_entry'] < 0 ? '−' : '+' }} {{ $m(abs($plan['opening_entry'])) }}</dd></div>@endif
                        <div class="flex justify-between py-1.5"><dt class="text-chrome-600">{{ __('Cash given') }}</dt><dd class="font-medium text-chrome-900">+ {{ $m($plan['given']) }}</dd></div>
                        <div class="flex justify-between py-1.5"><dt class="text-chrome-600">{{ __('His bills') }}</dt><dd class="font-medium text-chrome-900">− {{ $m($plan['bills']) }}</dd></div>
                        @if ($plan['returned'] > 0.0005)<div class="flex justify-between py-1.5"><dt class="text-chrome-600">{{ __('Cash returned') }}</dt><dd class="font-medium text-chrome-900">− {{ $m($plan['returned']) }}</dd></div>@endif
                        @if ($plan['written_off'] > 0.0005)<div class="flex justify-between py-1.5"><dt class="text-chrome-600">{{ __('Not collected') }}</dt><dd class="font-medium text-chrome-900">− {{ $m($plan['written_off']) }}</dd></div>@endif
                        <div class="flex justify-between py-2 text-base font-bold {{ $plan['carried'] < -0.0005 ? 'text-red-600' : 'text-chrome-900' }}">
                            <dt>{{ $plan['carried'] > 0.0005 ? __('He holds, carried forward') : ($plan['carried'] < -0.0005 ? __('We owe him, carried forward') : __('Clear')) }}</dt>
                            <dd>{{ $m(abs($plan['carried'])) }}</dd>
                        </div>
                    </dl>
                    @if ($plan['carried'] > 0.0005)
                        <p class="mt-2 text-xs text-chrome-500">{{ __('If he is handing cash back now, record it first with "Cash returned", then close.') }}</p>
                    @elseif ($plan['carried'] < -0.0005)
                        <p class="mt-2 text-xs text-chrome-500">{{ __('Nothing is paid out. It comes off the next cash he is given.') }}</p>
                    @endif
                    @if ($waiting->isNotEmpty())
                        <p class="mt-2 rounded-lg border border-amber-400 px-3 py-2 text-xs font-semibold text-amber-600" data-close-waiting>{{ trans_choice('{1} :count bill is still not decided. It is left out of this closing and waits for the next one.|[2,*] :count bills are still not decided. They are left out of this closing and wait for the next one.', $waiting->count(), ['count' => $waiting->count()]) }}</p>
                    @endif
                    <p class="mt-2 text-xs text-chrome-500">{{ __('Closing locks every cash and bill up to now. Only the owner can undo it.') }}</p>
                @endif

                <div class="mt-4 space-y-4">
                    @if ($dialog !== 'close')
                        <div class="grid grid-cols-2 gap-4">
                            <div class="{{ $dialog === 'limit' ? 'col-span-2' : '' }}">
                                <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }}</label>
                                <input type="number" step="0.001" min="0" wire:model="amount" class="o-input w-full" data-dialog-amount>
                            </div>
                            @if ($dialog !== 'limit')
                                <div>
                                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Date') }}</label>
                                    <x-date-field wire:model="date" class="o-input w-full" />
                                </div>
                            @endif
                        </div>
                        @error('amount') <p class="-mt-2 text-xs font-medium text-red-600" data-dialog-error>{{ $message }}</p> @enderror
                    @endif
                    @if ($dialog !== 'limit')
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ $dialog === 'written_off' ? __('Reason') : __('Note') }} @if ($dialog === 'written_off')<span class="text-red-500">*</span>@endif</label>
                            <input type="text" wire:model="notes" class="o-input w-full">
                            @error('notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </div>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeDialog" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                    <button type="button" wire:click="save" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-dialog-save>{{ $dialogs[$dialog][1] }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
