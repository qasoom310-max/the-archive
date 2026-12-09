<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The staff assistant's own settings (single row, per database): the AI key,
 * the model, the master kill-switch, and which WhatsApp provider carries the
 * messages. With `meta` the credentials are the WhatsApp tab's
 * ({@see WhatsAppConfiguration}); with `karzoun` they are the two Karzoun
 * secrets here (the number's API key and its webhook signing secret).
 *
 * @property int $id
 * @property string|null $ai_api_key
 * @property string|null $ai_model
 * @property bool $enabled
 * @property string|null $provider
 * @property string|null $karzoun_api_key
 * @property string|null $karzoun_webhook_secret
 */
final class AssistantConfiguration extends Model
{
    public const DEFAULT_MODEL = 'claude-opus-5';

    public const PROVIDER_META = 'meta';

    public const PROVIDER_KARZOUN = 'karzoun';

    public const KARZOUN_BASE = 'https://waba.karzoun.chat';

    protected $table = 'whatsapp_assistant_configuration';

    /** @var list<string> */
    protected $fillable = ['ai_api_key', 'ai_model', 'enabled', 'provider', 'karzoun_api_key', 'karzoun_webhook_secret'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ai_api_key' => 'encrypted',
            'karzoun_api_key' => 'encrypted',
            'karzoun_webhook_secret' => 'encrypted',
            'enabled' => 'boolean',
        ];
    }

    public static function current(): self
    {
        return self::query()->firstOrNew([]);
    }

    public function model(): string
    {
        $model = trim((string) $this->ai_model);

        return $model !== '' ? $model : self::DEFAULT_MODEL;
    }

    /** Switched on AND able to think: a key is set. */
    public function isReady(): bool
    {
        return (bool) $this->enabled && trim((string) $this->ai_api_key) !== '';
    }

    /**
     * Karzoun only when chosen AND the column exists (a database not yet
     * migrated keeps talking to Meta).
     */
    public function usesKarzoun(): bool
    {
        return $this->getAttribute('provider') === self::PROVIDER_KARZOUN;
    }

    /** Karzoun chosen and both of its secrets entered. */
    public function karzounReady(): bool
    {
        return $this->usesKarzoun()
            && trim((string) $this->karzoun_api_key) !== ''
            && trim((string) $this->karzoun_webhook_secret) !== '';
    }
}
