<?php

declare(strict_types=1);

namespace App\Livewire\Navigation;

use App\Erp\Business\Features;
use App\Erp\Enums\ModuleState;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Models\Ir\IrModule;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * Global ⌘K / Ctrl+K command palette: fuzzy-jump to any app this database
 * exposes, or a navigation target. Designed to grow into record search &
 * server actions.
 */
final class CommandPalette extends Component
{
    public string $query = '';

    /**
     * Pages inside an app that people look for by a word that is not in the
     * page's name: the Coupons page is "the voucher page" at the desk. Offered
     * only once something is typed (the open list stays the apps), and only to
     * the people the page itself lets in.
     *
     * `model` is the key the page's tab is registered under; `words` is what
     * the typed text is matched against besides the name, in both languages.
     *
     * @var list<array{label: string, app: string, model: string, hint: string, path: string, words: string}>
     */
    private const PAGES = [[
        'label' => 'Coupons',
        'app' => 'limousine',
        'model' => AccessControl::COUPON_MODEL,
        'hint' => 'Vouchers a customer can spend on a booking',
        'path' => '/app/limousine/coupon',
        'words' => 'coupon coupons voucher vouchers قسيمة قسائم القسائم كوبون كوبونات',
    ]];

    /**
     * The searchable corpus (apps + core navigation targets + the pages above).
     *
     * @return list<array{label: string, group: string, hint: string, url: string, words?: string}>
     */
    private function corpus(): array
    {
        $items = [[
            'label' => 'Dashboard',
            'group' => 'Navigation',
            'hint' => 'Home',
            'url' => url('/'),
        ]];

        // For everybody signed in: where the team sends IT what it needs.
        if (\App\Erp\ItTasks\ItDesk::ready()) {
            $items[] = [
                'label' => 'IT Department tasks',
                'group' => 'Navigation',
                'hint' => 'Send a task to IT',
                'url' => url('/it-tasks'),
            ];
        }

        // Only the apps this database's business type exposes — the same gate as
        // the top app bar. Otherwise ⌘K would happily jump you into an app the
        // database doesn't run (e.g. Rent A Car in a perfume shop).
        $apps = IrModule::query()
            ->where('application', true)
            ->where('state', ModuleState::Installed)
            ->orderBy('sequence')
            ->get()
            ->filter(static fn (IrModule $app): bool => Features::moduleAllowed((string) $app->name));

        foreach ($apps as $app) {
            $items[] = [
                'label' => $app->display_name,
                'group' => 'Apps',
                'hint' => $app->summary ?? 'Open application',
                'url' => url('/app/' . $app->name),
            ];
        }

        if (trim($this->query) === '') {
            return $items;
        }

        foreach (self::PAGES as $page) {
            // The page's app must run in this database, and the person must be
            // let into the page: the same two checks its tab goes through.
            $app = $apps->firstWhere('name', $page['app']);
            if ($app === null || ! app(AccessControl::class)->allows(Auth::user(), $page['model'], Permission::Read)) {
                continue;
            }

            $items[] = [
                'label' => $page['label'],
                'group' => (string) $app->display_name,
                'hint' => $page['hint'],
                'url' => url($page['path']),
                'words' => $page['words'],
            ];
        }

        return $items;
    }

    /**
     * Subsequence fuzzy match: every query char must appear in order.
     * Lower score = better (earlier first match, tighter span).
     */
    private function score(string $haystack, string $needle): ?int
    {
        if ($needle === '') {
            return 0;
        }

        $haystack = Str::lower($haystack);
        $needle = Str::lower($needle);

        $pos = -1;
        $first = null;

        foreach (str_split($needle) as $char) {
            $found = strpos($haystack, $char, $pos + 1);

            if ($found === false) {
                return null;
            }

            $first ??= $found;
            $pos = $found;
        }

        return ($first ?? 0) * 100 + ($pos - ($first ?? 0));
    }

    /**
     * @return list<array{label: string, group: string, hint: string, url: string, words?: string}>
     */
    private function results(): array
    {
        $scored = [];

        foreach ($this->corpus() as $item) {
            $score = $this->score(trim($item['label'] . ' ' . $item['group'] . ' ' . ($item['words'] ?? '')), trim($this->query));

            if ($score !== null) {
                $scored[] = ['score' => $score, 'item' => $item];
            }
        }

        usort($scored, fn (array $a, array $b): int => $a['score'] <=> $b['score']);

        return array_map(fn (array $row): array => $row['item'], array_slice($scored, 0, 8));
    }

    public function render(): View
    {
        return view('livewire.navigation.command-palette', [
            'results' => $this->results(),
        ]);
    }
}
