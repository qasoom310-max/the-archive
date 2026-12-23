<div class="mt-8 border-t border-chrome-200 pt-6" data-mail-check>
    <h3 class="text-sm font-semibold text-chrome-900">{{ __('Email check') }}</h3>
    <p class="mt-1 text-xs text-chrome-500">{{ __('Sends one test email and shows what the mail server answered. Use it when a password email does not arrive.') }}</p>

    <dl class="mt-3 grid grid-cols-1 gap-x-6 gap-y-1 text-xs sm:grid-cols-2">
        <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Sending method') }}</dt><dd class="font-medium {{ $delivers ? 'text-chrome-900' : 'text-red-600' }}" dir="ltr">{{ $mailer }}</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Mail server') }}</dt><dd class="font-medium text-chrome-900" dir="ltr">{{ $host }}:{{ $port }}</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Signs in as') }}</dt><dd class="font-medium text-chrome-900" dir="ltr">{{ $mailbox !== '' ? $mailbox : '—' }}</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-chrome-500">{{ __('Sent from') }}</dt><dd class="font-medium text-chrome-900" dir="ltr">{{ $from }}</dd></div>
    </dl>

    @unless ($delivers)
        <p class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-xs font-medium text-red-700" data-mail-check-off>
            {{ __('This server is set to send no email at all. Emails are only written to a file. MAIL_MAILER must be "smtp" in the server settings file.') }}
        </p>
    @endunless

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
