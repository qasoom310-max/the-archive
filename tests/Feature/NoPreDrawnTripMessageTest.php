<?php

declare(strict_types=1);

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A trip's WhatsApp message is never written into a page.
 *
 * It used to be: the trip number carried the message in the page and copied
 * what it carried. A page is often older than the trip's driver (a phone keeps
 * the ERP open for days, Back puts the previous screen on from memory, somebody
 * else names the driver meanwhile), so drivers kept being sent the old full
 * message without their trip link and bills link. Two fixes missed it
 * (2026-12-03 and 2026-12-04) because the stale copy was still in the page.
 *
 * Since 2026-12-13 the message is built only when a trip number is pressed, by
 * the server, and nothing in a page can stand in for it. This test reads the
 * code itself, so the old shape cannot come back unnoticed: it fails when a
 * screen builds the message while drawing, when a view carries copy text, or
 * when the page's script copies something the page held.
 *
 * What the buttons do when pressed is tested in LimoTripCopyTextTest.
 */
final class NoPreDrawnTripMessageTest extends TestCase
{
    /**
     * The only code that builds a trip's message: the builder, and the two
     * doors that answer a press. A Livewire screen or a view composer here
     * would be building it while a page is drawn.
     */
    private const MAY_BUILD = [
        'Modules/Limousine/Services/AppTrips.php',      // the staff app's answer
        'Modules/Limousine/Services/LimoQueueRows.php', // the builder
        'Modules/Limousine/Support/TripCopy.php',       // the ERP's answer to a press
    ];

    /** The only code that hands the answer out: the staff app's press and the ERP's. */
    private const MAY_ANSWER = [
        'Modules/Limousine/Http/Controllers/App/TripController.php',
        'Modules/Limousine/Http/Controllers/TripCopyTextController.php',
    ];

    /**
     * Views allowed to hold copy text in a `data-copy` attribute, each with
     * the reason its text can never be out of date. None today: add one only
     * for text that cannot change after the page is drawn.
     *
     * @var array<string, string>
     */
    private const MAY_CARRY_COPY_TEXT = [];

    public function test_only_the_builder_and_the_two_press_doors_build_the_message(): void
    {
        $build = [];
        $answer = [];
        $driverMessage = [];

        foreach ($this->files(['app', 'Modules', 'routes'], '*.php', notName: '*.blade.php') as $path => $source) {
            $code = $this->withoutPhpComments($source);
            if (preg_match('/\bwhatsappText\s*\(/i', $code) === 1) {
                $build[] = $path;
            }
            if (preg_match('/\bTripCopy::answer\s*\(/', $code) === 1) {
                $answer[] = $path;
            }
            if (preg_match('/\bDriverTripLink::message\s*\(/', $code) === 1) {
                $driverMessage[] = $path;
            }
        }

        $this->assertSame(self::MAY_BUILD, $build, "A trip's WhatsApp message may be built only when a trip number is pressed. "
            . 'A screen that builds it while drawing puts an old message in front of somebody: ask the server at the press instead '
            . '(limousine::partials.trip-copy-button).');
        $this->assertSame(self::MAY_ANSWER, $answer, "Only the press-time doors hand out a trip's message.");
        $this->assertSame(['Modules/Limousine/Services/LimoQueueRows.php'], $driverMessage, "The driver's link message is built by the one builder only.");
    }

    public function test_no_view_builds_or_carries_the_message(): void
    {
        $carriers = [];
        $buttons = [];

        foreach ($this->files(['resources/views', 'Modules'], '*.blade.php') as $path => $source) {
            $view = $this->withoutBladeComments($source);

            foreach ([
                'whatsappText' => "builds a trip's WhatsApp message",
                'TripCopy::answer' => "builds a trip's WhatsApp message",
                'DriverTripLink::message' => "builds the driver's link message",
                'DriverTripLink::short' => "writes the driver's trip link",
                'DriverTripLink::for' => "writes the driver's trip link",
                'DriverBillLink::short' => "writes the driver's bills link",
                'DriverBillLink::for' => "writes the driver's bills link",
                'ShortDriverLink::' => "writes one of the driver's links",
                'limoTrip.copy' => 'copies text the page held',
            ] as $needle => $what) {
                $this->assertStringNotContainsString($needle, $view, $path . ' ' . $what . ' while the page is drawn. '
                    . 'A page can be days older than the trip: the trip number must ask the server when it is pressed '
                    . '(limousine::partials.trip-copy-button).');
            }

            if (preg_match('/\bdata-copy\s*=/', $view) === 1) {
                $carriers[] = $path;
            }
            if (str_contains($view, 'data-copy-url')) {
                $buttons[] = $path;
            }
        }

        $this->assertSame(array_keys(self::MAY_CARRY_COPY_TEXT), $carriers, 'A view holds copy text in a data-copy attribute. '
            . 'Text written with the page is copied as it was, however old the page is. Ask the server at the press; '
            . 'or, for text that can never change, list the view in MAY_CARRY_COPY_TEXT with the reason.');

        // One button, in one place, so the screens cannot drift apart again.
        $this->assertSame(['Modules/Limousine/resources/views/partials/trip-copy-button.blade.php'], $buttons);
    }

    public function test_the_page_script_copies_only_what_the_server_answers(): void
    {
        foreach ($this->files(['resources/js'], '*.js') as $path => $source) {
            $this->assertDoesNotMatchRegularExpression('/dataset\.copy(?![A-Za-z0-9_$])/', $source, $path . ' reads copy text from the page.');
            $this->assertDoesNotMatchRegularExpression('/getAttribute\(\s*[\'"`]data-copy[\'"`]\s*\)/', $source, $path . ' reads copy text from the page.');
            $this->assertStringNotContainsString('limoTrip.copy', $source, $path . ' copies text the page held.');
        }

        // The press asks the address the button carries, and takes no stored answer.
        $press = (string) file_get_contents(base_path('resources/js/trip-copy.js'));
        $this->assertStringContainsString('fetch(el.dataset.copyUrl', $press);
        $this->assertStringContainsString("cache: 'no-store'", $press);
        $this->assertStringContainsString("window.Alpine.store('limoTrip', limoTrip)", (string) file_get_contents(base_path('resources/js/app.js')));
    }

    public function test_the_button_carries_the_address_to_ask_and_no_text(): void
    {
        $button = $this->withoutBladeComments((string) file_get_contents(
            base_path('Modules/Limousine/resources/views/partials/trip-copy-button.blade.php'),
        ));

        $this->assertStringContainsString('data-copy-url="{{ \Modules\Limousine\Support\TripCopy::url($leg) }}"', $button);
        $this->assertStringContainsString('data-copy-version="{{ \Modules\Limousine\Support\TripCopy::version($leg) }}"', $button);
        $this->assertStringNotContainsString('$text', $button);
        $this->assertStringNotContainsString('$message', $button);
    }

    /**
     * @param list<string> $folders
     * @return array<string, string> path from the project root => contents, in path order
     */
    private function files(array $folders, string $name, ?string $notName = null): array
    {
        $finder = Finder::create()->files()->name($name)
            ->in(array_map(static fn (string $folder): string => base_path($folder), $folders));
        if ($notName !== null) {
            $finder->notName($notName);
        }

        $found = [];
        foreach ($finder as $file) {
            $found[str_replace('\\', '/', ltrim(substr($file->getPathname(), strlen(base_path())), '/\\'))] = $file->getContents();
        }
        ksort($found);

        return $found;
    }

    /** The code alone: a comment may name what it warns about. */
    private function withoutPhpComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                $code .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1];
            } else {
                $code .= $token;
            }
        }

        return $code;
    }

    private function withoutBladeComments(string $source): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
    }
}
