<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ─────────────────────────────────────────────────────────────────────────
// Queue drainer. Hostinger Cloud doesn't run persistent processes, so
// `queue:work` daemonised via systemd isn't an option. Instead we hook
// Laravel's scheduler: a single `* * * * * php artisan schedule:run`
// cron entry in hPanel triggers this every minute, draining whatever
// queued jobs accumulated since the last tick.
//
// `--stop-when-empty` exits cleanly once the queue is drained so the
// process doesn't outlive its cron slot. `--max-time=50` caps wall time
// at 50s so a worker can't meaningfully outlive its 60s cron slot.
//
// DELIBERATELY NO `withoutOverlapping()` here. We learned the hard way
// (prod queue frozen 2026-05-26 → 2026-06-09): combined with
// `runInBackground()`, the host can kill the detached worker AFTER
// `schedule:run` returns but BEFORE the chained `schedule:finish`
// releases the overlap mutex — orphaning the lock. Once orphaned, every
// subsequent `schedule:run` (cron AND manual) silently skips `queue:work`,
// and the stuck mutex outlived even its 24h TTL (sat stuck for 14 days).
// `--max-time=50` already bounds the worker, and the `database` queue
// driver reserves rows so a brief two-worker overlap can't double-process
// a job — so overlap protection buys us nothing but this failure mode.
//
// Symptom of NOT having a worker wired at all: queued WhatsApp messages
// (`whatsapp_messages_log.status='queued'`) never advance to `sent`,
// even though the order Chatter shows the send was queued — the actual
// HTTP POST to Meta's Graph API lives in `SendWhatsAppMessage`, which
// needs a worker to dequeue it.
Schedule::command('queue:work --stop-when-empty --max-time=50')
    ->everyMinute()
    ->runInBackground();

// Daily housekeeping: drop rendered WhatsApp receipt PNGs older than
// 7 days. Meta typically fetches the image within seconds of the send
// (and never re-fetches), so anything past a week is just clutter on
// disk. Kept locally rather than pushed to S3 — Hostinger Cloud has
// plenty of headroom and the per-order PNG is ~80–150 KB.
Schedule::call(function (): void {
    $disk = \Illuminate\Support\Facades\Storage::disk('public');
    $bucket = \Modules\Pos\Services\PosReceiptImageRenderer::BUCKET;
    $cutoff = now()->subDays(7)->getTimestamp();

    foreach ($disk->files($bucket) as $path) {
        if ($disk->lastModified($path) < $cutoff) {
            $disk->delete($path);
        }
    }
})->daily()->name('prune-whatsapp-receipts')->withoutOverlapping();

// Daily: drop PDFs generated for the in-ERP assistant test chat (booking
// confirmations, quotations, invoices, service orders offered as a download
// there — see `Modules\WhatsApp\Assistant\WebReplySink`). These are meant to
// be downloaded once, right after the turn that produced them; anything
// older than a day is an abandoned tab.
Schedule::call(function (): void {
    $disk = \Illuminate\Support\Facades\Storage::disk('local');
    $cutoff = now()->subDay()->getTimestamp();

    foreach ($disk->allFiles(\Modules\WhatsApp\Assistant\WebReplySink::DOCUMENT_DIR) as $path) {
        if ($disk->lastModified($path) < $cutoff) {
            $disk->delete($path);
        }
    }
})->daily()->name('prune-whatsapp-assistant-chat-files')->withoutOverlapping();

// Daily: drop the chunks of video uploads that were abandoned part-way (a
// closed tab, a lost signal). A finished upload removes its own folder, so
// anything a day old is dead.
Schedule::call(function (): void {
    $disk = \Illuminate\Support\Facades\Storage::disk('local');
    $cutoff = now()->subDay()->getTimestamp();

    foreach ($disk->directories(\App\Http\Controllers\VideoUploadController::CHUNK_DIRECTORY) as $userFolder) {
        foreach ($disk->directories($userFolder) as $upload) {
            $files = $disk->files($upload);
            $newest = 0;
            foreach ($files as $file) {
                $newest = max($newest, $disk->lastModified($file));
            }
            if ($newest < $cutoff) {
                $disk->deleteDirectory($upload);
            }
        }
    }
})->daily()->name('prune-video-chunks')->withoutOverlapping();

// Daily: lapse per-phone customer discounts that have gone 90 days with no
// qualifying purchase. The rolling window (`pos_customer_discounts.expires_at`)
// is pushed forward on every paid order that uses the discount; once it lapses
// this sweep flips `active` off so the admin list shows it as inactive.
// (The register stops applying it the moment it expires regardless — see
// `PosCustomerDiscount::findForPhone()` — so a missed cron tick is harmless.)
// Guarded so it no-ops when the POS module isn't installed.
// Runs against EVERY database (Main + each workspace) — a second database's
// lapsed discounts otherwise kept showing as active for ever.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('pos_customer_discounts')) {
            return;
        }

        \Modules\Pos\Models\PosCustomerDiscount::deactivateLapsed();
    });
})->daily()->name('expire-customer-discounts')->withoutOverlapping();

// Limousine: the customer is promised their driver and car 12 hours before
// pick-up. Every five minutes, for every database running Limousine: send the
// details for trips that have both, and remind operations (every 10 minutes)
// and tell the owner (once) about trips that don't — see CrewNotices. Each
// database's own switch (Settings → Driver details) decides whether it sends.
// The lock expires after 10 minutes, so a crashed run can never block it for
// a day the way an orphaned default lock would.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('limo_crew_alert_configuration')
            || ! \Illuminate\Support\Facades\Schema::hasTable('whatsapp_configuration')) {
            return;
        }

        app(\Modules\Limousine\Services\CrewNotices::class)->run();
    });
})->everyFiveMinutes()->name('limo-crew-notices')->withoutOverlapping(10);

// Rent Car Fares step 4: a website booking request still waiting for the team
// an hour after it arrived emails the managers once — see FareBookingRequests.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('rental_fare_booking_requests')) {
            return;
        }

        $requests = app(\Modules\Rental\Services\FareBookingRequests::class);
        // Give back crashed confirms, void expired links, cancel drafts nobody
        // handled for a week (cancelled, never deleted) — then the reminder.
        $requests->sweep();
        $requests->remindOverdue();
    });
})->everyFiveMinutes()->name('rental-website-request-reminders')->withoutOverlapping(10);

// Car installments: on the day a payment is due, and every morning while it is
// late, one email to the owner and the accountant of each database — see
// CarInstallmentReminders. Every hour, so a missed run only delays it: each car
// is stamped once a day, and nothing goes out at night.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Modules\Rental\Services\CarInstallmentReminders::ready()) {
            return;
        }

        app(\Modules\Rental\Services\CarInstallmentReminders::class)->run();
    });
})->hourlyAt(5)->name('car-installment-reminders')->withoutOverlapping(10);

// A limousine trip booked on the website and paid only in part: about an hour
// before pick-up the customer is emailed what is still owed — see
// BalanceReminders. Once per booking; obeys the customer-email switch.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('limo_bookings')
            || ! \Illuminate\Support\Facades\Schema::hasColumn('limo_bookings', 'balance_reminded_at')) {
            return;
        }

        app(\Modules\Limousine\Services\BalanceReminders::class)->run();
    });
})->everyFiveMinutes()->name('limo-balance-reminders')->withoutOverlapping(10);

// The staff app (Android / iPhone): phone notifications to the ticked
// operations staff about trips inside the 12 hours still without a car or a
// driver, every 10 minutes until assigned, and to the owner once when the
// promise is missed — see AppCrewReminders. Free (Expo push), no Meta, and it
// only reaches people signed in to the app. Same 10-minute lock expiry as above.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('app_devices')
            || ! \Illuminate\Support\Facades\Schema::hasColumn('limo_legs', 'push_reminded_at')) {
            return;
        }

        app(\Modules\Limousine\Services\AppCrewReminders::class)->run();
    });
})->everyFiveMinutes()->name('app-crew-reminders')->withoutOverlapping(10);

// Abdullah: today's limousine trips still without a driver or car. Checked every
// minute; each trip is emailed to operations on the owner's timer (15 minutes,
// 12 times by default, set on Settings → Abdullah), then the owner is told.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('limo_legs')
            || ! \App\Erp\Abdullah\Abdullah::ready()) {
            return;
        }

        app(\Modules\Limousine\Services\AbdullahTrips::class)->run();
    });
})->everyMinute()->name('abdullah-trips')->withoutOverlapping(10);

// Abdullah: trips past their time whose driver has not pressed Start trip on his
// trip link. Each trip is reported once to operations.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('limo_trip_runs')
            || ! \App\Erp\Abdullah\Abdullah::ready()) {
            return;
        }

        app(\Modules\Limousine\Services\AbdullahTripStarts::class)->run();
    });
})->everyMinute()->name('abdullah-trip-starts')->withoutOverlapping(10);

// Abdullah on the website: emails the payment link to a customer who left the
// chat (5 min), asks the team to call when unpaid (1 hour), and clears website
// chats older than 3 days unless saved.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('abdullah_web_chats')) {
            return;
        }

        app(\Modules\Limousine\AbdullahWeb\WebFollowUp::class)->run();
    });
})->everyMinute()->name('abdullah-web-follow-up')->withoutOverlapping(10);

// Abdullah on the website, counted per day and kept for ever (owner,
// 2026-12-12): every hour, yesterday and the day before are counted again from
// the chats (still there: the wipe above needs more than 3 days), any older day
// with chats but no count yet is filled in (the first run), and older days'
// confirmed / paid follow their bookings — see WebDayStats. Only numbers: the
// chat wipe itself is unchanged.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('abdullah_web_chats')
            || ! \Illuminate\Support\Facades\Schema::hasTable('abdullah_web_days')) {
            return;
        }

        app(\Modules\Limousine\AbdullahWeb\WebDayStats::class)->run();
    });
})->hourlyAt(17)->name('abdullah-web-days')->withoutOverlapping(10);

// The app-store reviewers' made-up business (staff-app:review-demo): its trips
// dated from now again and put back as they started, so a reviewer always finds
// trips waiting for a car and driver. A no-op until the demo has been created.
// In-process for the same reason as the nightly backup below (no proc_open on the host).
Schedule::call(static fn () => \Illuminate\Support\Facades\Artisan::call('staff-app:review-demo', ['--refresh' => true]))->cron('0 */4 * * *')->name('staff-app-review-demo')->withoutOverlapping(30);

// Automated daily sales + stock PDF report. The cafe trades noon → 6 AM, so
// this fires at 6:10 AM (in the company timezone) and emails the report for the
// night that just closed (yesterday 12:00 → today 06:00) to the admin-managed
// recipient list. The timezone is read once at schedule-build time (guarded so
// it can't fail before the settings table exists); the window math + send are
// guarded again inside the closure so it no-ops with no POS / no recipients.
$reportTimezone = (string) config('app.timezone');

try {
    if (\Illuminate\Support\Facades\Schema::hasTable('ir_config_parameter')) {
        $companyTz = \App\Erp\Settings\Setting::get('company.timezone');
        if (is_string($companyTz) && $companyTz !== '') {
            $reportTimezone = $companyTz;
        }
    }
} catch (\Throwable) {
    // Settings unavailable (e.g. pre-migration) — fall back to app timezone.
}

// Sent for EVERY database (Main + each workspace), each with its own
// recipients, its own trading window and its own timezone — a second database
// never received its report at all. The schedule's own timezone is still Main's
// (one fixed fire time); each database's window maths uses its own setting.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('pos_orders')
            || ! \Illuminate\Support\Facades\Schema::hasTable('report_recipients')) {
            return;
        }

        app(\Modules\Pos\Services\DailyReport::class)->sendLastClosedReport();
    });
})->dailyAt('06:10')->timezone($reportTimezone)->name('daily-pos-report')->withoutOverlapping();

// Daily: permanently purge trashed (soft-deleted) workspaces whose 14-day
// retention window has elapsed — removes the SQLite file + the registry row.
// A deleted database is restorable until this runs. Guarded so it no-ops when
// the workspaces table is absent (e.g. pre-migration). Runs in-process, so
// withoutOverlapping() is safe here (unlike the runInBackground queue:work).
Schedule::call(function (): void {
    if (! \Illuminate\Support\Facades\Schema::hasTable('workspaces')) {
        return;
    }

    try {
        app(\App\Erp\Tenancy\WorkspaceManager::class)->purgeExpired();
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('Workspace purge failed: ' . $e->getMessage());
    }
})->dailyAt('03:30')->name('purge-expired-workspaces')->withoutOverlapping();

// Daily whole-database backup (the in-app "Hostinger backup"): snapshot EVERY
// database (Main + each tenant workspace) to a gzipped file and prune snapshots
// past the 14-day retention window. Restorable from the Activity Log. Fires just
// after midnight. Runs in-process, so withoutOverlapping() is safe. Depends on
// the same hPanel schedule:run cron as the other daily tasks.
//
// Schedule::call, NOT Schedule::command: a scheduled COMMAND is started as a
// separate process (proc_open), which the host has switched off since
// 2026-10-02. Every scheduled command failed from that day, once a run, with
// only a line in the log: no nightly backup was taken for 80 days before this
// was noticed (2026-12-20). A call runs inside the scheduler itself.
Schedule::call(static fn () => \Illuminate\Support\Facades\Artisan::call('backups:run'))
    ->dailyAt('00:05')->name('backup-databases')->withoutOverlapping();

// Pop-up notifications: every minute, for every database, send each person's
// NEW bell alerts to the computers where they turned pop-ups on (PushAlerts).
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        app(\App\Erp\Push\PushAlerts::class)->run();
    });
})->everyMinute()->name('push-alerts')->withoutOverlapping(5);

// The team page's duty checks: every ten minutes, in every database. Reminds the
// person before their day closes, then their lead, then the owner once a day;
// the Sunday score. Same 10-minute lock expiry as the jobs above.
Schedule::call(function (): void {
    \App\Erp\Tenancy\EachDatabase::run(static function (): void {
        if (! \Illuminate\Support\Facades\Schema::hasTable('team_duty_items')) {
            return;
        }

        app(\App\Erp\Team\TeamRun::class)->run();
    });
})->everyTenMinutes()->name('team-duties')->withoutOverlapping(10);

// Proof the server's timer is on: the team page warns the owner when it is not.
Schedule::call(static fn () => \App\Erp\Team\SchedulerHeartbeat::beat())->everyMinute()->name('scheduler-heartbeat');
