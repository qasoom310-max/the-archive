<?php

declare(strict_types=1);

use App\Http\Controllers\FormFileUploadController;
use App\Http\Controllers\FormImageUploadController;
use App\Http\Controllers\PayslipPdfController;
use App\Http\Controllers\ProfileEmailVerificationController;
use App\Http\Controllers\ChooseWorkspaceController;
use App\Http\Controllers\SwitchWorkspaceController;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\ResetPassword;
use App\Livewire\Pages\ActivityLog;
use App\Livewire\Pages\AppFeatureSettings;
use App\Livewire\Pages\DailySummary;
use App\Livewire\Pages\CarIncomeSchedule;
use App\Livewire\Pages\Dashboard;
use App\Livewire\Pages\EmployeeForm;
use App\Livewire\Pages\EmployeePayroll;
use App\Livewire\Pages\Employees;
use App\Livewire\Pages\ModuleHome;
use App\Livewire\Pages\MonthlyProfit;
use App\Livewire\Pages\Payroll;
use App\Livewire\Pages\Playground;
use App\Livewire\Pages\SettingsPage;
use App\Livewire\Pages\UpdateDetail;
use App\Livewire\Pages\Updates;
use App\Livewire\ProfilePage;
use App\Livewire\WorkspacesPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// The staff app's public pages that the App Store and Google Play require — its
// privacy policy and how to have an account deleted. No sign-in, for anyone.
Route::view('/staff-app/privacy', 'staff-app.privacy')->name('staff-app.privacy');
Route::view('/staff-app/account-deletion', 'staff-app.account-deletion')->name('staff-app.account-deletion');
Route::post('/staff-app/account-deletion', [\App\Http\Controllers\StaffAppPageController::class, 'requestDeletion'])
    ->middleware('throttle:5,10')->name('staff-app.account-deletion.request');
Route::view('/staff-app/support', 'staff-app.support')->name('staff-app.support');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', Login::class)->name('login');

    // Locked out: ask for a reset link, then set the new password from it.
    // Guests always run against MAIN (SetActiveWorkspace short-circuits an
    // unauthenticated request), which is the database login authenticates
    // against - so the password rewritten here is the one that signs in.
    Route::get('/forgot-password', ForgotPassword::class)->name('password.request');
    Route::get('/reset-password/{token}', ResetPassword::class)->name('password.reset');
});

// A page that was refused (expired token, or a press that went to the wrong
// address) asks here for a fresh token and whether the person is still signed
// in, so it can carry on where it is, with what was typed, instead of being
// reloaded or sent to the dashboard. The reason it asked is written to the
// log: it is the only record of what was refused and from which screen.
Route::get('/page-token', function (\Illuminate\Http\Request $request): \Illuminate\Http\JsonResponse {
    if ($request->filled('why')) {
        \Illuminate\Support\Facades\Log::warning('Page renewed after a refusal', [
            'why' => substr((string) $request->query('why'), 0, 10),
            'went' => substr((string) $request->query('went'), 0, 120),
            'from' => (string) parse_url((string) $request->headers->get('referer', ''), PHP_URL_PATH),
            'user' => Auth::id(),
        ]);
    }

    return response()->json(['token' => csrf_token(), 'signed_in' => Auth::check()])
        ->header('Cache-Control', 'no-store, private');
})->middleware('throttle:30,1')->name('page-token');

Route::post('/logout', function (): RedirectResponse {
    Auth::logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();

    return redirect()->route('login');
})->middleware('auth')->name('logout');

// Idle sign-out: posted by the layout's inactivity timer after 1 hour
// without a key press, click or mouse movement on a laptop/desktop (phones
// are exempt - see the idle script in layouts/app.blade.php). The request
// attribute tells the Logout listener to audit it as an idle sign-out rather
// than a deliberate one.
Route::post('/logout/idle', function (): RedirectResponse {
    request()->attributes->set('idle_logout', true);
    Auth::logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();

    return redirect()->route('login')
        ->with('status', __('You were signed out after 1 hour of inactivity.'));
})->middleware('auth')->name('logout.idle');

// Email-change verification — public + signed (Laravel's `signed` middleware
// enforces the URL signature). The signed token IS the auth; no login
// required, so a user who clicks the link from another device / after
// signing out still completes verification. The controller additionally
// re-hashes the user's CURRENT `new_email` against the URL's `hash` so
// stale links (after a second email-change request) are refused.
Route::get('/profile/email/verify/{id}/{hash}', ProfileEmailVerificationController::class)
    ->middleware('signed')
    ->name('profile.email.verify');

Route::middleware('auth')->group(function (): void {
    Route::get('/', Dashboard::class)->name('dashboard');
    Route::get('/playground', Playground::class)->name('playground');

    // Owner's daily cash flow: sales vs purchases (admin-gated in the component).
    Route::get('/reports/daily-summary', DailySummary::class)->name('reports.daily_summary');

    // Owner's monthly P&L: sales − COGS − expenses, with recurring-bill tracking.
    Route::get('/reports/profit', MonthlyProfit::class)->name('reports.profit');

    // One schedule of what each car earned per month from Rent A Car and
    // Limousine together, against its yearly target (owner-gated in the component).
    Route::get('/reports/car-income', CarIncomeSchedule::class)->name('reports.car_income');

    // The quarterly VAT return in the NBR form's lines (owner, accountants, or given by name; gated in the component).
    Route::get('/reports/vat-return', \App\Livewire\Pages\VatReturnPage::class)->name('reports.vat_return');
    Route::get('/reports/vat-return/export', \App\Http\Controllers\VatReturnExportController::class)->name('reports.vat_return.export');

    // HR / payroll (each page is admin-gated in its component). More specific
    // suffix routes are declared before the bare /{id} so they aren't swallowed.
    Route::get('/hr/employees', Employees::class)->name('hr.employees');
    Route::get('/hr/payroll', Payroll::class)->name('hr.payroll');
    Route::get('/hr/employee/new', EmployeeForm::class)->name('hr.employee.create');
    Route::get('/hr/employee/{id}/payslip', PayslipPdfController::class)->whereNumber('id')->name('hr.employee.payslip');
    Route::get('/hr/employee/{id}/payroll', EmployeePayroll::class)->whereNumber('id')->name('hr.employee.payroll');
    Route::get('/hr/employee/{id}', EmployeeForm::class)->whereNumber('id')->name('hr.employee.edit');

    // Direct synchronous image upload for FormView image fields. Bypasses
    // Livewire's two-phase async upload mechanism (unreliable on shared
    // hosts that gate multipart POSTs through mod_security). Throttle
    // bounds disk-fill DoS by a logged-in user — 30 uploads/min/user is
    // generous for legitimate use (one upload per product edit).
    Route::post('/form/upload-image', FormImageUploadController::class)
        ->middleware('throttle:30,1')
        ->name('form.upload-image');

    // Document sibling of the image upload — accepts PDF + images for
    // FormView `file` widget fields. Same throttle (disk-fill DoS guard).
    Route::post('/form/upload-file', FormFileUploadController::class)
        ->middleware('throttle:30,1')
        ->name('form.upload-file');

    // Self-service profile settings — accessible from the user dropdown
    // in the topbar. Role display is read-only here; the admin user
    // resource is the entry point for editing other users' roles.
    Route::get('/profile', ProfilePage::class)->name('profile');
    // The look each person picks: Modern (default), Glass or Classic.
    Route::post('/interface', \App\Http\Controllers\InterfaceController::class)->name('interface');
    // Pop-up notifications on this computer (installed app or browser).
    Route::get('/push/key', [\App\Http\Controllers\PushController::class, 'key'])->name('push.key');
    Route::post('/push/subscribe', [\App\Http\Controllers\PushController::class, 'subscribe'])->middleware('throttle:20,1')->name('push.subscribe');
    Route::post('/push/unsubscribe', [\App\Http\Controllers\PushController::class, 'unsubscribe'])->middleware('throttle:20,1')->name('push.unsubscribe');
    Route::post('/push/status', [\App\Http\Controllers\PushController::class, 'status'])->middleware('throttle:60,1')->name('push.status');
    Route::get('/push/open/{workspace}', [\App\Http\Controllers\PushController::class, 'open'])->whereNumber('workspace')->name('push.open');
    // The Glass component kit, every component in every state (super admins).
    Route::get('/app/_ui', \App\Livewire\Pages\GlassStyleGuide::class)->name('glass.guide');

    // Multi-database ("My database") manager — admin-only. List/create/delete
    // is the Livewire page; switching is a plain GET so the cookie rides the
    // redirect (see SwitchWorkspaceController).
    Route::get('/workspaces', WorkspacesPage::class)->name('workspaces');
    Route::get('/workspaces/switch/{workspace}', SwitchWorkspaceController::class)
        ->whereNumber('workspace')->name('workspaces.switch');

    // Post-login database chooser — every sign-in lands here so the user picks
    // which business database to enter (instead of a stale cookie deciding).
    // Plain GET controller so the workspace cookie rides the redirect.
    Route::get('/choose', [ChooseWorkspaceController::class, 'index'])->name('workspaces.choose');
    Route::get('/choose/{workspace}', [ChooseWorkspaceController::class, 'enter'])
        ->whereNumber('workspace')->name('workspaces.enter');

    // "What's new" — every change to the system, for everyone signed in
    // (topbar megaphone icon). Entries are files in resources/updates/.
    Route::get('/updates', Updates::class)->name('updates');
    Route::get('/updates/{key}', UpdateDetail::class)
        ->where('key', '\d{4}-\d{2}-\d{2}-[a-z0-9-]+')->name('updates.show');
    // Before/after pictures. Served through the app, not from public/, so a
    // screenshot of the system is never readable without signing in.
    Route::get('/updates/{key}/image/{file}', \App\Http\Controllers\UpdateImageController::class)
        ->where('key', '\d{4}-\d{2}-\d{2}-[a-z0-9-]+')
        ->where('file', '[a-z0-9][a-z0-9-]*\.(png|jpg|jpeg|webp)')
        ->name('updates.image');
    // Admin-only audit trail (topbar activity icon). Component gates on admin.
    Route::get('/activity', ActivityLog::class)->name('activity');

    // Admin-only ad calendar: last year's sales as a heatmap, the selling
    // windows ahead, and when the ads must be live. Component gates on admin.
    Route::get('/calendar', \App\Livewire\Pages\AdCalendar::class)->name('calendar');

    // Saved logins for this database. Admin-gated in the component, with
    // owner-only entries excluded by the query for everyone else.
    Route::get('/logins', \App\Livewire\Pages\Vault::class)->name('vault');

    // Admin-only published fares — the single source the website reads over
    // the pricing API. Component gates on admin.
    Route::get('/fares', \App\Livewire\Pages\PricingManager::class)->name('pricing');

    // Admin-only prices agreed with companies. Never published to the
    // website; read by the staff assistant. Component gates on admin.
    Route::get('/corporate-rates', \App\Livewire\Pages\CorporateRates::class)->name('corporate-rates');

    // Admin-only database-backup download (the list + restore UI lives in the
    // Activity Log page). Before the /app/{module} wildcard so it isn't shadowed.
    Route::get('/app/backups/download', \App\Http\Controllers\BackupDownloadController::class)->name('backups.download');

    // Explicit before the /app/{module} wildcard so it wins.
    Route::get('/app/settings', SettingsPage::class)->name('settings');

    // Cloudflare Stream: admin settings tab + the browser uploader's two
    // endpoints (mint a one-time upload URL, then read the video's watch URL).
    Route::get('/app/settings/stream', \App\Livewire\Settings\StreamSettings::class)->name('stream.settings');
    Route::get('/app/settings/ai-office', \App\Livewire\Settings\OfficeKeys::class)->name('ai-office.settings');
    Route::get('/app/settings/abdullah', \App\Livewire\Settings\AbdullahSettings::class)->name('abdullah.settings');
    Route::get('/app/settings/team', \App\Livewire\Team\TeamPage::class)->name('team.settings');
    Route::get('/my-tasks', \App\Livewire\Team\MyTasks::class)->name('team.my_tasks');
    // Company rules for everyone signed in, with "I have read and agree".
    Route::get('/rules', \App\Livewire\Pages\CompanyRulesPage::class)->name('rules');
    // IT Department tasks: the team sends what it needs from IT, with pictures,
    // and IT answers there. Pictures go straight to the controller and stay on
    // the private disk (a screenshot can show customer data).
    Route::get('/it-tasks', \App\Livewire\ItTasks\ItTaskList::class)->name('it_tasks.index');
    Route::post('/it-tasks/picture', [\App\Http\Controllers\ItTaskPictureController::class, 'store'])
        ->middleware('throttle:60,1')->name('it_tasks.picture.store');
    Route::get('/it-tasks/picture/{file}', [\App\Http\Controllers\ItTaskPictureController::class, 'show'])
        ->whereNumber('file')->name('it_tasks.picture');
    Route::get('/it-tasks/{task}', \App\Livewire\ItTasks\ItTaskPage::class)
        ->whereNumber('task')->name('it_tasks.show');
    Route::get('/app/settings/abdullah/website', \App\Livewire\Settings\AbdullahWebsite::class)->name('abdullah.website');
    Route::post('/app/settings/abdullah/website/upload', \App\Http\Controllers\AbdullahChatUploadController::class)
        ->middleware('throttle:600,1')->name('abdullah.chat-upload');
    Route::get('/app/settings/customer-emails', \App\Livewire\Settings\CustomerEmailSettings::class)->name('customer-emails.settings');
    Route::post('/app/stream/upload-url', [\App\Http\Controllers\StreamUploadController::class, 'uploadUrl'])
        ->middleware('throttle:60,1')->name('stream.upload-url');
    Route::get('/app/stream/{uid}/info', [\App\Http\Controllers\StreamUploadController::class, 'info'])
        ->where('uid', '[A-Za-z0-9]+')->middleware('throttle:120,1')->name('stream.info');
    // The same uploader, storing on this server instead (config erp.video_storage
    // = local). Chunked, so the throttle is per chunk: 1,000 a minute is ~2 GB.
    Route::post('/app/video/upload-chunk', \App\Http\Controllers\VideoUploadController::class)
        ->middleware('throttle:1000,1')->name('video.upload-chunk');

    // Per-app feature toggles (the app's own "Settings" tab). Two-segment and
    // more specific than the /app/{module} home below; no module defines an
    // `/app/{module}/settings` route, so this owns the path.
    Route::get('/app/{module}/settings', AppFeatureSettings::class)
        ->where('module', '[A-Za-z0-9_-]+')
        ->name('app.feature-settings');

    // Downloads of any engine list export (Copy needs no route — it lifts
    // the rendered table client-side). {modelKey} is a dotted ir_model id
    // (e.g. "rental.vehicle"), so the constraint allows dots.
    Route::get('/app/export/{modelKey}/csv', [\App\Http\Controllers\ListExportController::class, 'csv'])
        ->where('modelKey', '[A-Za-z0-9_.]+')->name('list.export.csv');
    Route::get('/app/export/{modelKey}/excel', [\App\Http\Controllers\ListExportController::class, 'excel'])
        ->where('modelKey', '[A-Za-z0-9_.]+')->name('list.export.excel');
    Route::get('/app/export/{modelKey}/pdf', [\App\Http\Controllers\ListExportController::class, 'pdf'])
        ->where('modelKey', '[A-Za-z0-9_.]+')->name('list.export.pdf');
    Route::get('/app/export/{modelKey}/print', [\App\Http\Controllers\ListExportController::class, 'print'])
        ->where('modelKey', '[A-Za-z0-9_.]+')->name('list.export.print');

    Route::get('/app/{module}', ModuleHome::class)->name('module.home');
});

/*
 * Published fares, read by the Wanaan website server-to-server.
 *
 * Outside the `auth` group on purpose — WordPress has no session here. Its
 * only credential is the path-bound HMAC signature, verified in the
 * controller against that workspace's own shared secret, so a signature
 * minted for one database cannot read another's prices.
 */
Route::get('/api/v1/workspaces/{ws}/pricing', \App\Http\Controllers\PricingApiController::class)
    ->where('ws', '[0-9]+')
    ->middleware('throttle:60,1')
    ->name('api.pricing');

// Abdullah's chat on wanaan-bh.com. The browser talks to the WordPress plugin,
// which signs each turn (path-bound HMAC, the pricing API's scheme) and passes
// the visitor on. Every visitor arrives from the one WordPress server, so the
// throttle here is generous; the per-visitor limit is in the controller.
Route::post('/api/v1/workspaces/{ws}/abdullah/chat', \App\Http\Controllers\AbdullahWebChatController::class)
    ->where('ws', '[0-9]+')
    ->middleware('throttle:600,1')
    ->name('api.abdullah-chat');

// The cross-border empty-car offer (which departure hours are discounted),
// read by the website's search box. Same signing, with the query string
// signed too. Every visitor's search arrives from the one WordPress server,
// so the limit is higher than the fares read (the plugin also caches).
Route::get('/api/v1/workspaces/{ws}/border-offers', \App\Http\Controllers\BorderOffersApiController::class)
    ->where('ws', '[0-9]+')
    ->middleware('throttle:240,1')
    ->name('api.border-offers');
