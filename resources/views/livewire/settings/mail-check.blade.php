<div class="mt-8 border-t border-chrome-200 pt-6" data-mail-check>
    <h3 class="text-sm font-semibold text-chrome-900">{{ __('Email check') }}</h3>
    <p class="mt-1 text-xs text-chrome-500">{{ __('Sends one test email and shows what the mail server answered. Use it when a password email does not arrive.') }}</p>

    <dl class="mt-3 grid grid-cols-1 gap-x-6 gap-y-1 text-xs sm:grid-cols-2">
        <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Sending method') }}</dt><dd class="font-medium {{ $delivers ? 'text-chrome-900' : 'text-red-600' }}" dir="ltr">{{ $usesMicrosoft ? 'Microsoft 365' : $mailer }}</dd></div>
        @unless ($usesMicrosoft)
            <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Mail server') }}</dt><dd class="font-medium text-chrome-900" dir="ltr">{{ $serverHost }}:{{ $serverPort }}</dd></div>
        @endunless
        <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Signs in as') }}</dt><dd class="font-medium text-chrome-900" dir="ltr">{{ $mailbox !== '' ? $mailbox : '—' }}</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Sent from') }}</dt><dd class="font-medium text-chrome-900" dir="ltr">{{ $from }}</dd></div>
    </dl>

    @unless ($delivers)
        <p class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-xs font-medium text-red-700" data-mail-check-off>
            {{ __('This server is set to send no email at all. Emails are only written to a file. MAIL_MAILER must be "smtp" in the server settings file.') }}
        </p>
    @endunless

    <form wire:submit="saveMailbox" class="mt-5 rounded-lg border border-chrome-200 p-4" data-mailbox-form>
        <h4 class="text-xs font-semibold text-chrome-900">{{ __('Mailbox the system sends through') }}</h4>
        <p class="mt-1 text-xs text-chrome-500">{{ __('Type the mailbox details from your email provider. While this is switched on it replaces the server settings.') }}</p>

        <div class="mt-3 flex flex-wrap gap-4 text-xs font-medium text-chrome-800" data-mail-provider>
            <label class="flex items-center gap-2">
                <input type="radio" wire:model.live="provider" value="microsoft" class="border-chrome-300">
                {{ __('Microsoft 365 (recommended for Outlook / GoDaddy email)') }}
            </label>
            <label class="flex items-center gap-2">
                <input type="radio" wire:model.live="provider" value="smtp" class="border-chrome-300">
                {{ __('Mail server with a password (SMTP)') }}
            </label>
        </div>

        @if ($secretDaysLeft !== null && $secretDaysLeft <= 30)
            <p class="mt-3 rounded-lg px-3 py-2 text-xs font-medium {{ $secretDaysLeft < 0 ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-800' }}" data-secret-expiry>
                {{ $secretDaysLeft < 0
                    ? __('The Microsoft secret has expired. No email leaves the system until you make a new one in Entra and type it here.')
                    : __('The Microsoft secret stops working in :days days. Make a new one in Entra and type it here before then.', ['days' => $secretDaysLeft]) }}
            </p>
        @endif

        @if (session('mailbox_saved'))
            <p class="mt-3 rounded-lg bg-emerald-50 px-3 py-2 text-xs font-medium text-emerald-800">{{ session('mailbox_saved') }}</p>
        @endif

        @if ($provider === 'microsoft')
        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2" data-microsoft-fields wire:key="mail-fields-microsoft">
            <label class="block text-xs text-chrome-600">{{ __('Directory (tenant) ID') }}
                <input type="text" wire:model="tenantId" dir="ltr" autocomplete="off" class="o-input mt-1 w-full">
                @error('tenantId') <span class="mt-1 block text-red-600">{{ $message }}</span> @enderror
            </label>
            <label class="block text-xs text-chrome-600">{{ __('Application (client) ID') }}
                <input type="text" wire:model="clientId" dir="ltr" autocomplete="off" class="o-input mt-1 w-full">
                @error('clientId') <span class="mt-1 block text-red-600">{{ $message }}</span> @enderror
            </label>
            <label class="block text-xs text-chrome-600">{{ __('Client secret value') }}
                <input type="password" wire:model="clientSecret" dir="ltr" autocomplete="new-password"
                    placeholder="{{ $hasSecret ? __('Saved. Leave empty to keep it.') : '' }}" class="o-input mt-1 w-full">
                @error('clientSecret') <span class="mt-1 block text-red-600">{{ $message }}</span> @enderror
            </label>
            <label class="block text-xs text-chrome-600">{{ __('Secret expires on') }}
                <input type="date" wire:model="secretExpiresOn" class="o-input mt-1 w-full">
                @error('secretExpiresOn') <span class="mt-1 block text-red-600">{{ $message }}</span> @enderror
            </label>
            <label class="block text-xs text-chrome-600 sm:col-span-2">{{ __('Mailbox address') }}
                <input type="email" wire:model="username" dir="ltr" placeholder="name@example.com" autocomplete="off" class="o-input mt-1 w-full">
                <span class="mt-1 block text-chrome-500">{{ __('The mailbox the emails come from. Customers see this address.') }}</span>
                @error('username') <span class="mt-1 block text-red-600">{{ $message }}</span> @enderror
            </label>
        </div>
        @else
        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2" wire:key="mail-fields-smtp">
            <label class="block text-xs text-chrome-600">{{ __('Mail server') }}
                <input type="text" wire:model="host" dir="ltr" placeholder="smtp.office365.com" class="o-input mt-1 w-full">
                @error('host') <span class="mt-1 block text-red-600">{{ $message }}</span> @enderror
            </label>
            <label class="block text-xs text-chrome-600">{{ __('Port') }}
                <select wire:model="port" dir="ltr" class="o-input mt-1 w-full">
                    <option value="587">587</option>
                    <option value="465">465</option>
                    <option value="25">25</option>
                    <option value="2525">2525</option>
                </select>
                @error('port') <span class="mt-1 block text-red-600">{{ $message }}</span> @enderror
            </label>
            <label class="block text-xs text-chrome-600">{{ __('Mailbox address') }}
                <input type="email" wire:model="username" dir="ltr" placeholder="name@example.com" autocomplete="off" class="o-input mt-1 w-full">
                @error('username') <span class="mt-1 block text-red-600">{{ $message }}</span> @enderror
            </label>
            <label class="block text-xs text-chrome-600">{{ __('Mailbox password') }}
                <input type="password" wire:model="password" dir="ltr" autocomplete="new-password"
                    placeholder="{{ $hasPassword ? __('Saved. Leave empty to keep it.') : '' }}" class="o-input mt-1 w-full">
                @error('password') <span class="mt-1 block text-red-600">{{ $message }}</span> @enderror
            </label>
        </div>
        @endif

        <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
            <label class="flex items-center gap-2 text-xs font-medium text-chrome-800">
                <input type="checkbox" wire:model="enabled" class="rounded border-chrome-300" data-mailbox-switch>
                {{ __('Send through this mailbox') }}
            </label>
            <button type="submit" class="o-btn-primary" wire:loading.attr="disabled" wire:target="saveMailbox">{{ __('Save') }}</button>
        </div>
    </form>

    <form wire:submit="send" class="mt-4 flex flex-col gap-2 sm:flex-row sm:items-start">
        <div class="flex-1">
            <input type="email" wire:model="to" placeholder="name@example.com" dir="ltr" class="o-input w-full" aria-label="{{ __('Email') }}">
            @error('to') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </div>
        <button type="submit" class="o-btn-primary" wire:loading.attr="disabled" wire:target="send">
            <span wire:loading.remove wire:target="send">{{ __('Send a test email') }}</span>
            <span wire:loading wire:target="send">{{ __('Sending…') }}</span>
        </button>
    </form>

    @if ($result !== null)
        <div class="mt-3 rounded-lg px-3 py-2 text-xs {{ $result['ok'] ? 'bg-emerald-50 text-emerald-800' : 'bg-red-50 text-red-700' }}" data-mail-check-result>
            <p class="font-medium">{{ $result['summary'] }}</p>
            @if ($result['lines'] !== [])
                <p class="mt-2 text-chrome-500">{{ __('What the mail server answered:') }}</p>
                <pre class="mt-1 overflow-x-auto whitespace-pre-wrap text-start" dir="ltr">{{ implode("\n", $result['lines']) }}</pre>
            @endif
        </div>
    @endif
</div>
