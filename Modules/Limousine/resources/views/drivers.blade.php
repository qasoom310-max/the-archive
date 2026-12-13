<div class="mx-auto max-w-7xl p-4 sm:p-6">
    {{-- The same people drive for both apps, so this list is shared with Rent A
         Car: a driver added or corrected here shows up there too. --}}
    <x-page-header :title="__('Drivers')" :subtitle="__('Shared with Rent A Car.')" icon="user" accent="indigo">
        <x-slot:actions>
            @if ($canManage)
                <button type="button" onclick="document.getElementById('import-drivers').classList.toggle('hidden')" class="o-btn-ghost">{{ __('Import') }}</button>
            @endif
            <a href="{{ url('/app/limousine/driver-names') }}" wire:navigate class="o-btn-ghost">{{ __('Old driver names') }}</a>
            <a href="{{ url('/app/limousine/driver/new') }}" wire:navigate class="o-btn-primary">
                <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 5a1 1 0 0 1 1 1v3h3a1 1 0 1 1 0 2h-3v3a1 1 0 1 1-2 0v-3H6a1 1 0 1 1 0-2h3V6a1 1 0 0 1 1-1Z"/></svg>
                {{ __('New') }}
            </a>
        </x-slot:actions>
    </x-page-header>

    {{-- Import drivers from a CSV (managers). Direct POST — Hostinger-safe.
         Same endpoint Rent A Car's Drivers page posts to: one shared store,
         one importer, never two ways to end up with duplicates. --}}
    @if ($canManage)
        <div id="import-drivers" class="mb-4 {{ $errors->any() ? '' : 'hidden' }} rounded-2xl border border-dashed border-chrome-300 bg-white p-4">
            <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Import drivers (CSV)') }}</h3>
            <p class="mb-3 text-xs text-chrome-500">{{ __('Columns: Name, CPR, License No, License Expiry, Phone, Nationality. Other columns are ignored. Duplicates (by CPR, then licence, then phone) are skipped.') }}</p>
            <form method="POST" action="{{ url('/app/rental/driver/import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
                @csrf
                <input type="hidden" name="redirect" value="/app/limousine/driver">
                <input type="file" name="file" accept=".csv,text/csv,text/plain" required class="text-sm">
                <button type="submit" class="o-btn-primary text-sm">{{ __('Import') }}</button>
            </form>
            @error('file')<p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
            @if (session('toast'))
                <p class="mt-2 text-xs font-medium text-emerald-600">{{ session('toast') }}</p>
            @endif
        </div>
    @endif

    {{-- Who holds a Wanaan authorization letter and until when. A driver takes
         his letter once from his trip link; the ones running out are on top. --}}
    @if ($papersReady)
        <section class="mb-4 rounded-2xl border border-chrome-200 bg-white p-4" data-authorizations>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h3 class="text-sm font-semibold text-chrome-800">{{ __('Driver authorizations') }}</h3>
                    <p class="text-xs text-chrome-500">{{ __('A driver downloads his letter once from his trip link. To give him another, issue a new one here.') }}</p>
                </div>
                @if ($canManage)
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="text-xs font-medium text-chrome-600">{{ __('Valid for (days)') }}
                            <span class="mt-1 flex gap-2">
                                <input type="number" min="1" max="366" wire:model="days" class="o-input w-20 text-sm">
                                <button type="button" wire:click="saveDays" class="o-btn-ghost text-sm">{{ __('Save') }}</button>
                            </span>
                        </label>
                        <label class="text-xs font-medium text-chrome-600">{{ __('Issue to a driver') }}
                            <span class="mt-1 flex gap-2">
                                <select wire:model="issueTo" class="o-input text-sm">
                                    <option value="">{{ __('Choose a driver') }}</option>
                                    @foreach ($allDrivers as $option)
                                        <option value="{{ $option->id }}">{{ $option->name }}</option>
                                    @endforeach
                                </select>
                                <button type="button" x-on:click="$wire.issueTo && $wire.issue($wire.issueTo)" class="o-btn-primary text-sm">{{ __('Issue') }}</button>
                            </span>
                        </label>
                    </div>
                @endif
            </div>
            @error('days')<p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
            @if ($notice !== '')
                <p class="mt-2 text-xs font-medium text-emerald-600" data-authorization-notice>{{ $notice }}</p>
            @endif

            @if ($board === [])
                <p class="mt-3 text-sm text-chrome-500">{{ __('No driver has an authorization yet.') }}</p>
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-chrome-200 text-start text-xs uppercase tracking-wide text-chrome-500">
                                <th class="py-2 pe-3 text-start font-semibold">{{ __('Driver') }}</th>
                                <th class="py-2 pe-3 text-start font-semibold">{{ __('Status') }}</th>
                                <th class="py-2 pe-3 text-start font-semibold">{{ __('Downloaded') }}</th>
                                <th class="py-2 pe-3 text-start font-semibold">{{ __('Valid until') }}</th>
                                <th class="py-2 text-end font-semibold"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($board as $row)
                                @php
                                    $authorization = $row['authorization'];
                                    [$label, $tone] = match ($row['state']) {
                                        'expired' => [__('Expired'), 'bg-red-100 text-red-800'],
                                        'ending' => [trans_choice('{1} Ends in 1 day|[2,*] Ends in :count days', $authorization->daysLeft()), 'bg-amber-100 text-amber-900'],
                                        'waiting' => [__('Issued, not downloaded yet'), 'bg-sky-100 text-sky-900'],
                                        default => [__('Valid'), 'bg-emerald-100 text-emerald-800'],
                                    };
                                @endphp
                                <tr class="border-b border-chrome-100 last:border-0" data-authorization-row="{{ $row['driver']->id }}" data-state="{{ $row['state'] }}">
                                    <td class="py-2 pe-3 font-medium text-chrome-900">{{ $row['driver']->name }}</td>
                                    <td class="py-2 pe-3"><span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $tone }}">{{ $label }}</span></td>
                                    <td class="py-2 pe-3 tabular-nums text-chrome-600">{{ $authorization->downloaded_at?->isoFormat('DD-MMM-YY HH:mm') ?? '—' }}</td>
                                    <td class="py-2 pe-3 tabular-nums text-chrome-600">{{ $authorization->valid_until->isoFormat('DD-MMM-YY') }}</td>
                                    <td class="py-2 text-end">
                                        @if ($canManage)
                                            <button type="button" wire:click="issue({{ $row['driver']->id }})"
                                                    wire:confirm="{{ __('Issue a new authorization for :name? He will be able to download it once.', ['name' => $row['driver']->name]) }}"
                                                    class="o-btn-ghost text-xs">{{ __('Issue again') }}</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    <livewire:views.list-view
        :model="\Modules\Limousine\Models\LimoDriver::class"
        model-key="limousine.driver"
        title="Drivers"
        :key="'limo-drivers'" />
</div>
