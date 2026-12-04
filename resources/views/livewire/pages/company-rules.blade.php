@php
    $money = static fn (int $amount): string => \App\Erp\Money\Currencies::format($amount, 'BHD');
@endphp
<div class="mx-auto max-w-3xl p-4 sm:p-6" data-company-rules>
    <div class="mb-5">
        <h1 class="text-xl font-bold text-chrome-900">{{ __('Wanaan rules') }}</h1>
        <p class="text-sm text-chrome-500">
            {{ __('Version') }} <span dir="ltr">{{ $version }}</span>
        </p>
    </div>

    @if ($mine !== null)
        <div class="mb-5 flex items-center gap-2 rounded-xl bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200" data-rules-accepted>
            <svg class="size-5 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-8 8a1 1 0 0 1-1.4 0l-4-4a1 1 0 1 1 1.4-1.4L8 12.6l7.3-7.3a1 1 0 0 1 1.4 0Z" clip-rule="evenodd"/></svg>
            <span>{{ __('You agreed to these rules on :date.', ['date' => $mine->accepted_at->isoFormat('DD-MMM-YY HH:mm')]) }}</span>
        </div>
    @else
        <div class="mb-5 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200" data-rules-pending>
            {{ __('Please read every section, then press "I have read and agree" at the bottom of the page.') }}
        </div>
    @endif

    {{-- Contents --}}
    <nav class="mb-6 rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5" aria-label="{{ __('Contents') }}">
        <ol class="list-decimal space-y-1 ps-5 text-sm text-chrome-700">
            @foreach ($sections as $section)
                <li><a href="#rules-{{ $section['key'] }}" class="hover:text-chrome-900 hover:underline">{{ __($section['title']) }}</a></li>
            @endforeach
        </ol>
    </nav>

    <div class="space-y-5">
        @foreach ($sections as $i => $section)
            <section id="rules-{{ $section['key'] }}" class="scroll-mt-4 rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5" wire:key="rules-{{ $section['key'] }}">
                <h2 class="mb-2 text-base font-bold text-chrome-900">{{ $i + 1 }}. {{ __($section['title']) }}</h2>
                <p class="mb-3 text-sm text-chrome-600">{{ __($section['intro']) }}</p>
                <ol class="space-y-2 text-sm text-chrome-800">
                    @foreach ($section['rules'] as $j => $rule)
                        <li class="flex gap-2">
                            <span class="shrink-0 font-semibold text-chrome-500">{{ $i + 1 }}.{{ $j + 1 }}</span>
                            <span>{{ __($rule) }}</span>
                        </li>
                    @endforeach
                </ol>

                @if ($section['key'] === 'vehicle_care')
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm" data-fines-table>
                            <thead>
                                <tr class="border-b border-chrome-200 text-chrome-500">
                                    <th class="py-2 pe-3 text-start font-medium">{{ __('Offence') }}</th>
                                    <th class="whitespace-nowrap py-2 pe-3 text-end font-medium">{{ __('Driver') }}</th>
                                    <th class="whitespace-nowrap py-2 text-end font-medium">{{ __('Customer') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($fines as $fine)
                                    <tr class="border-b border-chrome-100 last:border-0">
                                        <td class="py-2 pe-3 text-chrome-800">{{ __($fine['offence']) }}</td>
                                        <td class="whitespace-nowrap py-2 pe-3 text-end font-semibold text-chrome-900" dir="ltr">{{ $money($fine['driver']) }}</td>
                                        <td class="whitespace-nowrap py-2 text-end font-semibold text-chrome-900" dir="ltr">{{ $money($fine['customer']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if ($section['key'] === 'damage')
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm" data-loss-of-use-table>
                            <thead>
                                <tr class="border-b border-chrome-200 text-chrome-500">
                                    <th class="py-2 pe-3 text-start font-medium">{{ __('Car class') }}</th>
                                    <th class="whitespace-nowrap py-2 text-end font-medium">{{ __('Per day in the garage after the 3 days') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rates as $rate)
                                    <tr class="border-b border-chrome-100 last:border-0">
                                        <td class="py-2 pe-3 text-chrome-800">{{ __($rate['class']) }}</td>
                                        <td class="whitespace-nowrap py-2 text-end font-semibold text-chrome-900" dir="ltr">{{ $money($rate['per_day']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if ($section['key'] === 'duties')
                    <a href="{{ route('team.my_tasks') }}" wire:navigate
                       class="mt-4 inline-flex items-center gap-1 text-sm font-semibold text-chrome-800 hover:underline">
                        {{ __('Open My tasks') }} <span class="inline-block rtl:rotate-180">→</span>
                    </a>
                @endif
            </section>
        @endforeach
    </div>

    {{-- Agree --}}
    @if ($mine === null)
        <div class="mt-6 rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5" data-rules-agree>
            <label class="flex items-start gap-3 text-sm text-chrome-800">
                <input type="checkbox" wire:model="confirmRead" class="mt-0.5 size-4 rounded border-chrome-300">
                <span>{{ __('I have read every section of the Wanaan rules, I understand them, and I agree to follow them.') }}</span>
            </label>
            @error('confirmRead')
                <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
            @enderror
            <button type="button" wire:click="accept" wire:loading.attr="disabled"
                class="mt-4 rounded-md bg-primary-400 px-4 py-2 text-sm font-semibold text-chrome-900 hover:bg-primary-500 disabled:opacity-50">
                {{ __('I have read and agree') }}
            </button>
        </div>
    @endif

    {{-- Owner: who has agreed to this version --}}
    @if ($isOwner)
        <div class="mt-6 rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5" data-rules-roster>
            <h2 class="mb-3 text-base font-bold text-chrome-900">{{ __('Who has agreed to this version') }}</h2>
            <table class="w-full text-sm">
                <tbody>
                    @foreach ($roster as $row)
                        <tr class="border-b border-chrome-100 last:border-0">
                            <td class="py-2 pe-3 text-chrome-800" dir="auto">{{ $row['name'] }}</td>
                            <td class="py-2 text-end">
                                @if ($row['accepted_at'] !== null)
                                    <span class="text-emerald-700">{{ __('Agreed') }} · <span dir="ltr">{{ \Illuminate\Support\Carbon::parse($row['accepted_at'])->isoFormat('DD-MMM-YY HH:mm') }}</span></span>
                                @else
                                    <span class="font-semibold text-red-600">{{ __('Not yet') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
