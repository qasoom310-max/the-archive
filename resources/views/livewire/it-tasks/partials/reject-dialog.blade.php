{{-- "Reject" asks why first: the reason is what the person who asked reads. --}}
@if ($rejectingId !== null)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.cancelReject()">
        <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.cancelReject()" data-reject-dialog>
            <h2 class="text-sm font-semibold text-chrome-800">{{ __('Reject task :number', ['number' => '#' . $rejectingId]) }}</h2>
            <p class="mt-1 text-xs text-chrome-500">{{ __('The person who asked gets an alert and reads this reason. The task stays on record and can be opened again.') }}</p>
            <label class="mb-1 mt-3 block text-sm font-medium text-chrome-700" for="it-reject-reason">{{ __('Why is it rejected?') }}</label>
            <textarea id="it-reject-reason" wire:model="rejectReason" rows="3" dir="auto" maxlength="1000" class="o-input w-full" data-reject-reason></textarea>
            @error('rejectReason')
                <p class="mt-1 text-xs font-medium text-red-600" data-reject-error>{{ $message }}</p>
            @enderror
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="cancelReject" class="o-btn-ghost">{{ __('Cancel') }}</button>
                <button type="button" wire:click="reject" wire:loading.attr="disabled" wire:target="reject" class="o-btn bg-red-600 text-white hover:bg-red-700" data-reject-confirm>{{ __('Reject the task') }}</button>
            </div>
        </div>
    </div>
@endif
