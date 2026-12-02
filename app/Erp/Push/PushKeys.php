<?php

declare(strict_types=1);

namespace App\Erp\Push;

use App\Erp\Settings\Setting;
use Illuminate\Support\Facades\Crypt;
use Minishlink\WebPush\VAPID;

/**
 * The key pair that signs this database's pop-up notifications (VAPID).
 * Made once, on first use, and kept in this database's settings — the private
 * half encrypted with the app key — so nothing has to be set up on the server.
 */
final class PushKeys
{
    public const PUBLIC = 'push.vapid_public';

    public const PRIVATE = 'push.vapid_private';

    /** @return array{public: string, private: string} */
    public function get(): array
    {
        $public = Setting::get(self::PUBLIC);
        $private = Setting::get(self::PRIVATE);

        if (is_string($public) && $public !== '' && is_string($private) && $private !== '') {
            return ['public' => $public, 'private' => Crypt::decryptString($private)];
        }

        $keys = VAPID::createVapidKeys();
        Setting::set(self::PUBLIC, $keys['publicKey']);
        Setting::set(self::PRIVATE, Crypt::encryptString($keys['privateKey']));

        return ['public' => $keys['publicKey'], 'private' => $keys['privateKey']];
    }

    public function publicKey(): string
    {
        return $this->get()['public'];
    }
}
