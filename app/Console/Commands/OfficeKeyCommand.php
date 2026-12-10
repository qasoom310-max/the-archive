<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Erp\Office\OfficeTokens;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\OfficeToken;
use App\Models\Workspace;
use Illuminate\Console\Command;

/**
 * Keys for the AI office's read-only API (/api/office/v1).
 *
 *   php artisan office:key create "AI office" --workspace=main --workspace=wanaan
 *   php artisan office:key list
 *   php artisan office:key revoke 3
 *   php artisan office:key fare-seo 3            (allow Rent Car Fares SEO drafts; --off takes it away)
 *   php artisan office:key ad-calendar 3         (allow adding ad-calendar events; --off takes it away)
 *
 * The plain key is printed once, at create. Workspaces are given by id or slug.
 */
final class OfficeKeyCommand extends Command
{
    protected $signature = 'office:key {action : create, list, revoke, fare-seo or ad-calendar} {target? : the name (create), id (revoke), or id or name (fare-seo, ad-calendar)} {--workspace=* : a workspace id or slug the key may read; repeat for more} {--off : with fare-seo or ad-calendar: take the right away again}';

    protected $description = 'Create, list or revoke read-only keys for the AI office; switch the Rent Car Fares SEO-draft right or the ad-calendar right on or off';

    public function handle(OfficeTokens $tokens, WorkspaceManager $workspaces): int
    {
        $workspaces->ensureMain();

        return match ($this->argument('action')) {
            'create' => $this->create($tokens),
            'list' => $this->listKeys(),
            'revoke' => $this->revoke($tokens),
            'fare-seo' => $this->switchRight('may_write_fare_seo', 'fare-seo', 'Rent Car Fares SEO drafts'),
            'ad-calendar' => $this->switchRight('may_write_ad_calendar', 'ad-calendar', 'adding and editing its own ad-calendar events'),
            default => $this->failWith('Unknown action. Use create, list, revoke, fare-seo or ad-calendar.'),
        };
    }

    /**
     * Switch one write right on or off for a key: SEO drafts for Rent Car Fares
     * cards (fare-seo), or adding and editing its own ad-calendar events
     * (ad-calendar). Each right is separate. By key id, or by name (every live
     * key with that name, which is how the office's connect workflow finds its own).
     */
    private function switchRight(string $column, string $action, string $label): int
    {
        $target = trim((string) $this->argument('target'));
        if ($target === '') {
            return $this->failWith('Give the key id or name, e.g. office:key ' . $action . ' 3');
        }
        $keys = OfficeToken::query()->whereNull('revoked_at')
            ->where(ctype_digit($target) ? 'id' : 'name', ctype_digit($target) ? (int) $target : $target)->get();
        if ($keys->isEmpty()) {
            return $this->failWith('No live key "' . $target . '". See office:key list.');
        }

        $on = ! (bool) $this->option('off');
        foreach ($keys as $key) {
            $key->forceFill([$column => $on])->save();
            $this->info('Key #' . $key->id . ' "' . $key->name . '": ' . $label . ' ' . ($on ? 'ALLOWED' : 'not allowed') . '.');
        }

        return self::SUCCESS;
    }

    private function create(OfficeTokens $tokens): int
    {
        $name = trim((string) $this->argument('target'));
        if ($name === '') {
            return $this->failWith('Give the key a name, e.g. office:key create "AI office" --workspace=main');
        }

        /** @var list<string> $asked */
        $asked = (array) $this->option('workspace');
        if ($asked === []) {
            return $this->failWith('Name at least one --workspace (id or slug) the key may read.');
        }

        $ids = [];
        foreach ($asked as $value) {
            $workspace = Workspace::query()
                ->where(ctype_digit($value) ? 'id' : 'slug', $value)
                ->first();
            if (! $workspace instanceof Workspace) {
                return $this->failWith('No workspace "' . $value . '".');
            }
            $ids[] = (int) $workspace->id;
        }

        [$token, $plain] = $tokens->issue($name, $ids);

        $this->info('Key #' . $token->id . ' "' . $name . '" may read workspace(s): ' . implode(', ', $ids));
        $this->line('');
        $this->line($plain);
        $this->line('');
        $this->warn('Shown once. Store it in the office app\'s .env, never in chat or git.');

        return self::SUCCESS;
    }

    private function listKeys(): int
    {
        $rows = OfficeToken::query()->orderBy('id')->get()->map(static fn (OfficeToken $t): array => [
            $t->id,
            $t->name,
            implode(', ', $t->workspace_ids),
            $t->mayWriteFareSeo() ? 'yes' : 'no',
            $t->mayWriteAdCalendar() ? 'yes' : 'no',
            $t->last_used_at?->format('Y-m-d H:i') ?? 'never',
            $t->isRevoked() ? 'revoked ' . $t->revoked_at?->format('Y-m-d') : 'live',
        ])->all();

        $this->table(['#', 'Name', 'Workspaces', 'Fare SEO drafts', 'Ad calendar', 'Last used', 'State'], $rows);

        return self::SUCCESS;
    }

    private function revoke(OfficeTokens $tokens): int
    {
        $id = (string) $this->argument('target');
        $token = ctype_digit($id) ? OfficeToken::query()->find((int) $id) : null;
        if (! $token instanceof OfficeToken) {
            return $this->failWith('No key #' . $id . '. See office:key list.');
        }

        $tokens->revoke($token);
        $this->info('Key #' . $token->id . ' revoked. It stops working at once.');

        return self::SUCCESS;
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
