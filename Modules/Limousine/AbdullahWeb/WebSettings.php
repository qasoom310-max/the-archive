<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use App\Erp\Settings\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * The owner's switches for Abdullah on the website (Settings → Abdullah →
 * On the website). Off until the owner turns it on.
 */
final class WebSettings
{
    public const DEFAULT_TEAM_EMAIL = 'info@wanaanbahrain.com';

    /** The office WhatsApp the customer is sent to (owner, 2026-12-02). */
    public const DEFAULT_WHATSAPP = '97339991869';

    /** Messages one customer may send before the team takes over (team history: 9 in 10 deals closed within 20). */
    public const DEFAULT_MAX_MESSAGES = 25;

    /** Whole-site safety cap per day, against scripted spam. */
    public const DEFAULT_DAILY_CAP_BHD = 30.0;

    /** AI replies written at the same moment, so staff screens never wait on the website. */
    public const MAX_AT_ONCE = 3;

    /** Website chats are kept this long unless saved (owner's rule). */
    public const KEEP_DAYS = 3;

    /** Emails to the team per hour, so nobody can flood the inbox through the chat. */
    public const TEAM_EMAILS_PER_HOUR = 30;

    /** Counts one team email; false once this hour's allowance is used. */
    public static function mayEmailTeam(): bool
    {
        $key = 'abdullah-web-team-mails-' . date('YmdH');
        Cache::add($key, 0, 3700);

        return (int) Cache::increment($key) <= self::TEAM_EMAILS_PER_HOUR;
    }

    /**
     * Who reviews Abdullah: answers his questions and writes lessons. The
     * owner's choice (2026-12-02): the owner, Mac and Via. Until the owner
     * picks on the settings page, that is every super admin plus the staff
     * whose first name is Mac or Via.
     *
     * @return list<int>
     */
    public static function reviewerIds(): array
    {
        $saved = Setting::get('abdullah.web.reviewers', null);
        if (is_array($saved)) {
            return array_values(array_unique(array_map('intval', $saved)));
        }
        if (is_string($saved) && $saved !== '') {
            $decoded = json_decode($saved, true);
            if (is_array($decoded)) {
                return array_values(array_unique(array_map('intval', $decoded)));
            }
        }

        $ids = [];
        foreach (User::query()->get(['id', 'name', 'is_super_admin']) as $user) {
            $first = strtolower((string) strtok(trim((string) $user->name), ' '));
            if ((bool) $user->is_super_admin || in_array($first, ['mac', 'via'], true)) {
                $ids[] = (int) $user->id;
            }
        }

        return $ids;
    }

    public static function isReviewer(?User $user): bool
    {
        return $user instanceof User && ($user->isSuperAdmin() || in_array((int) $user->id, self::reviewerIds(), true));
    }

    /**
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function reviewers(): \Illuminate\Support\Collection
    {
        $ids = self::reviewerIds();

        return User::query()->where(static fn ($q) => $q->whereIn('id', $ids === [] ? [0] : $ids)->orWhere('is_super_admin', true))->get();
    }

    /**
     * Chats started this month, kept apart from the chats themselves, which
     * are deleted after 3 days — so the owner's "cost per chat" stays right.
     */
    public static function countChat(): void
    {
        $key = 'abdullah.web.chats.' . date('Ym');
        Setting::set($key, (int) Setting::get($key, 0) + 1);
    }

    public static function chatsThisMonth(): int
    {
        return (int) Setting::get('abdullah.web.chats.' . date('Ym'), 0);
    }

    public static function enabled(): bool
    {
        return (bool) Setting::get('abdullah.web.enabled', false);
    }

    /**
     * May Abdullah approve his own normal-price website sale at night
     * (00:00 up to 06:00 company time)? On unless the owner switches it off
     * on Settings → Abdullah.
     */
    public static function nightApproval(): bool
    {
        return (bool) Setting::get('abdullah.web.night_approval', true);
    }

    public static function teamEmail(): string
    {
        $email = trim((string) Setting::get('abdullah.web.team_email', self::DEFAULT_TEAM_EMAIL));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
    }

    public static function whatsapp(): string
    {
        $digits = preg_replace('/\D+/', '', (string) Setting::get('abdullah.web.whatsapp', self::DEFAULT_WHATSAPP)) ?? '';

        return $digits !== '' ? $digits : self::DEFAULT_WHATSAPP;
    }

    public static function whatsappLink(): string
    {
        return 'https://wa.me/' . self::whatsapp();
    }

    public static function maxMessages(): int
    {
        return max(5, (int) Setting::get('abdullah.web.max_messages', self::DEFAULT_MAX_MESSAGES));
    }

    public static function dailyCapBhd(): float
    {
        return max(1.0, (float) Setting::get('abdullah.web.daily_cap', self::DEFAULT_DAILY_CAP_BHD));
    }
}
