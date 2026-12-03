{{-- A booking whose details are held back from this user until every trip on
     it has a car and a driver (Modules\Limousine\Support\TripDetailsLock). Only
     what is needed to choose the crew is here; nothing else was loaded. --}}
<div class="mx-auto max-w-3xl p-4 sm:p-6" data-booking-locked>
    <x-form-breadcrumb :parent="__('Bookings')" :parent-url="url('/app/limousine/booking')" :current="$reference ?: __('Booking')" />

    <div class="mb-5 rounded-2xl bg-amber-50 p-4 text-sm text-amber-800 ring-1 ring-amber-200">
        <p class="font-semibold">🔒 {{ __('The details of this booking show once every trip on it has a car and a driver.') }}</p>
        <p class="mt-1">{{ __('Assign them below — the customer is sent their driver automatically as soon as you do.') }}</p>
    </div>

    @livewire(\Modules\Limousine\Livewire\TripCrewPanel::class, ['booking' => $bookingId, 'held' => true], key('trip-crew-held-' . $bookingId))
</div>
