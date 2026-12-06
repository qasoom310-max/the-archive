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
        ], [], ['siteUrl' => __('Website address'), 'sharedSecret' => __('Shared secret')]);

        // The ERP itself calls this address: only a public website (no IPs,
        // no private network, no user:password@). Checked again at each ping.
        if (trim($this->siteUrl) !== '' && ($problem = SafeWebsiteUrl::problem(trim($this->siteUrl))) !== null) {
            $this->addError('siteUrl', __($problem));

            return;
        }

        $config = RentalCatalogueConfiguration::current();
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
