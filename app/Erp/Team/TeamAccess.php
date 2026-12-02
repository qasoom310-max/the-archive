<?php

declare(strict_types=1);

namespace App\Erp\Team;

use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use Throwable;

/**
 * Who may open the team page and its reports: the owner only, never an
 * ordinary admin. Inside a second database the owner's account is a plain
 * admin copy, so the owner is also recognised by the email of a super admin
 * of the main database.
 */
final class TeamAccess
{
    public static function isOwner(?User $user): bool
    {
        if (! $user instanceof User || $user->isPaused()) {
            return false;
        }
        if ($user->isSuperAdmin()) {
            return true;
        }

        $email = strtolower(trim((string) $user->email));
        if ($email === '' || ! $user->isAdmin()) {
            return false;
        }

        try {
            $workspaces = app(WorkspaceManager::class);
            if ($workspaces->activeWorkspaceId() === null) {
                return false;
            }

            return (bool) $workspaces->withMain(static fn (): bool => User::query()
                ->where('is_super_admin', true)->whereRaw('lower(email) = ?', [$email])->exists());
        } catch (Throwable) {
            return false;
        }
    }
}
