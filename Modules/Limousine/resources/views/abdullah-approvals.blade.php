<div wire:poll.30s data-abdullah-approvals>
    @if ($reviewer)
        <div class="mb-3 flex justify-end">
            <a href="{{ url('/app/limousine/abdullah') }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-full bg-chrome-900 px-3 py-1 text-xs font-semibold text-primary-400 hover:bg-chrome-800" data-review-shortcut>
                <span>ع</span> {{ __('Abdullah\'s chats') }}
                @if ($openQuestions > 0)
                    <span class="rounded-full bg-red-600 px-1.5 text-[10px] text-white">{{ $openQuestions }}</span>
                @endif
            </a>
        </div>
    @endif
    @if ($notice !== '')
        <div class="mb-3 rounded-lg bg-emerald-50 px-4 py-2.5 text-sm font-medium text-emerald-800 ring-1 ring-emerald-200" data-approval-notice>{{ $notice }}</div>
    @endif

    @if ($rows->isNotEmpty())
        <section class="mb-4 rounded-2xl bg-amber-50 p-4 ring-1 ring-amber-200">
            <div class="mb-3 flex items-center gap-2">
                <span class="relative flex size-2.5"><span class="absolute inline-flex size-full animate-ping rounded-full bg-amber-400 opacity-75"></span><span class="relative inline-flex size-2.5 rounded-full bg-amber-500"></span></span>
                <h2 class="text-sm font-semibold text-amber-900">{{ __("Abdullah's sale — needs approval") }}</h2>
                <span class="rounded-full bg-amber-200 px-2 py-0.5 text-xs font-semibold text-amber-900">{{ $rows->count() }}</span>
            </div>
            <p class="mb-3 text-xs text-amber-800">{{ __('Abdullah took these on the website. Check a car and driver are free, then approve: the customer gets the Tap payment link straight away.') }}</p>

            <div class="space-y-3">
                @foreach ($rows as $booking)
                    @php $chat = $chats->get($booking->abdullah_chat_id); @endphp
                    <article class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-amber-200" data-approval-row="{{ $booking->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <a href="{{ url('/app/limousine/booking/' . $booking->id) }}" wire:navigate class="text-sm font-semibold text-chrome-900 hover:underline">{{ $booking->reference }}</a>
                                <span class="ms-2 rounded-full bg-primary-100 px-2 py-0.5 text-[11px] font-semibold text-primary-800">{{ __("Abdullah's sale") }}</span>
                                <div class="mt-1 text-sm text-chrome-700">{{ $booking->pax_name }} · <span dir="ltr">{{ $booking->pax_contact }}</span>@if ($booking->email) · {{ $booking->email }}@endif</div>
                            </div>
                            <div class="text-end">
                                <div class="text-base font-semibold text-chrome-900">{{ \App\Erp\Money\Currencies::format((float) $booking->amount) }}</div>
                            </div>
                        </div>

                        <ul class="mt-3 space-y-1 text-sm text-chrome-700">
                            @foreach ($booking->legs as $leg)
                                <li data-approval-trip>
                                    <span class="font-medium">{{ __('Trip :n', ['n' => $loop->iteration]) }}:</span>
                                    {{ $leg->start_at ? \Illuminate\Support\Carbon::parse($leg->start_at)->format('d M, H:i') : '—' }}
                                    · {{ $leg->from_location }}@if ($leg->to_location) → {{ $leg->to_location }}@endif
                                    · <span class="text-chrome-500">{{ $leg->vehicle_details }}</span>
                                </li>
                            @endforeach
                        </ul>

                        @if ($chat?->summary)
                            <p class="mt-3 whitespace-pre-line rounded-lg bg-chrome-50 p-2.5 text-xs text-chrome-700" data-approval-summary>{{ $chat->summary }}</p>
                        @endif

                        @if ($declining === $booking->id)
                            <div class="mt-3 flex flex-wrap items-center gap-2">
                                <input type="text" wire:model="reason" maxlength="190" placeholder="{{ __('Why? (the customer sees this)') }}" class="o-input flex-1">
                                <button type="button" wire:click="decline" wire:loading.attr="disabled" class="o-btn-ghost text-red-700">{{ __('Decline') }}</button>
                                <button type="button" wire:click="$set('declining', null)" class="o-btn-ghost">{{ __('Back') }}</button>
                            </div>
                        @else
                            <div class="mt-3 flex flex-wrap gap-2">
                                <button type="button" wire:click="approve({{ $booking->id }})" wire:loading.attr="disabled" class="o-btn-primary" data-approve>{{ __('Approve and send payment link') }}</button>
                                <button type="button" wire:click="startDecline({{ $booking->id }})" class="o-btn-ghost" data-decline>{{ __('Decline') }}</button>
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @endif
</div>
