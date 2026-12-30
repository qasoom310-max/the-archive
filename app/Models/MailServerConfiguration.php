<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The mailbox the whole system sends email through, when the owner has typed
 * one in Settings. It is kept on MAIN only: one server sends for every company
 * database. With no row, or with it switched off, the server's own settings
 * file decides, as before.
 *
 * @property string|null $host
 * @property int $port
 * @property string|null $username
 * @property string|null $password
 * @property bool $enabled
 * @property string $provider smtp|microsoft
 * @property string|null $ms_tenant_id
 * @property string|null $ms_client_id
 * @property string|null $ms_client_secret
 * @property \Illuminate\Support\Carbon|null $ms_secret_expires_on
 */
final class MailServerConfiguration extends Model
{
    public const SMTP = 'smtp';

    /** Microsoft 365's mail API, signed in as an approved app (no password). */
    public const MICROSOFT = 'microsoft';

    protected $table = 'mail_server_configuration';

    /** @var list<string> */
    protected $fillable = ['host', 'port', 'username', 'password', 'enabled', 'provider', 'ms_tenant_id', 'ms_client_id', 'ms_client_secret', 'ms_secret_expires_on'];

    /** @var array<string, mixed> */
    protected $attributes = ['port' => 587, 'enabled' => false, 'provider' => self::SMTP];

    public function getConnectionName(): string
    {
        return Workspace::$landlordConnection;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'ms_client_secret' => 'encrypted',
            'ms_secret_expires_on' => 'date',
            'port' => 'integer',
            'enabled' => 'boolean',
        ];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self();
    }

    public function usesMicrosoft(): bool
    {
        return $this->provider === self::MICROSOFT;
    }

    public function isComplete(): bool
    {
        if ($this->usesMicrosoft()) {
            return trim((string) $this->ms_tenant_id) !== ''
                && trim((string) $this->ms_client_id) !== ''
                && (string) $this->ms_client_secret !== ''
                && trim((string) $this->username) !== '';
        }

        return trim((string) $this->host) !== ''
            && trim((string) $this->username) !== ''
            && (string) $this->password !== ''
            && $this->port > 0;
    }

    public function isInUse(): bool
    {
        return $this->enabled && $this->isComplete();
    }
}
