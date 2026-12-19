{{-- One "We pay :name for this trip" question in the Assign dialog: an
     amount, Not agreed yet, or Nothing to pay. An empty amount box is not an
     answer, so the three are choices and the amount box belongs to the first.

     $hook         'company' or 'driver' (data-pay-question)
     $name         who is paid, as the label says it
     $answerModel  the component property holding the answer
     $amountModel  the component property holding the typed amount; its
                   validation message is shown here
     $hint         one more line under the question, or '' --}}
<fieldset class="space-y-2" data-pay-question="{{ $hook }}" wire:key="assign-pay-{{ $hook }}">
    <legend class="mb-1 block text-sm font-medium text-chrome-700">{{ __('We pay :name for this trip (BD)', ['name' => $name]) }}</legend>

    {{-- Typing an amount picks this answer by itself, so nobody has to
         press the dot first. Only typing does: passing through the box with
         the Tab key must not undo one of the other two answers. --}}
    <label class="flex items-center gap-2">
        <input type="radio" name="assign-pay-{{ $hook }}" wire:model.live="{{ $answerModel }}" value="{{ \Modules\Limousine\Models\LimoLeg::PAY_AMOUNT }}"
               class="size-4 border-chrome-300 text-primary-600 focus:ring-primary-500" aria-label="{{ __('An amount') }}">
        <input type="number" step="any" min="0" inputmode="decimal" wire:model="{{ $amountModel }}" placeholder="0"
               x-on:input="$wire.{{ $answerModel }} = '{{ \Modules\Limousine\Models\LimoLeg::PAY_AMOUNT }}'"
               class="o-input w-28" aria-label="{{ __('Amount in BD') }}" data-pay-amount>
        <span class="text-sm text-chrome-600">{{ __('BD') }}</span>
    </label>
    <label class="flex items-center gap-2 text-sm text-chrome-700">
        <input type="radio" name="assign-pay-{{ $hook }}" wire:model.live="{{ $answerModel }}" value="{{ \Modules\Limousine\Models\LimoLeg::PAY_NOT_AGREED }}"
               class="size-4 border-chrome-300 text-primary-600 focus:ring-primary-500">
        {{ __('Not agreed yet') }}
    </label>
    <label class="flex items-center gap-2 text-sm text-chrome-700">
        <input type="radio" name="assign-pay-{{ $hook }}" wire:model.live="{{ $answerModel }}" value="{{ \Modules\Limousine\Models\LimoLeg::PAY_NOTHING }}"
               class="size-4 border-chrome-300 text-primary-600 focus:ring-primary-500">
        {{ __('Nothing to pay') }}
    </label>

    @error($amountModel) <p class="text-xs text-red-600" data-pay-error>{{ $message }}</p> @enderror
    @if ($hint !== '')
        <p class="text-xs text-chrome-500" data-pay-hint>{{ $hint }}</p>
    @endif
    <p class="text-xs text-chrome-500">{{ __('One of these three answers is needed to save. An empty box is not an answer.') }}</p>
</fieldset>
