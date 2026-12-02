<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Erp\Branding\GlassUi;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/** Switch this person's look: Modern, Glass or Classic. Anyone signed in may. */
final class InterfaceController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && GlassUi::maySwitch($user), 403);

        $theme = GlassUi::normalise($request->input('theme'));
        $user->forceFill(['ui_theme' => $theme])->save();

        Cookie::queue(Cookie::make(GlassUi::COOKIE, $theme, 60 * 24 * 365, null, null, null, false));

        return redirect()->back();
    }
}
