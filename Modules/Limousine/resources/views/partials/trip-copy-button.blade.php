{{-- The trip number that copies the trip's WhatsApp message. ONE button for
     every place a trip number copies (Bookings rows, the booking preview, the
     Car & driver box), so they cannot drift apart again.

     The message is NOT in the page. The press asks the server for it
     (data-copy-url) and copies the answer, then says which message it was:
     the driver's link message, or the full details because no driver is
     linked. It used to be drawn with the page, and a page can be far older
     than the trip: a phone keeps the ERP open for days, Back puts the previous
     screen on from memory, and somebody else may have named the driver since —
     so the old full message without the driver's links kept going out. Nothing
     is copied when the server cannot be asked; the button says so.
     tests/Feature/NoPreDrawnTripMessageTest.php keeps the message out of pages.

     A screen still running the script from before this button (the hours after
     the deploy of 2026-12-13) has no press(): the list loads itself again to
     get it ($reloads), the Car & driver box only says it did not copy, because
     a reload there could lose what is typed in the booking form. That branch
     can go once no such screen is left open.

     $leg (LimoLeg), $label, $class, $reloads (optional). --}}
<button type="button" x-data="{ done: false, failed: false, busy: false, kind: '' }"
        data-copy-url="{{ \Modules\Limousine\Support\TripCopy::url($leg) }}"
        data-copy-version="{{ \Modules\Limousine\Support\TripCopy::version($leg) }}"
        x-on:click="($store.limoTrip && $store.limoTrip.press) ? $store.limoTrip.press($el, $data, $wire) : {{ ($reloads ?? false) ? 'window.location.reload()' : '(failed = true)' }}"
        x-bind:aria-busy="busy"
        title="{{ __('Copy trip details for WhatsApp') }}"
        class="{{ $class }}">
    <span x-show="! done && ! failed" x-bind:class="busy && 'opacity-60'">{{ $label }}</span>
    <span x-show="done && kind === 'driver'" x-cloak class="text-emerald-600" data-copied-driver>✓ {{ __('Driver link copied') }}</span>
    <span x-show="done && kind !== 'driver'" x-cloak class="text-amber-700" data-copied-full>✓ {{ __('Full details copied — no driver linked') }}</span>
    <span x-show="failed" x-cloak class="text-red-600" data-copy-failed>✕ {{ __('Not copied — press again') }}</span>
</button>
