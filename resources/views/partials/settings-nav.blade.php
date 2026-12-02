@php
    /** @var string $active */
    // A page that forgets to say which tab it is shows no tab open, not a 500.
    $active = $active ?? '';
    $authUser = \Illuminate\Support\Facades\Auth::user();
    $isAdmin = $authUser instanceof \App\Models\User && $authUser->isAdmin();

    $installedModule = fn (string $name): bool => \App\Models\Ir\IrModule::query()
        ->where('name', $name)
        ->where('state', \App\Erp\Enums\ModuleState::Installed)
        ->exists();

    $sections = [
        ['key' => 'general', 'label' => 'General', 'url' => route('settings')],
    ];

    // Integration tabs are admin-only — the inner pages also `abort 403`, but
    // hiding the pill avoids a misleading entry point for cashiers.
    // Every email a customer receives: look, signature, wording, sending.
    if ($isAdmin) {
        $sections[] = ['key' => 'customer_emails', 'label' => 'Customer emails', 'url' => url('/app/settings/customer-emails')];
    }

    if ($isAdmin && $installedModule('whatsapp')) {
        $sections[] = ['key' => 'whatsapp', 'label' => 'WhatsApp', 'url' => url('/app/settings/whatsapp')];

        // The staff assistant quotes + books limousine trips, so it only makes
        // sense where Limousine runs too.
        if ($installedModule('limousine')) {
            $sections[] = ['key' => 'whatsapp_assistant', 'label' => 'WhatsApp assistant', 'url' => url('/app/settings/whatsapp-assistant')];
        }
    }

    if ($isAdmin && $installedModule('woocommerce')) {
        $sections[] = ['key' => 'woocommerce', 'label' => 'WooCommerce', 'url' => url('/app/settings/woocommerce')];
    }

    if ($isAdmin && $installedModule('limousine')) {
        $sections[] = ['key' => 'limo_portal', 'label' => 'Service Portal', 'url' => url('/app/settings/limo-portal')];
        $sections[] = ['key' => 'limo_crew', 'label' => 'Driver details', 'url' => url('/app/settings/limo-crew-alerts')];
    }

    // How the website sends car-rental bookings in. Its own secret, separate
    // from the limousine portal's — see RentalPortalConfiguration.
    if ($isAdmin && $installedModule('rental')) {
        $sections[] = ['key' => 'web_bookings', 'label' => 'Web Bookings', 'url' => url('/app/settings/web-bookings')];
    }

    // Keys for the AI office to read this ERP: the owner only, since a key reads
    // every company it lists.
    if ($authUser instanceof \App\Models\User && $authUser->isSuperAdmin()) {
        $sections[] = ['key' => 'ai_office', 'label' => __('AI office'), 'url' => url('/app/settings/ai-office')];
        $sections[] = ['key' => 'abdullah', 'label' => __('Abdullah'), 'url' => url('/app/settings/abdullah')];
    }

    // The team's duties and scores: the owner only, never an ordinary admin.
    if (\App\Erp\Team\TeamAccess::isOwner($authUser instanceof \App\Models\User ? $authUser : null)) {
        $sections[] = ['key' => 'team', 'label' => __('Team'), 'url' => url('/app/settings/team')];
    }

    // Cloudflare Stream is a core integration (no module) — admin-only tab.
    if ($isAdmin) {
        $sections[] = ['key' => 'stream', 'label' => 'Cloudflare Stream', 'url' => url('/app/settings/stream')];
    }
@endphp

@if (count($sections) > 1)
    <div class="mb-5 flex flex-wrap gap-2">
        @foreach ($sections as $section)
            <a href="{{ $section['url'] }}" wire:navigate
                class="rounded-lg px-3 py-1.5 text-sm font-medium ring-1 transition
                    {{ $active === $section['key']
                        ? 'bg-primary-400 text-chrome-900 ring-primary-400'
                        : 'bg-white text-chrome-600 ring-chrome-200 hover:text-chrome-900' }}">
                {{ __($section['label']) }}
            </a>
        @endforeach
    </div>
@endif
