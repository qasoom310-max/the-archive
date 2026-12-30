<?php

declare(strict_types=1);

namespace Modules\Limousine\Console;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Backup\DatabaseBackup;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Modules\Limousine\Services\LegacyReceiptBookings;
use RuntimeException;
use Throwable;

/**
 * `php artisan limo:tie-old-receipts --workspace=7`
 *
 * The old system's receipts were brought over before its bookings, so each
 * was saved alone with "Booking #N (not on file)" in its notes. This gives
 * each one the trip it names and, where it is certain, the invoice that bills
 * that trip ({@see LegacyReceiptBookings} has the rules).
 *
 * Without --change it takes the very same steps and then throws them away:
 * the report is exactly what --change would do. With --change it needs
 * --said-by (who decided) and --expect (the number of receipts the report
 * said it would tie), so nothing other than what was read gets saved. A
 * backup is taken first.
 *
 * --undo takes the links off again (same rules: a report first, then
 * --change with --said-by and --expect).
 *
 * IT PRINTS NAMES AND AMOUNTS. On the live server run it only through its
 * sealed workflow (tie-old-receipts.yml), never into a log anyone can read.
 */
final class TieOldReceipts extends Command
{
    protected $signature = 'limo:tie-old-receipts
        {--workspace= : The workspace id. Left out: the database this runs on}
        {--undo : Take the links off again instead}
        {--change : Do it. Without it, nothing is changed}
        {--said-by= : With --change: the user id of who decided it}
        {--expect= : With --change: how many receipts the report said}';

    protected $description = 'Gives the old system\'s receipts the trip and invoice they belong to. Prints names: sealed output only.';

    private const REASONS = [
        LegacyReceiptBookings::LEFT_NO_BOOKING => 'the booking number is not on file',
        LegacyReceiptBookings::LEFT_NOT_IMPORTED => 'that number is a booking made in this ERP, not the old trip',
        LegacyReceiptBookings::LEFT_OTHER_CUSTOMER => 'the receipt and the trip are under different customers',
        LegacyReceiptBookings::TRIP_ONLY_NO_INVOICE => 'the trip has no invoice',
        LegacyReceiptBookings::TRIP_ONLY_CANCELLED => 'the trip was cancelled',
        LegacyReceiptBookings::TRIP_ONLY_SEVERAL => 'more than one invoice bills the trip',
        LegacyReceiptBookings::TRIP_ONLY_INVOICE_CUSTOMER => 'the invoice is under another customer',
        LegacyReceiptBookings::TRIP_ONLY_OVER_TOTAL => 'the invoice would hold more than its total',
        LegacyReceiptBookings::TRIP_ONLY_TRIP_CHANGES => 'the trip would read differently',
    ];

    public function handle(WorkspaceManager $workspaces): int
    {
        $only = $this->option('workspace');
        if ($only === null || $only === '') {
            return $this->work();
        }

        if (! is_string($only) || ! ctype_digit($only)) {
            $this->error('The workspace must be a number.');

            return self::FAILURE;
        }

        // Never fall back to another database for a number that is not there.
        $workspace = $workspaces->all()->first(static fn (Workspace $w): bool => (int) $w->id === (int) $only);
        if (! $workspace instanceof Workspace) {
            $this->error('There is no workspace ' . $only . '. Nothing was changed.');

            return self::FAILURE;
        }

        if ($workspace->is_main) {
            return $this->work();
        }

        $path = $workspace->databasePath();
        if ($path === null || ! is_file($path)) {
            $this->error('The database file of workspace ' . $only . ' is missing. Nothing was changed.');

            return self::FAILURE;
        }

        return (int) $workspaces->withTenant($path, fn (): int => $this->work());
    }

    private function work(): int
    {
        try {
            return $this->option('undo') === true ? $this->undo() : $this->tie();
        } catch (Throwable $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');

            return self::FAILURE;
        }
    }

    private function tie(): int
    {
        $service = app(LegacyReceiptBookings::class);
        $change = $this->option('change') === true;
        $user = $change ? $this->decider() : null;

        // Read first, always: the saved run must match what the report said.
        $report = $service->tie(false);
        $this->report($report, $service->customerTotals());

        if (! $change) {
            $this->line('');
            $this->line('Listed only. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->expect($report['tied']['count']);
        if ($report['tied']['count'] === 0) {
            $this->line('');
            $this->line('There is nothing to tie. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->line('');
        $this->line('Backup taken: ' . basename(app(DatabaseBackup::class)->snapshot()));

        $done = $service->tie(true);
        if ($done['tied'] !== $report['tied'] || $done['to_invoice'] !== $report['to_invoice']) {
            // Saved all the same: say so loudly rather than pretend it matched.
            $this->warn('The saved run differs from the report above (someone was working at the same moment). Saved figures follow.');
            $this->report($done, $service->customerTotals());
        }

        app(ActivityLogger::class)->log(
            'old_receipts_tied',
            'Receipts',
            sprintf('%d receipts of the old system were tied to the trips they name (%s); %d of them also to their invoice (%s), %d invoices now paid in full and %d in part. Decided by %s.',
                $done['tied']['count'], $this->money($done['tied']['amount']),
                $done['to_invoice']['count'], $this->money($done['to_invoice']['amount']),
                $done['invoices']['paid'], $done['invoices']['part'], (string) $user?->name),
            $user,
        );

        $this->line('');
        $this->line(sprintf('Done. %d receipts tied.', $done['tied']['count']));

        return self::SUCCESS;
    }

    private function undo(): int
    {
        $service = app(LegacyReceiptBookings::class);
        $change = $this->option('change') === true;
        $user = $change ? $this->decider() : null;

        $would = $service->untie(false);
        $this->line(sprintf('Receipts tied to the trip their notes name: %d = %s, on %d invoices.',
            $would['count'], $this->money($would['amount']), $would['invoices']));

        if (! $change) {
            $this->line('Listed only. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->expect($would['count']);
        $this->line('Backup taken: ' . basename(app(DatabaseBackup::class)->snapshot()));
        $done = $service->untie(true);

        app(ActivityLogger::class)->log(
            'old_receipts_untied',
            'Receipts',
            sprintf('The link to trip and invoice was taken off %d receipts of the old system (%s), %d invoices worked out again. Decided by %s.',
                $done['count'], $this->money($done['amount']), $done['invoices'], (string) $user?->name),
            $user,
        );
        $this->line(sprintf('Done. %d receipts are alone again.', $done['count']));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, float>  $customers
     */
    private function report(array $report, array $customers): void
    {
        $row = fn (string $label, int $count, float $amount): string => sprintf('  %-66s %6d  %14s', $label, $count, $this->money($amount));

        $this->line('OLD RECEIPTS WAITING FOR THEIR TRIP');
        $this->line($row('found (no trip, no invoice, a booking number in the notes)', $report['found']['count'], $report['found']['amount']));
        $this->line($row('WILL BE TIED to the trip they name', $report['tied']['count'], $report['tied']['amount']));
        $this->line($row('  of which also to the invoice that bills the trip', $report['to_invoice']['count'], $report['to_invoice']['amount']));
        $this->line(sprintf('  invoices that take them: %d (%d then paid in full, %d in part)',
            $report['invoices']['touched'], $report['invoices']['paid'], $report['invoices']['part']));

        $this->line('');
        $this->line('TIED TO THE TRIP ONLY, because:');
        foreach ($report['trip_only'] as $reason => $v) {
            $this->line($row(self::REASONS[$reason] ?? $reason, $v['count'], $v['amount']));
        }
        $this->line('');
        $this->line('LEFT AS THEY ARE, because:');
        foreach ($report['left'] as $reason => $v) {
            $this->line($row(self::REASONS[$reason] ?? $reason, $v['count'], $v['amount']));
        }

        $b = $report['before'];
        $a = $report['after'];
        $this->line('');
        $this->line('WHAT MOVES AND WHAT DOES NOT                              before            after');
        $fig = fn (string $label, string $key, bool $money): string => sprintf('  %-48s %14s   %14s%s', $label,
            $money ? $this->money((float) $b[$key]) : (string) $b[$key],
            $money ? $this->money((float) $a[$key]) : (string) $a[$key],
            abs((float) $a[$key] - (float) $b[$key]) > 0.0005 ? '   <- moves' : '');
        $this->line($fig('receipts on file', 'receipts', false));
        $this->line($fig('all receipts together', 'receipts_total', true));
        $this->line($fig('trips on the Unpaid list', 'unpaid_trips', false));
        $this->line($fig('bookings still owing', 'unpaid_bookings', false));
        $this->line($fig('still owed on those bookings', 'unpaid_total', true));
        $this->line($fig('invoices with something left to pay', 'invoices_open', false));
        $this->line($fig('left to pay on all invoices', 'invoices_left', true));
        $this->line($fig('invoices paid in full', 'invoices_paid', false));
        if ($customers !== []) {
            $this->line(sprintf('  %-48s %14s   %14s%s', 'customers: can still be taken on their bills',
                $this->money($customers['owed_before']), $this->money($customers['owed_after']),
                abs($customers['owed_after'] - $customers['owed_before']) > 0.0005 ? '   <- moves' : ''));
            $this->line(sprintf('  %-48s %14s   %14s%s', 'customers: on bills but not counted',
                $this->money($customers['elsewhere_before']), $this->money($customers['elsewhere_after']),
                abs($customers['elsewhere_after'] - $customers['elsewhere_before']) > 0.0005 ? '   <- moves' : ''));
        }

        if ($report['customers'] !== []) {
            $this->line('');
            $this->line('CUSTOMERS WHOSE "CAN STILL BE TAKEN" FIGURE MOVES (' . count($report['customers']) . ')');
            foreach ($report['customers'] as $c) {
                $this->line(sprintf('  %-48s %14s   %14s', mb_substr((string) $c['name'], 0, 48), $this->money((float) $c['before']), $this->money((float) $c['after'])));
            }
        }

        foreach ($report['lists'] as $reason => $lines) {
            $this->line('');
            $this->line('LIST: ' . (self::REASONS[$reason] ?? $reason) . ' (' . count($lines) . ' lines shown)');
            foreach ($lines as $line) {
                $this->line('  ' . $line);
            }
        }
    }

    private function decider(): User
    {
        $saidBy = $this->option('said-by');
        $user = is_string($saidBy) && ctype_digit($saidBy) ? User::query()->find((int) $saidBy) : null;
        if (! $user instanceof User || trim((string) $user->name) === '') {
            throw new RuntimeException('--said-by must be the number of a user here.');
        }

        return $user;
    }

    private function expect(int $count): void
    {
        $expect = $this->option('expect');
        if (! is_string($expect) || ! ctype_digit($expect) || (int) $expect !== $count) {
            throw new RuntimeException(sprintf('--expect must be the number the report gives (%d).', $count));
        }
    }

    private function money(float $amount): string
    {
        return number_format($amount, 3, '.', ',');
    }
}
