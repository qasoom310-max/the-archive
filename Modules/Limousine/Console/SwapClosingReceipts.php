<?php

declare(strict_types=1);

namespace Modules\Limousine\Console;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Backup\DatabaseBackup;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Modules\Limousine\Services\ClosingReceipts;
use RuntimeException;
use Throwable;

/**
 * `php artisan limo:swap-closing-receipts --workspace=7`
 *
 * Some old invoices were made to read Paid by typing a receipt with a note
 * saying "paid in old system": no money came in that day. This takes those
 * receipts out and lets the old system's own receipts pay the invoice instead,
 * wherever they cover it ({@see ClosingReceipts} has the rules). An invoice
 * they do not cover is left exactly as it is and listed.
 *
 * Without --change it takes the very same steps and then throws them away:
 * the report is exactly what --change would do. With --change it needs
 * --said-by (who decided) and --expect (the number of receipts the report
 * said it would take out), so nothing other than what was read gets saved. A
 * backup is taken first, and what was taken out is kept in a file.
 *
 * --undo puts the last saved swap back from that file (same two steps).
 *
 * IT PRINTS NAMES AND AMOUNTS. On the live server run it only through its
 * sealed workflow (swap-closing-receipts.yml), never into a log anyone can read.
 */
final class SwapClosingReceipts extends Command
{
    protected $signature = 'limo:swap-closing-receipts
        {--workspace= : The workspace id. Left out: the database this runs on}
        {--undo : Put the last saved swap back instead}
        {--change : Do it. Without it, nothing is changed}
        {--said-by= : With --change: the user id of who decided it}
        {--expect= : With --change: how many receipts the report said}';

    protected $description = 'Takes out receipts typed only to close an old invoice and lets the old system\'s receipts pay it. Prints names: sealed output only.';

    private const REASONS = [
        ClosingReceipts::LEFT_NO_INVOICE => 'the receipt is on no invoice',
        ClosingReceipts::LEFT_SEVERAL => 'a trip of the invoice is billed by another invoice too',
        ClosingReceipts::LEFT_NO_OLD => 'no old receipt was found for the trips of the invoice',
        ClosingReceipts::LEFT_COVERS_LESS => 'the old receipts cover less than the closing receipt did',
        ClosingReceipts::LEFT_OVER_TOTAL => 'the old receipts would put more than its total on the invoice',
        ClosingReceipts::LEFT_WOULD_CHANGE => 'the invoice or a trip would read differently',
        ClosingReceipts::LEFT_NOT_TAKEN_ON_TRIP => 'the receipt was typed on the invoice, so what it did to the trip is not certain',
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
            return $this->option('undo') === true ? $this->undo() : $this->swap();
        } catch (Throwable $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');

            return self::FAILURE;
        }
    }

    private function swap(): int
    {
        $service = app(ClosingReceipts::class);
        $change = $this->option('change') === true;
        $user = $change ? $this->decider() : null;

        // Read first, always: the saved run must match what the report said.
        $report = $service->swap(false);
        $this->report($report, $service->customerTotals());

        if (! $change) {
            $this->line('');
            $this->line('Listed only. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->expect($report['removed']['count']);
        if ($report['removed']['count'] === 0) {
            $this->line('');
            $this->line('There is nothing to take out. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->line('');
        $this->line('Backup taken: ' . basename(app(DatabaseBackup::class)->snapshot()));

        $done = $service->swap(true);
        if ($done['removed'] !== $report['removed'] || $done['linked'] !== $report['linked']) {
            // Saved all the same: say so loudly rather than pretend it matched.
            $this->warn('The saved run differs from the report above (someone was working at the same moment). Saved figures follow.');
            $this->report($done, $service->customerTotals());
        }

        app(ActivityLogger::class)->log(
            'closing_receipts_swapped',
            'Receipts',
            sprintf('%d receipts typed only to close an old invoice were taken out (%s). %d receipts of the old system (%s) now pay those %d invoices instead. Kept in %s. Decided by %s.',
                $done['removed']['count'], $this->money($done['removed']['amount']),
                $done['linked']['count'], $this->money($done['linked']['amount']),
                $done['invoices']['swapped'], basename((string) $done['kept']), (string) $user?->name),
            $user,
        );

        $this->line('Kept for undo: ' . basename((string) $done['kept']));
        $this->line('');
        $this->line(sprintf('Done. %d receipts taken out.', $done['removed']['count']));

        return self::SUCCESS;
    }

    private function undo(): int
    {
        $service = app(ClosingReceipts::class);
        $change = $this->option('change') === true;
        $user = $change ? $this->decider() : null;

        $would = $service->restore(false);
        $this->line(sprintf('The last saved swap (%s) took out %d receipts = %s, on %d invoices.',
            $would['file'], $would['count'], $this->money($would['amount']), $would['invoices']));

        if (! $change) {
            $this->line('Listed only. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->expect($would['count']);
        $this->line('Backup taken: ' . basename(app(DatabaseBackup::class)->snapshot()));
        $done = $service->restore(true);

        app(ActivityLogger::class)->log(
            'closing_receipts_restored',
            'Receipts',
            sprintf('%d receipts typed to close an old invoice were put back (%s), %d invoices worked out again. Decided by %s.',
                $done['count'], $this->money($done['amount']), $done['invoices'], (string) $user?->name),
            $user,
        );
        $this->line(sprintf('Done. %d receipts are back.', $done['count']));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, float>  $customers
     */
    private function report(array $report, array $customers): void
    {
        $row = fn (string $label, int $count, float $amount): string => sprintf('  %-66s %6d  %14s', $label, $count, $this->money($amount));

        $this->line('RECEIPTS TYPED TO CLOSE AN OLD INVOICE (their own note says "old system")');
        $this->line($row('found', $report['found']['count'], $report['found']['amount']));
        $this->line($row('WILL BE TAKEN OUT', $report['removed']['count'], $report['removed']['amount']));
        $this->line($row('old receipts that pay those invoices instead', $report['linked']['count'], $report['linked']['amount']));
        $this->line(sprintf('  invoices swapped: %d (%d then paid in full, %d in part)',
            $report['invoices']['swapped'], $report['invoices']['paid'], $report['invoices']['part']));
        $this->line($row('trips whose advance comes back down by the closing amount', $report['trips']['count'], $report['trips']['amount']));

        $this->line('');
        $this->line('LEFT EXACTLY AS THEY ARE, because:');
        foreach ($report['left'] as $reason => $v) {
            $this->line($row(self::REASONS[$reason] ?? $reason, $v['count'], $v['amount']));
        }

        $this->line('');
        $this->line('THE PAYMENTS THEY CAME FROM (one line for each press)');
        foreach ($report['presses'] as $line) {
            $this->line('  ' . $line);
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
