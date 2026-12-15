    {{-- Settle all of one driver's cash: the decision is spelled out BEFORE it is made. --}}
    @if ($settleAll !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeSettleAll()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeSettleAll()" data-settle-all-dialog>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Settle all of :driver’s petty cash', ['driver' => $settleAll['name']]) }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ $settleAll['advances']->pluck('reference')->implode(' · ') }}</p>
                <p class="mt-3 text-sm text-chrome-700">
                    {{ __('Given :given · receipts :receipts.', ['given' => \App\Erp\Views\ValueFormat::money($settleAll['given']), 'receipts' => \App\Erp\Views\ValueFormat::money($settleAll['receipts'])]) }}
                </p>
                <p class="mt-2 text-sm font-medium {{ $settleAll['shortfall'] > 0 ? 'text-red-600' : ($settleAll['excess'] > 0 ? 'text-emerald-700' : 'text-chrome-700') }}">
                    @if ($settleAll['shortfall'] > 0)
                        {{ __(':amount short. It will not be deducted from :driver’s salary.', ['amount' => \App\Erp\Views\ValueFormat::money($settleAll['shortfall']), 'driver' => $settleAll['name']]) }}
                    @elseif ($settleAll['excess'] > 0)
                        {{ __(':amount will be paid back to :driver from the float.', ['amount' => \App\Erp\Views\ValueFormat::money($settleAll['excess']), 'driver' => $settleAll['name']]) }}
                    @else
                        {{ __('Receipts match the amount exactly — nothing to adjust.') }}
                    @endif
                </p>
                @if ($settleAll['waiting'] > 0)
                    <p class="mt-3 rounded-lg border border-red-300 px-3 py-2 text-xs font-semibold text-red-600" data-settle-waiting>{{ trans_choice('{1} :count bill of his is still waiting in Expenses and is NOT counted here. Close this and press "Add his bills" first.|[2,*] :count bills of his are still waiting in Expenses and are NOT counted here. Close this and press "Add his bills" first.', $settleAll['waiting'], ['count' => $settleAll['waiting']]) }}</p>
                @endif
                @if ($settleAll['unconfirmed'] > 0)
                    <p class="mt-2 text-xs text-amber-700">{{ trans_choice('{1} :count petty cash is not confirmed as handed over yet. It stays open.|[2,*] :count petty cash are not confirmed as handed over yet. They stay open.', $settleAll['unconfirmed'], ['count' => $settleAll['unconfirmed']]) }}</p>
                @endif
                <p class="mt-2 text-xs text-chrome-500">{{ __('Settling locks them and writes every receipt into the expense ledger. The short or over amount is one figure for all of them together.') }}</p>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeSettleAll" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveSettleAll" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-settle-all-save>{{ trans_choice('{1} Settle :count petty cash|[2,*] Settle all :count', $settleAll['advances']->count(), ['count' => $settleAll['advances']->count()]) }}</button>
                </div>
            </div>
        </div>
    @endif
