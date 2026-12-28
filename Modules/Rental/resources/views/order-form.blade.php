@php use App\Erp\Views\ValueFormat; @endphp
@php use Modules\Rental\Models\RentalOrder; @endphp
@php $lbl = 'mb-1.5 block text-xs font-medium uppercase tracking-wide text-chrome-500'; @endphp
<div class="mx-auto max-w-6xl p-4 sm:p-6">
    {{-- Breadcrumb + title --}}
    <div class="mb-5">
        <div class="flex items-center gap-2 text-sm text-chrome-400">
            <a href="{{ url('/app/rental/order') }}" wire:navigate class="hover:text-primary-700">{{ __('Orders') }}</a>
            <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>
            <span class="font-medium text-chrome-600">{{ $isEditing ? ($reference ?: __('Order')) : __('New order') }}</span>
        </div>
        <h1 class="mt-1 flex flex-wrap items-center gap-2 text-xl font-bold text-chrome-900">
            {{ $isEditing ? __('Rental order') : __('New rental order') }}
            @if ($fromWebsite)
                <span class="rounded bg-violet-100 px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-violet-700" data-from-website>{{ __('Booked on the website') }}</span>
            @endif
        </h1>
    </div>

    @php
        $stateBadge = [
            'draft' => 'bg-chrome-200 text-chrome-700',
            'active' => 'bg-sky-100 text-sky-700',
            'closed' => 'bg-emerald-100 text-emerald-700',
            'cancelled' => 'bg-red-100 text-red-700',
        ][$state] ?? 'bg-chrome-200 text-chrome-700';
    @endphp

    {{-- Status / actions panel (existing orders only) --}}
    @if ($isEditing)
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
            <div class="flex flex-wrap items-center gap-2.5">
                <span class="text-sm font-semibold text-chrome-800">{{ $reference }}</span>
                <span class="rounded-full px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide {{ $stateBadge }}">{{ $state === 'draft' ? __('Reservation') : __(ucfirst($state)) }}</span>
                @if ($savedOrder?->createdBy)
                    <span class="text-[11px] text-chrome-400">{{ __('Created by') }} {{ $savedOrder->createdBy->name }} · {{ $savedOrder->created_at?->format('Y-m-d') }}</span>
                @endif
                @php
                    // Paid+confirmed → green; paid-but-unconfirmed / partial / unpaid → amber.
                    $confirmed = $payment_status === 'paid' && $payment_confirmed;
                    $payBadge = $confirmed ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700';
                    $payLabel = match (true) {
                        $confirmed => __('Paid'),
                        $payment_status === 'paid' => __('Paid · unconfirmed'),
                        $payment_status === 'partial' => __('Partial'),
                        default => __('Unpaid'),
                    };
                @endphp
                <span class="rounded-full px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide {{ $payBadge }}">{{ $payLabel }}</span>
                @if ($confirmed && $savedOrder?->confirmedBy)
                    <span class="text-[11px] text-chrome-400">{{ __('by') }} {{ $savedOrder->confirmedBy->name }} · {{ $savedOrder->confirmed_at?->format('Y-m-d H:i') }}</span>
                @elseif ($payment_status === 'paid' && ! $payment_confirmed)
                    <span class="text-[11px] text-amber-600">{{ __('Awaiting accountant confirmation') }}</span>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if ($state === 'draft')
                    <button wire:click="startRental" class="o-btn-primary text-sm">{{ __('Start rental') }}</button>
                @elseif ($state === 'active')
                    <button wire:click="closeRental" class="o-btn-primary text-sm">{{ __('Close rental') }}</button>
                @endif

                {{-- Swap the car mid-rental (only while it's actually out). --}}
                @if ($savedOrder && $state === 'active' && $savedOrder->started_at && ! $savedOrder->returned_at)
                    <a href="{{ url('/app/rental/replacement/new?order=' . $id) }}" wire:navigate class="o-btn-ghost text-sm">{{ __('Replace car') }}</a>
                @endif

                {{-- Traffic-fines check during the deposit hold (after return). --}}
                @if ($savedOrder && $savedOrder->returned_at && $savedOrder->depositPending())
                    <button wire:click="openFines" class="o-btn-ghost text-sm">
                        {{ __('Traffic fines') }}
                        @if ($savedOrder->finesCheckPending())
                            <span class="ms-1 inline-block size-2 rounded-full bg-amber-500" title="{{ __('Not checked yet') }}"></span>
                        @endif
                    </button>
                @endif

                @if ($state !== 'cancelled')
                    <button wire:click="createInvoice" class="o-btn-ghost text-sm">{{ __('Create invoice') }}</button>
                @elseif (app(\App\Erp\Mail\CustomerMailer::class)->enabled())
                    <button wire:click="emailCancellation"
                        wire:confirm="{{ __('Send the customer a cancellation email for this order?') }}"
                        data-email-cancellation class="o-btn-ghost text-sm">{{ __('Email cancellation') }}</button>
                @endif

                <a href="{{ url('/app/rental/order/' . $id . '/agreement') }}" target="_blank" rel="noopener" class="o-btn-ghost text-sm">{{ __('Print agreement') }}</a>
                @if ($savedOrder?->agreement_emailed_at)
                    <span class="inline-flex items-center gap-1 text-sm text-emerald-600">
                        <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-7.5 7.5a1 1 0 0 1-1.4 0l-3.5-3.5a1 1 0 1 1 1.4-1.4l2.8 2.79 6.8-6.79a1 1 0 0 1 1.4 0Z" clip-rule="evenodd"/></svg>
                        {{ __('Agreement sent') }} · {{ $savedOrder->agreement_emailed_at->format('Y-m-d H:i') }}
                    </span>
                @else
                    <button wire:click="emailAgreement" wire:confirm="{{ __('Email the agreement PDF to the customer? (sends once)') }}" class="o-btn-ghost text-sm">{{ __('Email agreement') }}</button>
                @endif
                <a href="{{ url('/app/rental/order/' . $id . '/agreement/pdf') }}" target="_blank" rel="noopener" class="text-sm font-medium text-chrome-500 hover:underline">{{ __('PDF') }}</a>

                {{-- Payment confirmation — accountant / super-admin only. --}}
                @if ($canConfirmPayment)
                    @if ($payment_status === 'paid' && ! $payment_confirmed)
                        <button wire:click="confirmPayment" class="o-btn-primary text-sm">{{ __('Confirm payment') }}</button>
                    @elseif ($payment_confirmed)
                        <button wire:click="unconfirmPayment" class="text-sm font-medium text-chrome-500 hover:underline">{{ __('Unconfirm') }}</button>
                    @endif
                @endif

                @if (in_array($state, ['draft', 'active'], true))
                    <button wire:click="cancelOrder"
                        wire:confirm="{{ app(\App\Erp\Mail\CustomerMailer::class)->enabled() ? __('Cancel this order? If the customer has an email address, they will be told by email.') : __('Cancel this order?') }}"
                        class="text-sm font-medium text-red-600 hover:underline">{{ __('Cancel order') }}</button>
                @endif
            </div>
        </div>
    @endif

    {{-- Handover / Return inspection summary (saved orders) --}}
    @if ($savedOrder && ($savedOrder->started_at || $savedOrder->returned_at))
        <div class="mb-5 grid grid-cols-1 gap-4 sm:grid-cols-2">
            @if ($savedOrder->started_at)
                <div class="rounded-2xl bg-white p-4 text-sm shadow-sm ring-1 ring-chrome-900/5">
                    <h3 class="mb-2 font-semibold text-chrome-800">{{ __('Handover') }} <span class="text-xs font-normal text-chrome-400">{{ $savedOrder->started_at->format('Y-m-d H:i') }}</span></h3>
                    <dl class="space-y-1 text-chrome-600">
                        <div class="flex justify-between"><dt>{{ __('KM') }}</dt><dd class="font-medium text-chrome-800">{{ $savedOrder->handover_km !== null ? number_format((float) $savedOrder->handover_km) : '—' }}</dd></div>
                        <div class="flex justify-between"><dt>{{ __('Fuel') }}</dt><dd class="font-medium text-chrome-800">{{ RentalOrder::fuelLabel($savedOrder->handover_fuel) }}</dd></div>
                        @if ($savedOrder->handover_notes)<div><dt class="text-chrome-400">{{ __('Condition') }}</dt><dd class="text-chrome-700">{{ $savedOrder->handover_notes }}</dd></div>@endif
                        @if ($savedOrder->handover_video_url)<a href="{{ $savedOrder->handover_video_url }}" target="_blank" rel="noopener" class="inline-block text-primary-700 hover:underline">{{ __('View video') }} ↗</a>@endif
                    </dl>
                </div>
            @endif
            @if ($savedOrder->returned_at)
                <div class="rounded-2xl bg-white p-4 text-sm shadow-sm ring-1 ring-chrome-900/5">
                    <div class="mb-2 flex items-center justify-between gap-2">
                        <h3 class="font-semibold text-chrome-800">{{ __('Return') }} <span class="text-xs font-normal text-chrome-400">{{ $savedOrder->returned_at->format('Y-m-d H:i') }}</span></h3>
                        {{-- A closed order's return figures are fixed for everyone
                             but the owner, who can put a typing slip right. --}}
                        @if ($isSuperAdmin && $savedOrder->state === RentalOrder::STATE_CLOSED)
                            <button type="button" wire:click="openReturnCorrection" data-correct-return
                                class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold text-primary-800 ring-1 ring-primary-300 hover:bg-primary-50">
                                <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="m5.433 13.917 1.262-3.155A4 4 0 0 1 7.58 9.42l6.92-6.918a2.121 2.121 0 0 1 3 3l-6.92 6.918c-.383.383-.84.685-1.343.886l-3.154 1.262a.5.5 0 0 1-.65-.65Z"/><path d="M3.5 5.75c0-.69.56-1.25 1.25-1.25H10A.75.75 0 0 0 10 3H4.75A2.75 2.75 0 0 0 2 5.75v9.5A2.75 2.75 0 0 0 4.75 18h9.5A2.75 2.75 0 0 0 17 15.25V10a.75.75 0 0 0-1.5 0v5.25c0 .69-.56 1.25-1.25 1.25h-9.5c-.69 0-1.25-.56-1.25-1.25v-9.5Z"/></svg>
                                {{ __('Correct figures') }}
                            </button>
                        @endif
                    </div>
                    <dl class="space-y-1 text-chrome-600">
                        <div class="flex justify-between"><dt>{{ __('KM') }}</dt><dd class="font-medium text-chrome-800">{{ $savedOrder->return_km !== null ? number_format((float) $savedOrder->return_km) : '—' }}</dd></div>
                        <div class="flex justify-between"><dt>{{ __('Fuel') }}</dt><dd class="font-medium text-chrome-800">{{ RentalOrder::fuelLabel($savedOrder->return_fuel) }}</dd></div>
                        @if ($savedOrder->fuelChargeTotal() > 0)
                            <div class="flex justify-between"><dt>{{ __('Fuel charge') }}</dt><dd class="font-medium text-amber-700">{{ ValueFormat::money($savedOrder->fuelChargeTotal()) }}</dd></div>
                        @endif
                        @if ($savedOrder->extra_charge > 0)
                            <div class="flex justify-between"><dt>{{ __('Extra charge') }}{{ $savedOrder->extra_charge_note ? ' · ' . $savedOrder->extra_charge_note : '' }}</dt><dd class="font-medium text-amber-700">{{ ValueFormat::money($savedOrder->extra_charge) }}</dd></div>
                        @endif
                        <div class="flex justify-between"><dt>{{ __('Damage') }}</dt><dd class="font-medium {{ $savedOrder->has_damage ? 'text-red-600' : 'text-emerald-600' }}">{{ $savedOrder->has_damage ? __('Yes') : __('No') }}</dd></div>
                        @if ($savedOrder->damage_notes)<div><dt class="text-chrome-400">{{ __('Damage notes') }}</dt><dd class="text-chrome-700">{{ $savedOrder->damage_notes }}</dd></div>@endif
                        @if ($savedOrder->damage_video_url)<a href="{{ $savedOrder->damage_video_url }}" target="_blank" rel="noopener" class="inline-block text-primary-700 hover:underline">{{ __('View damage video') }} ↗</a>@endif
                        @if ($savedOrder->return_video_url)<a href="{{ $savedOrder->return_video_url }}" target="_blank" rel="noopener" class="inline-block text-primary-700 hover:underline">{{ __('View return video') }} ↗</a>@endif
                    </dl>
                </div>
            @endif
        </div>
    @endif

    {{-- Security deposit — held after return, then settled by an accountant. --}}
    @if ($savedOrder && $savedOrder->deposit > 0)
        @php
            $depBadge = [
                'held' => 'bg-amber-100 text-amber-700',
                'refunded' => 'bg-emerald-100 text-emerald-700',
                'partial' => 'bg-amber-100 text-amber-700',
                'forfeited' => 'bg-red-100 text-red-700',
            ][$savedOrder->deposit_status] ?? 'bg-chrome-200 text-chrome-700';
            $depLabel = [
                'held' => __('Held'),
                'refunded' => __('Refunded'),
                'partial' => __('Partially refunded'),
                'forfeited' => __('Non-refundable'),
            ][$savedOrder->deposit_status] ?? __('Held');
            // Still held but not (all) handed over yet: say so, instead of "Held".
            $depOutstanding = $savedOrder->depositOutstanding();
            $depReceived = $savedOrder->depositReceivedAmount();
            if ($savedOrder->deposit_status === 'held' && $depOutstanding > 0.0005) {
                $depBadge = 'bg-red-100 text-red-700';
                $depLabel = $depReceived > 0 ? __('Part received') : __('Not received');
            }
            $depMethodLabel = $savedOrder->deposit_received_method
                ? (collect($depositMethods)->firstWhere('value', $savedOrder->deposit_received_method)['label'] ?? ucfirst((string) $savedOrder->deposit_received_method))
                : null;
        @endphp
        <div class="mb-5 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5" data-deposit-box>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2.5">
                    <h3 class="text-sm font-semibold text-chrome-800">{{ __('Security deposit') }}</h3>
                    <span class="text-sm font-medium text-chrome-700">{{ ValueFormat::money($savedOrder->deposit) }}</span>
                    <span class="rounded-full px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide {{ $depBadge }}" data-deposit-badge>{{ $depLabel }}</span>
                    @if ($depReceived > 0 && $savedOrder->deposit_received_at)
                        <span class="text-[11px] text-emerald-700" data-deposit-received-line>
                            {{ __('Received :amount on :date', ['amount' => ValueFormat::money($depReceived), 'date' => $savedOrder->deposit_received_at->format('Y-m-d')]) }}{{ $depMethodLabel ? ' · ' . __($depMethodLabel) : '' }}
                        </span>
                    @endif
                    @if ($savedOrder->depositPending() && $savedOrder->depositHoldUntil())
                        <span class="text-[11px] text-chrome-400">{{ __('Refundable from') }} {{ $savedOrder->depositHoldUntil()->format('Y-m-d') }}</span>
                    @endif
                </div>
                @if ($canWriteOrder && $depOutstanding > 0.0005 && $savedOrder->state !== 'cancelled')
                    <div class="text-end">
                        <button type="button" wire:click="openDepositReceive" class="o-btn-primary text-sm" data-deposit-receive>{{ __('Deposit received') }}</button>
                        <p class="mt-1 text-[11px] text-chrome-400">{{ __('Paid at the counter? Record it here. A payment link records it by itself.') }}</p>
                    </div>
                @elseif ($canConfirmPayment && $depReceived > 0 && $savedOrder->deposit_status === 'held')
                    <button type="button" wire:click="undoDepositReceive"
                            wire:confirm="{{ __('Take back the deposit recorded as received? Use this only if it was recorded by mistake.') }}"
                            class="text-[11px] text-chrome-400 underline hover:text-chrome-600" data-deposit-receive-undo>{{ __('Recorded by mistake?') }}</button>
                @endif
                @if ($savedOrder->depositPending())
                    @if ($canConfirmPayment)
                        @if ($savedOrder->depositHoldElapsed())
                            <div class="text-end" data-deposit-settle>
                                <button wire:click="settleDeposit" class="o-btn-primary text-sm">{{ __('Refund or cut deposit') }}</button>
                                <p class="mt-1 text-[11px] text-chrome-400">{{ __('Opens the choices. Nothing changes until you press Confirm.') }}</p>
                            </div>
                        @elseif ($isSuperAdmin)
                            {{-- No "are you sure" here: it read as "refund it now"
                                 and got cancelled. The window is the confirmation. --}}
                            <div class="text-end" data-deposit-settle>
                                <button wire:click="settleDeposit" class="o-btn-primary text-sm">{{ __('Refund or cut deposit') }}</button>
                                <p class="mt-1 text-[11px] text-chrome-400">{{ __('Opens the choices. Nothing changes until you press Confirm.') }}</p>
                            </div>
                        @else
                            <span class="inline-flex items-center gap-1 text-[11px] font-medium text-chrome-500">
                                <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M10 1a4.5 4.5 0 0 0-4.5 4.5V9H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2h-.5V5.5A4.5 4.5 0 0 0 10 1Zm3 8V5.5a3 3 0 1 0-6 0V9h6Z" clip-rule="evenodd"/></svg>
                                {{ __('Locked until') }} {{ $savedOrder->depositHoldUntil()?->format('Y-m-d') }}
                            </span>
                        @endif
                    @else
                        <span class="text-[11px] text-amber-600">{{ __('Awaiting accountant settlement') }}</span>
                    @endif
                @endif
            </div>

            {{-- What was found at return + the fines check — the accountant's basis for any deduction. --}}
            @if ($savedOrder->depositPending() && ($savedOrder->has_damage || $savedOrder->extra_charge > 0 || $savedOrder->fuelChargeTotal() > 0 || $savedOrder->damage_video_url || $savedOrder->return_video_url || $savedOrder->fines_amount > 0 || $savedOrder->finesCheckPending()))
                <div class="mt-3 rounded-xl border border-amber-200 bg-amber-50/70 p-3">
                    <p class="mb-1.5 text-[11px] font-semibold uppercase tracking-wide text-amber-700">{{ __('From the return — basis for any deduction') }}</p>
                    @if ($savedOrder->finesCheckPending())
                        <p class="mb-1.5 inline-flex items-center gap-1 rounded-md bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">⚠ {{ __('Traffic fines not checked yet — use the “Traffic fines” button before settling.') }}</p>
                    @endif
                    <dl class="space-y-1 text-sm text-chrome-700">
                        @if ($savedOrder->has_damage)
                            <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Damage') }}</dt><dd class="font-semibold text-red-600">{{ __('Reported') }}</dd></div>
                            @if ($savedOrder->damage_notes)<p class="text-xs text-chrome-600">{{ $savedOrder->damage_notes }}</p>@endif
                        @endif
                        @if ($savedOrder->extra_charge > 0)
                            <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Extra charge') }}{{ $savedOrder->extra_charge_note ? ' · ' . $savedOrder->extra_charge_note : '' }}</dt><dd class="font-medium text-amber-700">{{ ValueFormat::money($savedOrder->extra_charge) }}</dd></div>
                        @endif
                        @if ($savedOrder->fuelChargeTotal() > 0)
                            <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Fuel charge') }}</dt><dd class="font-medium text-amber-700">{{ ValueFormat::money($savedOrder->fuelChargeTotal()) }}</dd></div>
                        @endif
                        @if ($savedOrder->fines_amount > 0)
                            <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Traffic fine') }}{{ $savedOrder->fines_notes ? ' · ' . $savedOrder->fines_notes : '' }}</dt><dd class="font-medium text-amber-700">{{ ValueFormat::money($savedOrder->fines_amount) }}</dd></div>
                        @endif
                    </dl>
                    @if ($savedOrder->damage_video_url || $savedOrder->return_video_url)
                        <div class="mt-1.5 flex flex-wrap gap-3 text-xs">
                            @if ($savedOrder->damage_video_url)<a href="{{ $savedOrder->damage_video_url }}" target="_blank" rel="noopener" class="font-medium text-primary-700 hover:underline">{{ __('Damage video') }} ↗</a>@endif
                            @if ($savedOrder->return_video_url)<a href="{{ $savedOrder->return_video_url }}" target="_blank" rel="noopener" class="font-medium text-primary-700 hover:underline">{{ __('Return video') }} ↗</a>@endif
                        </div>
                    @endif
                </div>
            @endif

            @unless ($savedOrder->depositPending())
                <dl class="mt-3 grid grid-cols-2 gap-x-6 gap-y-1 text-sm text-chrome-600 sm:grid-cols-3">
                    <div class="flex justify-between"><dt>{{ __('Returned') }}</dt><dd class="font-medium text-emerald-700">{{ ValueFormat::money($savedOrder->depositRefundAmount()) }}</dd></div>
                    @if ($savedOrder->deposit_deducted > 0)
                        <div class="flex justify-between"><dt>{{ __('Deducted') }}</dt><dd class="font-medium text-red-600">{{ ValueFormat::money($savedOrder->deposit_deducted) }}</dd></div>
                    @endif
                    @if ($savedOrder->depositResolvedBy)
                        <div class="flex justify-between"><dt>{{ __('By') }}</dt><dd class="text-chrome-500">{{ $savedOrder->depositResolvedBy->name }} · {{ $savedOrder->deposit_resolved_at?->format('Y-m-d') }}</dd></div>
                    @endif
                </dl>
                @if ($savedOrder->deposit_reason)
                    <p class="mt-2 text-sm text-chrome-700"><span class="text-chrome-400">{{ __('Reason') }}:</span> {{ $savedOrder->deposit_reason }}</p>
                @endif
                @if (! empty($savedOrder->deposit_images))
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ($savedOrder->deposit_images as $img)
                            <a href="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($img) }}" target="_blank" rel="noopener">
                                <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($img) }}" alt="{{ __('Deposit evidence') }}" class="size-16 rounded-lg object-cover ring-1 ring-chrome-900/10">
                            </a>
                        @endforeach
                    </div>
                @endif
            @endunless
        </div>
    @endif

    @if ($locked)
        <div class="mb-5 flex items-center gap-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            <svg class="size-4 shrink-0" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M10 1a4.5 4.5 0 0 0-4.5 4.5V9H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2h-.5V5.5A4.5 4.5 0 0 0 10 1Zm3 8V5.5a3 3 0 1 0-6 0V9h6Z" clip-rule="evenodd"/></svg>
            {{ __('This order is closed — only a super-admin can edit it.') }}
        </div>
    @elseif ($closedNeedsReason)
        <div class="mb-5 flex items-center gap-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" data-closed-edit-note>
            <svg class="size-4 shrink-0" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M10 1a4.5 4.5 0 0 0-4.5 4.5V9H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2h-.5V5.5A4.5 4.5 0 0 0 10 1Zm3 8V5.5a3 3 0 1 0-6 0V9h6Z" clip-rule="evenodd"/></svg>
            {{ __('This order is closed. You may change it, but write the reason next to Save: it is kept in the activity log.') }}
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        {{-- ─────────────── Form ─────────────── --}}
        <div class="lg:col-span-2">
            <fieldset @disabled($locked) class="space-y-5 m-0 min-w-0 border-0 p-0 disabled:opacity-70">

            {{-- Customer & contract --}}
            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5 sm:p-6">
                <header class="mb-4 flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600">
                        <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 8a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm-7 9a7 7 0 0 1 14 0H3Z"/></svg>
                    </span>
                    <div>
                        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Customer & contract') }}</h2>
                        <p class="text-xs text-chrome-400">{{ __('Who is renting, and the contract reference.') }}</p>
                    </div>
                </header>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label class="{{ $lbl }}">{{ __('Order number') }}</label>
                        <input type="text" value="{{ $reference ?: __('Auto') }}" class="o-input w-full bg-chrome-50 text-chrome-500" disabled>
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Date') }}</label>
                        {{-- Staff who may not backdate start at today; a saved
                             order keeps its own date reachable. --}}
                        <x-date-field wire:model="order_date" class="o-input w-full"
                            :min="$canBackdate ? null : min(now()->toDateString(), $order_date ?: now()->toDateString())" />
                        @error('order_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label class="text-xs font-medium uppercase tracking-wide text-chrome-500">{{ __('Customer') }} <span class="text-red-500">*</span></label>
                            <button type="button" wire:click="openCustomerModal"
                                class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-medium text-primary-700 hover:bg-primary-50">
                                <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor"><path d="M10 5a1 1 0 0 1 1 1v3h3a1 1 0 1 1 0 2h-3v3a1 1 0 1 1-2 0v-3H6a1 1 0 1 1 0-2h3V6a1 1 0 0 1 1-1Z"/></svg>
                                {{ __('New customer') }}
                            </button>
                        </div>
                        <x-searchable-select wire:model.live="customer_id" class="o-input w-full"
                            :options="collect($customers)->map(fn ($c) => [
                                'value' => $c->id,
                                'label' => $c->name . ($c->phone ? ' · ' . $c->phone : ''),
                            ])->all()"
                            :search-placeholder="__('Search name or number…')" />
                        @error('customer_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Phone') }}</label>
                        <input type="text" wire:model="phone" placeholder="{{ __('Customer phone number') }}" class="o-input w-full">
                    </div>

                    <div>
                        <label class="{{ $lbl }}">{{ __('Additional driver') }}</label>
                        <input type="text" wire:model="additional_driver" placeholder="{{ __('Additional driver') }}" class="o-input w-full">
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Licence number') }}</label>
                        <input type="text" wire:model="additional_driver_license" placeholder="{{ __("Additional driver's licence number") }}" class="o-input w-full">
                    </div>
                </div>
            </section>

            {{-- Vehicle --}}
            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5 sm:p-6">
                <header class="mb-4 flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600">
                        <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M3 9.5 4.2 6.6A2 2 0 0 1 6 5.5h8a2 2 0 0 1 1.8 1.1L17 9.5a2 2 0 0 1 1 1.7V13a1 1 0 0 1-1 1h-1a2 2 0 1 1-4 0H8a2 2 0 1 1-4 0H3a1 1 0 0 1-1-1v-1.8a2 2 0 0 1 1-1.7Z"/><circle cx="6.5" cy="14" r="1.5"/><circle cx="13.5" cy="14" r="1.5"/></svg>
                    </span>
                    <div>
                        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Car') }}</h2>
                        <p class="text-xs text-chrome-400">{{ __('The car, branch and delivery.') }}</p>
                    </div>
                </header>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label class="{{ $lbl }}">{{ __('Car') }} <span class="text-red-500">*</span></label>
                        {{-- Searchable car picker (type to filter by name or plate). --}}
                        <div class="relative" x-data="{
                                open: false,
                                q: '',
                                label: @js($selectedVehicle ? $selectedVehicle->displayName() . ' · ' . ($selectedVehicle->is_outside ? __('Outside') : __('Ours')) : ''),
                                pick(id, label) { this.label = label; this.open = false; this.q = ''; $wire.set('vehicle_id', id); },
                            }" @click.outside="open = false"
                            {{-- Lifted above the sections below while open: on a phone the
                                 list runs past this card, and the next card's heading was
                                 painting over its last rows. --}}
                            :class="open && 'z-40'">
                            {{-- `border px-3 py-2` on purpose: o-input sets the
                                 border COLOUR, the rounding and the background,
                                 but the WIDTH and the padding come from
                                 @tailwindcss/forms, which styles real controls
                                 — an input, a select — and not a button. Without
                                 them this drew no box at all and the car read as
                                 a stray line of text among bordered fields. --}}
                            {{-- On a phone, opening scrolls the field to the top so the
                                 list sits above the keyboard that the search box brings up. --}}
                            <button type="button" @click="open = ! open; if (open) $nextTick(() => { if (window.innerWidth < 768) $el.scrollIntoView({ block: 'start', behavior: 'smooth' }); $refs.q.focus({ preventScroll: true }) })"
                                class="o-input flex w-full items-center justify-between gap-2 border px-3 py-2 text-start max-md:text-base">
                                <span class="min-w-0 break-words" x-text="label || '{{ __('— Select —') }}'" :class="label ? '' : 'text-chrome-400'"></span>
                                <svg class="size-4 shrink-0 text-chrome-400" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                            </button>
                            <div x-show="open" x-cloak class="absolute z-50 mt-1 w-full overflow-hidden rounded-lg border border-chrome-200 bg-white shadow-pop">
                                <input type="text" x-ref="q" x-model="q" @click.stop placeholder="{{ __('Search car or plate…') }}" class="o-input m-2 w-[calc(100%-1rem)] text-sm">
                                <ul class="max-h-[45vh] overflow-y-auto overscroll-contain sm:max-h-72">
                                    @foreach ($vehicles as $v)
                                        <li data-label="{{ strtolower($v->displayName() . ' ' . ($v->plate_no ?? '')) }}"
                                            x-show="q === '' || $el.dataset.label.includes(q.toLowerCase().trim())"
                                            @click="pick({{ $v->id }}, @js($v->displayName() . ' · ' . ($v->is_outside ? __('Outside') : __('Ours'))))"
                                            class="cursor-pointer px-3 py-2 text-sm hover:bg-chrome-50 {{ (string) $vehicle_id === (string) $v->id ? 'bg-primary-50 font-medium' : 'text-chrome-700' }}">
                                            {{ $v->displayName() }} · <span class="{{ $v->is_outside ? 'text-orange-600' : 'text-emerald-600' }}">{{ $v->is_outside ? __('Outside') : __('Ours') }}</span> ({{ __(ucfirst($v->status)) }}){{ $v->needsRenewal() ? ' — ' . __('papers expired') : '' }}
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                        @error('vehicle_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        @if ($selectedVehicle && $selectedVehicle->needsRenewal())
                            <div class="mt-1 text-xs font-medium text-red-600" data-car-papers>
                                @foreach ($selectedVehicle->paperProblems() as $problem)
                                    <p>{{ $problem }}</p>
                                @endforeach
                                <a href="{{ url('/app/rental/vehicle/' . $selectedVehicle->id) }}" target="_blank" class="underline hover:text-red-700">{{ __('Open the car to update its papers') }}</a>
                            </div>
                        @elseif ($selectedVehicle && $selectedVehicle->expiringSoon())
                            <p class="mt-1 text-xs text-amber-600">{{ __('Papers expire on :date.', ['date' => $selectedVehicle->nextDocExpiry()?->format('Y-m-d')]) }}</p>
                        @endif
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('KM') }}</label>
                        <input type="number" min="0" wire:model="pickup_mileage" placeholder="{{ __('Current KM') }}" class="o-input w-full">
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Branch') }}</label>
                        <select wire:model="branch_id" class="o-input w-full">
                            <option value="">{{ __('— Select —') }}</option>
                            @foreach ($branches as $b)
                                <option value="{{ $b->id }}">{{ $b->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Delivery') }}</label>
                        <div class="space-y-2">
                            <label class="flex items-center gap-2 rounded-lg border border-chrome-200 px-3 py-2 text-sm text-chrome-700 has-[:checked]:border-primary-400 has-[:checked]:bg-primary-50/40">
                                <input type="checkbox" wire:model.live="delivery" class="rounded border-chrome-300 text-primary-600">
                                {{ __('Drop-off — deliver the car') }}
                                <span class="ms-auto text-xs text-chrome-400">+ {{ ValueFormat::money(RentalOrder::DELIVERY_FEE) }}</span>
                            </label>
                            <label class="flex items-center gap-2 rounded-lg border border-chrome-200 px-3 py-2 text-sm text-chrome-700 has-[:checked]:border-primary-400 has-[:checked]:bg-primary-50/40">
                                <input type="checkbox" wire:model.live="pickup" class="rounded border-chrome-300 text-primary-600">
                                {{ __('Pick-up — collect the car') }}
                                <span class="ms-auto text-xs text-chrome-400">+ {{ ValueFormat::money(RentalOrder::PICKUP_FEE) }}</span>
                            </label>
                        </div>
                        @if ($delivery || $pickup)
                            <input type="text" wire:model="delivery_location" class="o-input mt-2 w-full" placeholder="{{ __('Drop-off / pick-up location') }}">
                            @error('delivery_location') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        @endif
                    </div>
                </div>

                {{-- Selected vehicle read-out --}}
                @if ($selectedVehicle)
                    <div class="mt-4 rounded-xl border border-chrome-100 bg-chrome-50/70 p-3">
                        <div class="grid grid-cols-2 gap-x-4 gap-y-2.5 text-xs sm:grid-cols-4">
                            @php
                                $statusTint = [
                                    'available' => 'bg-emerald-100 text-emerald-700',
                                    'rented' => 'bg-sky-100 text-sky-700',
                                    'reserved' => 'bg-violet-100 text-violet-700',
                                    'maintenance' => 'bg-amber-100 text-amber-700',
                                ][$selectedVehicle->status] ?? 'bg-chrome-200 text-chrome-700';
                                $readout = [
                                    __('Car type') => $selectedVehicle->category ? __(ucfirst($selectedVehicle->category)) : '—',
                                    __('Fuel type') => $selectedVehicle->fuel_type ? __(ucfirst($selectedVehicle->fuel_type)) : '—',
                                    __('Year') => $selectedVehicle->year ?: '—',
                                    __('Colour') => $selectedVehicle->color ?: '—',
                                    __('KM') => $selectedVehicle->odometer !== null ? number_format((float) $selectedVehicle->odometer) : '—',
                                    __('Next maint. date') => $selectedVehicle->next_maintenance_date?->format('Y-m-d') ?? '—',
                                    __('Next maint. KM') => $selectedVehicle->next_maintenance_mileage !== null ? number_format((float) $selectedVehicle->next_maintenance_mileage) : '—',
                                ];
                            @endphp
                            <div>
                                <div class="uppercase tracking-wide text-chrome-400">{{ __('Reservation status') }}</div>
                                <span class="mt-0.5 inline-block rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide {{ $statusTint }}">{{ __(ucfirst($selectedVehicle->status)) }}</span>
                            </div>
                            @foreach ($readout as $label => $value)
                                <div>
                                    <div class="uppercase tracking-wide text-chrome-400">{{ $label }}</div>
                                    <div class="font-medium text-chrome-800">{{ $value }}</div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </section>

            {{-- Rental period & rate --}}
            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5 sm:p-6">
                <header class="mb-4 flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600">
                        <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.75 2a.75.75 0 0 1 .75.75V4h7V2.75a.75.75 0 0 1 1.5 0V4h.25A2.75 2.75 0 0 1 18 6.75v8.5A2.75 2.75 0 0 1 15.25 18H4.75A2.75 2.75 0 0 1 2 15.25v-8.5A2.75 2.75 0 0 1 4.75 4H5V2.75A.75.75 0 0 1 5.75 2ZM3.5 8.5v6.75c0 .69.56 1.25 1.25 1.25h10.5c.69 0 1.25-.56 1.25-1.25V8.5h-13Z" clip-rule="evenodd"/></svg>
                    </span>
                    <div>
                        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Rental period & rate') }}</h2>
                        <p class="text-xs text-chrome-400">{{ __('Dates, time and the pricing.') }}</p>
                    </div>
                </header>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    {{-- Worked out HERE, never as an @if inside the tag below.
                         Blade's component compiler cannot read a tag whose
                         attributes hold a directive: it gives up and prints the
                         tag as literal text, the browser makes nothing of an
                         unknown element, and the field silently disappears —
                         which is exactly what these two did. A bound attribute
                         that is null is simply left off. --}}
                    @php
                        // The picker stops at today for staff who cannot backdate;
                        // an order that already began keeps its own date reachable.
                        $earliestStart = $canBackdate ? null : min(now()->toDateString(), $start_date ?: now()->toDateString());
                        $earliestReturn = $start_date ?: null;
                    @endphp
                    <div>
                        <label class="{{ $lbl }}">{{ __('Pick-up date') }} <span class="text-red-500">*</span></label>
                        <x-date-field wire:model.live="start_date" class="o-input w-full" :min="$earliestStart" />
                        @error('start_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Return date') }} <span class="text-red-500">*</span></label>
                        <x-date-field wire:model.live="end_date" class="o-input w-full" :min="$earliestReturn" />
                        @error('end_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Hired time') }} <span class="text-red-500">*</span></label>
                        <input type="time" wire:model="hired_time" class="o-input w-full">
                        @error('hired_time') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Return time') }}</label>
                        <input type="time" wire:model="return_time" class="o-input w-full" data-return-time>
                        @error('return_time') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Return location') }}</label>
                        <input type="text" wire:model="return_location" class="o-input w-full" placeholder="{{ __('Where the car is handed back') }}" data-return-location>
                        @error('return_location') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Rate type') }} <span class="text-red-500">*</span></label>
                        <select wire:model.live="rate_type" class="o-input w-full">
                            <option value="daily">{{ __('Daily') }}</option>
                            <option value="weekly">{{ __('Weekly') }}</option>
                            <option value="monthly">{{ __('Monthly') }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Rate (BHD)') }} <span class="text-red-500">*</span></label>
                        <input type="number" step="0.001" min="0" wire:model.live="rate" class="o-input w-full">
                        @error('rate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('VAT') }} %</label>
                        <input type="text" value="{{ rtrim(rtrim(number_format(RentalOrder::DEFAULT_VAT_RATE, 2), '0'), '.') }}" class="o-input w-full bg-chrome-50 text-chrome-500" disabled>
                        <p class="mt-1 text-xs text-chrome-400">{{ __('Fixed rate') }}</p>
                    </div>
                </div>
            </section>

            {{-- Charges & payment --}}
            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5 sm:p-6">
                <header class="mb-4 flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600">
                        <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M1 4.25A2.25 2.25 0 0 1 3.25 2h13.5A2.25 2.25 0 0 1 19 4.25v1.5H1v-1.5ZM1 8h18v7.75A2.25 2.25 0 0 1 16.75 18H3.25A2.25 2.25 0 0 1 1 15.75V8Zm3 5.75a.75.75 0 0 1 .75-.75h3a.75.75 0 0 1 0 1.5h-3a.75.75 0 0 1-.75-.75Z"/></svg>
                    </span>
                    <div>
                        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Charges & payment') }}</h2>
                        <p class="text-xs text-chrome-400">{{ __('Discounts, advance, deposit and method.') }}</p>
                    </div>
                </header>

                {{-- What the customer on this order holds in coupons, as ONE amount
                     (the owner's decision, 2026-12-24): offered here so nobody has
                     to know it is there. Nothing is taken until the order is saved. --}}
                @if ($customerCouponBalance > 0.001)
                    @php $holderName = $customerCoupons?->name() ?: __('This customer'); @endphp
                    @if ($couponBalanceOn)
                        <div class="mb-4 rounded-lg bg-emerald-50 px-3 py-2.5 ring-1 ring-emerald-200" data-coupon-balance="on">
                            <div class="flex items-start justify-between gap-3">
                                <p class="min-w-0 text-sm font-semibold text-emerald-800">
                                    @if ($couponCredit > 0)
                                        {{ __(':amount comes off this order from the coupon balance.', ['amount' => ValueFormat::money($couponCredit)]) }}
                                    @else
                                        {{ __('The coupon balance will be used on this order.') }}
                                    @endif
                                </p>
                                <button type="button" wire:click="dropCouponBalance" class="shrink-0 text-xs font-medium text-chrome-600 underline hover:text-chrome-900" data-coupon-balance-drop>{{ __('Do not use') }}</button>
                            </div>
                            <p class="mt-0.5 text-xs text-emerald-800">
                                @if ($couponCredit > 0)
                                    {{ __('Taken when you save. :left stays with :customer for next time.', [
                                        'left' => ValueFormat::money(max(0, $customerCouponBalance - $couponCredit)),
                                        'customer' => $holderName,
                                    ]) }}
                                @else
                                    {{ __('Nothing is owed here yet. It comes off as soon as there is a price to pay.') }}
                                @endif
                            </p>
                        </div>
                    @else
                        <div class="mb-4 flex items-center justify-between gap-3 rounded-lg bg-amber-50 px-3 py-2.5 ring-1 ring-amber-200" data-coupon-balance="offer">
                            <div class="min-w-0">
                                <p class="break-words text-sm font-semibold text-amber-900">
                                    {{ __(':customer has a coupon balance of :amount.', ['customer' => $holderName, 'amount' => ValueFormat::money($customerCouponBalance)]) }}
                                </p>
                                <p class="mt-0.5 text-xs text-amber-900">
                                    @if ($customerCoupons?->hasNoLimit())
                                        {{ __('It has no last day.') }}
                                    @elseif ($customerCoupons?->lastDaysDiffer())
                                        {{ __(':amount of it must be used by :date.', ['amount' => ValueFormat::money($customerCoupons->endingFirst()), 'date' => $customerCoupons->lastDayText()]) }}
                                    @else
                                        {{ __('It must be used by :date.', ['date' => $customerCoupons?->lastDayText()]) }}
                                    @endif
                                </p>
                            </div>
                            <button type="button" wire:click="useCouponBalance" wire:loading.attr="disabled" wire:target="useCouponBalance"
                                    class="o-btn-primary shrink-0 text-sm" data-coupon-balance-use>{{ __('Use it') }}</button>
                        </div>
                    @endif
                @endif
                {{-- One coupon carried in by its code from the Coupons page: said
                     here, because until now nothing on this form showed it. --}}
                @if (! $couponBalanceOn && trim($couponCode) !== '')
                    <div class="mb-4 flex items-start justify-between gap-3 rounded-lg bg-emerald-50 px-3 py-2.5 ring-1 ring-emerald-200" data-coupon-carried>
                        <p class="min-w-0 text-sm font-semibold text-emerald-800">
                            {{ __('Coupon :code comes off this order when you save.', ['code' => trim($couponCode)]) }}
                        </p>
                        <button type="button" wire:click="dropCouponCode" class="shrink-0 text-xs font-medium text-chrome-600 underline hover:text-chrome-900" data-coupon-carried-drop>{{ __('Do not use') }}</button>
                    </div>
                @endif

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label class="{{ $lbl }}">{{ __('Discount (BHD)') }}</label>
                        <input type="number" step="0.001" min="0" wire:model.live="discount" class="o-input w-full">
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Advance amount (BHD)') }}</label>
                        <input type="number" step="0.001" min="0" wire:model.live="advance_amount" class="o-input w-full">
                    </div>
                    <div data-payment-date>
                        <label class="{{ $lbl }}">{{ __('Payment date') }}</label>
                        <x-date-field wire:model="payment_date" class="o-input w-full" :max="now()->toDateString()" />
                        <p class="mt-1 text-xs text-chrome-400">{{ __('The day the advance was received. Change it when the money came in on an earlier day.') }}</p>
                        @error('payment_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Deposit (BHD)') }}</label>
                        <input type="number" step="0.001" min="0" wire:model.live="deposit" class="o-input w-full">
                    </div>
                    {{-- Outside (rented-in) car: what we pay the vendor for this booking. --}}
                    @if ($selectedVehicle?->is_outside)
                        <div class="sm:col-span-2">
                            <label class="{{ $lbl }}">{{ __('Vendor cost — this booking (BHD)') }}</label>
                            <input type="number" step="0.001" min="0" wire:model.live="outside_cost" class="o-input w-full">
                            <p class="mt-1 text-xs text-chrome-400">{{ __('Outside car — revenue counts as total minus this cost.') }}</p>
                        </div>
                    @endif
                </div>

                <div class="mt-4">
                    <label class="{{ $lbl }}">{{ __('Payment type') }}</label>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($paymentTypes as $pt)
                            {{-- `relative` anchors the sr-only input here; without it, focusing
                                 the hidden radio scrolls the page (see the Limousine payment
                                 selector for the same fix). --}}
                            <label class="relative cursor-pointer" wire:key="pt-{{ $pt['value'] }}">
                                <input type="radio" wire:model.live="payment_type" value="{{ $pt['value'] }}" class="peer sr-only">
                                <span class="block rounded-lg border border-chrome-200 px-3 py-1.5 text-sm text-chrome-600 transition hover:bg-chrome-50 peer-checked:border-primary-500 peer-checked:bg-primary-50 peer-checked:font-medium peer-checked:text-primary-700">{{ __($pt['label']) }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>

                {{-- Every change to the Advance, dated: what the Daily Summary counts. --}}
                @php $orderPayments = $savedOrder?->payments ?? collect(); @endphp
                @if ($orderPayments->isNotEmpty())
                    <div class="mt-4 rounded-xl border border-chrome-200 p-3" data-order-payments>
                        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Payments received') }}</p>
                        <ul class="divide-y divide-chrome-100 text-sm">
                            @foreach ($orderPayments as $p)
                                <li class="flex flex-wrap items-center gap-x-3 gap-y-0.5 py-1.5" wire:key="op-{{ $p->id }}">
                                    <span class="w-20 shrink-0 text-chrome-500">{{ $p->date?->isoFormat('DD-MMM-YY') }}</span>
                                    <span class="min-w-0 flex-1 text-chrome-700">
                                        @if ($p->kind === 'credit') {{ __('Coupon credit (not money)') }}
                                        @elseif ($p->kind === 'correction') {{ __('Advance lowered') }}
                                        @else {{ __('Payment') }}@endif
                                        @if ($p->method && $p->kind !== 'credit') <span class="text-xs text-chrome-400">· {{ __(collect($paymentTypes)->firstWhere('value', $p->method)['label'] ?? ucfirst(str_replace('_', ' ', $p->method))) }}</span>@endif
                                        @if ($p->taken_by) <span class="text-xs text-chrome-400">· {{ $p->taken_by }}</span>@endif
                                    </span>
                                    <span class="font-medium tabular-nums {{ $p->amount < 0 ? 'text-red-600' : ($p->kind === 'credit' ? 'text-chrome-400' : 'text-chrome-800') }}">{{ \App\Erp\Views\ValueFormat::money($p->amount) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>

            {{-- Notes & documents --}}
            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5 sm:p-6">
                <header class="mb-4 flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600">
                        <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4.5 2A1.5 1.5 0 0 0 3 3.5v13A1.5 1.5 0 0 0 4.5 18h11a1.5 1.5 0 0 0 1.5-1.5V7.621a1.5 1.5 0 0 0-.44-1.06l-3.62-3.622A1.5 1.5 0 0 0 11.378 2H4.5Zm2.25 8.5a.75.75 0 0 0 0 1.5h6.5a.75.75 0 0 0 0-1.5h-6.5Zm0 3a.75.75 0 0 0 0 1.5h6.5a.75.75 0 0 0 0-1.5h-6.5Z" clip-rule="evenodd"/></svg>
                    </span>
                    <div>
                        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Notes & documents') }}</h2>
                        <p class="text-xs text-chrome-400">{{ __('Comments and the customer’s ID / licence.') }}</p>
                    </div>
                </header>

                <div>
                    <label class="{{ $lbl }}">{{ __('Comments') }}</label>
                    <textarea wire:model="notes" rows="2" class="o-input w-full"></textarea>
                </div>

                {{-- Direct (synchronous) image upload — Livewire's async upload
                     fails on Hostinger shared hosting, so the file is POSTed to
                     a controller and only the stored path is bound to Livewire. --}}
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    @foreach ([
                        ['label' => __('CPR image'), 'prop' => 'cprImagePath', 'existing' => $existingCprImage],
                        ['label' => __('Licence image'), 'prop' => 'licenseImagePath', 'existing' => $existingLicenseImage],
                    ] as $doc)
                        <div>
                            <label class="{{ $lbl }}">{{ $doc['label'] }}</label>
                            <div class="rounded-xl border border-dashed border-chrome-200 p-3"
                                 x-data="{
                                     busy: false, error: '',
                                     preview: @js($doc['existing'] ? \Illuminate\Support\Facades\Storage::disk('public')->url($doc['existing']) : ''),
                                     async upload(e) {
                                         const file = e.target.files[0]; if (!file) return;
                                         this.busy = true; this.error = '';
                                         const data = new FormData(); data.append('file', file); data.append('bucket', 'rental_orders');
                                         try {
                                             const r = await fetch(@js(route('form.upload-image')), { method: 'POST', headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json' }, body: data, credentials: 'same-origin' });
                                             if (!r.ok) { const j = await r.json().catch(() => ({})); this.error = (j.errors && j.errors.file && j.errors.file[0]) || j.message || @js(__('Upload failed.')); return; }
                                             const j = await r.json(); this.preview = j.url; await $wire.set(@js($doc['prop']), j.path);
                                         } catch (err) { this.error = err.message || @js(__('Upload failed.')); } finally { this.busy = false; }
                                     },
                                 }">
                                <input type="file" accept="image/*" @change="upload($event)" class="block w-full text-sm text-chrome-600 file:mr-3 file:rounded-md file:border-0 file:bg-chrome-100 file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-chrome-700 hover:file:bg-chrome-200">
                                <p x-show="busy" class="mt-1 text-xs text-chrome-400">{{ __('Uploading…') }}</p>
                                <p x-show="error" x-text="error" class="mt-1 text-xs text-red-600"></p>
                                <template x-if="preview"><img :src="preview" alt="" class="mt-2 h-24 rounded-lg object-cover ring-1 ring-chrome-200"></template>
                            </div>
                        </div>
                    @endforeach
                </div>

                {{-- Reference: which driving licences we accept and the rules.
                     Content is a placeholder until the official list is provided. --}}
                <div class="mt-4" x-data="{ open: false }">
                    <button type="button" @click="open = ! open"
                        class="flex w-full items-center justify-between rounded-xl border border-chrome-200 bg-chrome-50/60 px-4 py-2.5 text-sm font-medium text-chrome-700 hover:bg-chrome-50">
                        <span class="flex items-center gap-2">
                            <svg class="size-4 text-primary-600" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0Zm-7-4a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM9 9a.75.75 0 0 0 0 1.5h.25v1.75a.75.75 0 0 0 1.5 0V10A1 1 0 0 0 9.75 9H9Z" clip-rule="evenodd"/></svg>
                            {{ __('Accepted driving licences & rules') }}
                        </span>
                        <svg class="size-4 text-chrome-400 transition" :class="open && 'rotate-180'" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                    </button>
                    <div x-show="open" x-cloak x-transition class="mt-2 rounded-xl border border-chrome-200 p-4 text-sm text-chrome-600">
                        <p class="mb-2 text-xs text-chrome-400">{{ __('Reference only — for staff to check a customer’s licence before handover.') }}</p>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <h3 class="mb-1 text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Accepted countries') }}</h3>
                                <p class="text-chrome-400">{{ __('The official list will be added here.') }}</p>
                            </div>
                            <div>
                                <h3 class="mb-1 text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Rules & conditions') }}</h3>
                                <p class="text-chrome-400">{{ __('The rules will be added here.') }}</p>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
            </fieldset>
        </div>

        {{-- ─────────────── Live summary ─────────────── --}}
        <div class="lg:col-span-1">
            <div class="space-y-4 lg:sticky lg:top-6">
                {{-- Rent Car Fares step 4: this order came from a website booking request. --}}
                @if ($websiteRequest)
                    @php($wr = $websiteRequest)
                    <div class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 {{ $wr->isWaiting() ? 'ring-amber-300' : 'ring-chrome-900/5' }}" data-website-request>
                        <div class="border-b border-chrome-100 bg-amber-50/60 px-5 py-3">
                            <h2 class="text-sm font-semibold text-chrome-800">{{ __('Website request') }} {{ $wr->reference }}</h2>
                            <p class="mt-0.5 text-xs text-chrome-500">
                                @switch($wr->status)
                                    @case('received') {{ __('Waiting for you to confirm or decline.') }} @break
                                    @case('payment_sent') {{ __('Confirmed. Payment link sent; waiting for the customer to pay.') }} @break
                                    @case('paid') {{ __('Paid online. The customer has the confirmation and the tax invoice.') }} @break
                                    @case('declined') {{ __('Declined. The customer was told.') }} @break
                                    @default {{ $wr->status }}
                                @endswitch
                            </p>
                        </div>
                        <div class="space-y-2 p-5 text-sm">
                            <p><span class="text-chrome-500">{{ __('Car asked for') }}:</span> <span class="font-medium text-chrome-800">{{ $wr->car_name }}</span>
                                @if ($wr->sourcing === 'on_request')<span class="ms-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800">{{ __('On request') }}</span>@endif</p>
                            <p data-website-times><span class="text-chrome-500">{{ __('Pick-up') }}:</span> <span dir="ltr">{{ $wr->pickupLocal()->format('Y-m-d H:i') }}</span> · <span class="text-chrome-500">{{ __('Return') }}:</span> <span dir="ltr">{{ $wr->returnLocal()->format('Y-m-d H:i') }}</span></p>
                            <p><span class="text-chrome-500">{{ __('Customer') }}:</span> {{ $wr->customer_name }} · <span dir="ltr">{{ $wr->phone }}</span>@if ($wr->email) · {{ $wr->email }}@endif</p>
                            <p><span class="text-chrome-500">{{ __('Website total incl. VAT') }}:</span> {{ ValueFormat::money($wr->total) }} · {{ __('Deposit') }} {{ ValueFormat::money($wr->deposit) }}</p>
                            @if ($wr->notes)<p class="whitespace-pre-line text-chrome-600">{{ $wr->notes }}</p>@endif
                            @if ($wr->status === 'refund_due')
                                <p class="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700 ring-1 ring-red-200" role="alert">{{ __('Paid online after it was cancelled, declined or its link expired. Refund the customer, or check the car is free and confirm by hand.') }}</p>
                            @endif

                            @if ($websiteError !== '')
                                <p class="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700 ring-1 ring-red-200" role="alert">{{ $websiteError }}</p>
                            @endif
                            @php($shownLink = $websiteLink !== '' ? $websiteLink : ($wr->status === 'payment_sent' ? $websiteRequestLink : ''))
                            @if ($shownLink !== '')
                                <p class="break-all rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-800 ring-1 ring-emerald-200" dir="ltr">{{ $shownLink }}</p>
                                @php($waText = rawurlencode(($wr->isArabic() ? 'رابط الدفع لطلبك ' : 'Your payment link for ') . $wr->reference . ': ' . $shownLink))
                                <a href="https://wa.me/{{ ltrim($wr->phone, '+') }}?text={{ $waText }}" target="_blank" rel="noopener" class="inline-block text-xs font-medium text-emerald-700 hover:underline">{{ __('Send it on WhatsApp') }}</a>
                            @endif

                            @if ($wr->isWaiting() && ! $locked)
                                <p class="text-xs text-chrome-500">{{ __('Choose the car above (one of ours, or the outside car from the supplier) and save first.') }}</p>
                                @if ($savedOrder && abs((float) $savedOrder->total - (float) $wr->total) > 0.0005)
                                    <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200">{{ __('The order total (:now) is not the :quoted the customer was quoted.', ['now' => ValueFormat::money((float) $savedOrder->total), 'quoted' => ValueFormat::money((float) $wr->total)]) }}</p>
                                    <label class="flex items-center gap-2 text-xs text-chrome-700">
                                        <input type="checkbox" wire:model="websitePriceChanged" class="rounded border-chrome-300 text-primary-500 focus:ring-primary-500">
                                        {{ __('Price changed — I told the customer') }}
                                    </label>
                                @endif
                                <button type="button" wire:click="confirmWebsiteRequest" wire:loading.attr="disabled" class="o-btn-primary w-full text-sm">{{ __('Confirm & send payment link') }}</button>
                                <div class="flex gap-2">
                                    <input type="text" wire:model="websiteDeclineReason" maxlength="500" class="o-input flex-1 text-sm" placeholder="{{ __('Reason (sent to the customer)') }}">
                                    <button type="button" wire:click="declineWebsiteRequest" wire:confirm="{{ __('Decline this request? The customer is emailed.') }}" class="rounded-lg border border-chrome-200 px-3 py-1.5 text-sm font-medium text-chrome-700 transition hover:bg-chrome-50">{{ __('Decline') }}</button>
                                </div>
                                @error('websiteDeclineReason') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            @endif
                        </div>
                    </div>
                @endif

                <div class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5">
                    <div class="flex items-center justify-between border-b border-chrome-100 bg-chrome-50/60 px-5 py-3">
                        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Summary') }}</h2>
                        <span class="text-xs text-chrome-400">{{ $previewDays }} {{ __('days') }} · {{ $previewUnits }} {{ __('units') }}</span>
                    </div>
                    <div class="p-5">
                        <dl class="space-y-2 text-sm">
                            <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Amount') }}</dt><dd class="font-medium text-chrome-800">{{ ValueFormat::money($previewSubtotal) }}</dd></div>
                            <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Discount') }}</dt><dd class="text-chrome-600">− {{ ValueFormat::money((float) ($discount === '' ? '0' : $discount)) }}</dd></div>
                            {{-- Delivery sits before VAT when it is taxed (orders from 2026-12-06), after it when not. --}}
                            @if ($previewDeliveryTaxed)
                                <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Delivery charges') }}</dt><dd class="text-chrome-600">+ {{ ValueFormat::money($previewDelivery) }}</dd></div>
                            @endif
                            <div class="flex justify-between"><dt class="text-chrome-500">{{ __('VAT') }}</dt><dd class="text-chrome-600">+ {{ ValueFormat::money($previewVat) }}</dd></div>
                            @unless ($previewDeliveryTaxed)
                                <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Delivery charges') }}</dt><dd class="text-chrome-600">+ {{ ValueFormat::money($previewDelivery) }}</dd></div>
                            @endunless
                            <div class="mt-1 flex items-center justify-between border-t border-chrome-100 pt-3"><dt class="font-semibold text-chrome-700">{{ __('Net total') }}</dt><dd class="text-lg font-bold text-chrome-900">{{ ValueFormat::money($previewTotal) }}</dd></div>
                            <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Advance') }}</dt><dd class="text-chrome-600">− {{ ValueFormat::money((float) ($advance_amount === '' ? '0' : $advance_amount)) }}</dd></div>
                            {{-- The customer's coupon balance, when it is in use: what it will take off on save. --}}
                            @if ($couponCredit > 0)
                                <div class="flex justify-between" data-summary-coupon-balance><dt class="text-emerald-700">{{ __('Coupon balance') }}</dt><dd class="text-emerald-700">− {{ ValueFormat::money($couponCredit) }}</dd></div>
                            @endif
                            <div class="flex items-center justify-between rounded-lg bg-primary-50 px-3 py-2"><dt class="font-semibold text-primary-800">{{ __('Balance') }}</dt><dd class="text-base font-bold text-primary-700" data-summary-balance>{{ ValueFormat::money($previewBalance - $couponCredit) }}</dd></div>
                            <div class="flex justify-between pt-1 text-xs"><dt class="text-chrome-400">{{ __('Deposit (refundable)') }}</dt><dd class="text-chrome-500">{{ ValueFormat::money((float) ($deposit === '' ? '0' : $deposit)) }}</dd></div>
                            @if ($savedOrder && $savedOrder->deposit > 0 && $savedOrder->deposit_status === 'held')
                                <div class="flex justify-end text-[11px]" data-summary-deposit-state>
                                    @if ($savedOrder->depositOutstanding() > 0.0005)
                                        <span class="text-red-600">{{ $savedOrder->depositReceivedAmount() > 0 ? __('Part received') : __('Not received') }}</span>
                                    @else
                                        <span class="text-emerald-700">{{ __('Received') }}</span>
                                    @endif
                                </div>
                            @endif
                        </dl>

                        @if ($locked)
                            <p class="mt-5 rounded-lg bg-chrome-50 px-3 py-2.5 text-center text-xs text-chrome-500">{{ __('This order is closed and locked. Only a super-admin can edit it.') }}</p>
                            <a href="{{ url('/app/rental/order') }}" wire:navigate class="mt-2 block text-center text-sm text-chrome-500 hover:text-chrome-700">{{ __('Back to orders') }}</a>
                        @else
                            @if ($closedNeedsReason)
                                <div class="mt-5" data-closed-edit-reason>
                                    <label for="closedEditReason" class="block text-xs font-semibold text-chrome-700">{{ __('Why are you changing this closed order?') }} <span class="text-red-500">*</span></label>
                                    <textarea id="closedEditReason" wire:model="closedEditReason" rows="2" class="o-input mt-1 w-full" placeholder="{{ __('For example: wrong return KM typed') }}"></textarea>
                                    @error('closedEditReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>
                            @endif
                            <button wire:click="save" class="o-btn-primary mt-5 w-full justify-center py-2.5">
                                <span wire:loading.remove wire:target="save">{{ $isEditing ? __('Save order') : __('Add record') }}</span>
                                <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                            </button>
                            <a href="{{ url('/app/rental/order') }}" wire:navigate class="mt-2 block text-center text-sm text-chrome-500 hover:text-chrome-700" data-form-close>{{ __('Close') }}</a>
                            <p class="mt-2 text-center text-[11px] text-chrome-400">{{ __('Tip: press Ctrl + S to save') }}</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Audit trail: who created / edited / approved this order, in order. --}}
    @if ($savedOrder)
        <div class="mt-6">
            <x-activity-trail :subject="$savedOrder" :empty="__('No activity recorded yet. Actions from now on (edits, handover, return, payments) will appear here with who and when.')" />
        </div>
    @endif

    @include('rental::partials.customer-modal')

    {{-- Handover modal --}}
    @if ($showHandover)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" x-data x-on:keydown.escape.window="$wire.closeHandover()">
            <div class="absolute inset-0 bg-chrome-900/40" wire:click="closeHandover"></div>
            <div class="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-5 shadow-pop ring-1 ring-chrome-900/5">
                <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Hand over the car') }}</h3>
                <p class="mb-3 text-xs text-chrome-500">{{ __('Record the car’s condition before giving it to the customer.') }}</p>
                <form wire:submit.prevent="confirmHandover" class="space-y-3">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('KM') }}</label>
                            <input type="number" min="0" wire:model="handover_km" class="o-input w-full">
                            @error('handover_km') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Fuel') }}</label>
                            <select wire:model="handover_fuel" class="o-input w-full">
                                @foreach ($fuelLevels as $f)<option value="{{ $f['value'] }}">{{ __($f['label']) }}</option>@endforeach
                            </select>
                            @error('handover_fuel') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Condition / problems') }}</label>
                        <textarea wire:model="handover_notes" rows="2" class="o-input w-full" placeholder="{{ __('e.g. check-engine light, scratch on bumper…') }}"></textarea>
                        @error('handover_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Pickup video') }}</label>
                        <x-stream-video-upload target="handover_video_url" :url="$handover_video_url" />
                        <p class="mt-1 text-xs text-chrome-400">{{ __('Records the car at handover. Share the link with the team.') }}</p>
                        @error('handover_video_url') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2 pt-1">
                        <button type="button" wire:click="closeHandover" class="text-sm text-chrome-500 hover:text-chrome-700">{{ __('Cancel') }}</button>
                        <button type="submit" class="o-btn-primary">{{ __('Confirm & start') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- Correct a closed order's return figures (owner only) --}}
    @if ($showCorrection && $savedOrder !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" x-data x-on:keydown.escape.window="$wire.closeReturnCorrection()">
            <div class="absolute inset-0 bg-chrome-900/40" wire:click="closeReturnCorrection"></div>
            <div class="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-5 shadow-pop ring-1 ring-chrome-900/5" data-return-correction>
                <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Correct the return figures') }}</h3>
                <p class="mb-3 text-xs text-chrome-500">{{ __('The order is re-priced from what you save here, and an invoice already raised from it takes the new total. Money already received is not changed.') }}</p>
                <form wire:submit.prevent="saveReturnCorrection" class="space-y-3">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Return KM') }} <span class="text-red-500">*</span></label>
                            <input type="number" wire:model="fix.return_km" min="{{ $savedOrder->handover_km ?? 0 }}" class="o-input w-full">
                            @error('fix.return_km') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Return fuel') }}</label>
                            <select wire:model="fix.return_fuel" class="o-input w-full">
                                @foreach ($fuelLevels as $f)<option value="{{ $f['value'] }}">{{ __($f['label']) }}</option>@endforeach
                            </select>
                            @error('fix.return_fuel') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Fuel charge (BHD)') }}</label>
                        <input type="number" step="0.001" min="0" wire:model="fix.fuel_charge" class="o-input w-full" placeholder="0.000">
                        <p class="mt-1 text-xs text-chrome-400">{{ __('The refuel cost only. A :fee service fee is added when it is above zero. Type 0 for no fuel charge.', ['fee' => ValueFormat::money(RentalOrder::FUEL_SERVICE_FEE)]) }}</p>
                        @error('fix.fuel_charge') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Extra charge (BHD)') }}</label>
                            <input type="number" step="0.001" min="0" wire:model="fix.extra_charge" class="o-input w-full" placeholder="0.000">
                            @error('fix.extra_charge') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Extra charge note') }}</label>
                            <input type="text" wire:model="fix.extra_charge_note" class="o-input w-full">
                            @error('fix.extra_charge_note') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Reason for the correction') }} <span class="text-red-500">*</span></label>
                        <input type="text" wire:model="fix.reason" class="o-input w-full" placeholder="{{ __('e.g. the KM was typed in the fuel charge box') }}">
                        <p class="mt-1 text-xs text-chrome-400">{{ __('Kept in the activity log with the old and new figures and your name.') }}</p>
                        @error('fix.reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2 pt-1">
                        <button type="button" wire:click="closeReturnCorrection" class="o-btn-ghost">{{ __('Cancel') }}</button>
                        <button type="submit" class="o-btn-primary" wire:loading.attr="disabled">{{ __('Save correction') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- Return modal --}}
    @if ($showReturn)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" x-data x-on:keydown.escape.window="$wire.closeReturn()">
            <div class="absolute inset-0 bg-chrome-900/40" wire:click="closeReturn"></div>
            <div class="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-5 shadow-pop ring-1 ring-chrome-900/5">
                <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Return the car') }}</h3>
                <p class="mb-3 text-xs text-chrome-500">{{ __('Record the car’s condition on return. The KM updates the car.') }}</p>
                <form wire:submit.prevent="confirmReturn" class="space-y-3">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Return KM') }} <span class="text-red-500">*</span></label>
                            <input type="number" wire:model="return_km" min="{{ $savedOrder?->handover_km ?? 0 }}" class="o-input w-full">
                            @error('return_km') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Return fuel') }}</label>
                            <select wire:model="return_fuel" class="o-input w-full">
                                @foreach ($fuelLevels as $f)<option value="{{ $f['value'] }}">{{ __($f['label']) }}</option>@endforeach
                            </select>
                            @if ($receivedFuel && $receivedFuel !== '—')
                                <p class="mt-1 text-xs text-chrome-400">{{ __('Received at') }} <span class="font-medium text-chrome-600">{{ $receivedFuel }}</span> — {{ __('should return the same') }}</p>
                            @endif
                            @error('return_fuel') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    {{-- Fuel shortfall charge: employee enters the refuel amount; a flat service fee is added. --}}
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Fuel charge (BHD)') }}</label>
                        <input type="number" step="0.001" min="0" wire:model.live="fuel_charge" class="o-input w-full" placeholder="0.000">
                        <p class="mt-1 text-xs text-chrome-400">
                            {{ __('If returned with less fuel, enter the refuel cost. A :fee service fee is added.', ['fee' => ValueFormat::money(RentalOrder::FUEL_SERVICE_FEE)]) }}
                            @if ((float) ($fuel_charge ?: 0) > 0)
                                <span class="font-medium text-chrome-600">{{ __('Total charged') }}: {{ ValueFormat::money((float) $fuel_charge + RentalOrder::FUEL_SERVICE_FEE) }}</span>
                            @endif
                        </p>
                        @error('fuel_charge') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    {{-- Extra charge: an extra day, a fee, anything — VAT applies like the rental. --}}
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Extra charge (BHD)') }}</label>
                            <input type="number" step="0.001" min="0" wire:model.live="extra_charge" class="o-input w-full" placeholder="0.000">
                            @error('extra_charge') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('What for?') }}</label>
                            <input type="text" wire:model="extra_charge_note" maxlength="255" class="o-input w-full" placeholder="{{ __('e.g. extra day') }}">
                            @error('extra_charge_note') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    @if ((float) ($extra_charge ?: 0) > 0)
                        <p class="-mt-1 text-xs text-chrome-400">{{ __('VAT applies — added to the order total.') }}</p>
                    @endif
                    <label class="inline-flex items-center gap-2 text-sm text-chrome-700">
                        <input type="checkbox" wire:model.live="has_damage" class="rounded border-chrome-300 text-primary-600">
                        {{ __('Customer caused damage') }}
                    </label>
                    @if ($has_damage)
                        <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ __('Charge it now in “Extra charge” above; note any police/traffic report in the damage notes. Fines that arrive later go under the “Traffic fines” button.') }}</p>
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Damage notes') }} <span class="text-red-500">*</span></label>
                            <textarea wire:model="damage_notes" rows="2" class="o-input w-full" placeholder="{{ __('What was damaged…') }}"></textarea>
                            @error('damage_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Damage video') }}</label>
                            <x-stream-video-upload target="damage_video_url" :url="$damage_video_url" />
                            <p class="mt-1 text-xs text-chrome-400">{{ __('Records the damage at return. Share the link with the team.') }}</p>
                            @error('damage_video_url') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif
                    {{-- Mandatory return video — the car's condition on return, captured every time. --}}
                    <div class="border-t border-chrome-100 pt-3">
                        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Return video') }} @unless ($isSuperAdmin)<span class="text-red-500">*</span>@endunless</label>
                        <x-stream-video-upload target="return_video_url" :url="$return_video_url" />
                        <p class="mt-1 text-xs text-chrome-400">@unless ($isSuperAdmin){{ __('Required. ') }}@endunless{{ __('Record the car on return. Share the link with the team.') }}</p>
                        @error('return_video_url') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2 pt-1">
                        <button type="button" wire:click="closeReturn" class="text-sm text-chrome-500 hover:text-chrome-700">{{ __('Cancel') }}</button>
                        <button type="submit" class="o-btn-primary">{{ __('Confirm & return') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ─────────────── Deposit received (counter) ─────────────── --}}
    @if ($showDepositReceive)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" x-data x-on:keydown.escape.window="$wire.closeDepositReceive()" data-deposit-receive-modal>
            <div class="absolute inset-0 bg-chrome-900/40" wire:click="closeDepositReceive"></div>
            <div class="relative w-full max-w-sm rounded-2xl bg-white p-5 shadow-xl">
                <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Deposit received') }}</h3>
                <p class="mb-3 text-xs text-chrome-500">{{ __('The refundable deposit the customer handed over. It is kept apart from the rental money and is not counted as income.') }}</p>
                <form wire:submit.prevent="confirmDepositReceive" class="space-y-3">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Amount') }}</label>
                        <input type="number" step="0.001" min="0" wire:model="depositReceiveAmount" class="o-input w-full" dir="ltr">
                        @error('depositReceiveAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Method') }}</label>
                        <select wire:model="depositReceiveMethod" class="o-input w-full">
                            @foreach ($depositMethods as $m)
                                <option value="{{ $m['value'] }}">{{ __($m['label']) }}</option>
                            @endforeach
                        </select>
                        @error('depositReceiveMethod') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Date') }}</label>
                        <input type="date" wire:model="depositReceiveDate" max="{{ now()->toDateString() }}" class="o-input w-full">
                        @error('depositReceiveDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex items-center justify-end gap-2 pt-1">
                        <button type="button" wire:click="closeDepositReceive" class="text-sm text-chrome-500 hover:text-chrome-700">{{ __('Cancel') }}</button>
                        <button type="submit" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Record deposit') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ─────────────── Settle deposit (accountant / super-admin) ─────────────── --}}
    @if ($showDeposit)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" x-data x-on:keydown.escape.window="$wire.closeDeposit()">
            <div class="absolute inset-0 bg-chrome-900/40" wire:click="closeDeposit"></div>
            <div class="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-5 shadow-pop ring-1 ring-chrome-900/5">
                <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Settle deposit') }}</h3>
                <p class="mb-3 text-xs text-chrome-500">{{ __('Return the :amount deposit, deduct part of it, or keep it all.', ['amount' => ValueFormat::money($savedOrder?->deposit ?? 0)]) }}</p>

                {{-- Recap of what was found at return + any traffic fine, so the deduction is informed. --}}
                @if ($savedOrder && ($savedOrder->has_damage || $savedOrder->extra_charge > 0 || $savedOrder->fuelChargeTotal() > 0 || $savedOrder->damage_video_url || $savedOrder->fines_amount > 0 || $savedOrder->finesCheckPending()))
                    <div class="mb-3 rounded-lg border border-amber-200 bg-amber-50/70 p-3 text-sm">
                        <p class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-amber-700">{{ __('From the return') }}</p>
                        @if ($savedOrder->has_damage)
                            <p class="text-red-600"><span class="font-semibold">{{ __('Damage reported') }}</span>{{ $savedOrder->damage_notes ? ' — ' . $savedOrder->damage_notes : '' }}</p>
                        @endif
                        @if ($savedOrder->extra_charge > 0)
                            <p class="text-chrome-700">{{ __('Extra charge') }}: <span class="font-medium text-amber-700">{{ ValueFormat::money($savedOrder->extra_charge) }}</span>{{ $savedOrder->extra_charge_note ? ' · ' . $savedOrder->extra_charge_note : '' }}</p>
                        @endif
                        @if ($savedOrder->fuelChargeTotal() > 0)
                            <p class="text-chrome-700">{{ __('Fuel charge') }}: <span class="font-medium text-amber-700">{{ ValueFormat::money($savedOrder->fuelChargeTotal()) }}</span></p>
                        @endif
                        @if ($savedOrder->fines_amount > 0)
                            <p class="text-chrome-700">{{ __('Traffic fine') }}: <span class="font-medium text-amber-700">{{ ValueFormat::money($savedOrder->fines_amount) }}</span>{{ $savedOrder->fines_notes ? ' · ' . $savedOrder->fines_notes : '' }}</p>
                        @elseif ($savedOrder->finesCheckPending())
                            <p class="font-medium text-amber-800">⚠ {{ __('Traffic fines not checked yet.') }}</p>
                        @endif
                        @if ($savedOrder->damage_video_url)
                            <a href="{{ $savedOrder->damage_video_url }}" target="_blank" rel="noopener" class="text-xs font-medium text-primary-700 hover:underline">{{ __('Damage video') }} ↗</a>
                        @endif
                    </div>
                @endif

                @if ($savedOrder && ! $savedOrder->depositHoldElapsed())
                    <p class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800" data-deposit-early>
                        {{ $savedOrder->depositHoldUntil()
                            ? __('The 14-day hold ends on :date. You are settling this deposit early.', ['date' => $savedOrder->depositHoldUntil()->format('Y-m-d')])
                            : __('The car is not back yet. You are settling this deposit early.') }}
                    </p>
                @endif

                <form wire:submit.prevent="confirmDeposit" class="space-y-3">
                    <div class="space-y-2">
                        @foreach (['refund' => __('Refund in full'), 'deduct' => __('Deduct an amount'), 'forfeit' => __('Non-refundable (keep it all)')] as $val => $label)
                            <label class="flex items-center gap-2 rounded-lg border border-chrome-200 px-3 py-2 text-sm text-chrome-700 has-[:checked]:border-primary-400 has-[:checked]:bg-primary-50">
                                <input type="radio" wire:model.live="depositOutcome" value="{{ $val }}" class="text-primary-600">
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>

                    @if ($depositOutcome === 'deduct')
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Amount to deduct (BHD)') }} <span class="text-red-500">*</span></label>
                            <input type="number" step="0.001" min="0" max="{{ $savedOrder?->deposit ?? 0 }}" wire:model.live="deposit_deducted" class="o-input w-full" placeholder="0.000">
                            @if ((float) ($deposit_deducted ?: 0) > 0)
                                <p class="mt-1 text-xs text-chrome-400">{{ __('Refunding') }} <span class="font-medium text-emerald-700">{{ ValueFormat::money(max(0, ($savedOrder?->deposit ?? 0) - (float) ($deposit_deducted ?: 0))) }}</span></p>
                            @endif
                            @error('deposit_deducted') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    @if ($depositOutcome !== 'refund')
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Reason') }} <span class="text-red-500">*</span></label>
                            <textarea wire:model="deposit_reason" rows="2" class="o-input w-full" placeholder="{{ __('Why is the deposit being deducted / kept…') }}"></textarea>
                            @error('deposit_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div x-data="{
                                 busy: false, error: '', previews: [],
                                 async upload(e) {
                                     this.busy = true; this.error = '';
                                     for (const file of Array.from(e.target.files)) {
                                         const data = new FormData(); data.append('file', file); data.append('bucket', 'rental_deposits');
                                         try {
                                             const r = await fetch(@js(route('form.upload-image')), { method: 'POST', headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json' }, body: data, credentials: 'same-origin' });
                                             if (!r.ok) { const j = await r.json().catch(() => ({})); this.error = (j.errors && j.errors.file && j.errors.file[0]) || j.message || @js(__('Upload failed.')); continue; }
                                             const j = await r.json(); this.previews.push(j.url); await $wire.call('addDepositPhoto', j.path);
                                         } catch (err) { this.error = err.message || @js(__('Upload failed.')); }
                                     }
                                     e.target.value = ''; this.busy = false;
                                 },
                             }">
                            <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Photos') }}</label>
                            <input type="file" multiple accept="image/*" @change="upload($event)" class="block w-full text-sm text-chrome-600 file:mr-3 file:rounded-lg file:border-0 file:bg-chrome-100 file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-chrome-700">
                            <p class="mt-1 text-xs text-chrome-400">{{ __('Attach photos of the damage / reason (recommended).') }}</p>
                            <p x-show="busy" class="mt-1 text-xs text-chrome-400">{{ __('Uploading…') }}</p>
                            <p x-show="error" x-text="error" class="mt-1 text-xs text-red-600"></p>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <template x-for="u in previews" :key="u">
                                    <img :src="u" class="size-14 rounded-lg object-cover ring-1 ring-chrome-900/10" alt="">
                                </template>
                            </div>
                        </div>
                    @endif

                    <div class="flex justify-end gap-2 pt-1">
                        <button type="button" wire:click="closeDeposit" class="text-sm text-chrome-500 hover:text-chrome-700">{{ __('Cancel') }}</button>
                        <button type="submit" class="o-btn-primary">{{ __('Confirm') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ─────────────── Traffic fines check (any staff/admin) ─────────────── --}}
    @if ($showFines)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" x-data x-on:keydown.escape.window="$wire.closeFines()">
            <div class="absolute inset-0 bg-chrome-900/40" wire:click="closeFines"></div>
            <div class="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-5 shadow-pop ring-1 ring-chrome-900/5">
                <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Traffic fines') }}</h3>
                <p class="mb-3 text-xs text-chrome-500">{{ __('Fines often arrive after the car is back. Record any fine from the rental period — or 0 if none — so the deposit can be settled correctly.') }}</p>
                <form wire:submit.prevent="recordFines" class="space-y-3">
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Fine amount (BHD)') }}</label>
                        <input type="number" step="0.001" min="0" wire:model="fines_amount" class="o-input w-full" placeholder="0.000">
                        @error('fines_amount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-chrome-400">{{ __('Leave 0 to confirm there were no fines.') }}</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Details / reference') }}</label>
                        <textarea wire:model="fines_notes" rows="2" class="o-input w-full" placeholder="{{ __('e.g. speeding fine, ticket no. …') }}"></textarea>
                        @error('fines_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    @if ($savedOrder && $savedOrder->fines_checked_at)
                        <p class="text-xs text-chrome-400">{{ __('Last checked :when', ['when' => $savedOrder->fines_checked_at->format('Y-m-d H:i')]) }}{{ $savedOrder->finesCheckedBy ? ' · ' . $savedOrder->finesCheckedBy->name : '' }}</p>
                    @endif
                    <div class="flex items-center justify-end gap-3 pt-1">
                        <button type="button" wire:click="closeFines" class="text-sm text-chrome-500 hover:text-chrome-700">{{ __('Cancel') }}</button>
                        <button type="submit" class="o-btn-primary">{{ __('Save check') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @script
    <script>
        // Ctrl/Cmd + S saves the order (same as "Add record") instead of the
        // browser's "save page" dialog.
        window.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) {
                e.preventDefault();
                if (! @js($locked)) {
                    $wire.save();
                }
            }
        });

        // On a failed save, jump to the first missing/invalid field and focus it.
        $wire.on('order-scroll-to-error', () => {
            requestAnimationFrame(() => {
                const msg = document.querySelector('.text-red-600');
                if (! msg) return;
                msg.scrollIntoView({ behavior: 'smooth', block: 'center' });
                const field = msg.closest('div')?.querySelector('input, select, textarea');
                if (field) field.focus({ preventScroll: true });
            });
        });
    </script>
    @endscript
</div>
