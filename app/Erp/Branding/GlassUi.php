<?php

declare(strict_types=1);

namespace App\Erp\Branding;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Which look each person sees: Modern (default), Glass or Classic. A person's own
 * choice (users.ui_theme), never a company setting, so it is fully reversible.
 * Screens used fast on tablets and phones stay Classic even in Glass (owner,
 * 2026-12-02): the POS register, kitchen screen and floor plan.
 */
final class GlassUi
{
    public const GLASS = 'glass';

    public const CLASSIC = 'classic';

    /** The same new layout as Glass, in solid matte colours: no blur, no photo. */
    public const MODERN = 'modern';

    /** Every look a person may pick. */
    public const LOOKS = [self::CLASSIC, self::GLASS, self::MODERN];

    /** Mirrors the choice for pages without a signed-in user (the login screen). */
    public const COOKIE = 'erp_ui';

    /** Route names that always render Classic. */
    public const CLASSIC_ONLY = ['pos.terminal', 'pos.terminal.table', 'pos.terminal.order', 'pos.kitchen', 'pos.floor'];

    public static function chosenBy(?User $user): string
    {
        if (! $user instanceof User) {
            return self::default();
        }

        // Empty (never chosen, or before the migration) → the default look.
        return self::normalise($user->getAttribute('ui_theme'));
    }

    /** The look this page renders in: classic, glass or modern. */
    public static function look(?Request $request = null): string
    {
        $request ??= request();
        $user = Auth::user();
        $choice = $user instanceof User ? self::chosenBy($user) : self::normalise($request->cookie(self::COOKIE));

        return $request->routeIs(...self::CLASSIC_ONLY) ? self::CLASSIC : $choice;
    }

    /** Whether this page renders in the new layout (Glass or Modern). */
    public static function active(?Request $request = null): bool
    {
        return self::look($request) !== self::CLASSIC;
    }

    /** A stored or submitted value, or the default look when it is not a known one. */
    public static function normalise(mixed $value): string
    {
        return is_string($value) && in_array($value, self::LOOKS, true) ? $value : self::default();
    }

    /** The look for anyone who has not chosen (config erp.ui_default; Modern). */
    public static function default(): string
    {
        $default = config('erp.ui_default');

        return is_string($default) && in_array($default, self::LOOKS, true) ? $default : self::MODERN;
    }

    /** Everyone signed in picks their own look, and can go back to Classic any time. */
    public static function maySwitch(?User $user): bool
    {
        return $user instanceof User;
    }

    /** The component style guide (/app/_ui) is a design tool for the owner only. */
    public static function maySeeGuide(?User $user): bool
    {
        return $user instanceof User && $user->isSuperAdmin();
    }
}
