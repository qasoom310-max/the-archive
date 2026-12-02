<?php

declare(strict_types=1);

namespace App\Erp\Push;

use App\Models\PushSubscription;

/** Sends pop-up notifications. Swapped for a fake in tests. */
interface PushSender
{
    /**
     * @param  list<array{subscription: PushSubscription, payload: array<string, mixed>}>  $messages
     * @return list<string> endpoint hashes the browser says are gone (to delete)
     */
    public function send(array $messages): array;
}
