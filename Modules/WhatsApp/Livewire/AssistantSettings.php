<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Livewire;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Modules\WhatsApp\Models\AssistantStaff;
use Modules\WhatsApp\Models\WhatsAppConfiguration;
use Throwable;

/**
 * Admin-only settings for the WhatsApp staff assistant: the master switch, the
 * AI key and model, the WhatsApp provider, and which WhatsApp numbers may use
 * it as which ERP user.
 *
 * Provider `meta` uses the WhatsApp tab's credentials. Provider `karzoun`
 * uses the number's Karzoun API key and webhook signing secret, entered here.
 * Every secret is write-only: never echoed back, and a blank box on save keeps
 * the stored one. English by design, like the other integration tabs.
 */
#[Layout('components.layouts.app')]
#[Title('WhatsApp assistant')]
final class AssistantSettings extends Component
{
    public bool $enabled = false;

    public string $aiModel = AssistantConfiguration::DEFAULT_MODEL;

    public string $aiApiKey = '';

    public bool $hasApiKey = false;

    public string $provider = AssistantConfiguration::PROVIDER_META;

    public string $karzounApiKey = '';

    public string $karzounWebhookSecret = '';

    public bool $hasKarzounKey = false;

    public bool $hasKarzounSecret = false;

    public string $newPhone = '';

    public ?int $newUserId = null;

    public bool $saved = false;

    public function mount(): void
    {
        $this->authorizeAdmin();

        $config = AssistantConfiguration::current();
        $this->enabled = (bool) $config->enabled;
        $this->aiModel = $config->model();
        $this->hasApiKey = trim((string) $config->ai_api_key) !== '';
        $this->loadProvider($config);
    }

    public function save(): void
    {
        $this->authorizeAdmin();

        $this->validate([
            'aiModel' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9.\-]+$/'],
            'provider' => ['required', 'in:' . AssistantConfiguration::PROVIDER_META . ',' . AssistantConfiguration::PROVIDER_KARZOUN],
            'karzounApiKey' => ['nullable', 'string', 'max:255'],
            'karzounWebhookSecret' => ['nullable', 'string', 'max:255'],
        ]);

        $config = AssistantConfiguration::current();
        $config->ai_model = trim($this->aiModel);
        $config->enabled = $this->enabled;

        if (trim($this->aiApiKey) !== '') {
            $config->ai_api_key = trim($this->aiApiKey);
        }

        $config->provider = $this->provider;
        if (trim($this->karzounApiKey) !== '') {
            $config->karzoun_api_key = trim($this->karzounApiKey);
        }
        if (trim($this->karzounWebhookSecret) !== '') {
            $config->karzoun_webhook_secret = trim($this->karzounWebhookSecret);
        }

        // The signing secret may stay empty: Karzoun shows it only after the
        // webhook URL is saved there. Until it is saved here, every real
        // message is refused, so the assistant stays silent, not open.
        if ($config->enabled && $config->usesKarzoun() && trim((string) $config->karzoun_api_key) === '') {
            $this->addError('enabled', 'Add the Karzoun API key before switching the assistant on.');

            return;
        }

        if ($config->enabled && trim((string) $config->ai_api_key) === '') {
            $this->addError('enabled', 'Add the Claude API key before switching the assistant on.');

            return;
        }

        $config->save();
        app(ActivityLogger::class)->log(
            'settings_updated',
            'WhatsApp assistant',
            ($config->enabled ? 'Assistant on' : 'Assistant off') . ' · ' . ($config->usesKarzoun() ? 'Karzoun' : 'Meta'),
        );

        $this->aiApiKey = '';
        $this->karzounApiKey = '';
        $this->karzounWebhookSecret = '';
        $this->loadProvider($config);
        $this->hasApiKey = trim((string) $config->ai_api_key) !== '';
        $this->saved = true;
    }

    public function addStaff(): void
    {
        $this->authorizeAdmin();

        $this->newPhone = AssistantStaff::normalise($this->newPhone);

        $this->validate([
            'newPhone' => ['required', 'string', 'min:8', 'max:15', 'unique:whatsapp_assistant_staff,phone'],
            'newUserId' => ['required', 'integer', 'exists:users,id'],
        ], [
            'newPhone.min' => 'Enter the full number with its country code, e.g. 97338467744.',
            'newPhone.unique' => 'That number is already authorised.',
        ]);

        $staff = AssistantStaff::query()->create(['phone' => $this->newPhone, 'user_id' => (int) $this->newUserId, 'active' => true]);
        app(ActivityLogger::class)->log('settings_updated', 'WhatsApp assistant', 'Authorised +' . $staff->phone);

        $this->newPhone = '';
        $this->newUserId = null;
    }

    public function removeStaff(int $id): void
    {
        $this->authorizeAdmin();

        $staff = AssistantStaff::query()->find($id);
        if ($staff === null) {
            return;
        }

        app(ActivityLogger::class)->log('settings_updated', 'WhatsApp assistant', 'Removed +' . $staff->phone);
        $staff->delete();
    }

    public function updated(string $name): void
    {
        if (! in_array($name, ['newPhone', 'newUserId'], true)) {
            $this->saved = false;
        }
    }

    public function render(): View
    {
        $workspaceId = null;
        try {
            $workspaceId = Schema::hasTable('workspaces') ? (int) app(WorkspaceManager::class)->current()->id : null;
        } catch (Throwable) {
            $workspaceId = null;
        }

        $meta = WhatsAppConfiguration::current();
        $config = AssistantConfiguration::current();

        return view('whatsapp::assistant-settings', [
            'staff' => AssistantStaff::query()->with('user')->orderBy('phone')->get(),
            'users' => User::query()->orderBy('name')->get(['id', 'name', 'email']),
            'webhookUrl' => $workspaceId !== null ? url('/integrations/whatsapp/' . $workspaceId . '/webhook') : null,
            'metaReady' => (string) $meta->phone_number_id !== '' && (string) $meta->access_token !== ''
                && (string) $meta->app_secret !== '' && (string) $meta->webhook_verify_token !== '',
            'karzounReady' => trim((string) $config->karzoun_api_key) !== '' && trim((string) $config->karzoun_webhook_secret) !== '',
        ]);
    }

    private function loadProvider(AssistantConfiguration $config): void
    {
        $this->provider = $config->usesKarzoun() ? AssistantConfiguration::PROVIDER_KARZOUN : AssistantConfiguration::PROVIDER_META;
        $this->hasKarzounKey = trim((string) $config->karzoun_api_key) !== '';
        $this->hasKarzounSecret = trim((string) $config->karzoun_webhook_secret) !== '';
    }

    private function authorizeAdmin(): void
    {
        $user = Auth::user();

        abort_unless($user instanceof User && $user->isAdmin(), 403, 'Settings are administrator-only.');
    }
}
