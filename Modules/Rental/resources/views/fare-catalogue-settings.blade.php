{{--
    Rent Car Fares → Website settings: the connection the WordPress plugin uses.
    Addresses and header names stay in English: they are copied byte for byte.
--}}
<div class="mx-auto max-w-3xl p-4 sm:p-6">
    <a href="{{ url('/app/rental/fare_car') }}" wire:navigate class="text-sm text-chrome-500 hover:text-chrome-700">← {{ __('Rent Car Fares') }}</a>

    <h1 class="mb-1 mt-3 text-lg font-bold text-chrome-900">{{ __('Website car catalogue') }}</h1>
    <p class="mb-4 text-sm text-chrome-500">{{ __('How the website reads the cars, prices and availability from this database.') }}</p>

    @if ($flash !== '')
        <p class="mb-3 rounded-xl bg-emerald-50 px-4 py-2 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">{{ $flash }}</p>
    @endif

    <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06]">
        <label class="flex items-start gap-3">
            <input type="checkbox" wire:model.live="enabled" class="mt-0.5 rounded border-chrome-300 text-primary-500 focus:ring-primary-500">
            <span>
                <span class="text-sm font-medium text-chrome-800">{{ __('Let the website read the car catalogue') }}</span>
                <span class="block text-xs text-chrome-500">{{ __('Off, the website gets nothing. Every request is checked against the shared secret below.') }}</span>
            </span>
        </label>
        @error('enabled') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

        <div class="mt-5">
            <label class="mb-1.5 block text-xs font-medium uppercase tracking-wide text-chrome-500" for="catalogue-secret">{{ __('Shared secret') }}</label>
            <div class="flex flex-wrap gap-2">
                <input id="catalogue-secret" type="text" wire:model="sharedSecret" class="o-input flex-1 font-mono text-sm" dir="ltr" autocomplete="off"
                       placeholder="{{ $hasSecret ? __('Leave blank to keep the one you have') : __('Generate one, or paste your own') }}">
                <button type="button" wire:click="generateSecret"
                        class="rounded-lg border border-chrome-200 px-3 py-1.5 text-sm font-medium text-chrome-700 transition hover:bg-chrome-50">{{ __('Generate') }}</button>
            </div>
            @error('sharedSecret') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            <p class="mt-1 text-xs text-chrome-500">{{ __('The same value goes into the WordPress plugin. It is stored encrypted and never shown again once saved.') }}</p>
            @if ($generated !== '')
                <p class="mt-2 rounded-xl bg-amber-50 px-4 py-2 text-xs text-amber-900 ring-1 ring-amber-200">{{ __('Copy this into WordPress now — it is not shown again after you save.') }}</p>
            @endif
        </div>

        <div class="mt-5">
            <label class="mb-1.5 block text-xs font-medium uppercase tracking-wide text-chrome-500" for="catalogue-site">{{ __('Website address') }}</label>
            <input id="catalogue-site" type="url" wire:model="siteUrl" class="o-input w-full font-mono text-sm" dir="ltr" placeholder="https://www.wanaan-bh.com">
            @error('siteUrl') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            <p class="mt-1 text-xs text-chrome-500">{{ __('When a car, price, picture, extra or delivery place changes, the ERP tells this website to fetch the new catalogue.') }}</p>
        </div>

        <div class="mt-6 border-t border-chrome-100 pt-5">
            <h2 class="text-sm font-semibold text-chrome-800">{{ __('Booking requests from the website') }}</h2>

            <label class="mb-1.5 mt-3 block text-xs font-medium uppercase tracking-wide text-chrome-500" for="booking-mode">{{ __('Booking mode') }}</label>
            <select id="booking-mode" wire:model="bookingMode" class="o-input w-full text-sm">
                <option value="request">{{ __('Request: the team confirms, then the customer gets a Tap payment link') }}</option>
                <option value="instant" disabled>{{ __('Instant: pay at once on the website (not available yet)') }}</option>
            </select>
            @error('bookingMode') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

            <label class="mb-1.5 mt-4 block text-xs font-medium uppercase tracking-wide text-chrome-500" for="notify-emails">{{ __('Email booking requests to') }}</label>
            <textarea id="notify-emails" wire:model="notifyEmails" rows="2" class="o-input w-full font-mono text-sm" dir="ltr" placeholder="info@wanaanbahrain.com"></textarea>
            @error('notifyEmails') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

            <label class="mb-1.5 mt-4 block text-xs font-medium uppercase tracking-wide text-chrome-500" for="manager-emails">{{ __('Remind after an hour') }}</label>
            <textarea id="manager-emails" wire:model="managerEmails" rows="2" class="o-input w-full font-mono text-sm" dir="ltr" placeholder="{{ __('Blank: the list above') }}"></textarea>
            @error('managerEmails') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            <p class="mt-1 text-xs text-chrome-500">{{ __('A request nobody confirmed or declined within an hour is emailed to these people once.') }}</p>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1.5 block text-xs font-medium uppercase tracking-wide text-chrome-500" for="link-expiry">{{ __('Payment link valid for (hours)') }}</label>
                    <input id="link-expiry" type="number" min="1" max="720" wire:model="linkExpiryHours" class="o-input w-full text-sm" dir="ltr">
                    @error('linkExpiryHours') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-chrome-500">{{ __('After this, an unpaid link is voided and the request waits for you again.') }}</p>
                </div>
                <div>
                    <label class="mb-1.5 block text-xs font-medium uppercase tracking-wide text-chrome-500" for="hourly-cap">{{ __('Most requests per hour') }}</label>
                    <input id="hourly-cap" type="number" min="1" max="500" wire:model="hourlyRequestCap" class="o-input w-full text-sm" dir="ltr">
                    @error('hourlyRequestCap') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-chrome-500">{{ __('All customers together. Stops a flood of fake requests.') }}</p>
                </div>
            </div>
        </div>

        <div class="mt-5 flex flex-wrap justify-end gap-2">
            <button type="button" wire:click="sendUpdate"
                    class="rounded-lg border border-chrome-200 px-3 py-1.5 text-sm font-medium text-chrome-700 transition hover:bg-chrome-50">{{ __('Tell the website now') }}</button>
            <button type="button" wire:click="save" class="o-btn-primary text-sm">{{ __('Save') }}</button>
        </div>
    </div>

    <div class="mt-4 rounded-2xl bg-chrome-50 p-5 ring-1 ring-chrome-200">
        <h2 class="text-sm font-semibold text-chrome-800">{{ __('What to put in WordPress') }}</h2>
        <dl class="mt-3 space-y-3 text-sm">
            <div>
                <dt class="text-xs font-medium uppercase tracking-wide text-chrome-400">{{ __('Address') }}</dt>
                <dd class="select-all break-all font-mono text-xs text-chrome-700" dir="ltr">{{ $apiBase }}</dd>
            </div>
            <div>
                <dt class="text-xs font-medium uppercase tracking-wide text-chrome-400">{{ __('Catalogue version') }}</dt>
                <dd class="font-mono text-xs text-chrome-700" dir="ltr">v{{ $version }}</dd>
            </div>
        </dl>
        <p class="mt-3 text-xs text-chrome-500">{{ __('Every request is signed with the shared secret. Nothing secret is stored in the plugin file itself.') }}</p>
    </div>
</div>
