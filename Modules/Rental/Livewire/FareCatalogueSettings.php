<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Rental\Models\RentalCatalogueConfiguration;
use Modules\Rental\Services\FareCatalogue;
use Modules\Rental\Support\SafeWebsiteUrl;

/**
 * The website car catalogue's connection (Rent Car Fares step 3): the switch
 * that opens the API, the shared secret the WordPress plugin signs with, and
 * the website address the ERP tells when something changed.
 *
 * Only people who may change Rent Car Fares (ticked "Can change Rent Car
 * Fares", or admins of Rent A Car) open it. The secret is write-only, like the
 * web-booking one: never shown again once saved; a blank field keeps it.
 */
#[Layout('components.layouts.app')]
#[Title('Website car catalogue')]
final class FareCatalogueSettings extends Component
{
    public bool $enabled = false;

    /** Write-only: never pre-filled with the stored secret. */
    public string $sharedSecret = '';

    public string $siteUrl = '';

    /** Step 4: request (built) | instant (not available yet). */
    public string $bookingMode = 'request';

    /** Who gets each website booking request, one per line or comma separated. */
    public string $notifyEmails = '';

    /** Who is reminded of a request still waiting after an hour (blank = the list above). */
    public string $managerEmails = '';

    /** Hours a payment link stays good (then voided on our side). */
    public int $linkExpiryHours = 48;

    /** Website booking requests accepted per hour, all customers together. */
    public int $hourlyRequestCap = 20;

    #[Locked]
    public bool $hasSecret = false;

    #[Locked]
    public string $generated = '';

    #[Locked]
    public string $flash = '';

    public function mount(): void
    {
        $this->authorizeEditor();
        $config = RentalCatalogueConfiguration::current();
        $this->enabled = (bool) $config->enabled;
        $this->siteUrl = (string) $config->site_url;
        $this->bookingMode = (string) ($config->booking_mode ?? 'request');
        $this->notifyEmails = (string) ($config->notify_emails ?? \Modules\Rental\Services\FareBookingRequests::DEFAULT_NOTIFY_EMAIL);
        $this->managerEmails = (string) ($config->manager_emails ?? '');
        $this->linkExpiryHours = (int) ($config->link_expiry_hours ?? 48);
        $this->hourlyRequestCap = (int) ($config->hourly_request_cap ?? 20);
        $this->hasSecret = (string) $config->shared_secret !== '';
    }

    private function authorizeEditor(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canEditRentFares(), 403);
    }

    public function generateSecret(): void
    {
        $this->authorizeEditor();
        $this->generated = bin2hex(random_bytes(32));
        $this->sharedSecret = $this->generated;
        $this->flash = '';
    }

    public function save(): void
    {
        $this->authorizeEditor();
        $this->validate([
            'siteUrl' => ['nullable', 'string', 'max:255', 'url', 'starts_with:https://'],
            'sharedSecret' => ['nullable', 'string', 'min:32', 'max:200'],
            'bookingMode' => ['required', 'in:request,instant'],
            'notifyEmails' => ['nullable', 'string', 'max:1000'],
            'managerEmails' => ['nullable', 'string', 'max:1000'],
            'linkExpiryHours' => ['required', 'integer', 'min:1', 'max:720'],
            'hourlyRequestCap' => ['required', 'integer', 'min:1', 'max:500'],
        ], [], ['bookingMode' => __('Booking mode'), 'notifyEmails' => __('Email booking requests to'), 'managerEmails' => __('Remind after an hour'), 'linkExpiryHours' => __('Payment link valid for (hours)'), 'hourlyRequestCap' => __('Most requests per hour'), 'siteUrl' => __('Website address'), 'sharedSecret' => __('Shared secret')]);

        // The ERP itself calls this address: only a public website (no IPs,
        // no private network, no user:password@). Checked again at each ping.
        if (trim($this->siteUrl) !== '' && ($problem = SafeWebsiteUrl::problem(trim($this->siteUrl))) !== null) {
            $this->addError('siteUrl', __($problem));

            return;
        }

        if ($this->bookingMode === RentalCatalogueConfiguration::MODE_INSTANT) {
            $this->addError('bookingMode', __('Instant booking is not available yet. Keep Request.'));

            return;
        }
        foreach (['notifyEmails', 'managerEmails'] as $field) {
            $raw = trim($this->{$field});
            if ($raw !== '' && \Modules\Rental\Services\FareBookingRequests::emails($raw) === []) {
                $this->addError($field, __('Enter one or more valid email addresses.'));

                return;
            }
        }

        $config = RentalCatalogueConfiguration::current();
        $config->booking_mode = $this->bookingMode;
        $config->link_expiry_hours = $this->linkExpiryHours;
        $config->hourly_request_cap = $this->hourlyRequestCap;
        $config->notify_emails = implode(', ', \Modules\Rental\Services\FareBookingRequests::emails($this->notifyEmails)) ?: null;
        $config->manager_emails = implode(', ', \Modules\Rental\Services\FareBookingRequests::emails($this->managerEmails)) ?: null;
        if (trim($this->sharedSecret) !== '') {
            $config->shared_secret = trim($this->sharedSecret);
        }
        $config->site_url = trim($this->siteUrl) === '' ? null : rtrim(trim($this->siteUrl), '/');
        $config->enabled = $this->enabled;

        if ($config->enabled && (string) $config->shared_secret === '') {
            $this->addError('enabled', __('Set a shared secret before switching the catalogue on.'));

            return;
        }
        $config->save();

        $this->sharedSecret = '';
        $this->generated = '';
        $this->hasSecret = (string) $config->shared_secret !== '';
        $this->flash = __('Saved.');
    }

    /** Tell the website now (skips the 5-second debounce), e.g. after it was down. */
    public function sendUpdate(): void
    {
        $this->authorizeEditor();
        $version = RentalCatalogueConfiguration::bumpVersion();
        $result = app(FareCatalogue::class)->ping($version, force: true);
        $this->flash = $result['sent'] ? __('The website was told about the latest catalogue.') : __('Not sent: :reason', ['reason' => $result['message']]);
    }

    public function updated(): void
    {
        $this->flash = '';
    }

    public function render(): View
    {
        // The API addresses every database by its workspace row id, Main included.
        try {
            $ws = (int) app(\App\Erp\Tenancy\WorkspaceManager::class)->current()->getKey();
        } catch (\Throwable) {
            $ws = null;
        }
        $base = url('/api/v1/workspaces/' . ($ws ?? '{ws}') . '/rent-cars');

        return view('rental::fare-catalogue-settings', [
            'apiBase' => $base,
            'workspaceId' => $ws,
            'version' => (int) RentalCatalogueConfiguration::current()->version,
        ]);
    }
}
