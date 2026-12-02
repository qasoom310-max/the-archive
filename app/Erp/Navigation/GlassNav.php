<?php

declare(strict_types=1);

namespace App\Erp\Navigation;

use App\Erp\Business\Features;
use App\Erp\Enums\ModuleState;
use App\Models\Ir\IrModule;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * The Glass shell's navigation, from the same sources and permission checks as
 * the classic app bar: the left rail lists the apps (modules), the top tabs list
 * the current app's pages (its home, then the ACL-filtered ModuleMenu items).
 */
final class GlassNav
{
    /**
     * @return array{apps: list<array{name: string, label: string, icon: string, url: string, active: bool}>, tabs: list<array{label: string, url: string, active: bool}>, module: ?string, moduleLabel: ?string}
     */
    public static function build(?string $activeModule): array
    {
        $user = Auth::user();
        $modules = IrModule::query()
            ->where('application', true)
            ->where('state', ModuleState::Installed)
            ->orderBy('sequence')
            ->get()
            ->filter(fn (IrModule $app): bool => Features::moduleAllowed($app->name))
            ->values();

        $apps = [];
        $current = null;
        foreach ($modules as $module) {
            $key = 'module.' . $module->name;
            $label = __($key);
            if ($label === $key) {
                $label = (string) $module->display_name;
            }
            $active = $activeModule === $module->name;
            if ($active) {
                $current = ['module' => $module, 'label' => $label];
            }
            $apps[] = [
                'name' => $module->name,
                'label' => $label,
                'icon' => ModuleIcon::body($module->name),
                'url' => url('/app/' . $module->name),
                'active' => $active,
            ];
        }

        $tabs = [];
        if ($current !== null) {
            $path = '/' . ltrim(request()->path(), '/');
            $home = url('/app/' . $current['module']->name);
            $tabs[] = ['label' => __('Overview'), 'url' => $home, 'active' => rtrim($path, '/') === '/app/' . $current['module']->name];
            foreach (app(ModuleMenu::class)->items($current['module'], $user instanceof User ? $user : null) as $item) {
                $itemPath = (string) parse_url((string) $item['url'], PHP_URL_PATH);
                if (rtrim($itemPath, '/') === '/app/' . $current['module']->name) {
                    continue; // the app's own home is already the Overview tab
                }
                $tabs[] = [
                    'label' => (string) __((string) $item['label']),
                    'url' => (string) $item['url'],
                    'active' => $itemPath !== '' && $itemPath !== '/app/' . $current['module']->name && str_starts_with($path, $itemPath),
                ];
            }
        }

        return ['apps' => $apps, 'tabs' => $tabs, 'module' => $current['module']->name ?? null, 'moduleLabel' => $current['label'] ?? null];
    }
}
