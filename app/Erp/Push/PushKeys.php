<?php

declare(strict_types=1);

namespace App\Erp\Push;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Minishlink\WebPush\VAPID;
use RuntimeException;

/**
 * The ONE key pair that signs pop-up notifications for the whole site (VAPID).
 *
 * One for the site, not one per database: every database is served from the
 * same address, and a browser holds a single push subscription tied to one key.
 * Kept in storage/app/private (never touched by deploys), private half encrypted
 * with the app key. Made once, under a file lock so two first requests can't
 * each make a different pair.
 */
final class PushKeys
{
    public const FILE = 'push-vapid.json';

    /** @var array{public: string, private: string}|null */
    private ?array $cached = null;

    /** @return array{public: string, private: string} */
    public function get(): array
    {
        if ($this->cached !== null) {
            return $this->cached;
        }

        $disk = Storage::disk('local');
        $stored = $this->read();
        if ($stored === null) {
            $lockPath = $disk->path(self::FILE . '.lock');
            @mkdir(dirname($lockPath), 0775, true);
            $lock = fopen($lockPath, 'c');
            if ($lock === false) {
                throw new RuntimeException('Cannot lock the pop-up key file.');
            }
            try {
                flock($lock, LOCK_EX);
                $stored = $this->read(); // another request may have made it meanwhile
                if ($stored === null) {
                    $keys = VAPID::createVapidKeys();
                    $disk->put(self::FILE, (string) json_encode([
                        'public' => $keys['publicKey'],
                        'private' => Crypt::encryptString($keys['privateKey']),
                    ]));
                    $stored = $this->read();
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        if ($stored === null) {
            throw new RuntimeException('The pop-up key could not be stored.');
        }

        return $this->cached = $stored;
    }

    public function publicKey(): string
    {
        return $this->get()['public'];
    }

    /** @return array{public: string, private: string}|null */
    private function read(): ?array
    {
        $disk = Storage::disk('local');
        if (! $disk->exists(self::FILE)) {
            return null;
        }
        $data = json_decode((string) $disk->get(self::FILE), true);
        if (! is_array($data) || ! is_string($data['public'] ?? null) || ! is_string($data['private'] ?? null)) {
            return null;
        }

        return ['public' => $data['public'], 'private' => Crypt::decryptString($data['private'])];
    }
}
