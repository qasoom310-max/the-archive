<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Every dialog is a `fixed inset-0 flex items-center justify-center` backdrop.
 * On a phone a tall one ran past the screen with its Save button under the
 * bottom bar and nothing to scroll. The shared stylesheet makes the backdrop
 * scroll and leaves room below the bottom bar; checked in headless Chrome.
 */
final class PhoneDialogScrollTest extends TestCase
{
    private function css(): string
    {
        return (string) file_get_contents(resource_path('css/app.css'));
    }

    public function test_a_dialog_taller_than_the_screen_scrolls_from_the_top(): void
    {
        $css = preg_replace('/\s+/', ' ', $this->css());

        $this->assertStringContainsString('.fixed.inset-0.flex.items-center.justify-center { align-items: flex-start; overflow-y: auto;', $css);
        $this->assertStringContainsString('.fixed.inset-0.flex.items-center.justify-center > * { margin-block: auto; }', $css);
    }

    public function test_on_a_phone_the_buttons_can_scroll_above_the_bottom_bar(): void
    {
        $css = preg_replace('/\s+/', ' ', $this->css());

        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 767px\) \{[^@]*html\.ui-glass \.fixed\.inset-0\.flex\.items-center\.justify-center \{ padding-bottom: calc\(160px/',
            (string) $css,
        );
    }
}
