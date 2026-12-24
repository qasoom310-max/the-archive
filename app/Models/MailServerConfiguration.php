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
 */
final class MailServerConfiguration extends Model
{
    protected $table = 'mail_server_configuration';

    /** @var list<string> */
    protected $fillable = ['host', 'port', 'username', 'password', 'enabled'];

    /** @var array<string, mixed> */
    protected $attributes = ['port' => 587, 'enabled' => false];

    public function getConnectionName(): string
    {
        return Workspace::$landlordConnection;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['password' => 'encrypted', 'port' => 'integer', 'enabled' => 'boolean'];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self();
    }

    public function isComplete(): bool
    {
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
