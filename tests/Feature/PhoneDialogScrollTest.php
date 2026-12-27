<?php

declare(strict_types=1);

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A dialog is a full-screen `fixed inset-0` layer. On a phone, in the Modern
 * look, the bottom bar and Abdullah's button float over the page, and a dialog
 * drawn inside the page panel sat UNDER them: its Save button could not be
 * pressed. A first fix left room below one dialog shape, picked by its classes;
 * a dialog rebuilt in another shape lost it again (Assign car & driver, twice).
 *
 * The rule now does not depend on a dialog's shape: on a phone the page panel
 * is not a layer of its own, so every dialog covers the bar and the button by
 * its own z-index, and so does a three-dots menu or a drop-down list. That
 * holds only while every dialog sits above them, which is what the last test
 * here checks. Checked in headless Chrome at phone size.
 */
final class PhoneDialogScrollTest extends TestCase
{
    /** The bottom bar's layer on a phone. A menu or a drop-down list sits on it too. */
    private const BAR_LAYER = 30;

    /** Abdullah's button on a phone: over the page, under every menu and dialog. */
    private const ABDULLAH_LAYER = 25;

    private function css(): string
    {
        return (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('css/app.css')));
    }

    /** The phone block of the Modern / Glass shell (it holds the bottom bar). */
    private function phoneBlock(): string
    {
        $css = $this->css();
        $start = strpos($css, 'Phones: rail becomes a bottom bar');
        $this->assertNotFalse($start, 'The phone block of the shell was not found in app.css.');
        $end = strpos($css, 'Dialogs taller than the screen scroll', $start);
        $this->assertNotFalse($end, 'The end of the phone block was not found in app.css.');

        return substr($css, $start, $end - $start);
    }

    public function test_a_dialog_taller_than_the_screen_scrolls_from_the_top(): void
    {
        $css = $this->css();

        $this->assertStringContainsString('.fixed.inset-0.flex.items-center.justify-center:not(.flex-col) { align-items: flex-start; overflow-y: auto;', $css);
        $this->assertStringContainsString('.fixed.inset-0.flex.items-center.justify-center:not(.flex-col) > * { margin-block: auto; }', $css);
    }

    public function test_a_top_to_bottom_layer_stays_centred_across(): void
    {
        // align-items is the across direction in a column: flex-start there
        // pushed the IT task picture viewer to the left edge.
        $this->assertStringContainsString('.fixed.inset-0.flex.flex-col.items-center.justify-center { justify-content: safe center; overflow-y: auto;', $this->css());
    }

    public function test_on_a_phone_a_dialog_covers_the_bottom_bar_and_abdullah(): void
    {
        $phone = $this->phoneBlock();

        // The page panel is not its own layer on a phone (Modern)…
        $this->assertStringContainsString('html.ui-glass.ui-modern .g-shell { z-index: auto; }', $phone);
        // …and Abdullah's button comes down under every menu (30) and dialog (40 and up).
        $this->assertStringContainsString('html.ui-glass [data-abdullah] { bottom: 92px; z-index: ' . self::ABDULLAH_LAYER . '; }', $phone);
        $this->assertLessThan(self::BAR_LAYER, self::ABDULLAH_LAYER);
        // The bar itself is on that layer.
        $this->assertMatchesRegularExpression('/html\.ui-glass \.g-rail \{ position: fixed; z-index: ' . self::BAR_LAYER . ';/', $this->css());
    }

    public function test_on_a_glass_phone_every_dialog_shape_leaves_room_below(): void
    {
        // Glass keeps its blurred panel, which is always a layer of its own, so
        // there a dialog stays under the bar: every shape gets the room, not
        // only the centred one.
        $this->assertMatchesRegularExpression(
            '/html\.ui-glass:not\(\.ui-modern\) \.g-shell \.fixed\.inset-0 \{ padding-bottom: calc\(160px/',
            $this->phoneBlock(),
        );
    }

    public function test_every_full_screen_layer_sits_above_the_bottom_bar(): void
    {
        $tooLow = [];
        $seen = 0;

        $files = Finder::create()->files()->name('*.blade.php')
            ->in([resource_path('views'), base_path('Modules')]);

        foreach ($files as $file) {
            preg_match_all('/class="([^"]*\bfixed inset-0\b[^"]*)"/', $file->getContents(), $found);

            foreach ($found[1] as $classes) {
                $seen++;
                // z-40, z-50, z-[60]… The highest one named wins on a dialog.
                preg_match_all('/(?<![\w:-])z-\[?(\d+)\]?/', $classes, $layers);
                $layer = $layers[1] === [] ? 0 : max(array_map('intval', $layers[1]));

                if ($layer <= self::BAR_LAYER) {
                    $tooLow[] = $file->getRelativePathname() . ': "' . $classes . '"';
                }
            }
        }

        $this->assertGreaterThan(40, $seen, 'The scan found too few dialogs: has the pattern changed?');
        $this->assertSame([], $tooLow, 'A full-screen layer at z-' . self::BAR_LAYER . ' or lower is drawn under the phone bottom bar, so its buttons cannot be pressed. Give it z-40 or higher.');
    }
}
