<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\LimoQueueRows;
use Tests\TestCase;

/**
 * What the trip queue shows on a phone.
 *
 * A transfer starts and ends at the same moment, so From date and To date
 * printed the identical timestamp twice — half a narrow screen spent saying
 * one thing. The second date column now waits for a wider screen and the
 * price takes its place, beside the date rather than five columns along.
 */
final class LimoQueuePhoneColumnsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        // The sample trips are dated September 2026 and are read on the Queue
        // tab, which lists only trips still to come: stand before them.
        \Illuminate\Support\Carbon::setTestNow('2026-09-01 08:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function trip(): void
    {
        $customer = LimoCustomer::query()->create(['name' => 'Helen Friberg', 'phone' => '33112233']);

        $booking = LimoBooking::query()->create([
            'reference' => 'BK/15478',
            'customer_id' => $customer->id,
            'pickup_at' => '2026-09-17 17:01:00',
            'status' => LimoBooking::STATUS_QUEUE,
        ]);

        LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 1,
            'reference' => '15478',
            'status' => LimoLeg::STATUS_QUEUE,
            'start_at' => '2026-09-17 17:01:00',
            'from_location' => 'Arad',
            'to_location' => 'Bahrain airport',
            'rate' => 14, 'net_amount' => 14,
        ]);
    }

    public function test_a_phone_shows_one_date_and_the_price_in_place_of_the_second(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        // The price is on screen at every width; the second date waits for one.
        $this->assertStringContainsString(
            '<td class="px-2 py-2 text-end font-medium text-chrome-900"',
            $html,
        );
        $this->assertStringContainsString(
            '<td class="hidden px-2 py-2 text-chrome-900 sm:table-cell">',
            $html,
        );
    }

    /** With only one date on a phone, its heading is just "Date". */
    public function test_the_remaining_date_heading_reads_date_on_a_phone(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString('<span class="sm:hidden">Date</span>', $html);
        $this->assertStringContainsString('<span class="hidden sm:inline">From date</span>', $html);
    }

    /**
     * What the job IS comes before what it costs. The screen used to pull the
     * price up beside the dates; the desk asked for it back after the type and
     * the customer, which is where the service's own column list has it — so
     * the screen and the exports now read in one order rather than two.
     */
    public function test_the_type_and_customer_come_before_the_price_on_screen(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $type = mb_strpos($html, 'Sort by Type');
        $customer = mb_strpos($html, 'Sort by Customer');
        $amount = mb_strpos($html, 'Sort by Amount');

        $this->assertLessThan($customer, $type);
        $this->assertLessThan($amount, $customer, 'The price is still ahead of the customer.');

        // …and the cells follow their headings, not just the headings.
        $this->assertLessThan(
            mb_strpos($html, 'Price of this trip'),
            mb_strpos($html, 'Transfer</td>'),
        );
    }

    /**
     * Grey-on-white at this size is hard to read on a phone held at arm's
     * length in a car park, so every FACT in the row is near-black. What is
     * not a fact — the dash standing in for an empty cell, the sort arrows,
     * the menu's icons — stays light, or the table loses its shape.
     */
    public function test_the_rows_facts_read_near_black_and_only_markers_stay_light(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        foreach (['17-Sep-26', 'Arad', 'Bahrain airport', 'Helen Friberg'] as $fact) {
            $this->assertStringContainsString($fact, $html);
        }

        // The cells carrying those facts.
        $this->assertStringContainsString('<td class="px-2 py-2 text-chrome-900">', $html);
        $this->assertStringNotContainsString('<td class="px-2 py-2 text-chrome-600">', $html);

        // The sort arrows and the menu's own icons are markers, not facts.
        $this->assertStringContainsString('text-chrome-300', $html);
        $this->assertStringContainsString('size-4 shrink-0 text-chrome-400', $html);
    }

    /**
     * The sort arrows are desktop-only. On a phone they cost more room than
     * they earn beside a heading that already has to wrap, and tapping the
     * heading sorts whether an arrow is drawn on it or not.
     */
    public function test_the_sort_arrows_are_hidden_on_a_phone(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString('class="hidden size-3 shrink-0 transition sm:inline-block', $html);
        // Still sortable — the heading is the button, not the arrow.
        $this->assertStringContainsString('sortBy(\'from_date\')', $html);
    }

    /**
     * The page-size chips are desktop-only. Three hundred rows is not
     * something anyone reads on a phone, and the row of them was taking
     * space from the filters that are used there. The size itself still
     * rides in the URL, so a link set up on a laptop opens the same on both.
     */
    public function test_the_page_size_chips_are_hidden_on_a_phone(): void
    {
        $this->trip();

        $component = Livewire::test(Bookings::class);

        $this->assertStringContainsString(
            '<div class="hidden items-center gap-1 pb-1 sm:flex">',
            $component->html(),
        );

        // Hidden, not removed: a phone opens on 25 and pages through.
        $component->assertSet('perPage', 25);
    }

    /**
     * A phone reaches a row action only through the menu — the car and driver
     * buttons in their own columns are off the screen at that width — so the
     * menu carries Assign there. It no longer carries "Edit booking details":
     * "Open full booking" edits the same things, and the owner asked for the
     * duplicate to go.
     */
    public function test_the_menu_offers_assign_on_a_phone_and_no_duplicate_edit(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        // Assign is the phone's: in the markup, shown only below `sm`.
        $this->assertStringContainsString('Assign car &amp; driver', $html);
        $this->assertStringContainsString('flex w-full sm:hidden', $html);
        $this->assertStringContainsString('openAssign(', $html);

        // The duplicate edit entry is gone; the full booking is still one tap away.
        $this->assertStringNotContainsString('Edit booking details', $html);
        $this->assertStringContainsString('Open full booking', $html);
    }
    /**
     * The actions column is only as wide as the word "Actions", so a
     * start-aligned button sat in the middle of the row's trailing edge with
     * empty cell beside it. Both the heading and the dots are pinned to the
     * edge — the logical one, so it mirrors under RTL.
     */
    public function test_the_actions_column_sits_at_the_trailing_edge(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString(
            '<th class="sticky end-0 z-20 bg-chrome-50 px-2 py-2 text-end',
            $html,
        );
        $this->assertStringContainsString(
            '<td class="sticky end-0 z-10 bg-white px-2 py-2 text-end',
            $html,
        );
    }

    /**
     * Only the screen is reordered. Exports read the service's own column
     * list, which the office's spreadsheets are built around.
     */
    public function test_the_export_column_order_is_untouched(): void
    {
        $this->assertSame(
            ['reference', 'from_date', 'to_date', 'type', 'customer', 'amount'],
            array_slice(array_keys(app(LimoQueueRows::class)->headings()), 0, 6),
        );
    }

    /**
     * Received / Balance / Driver / Added by / Comments / Booked time used to
     * wait for `xl` (1280px) or even `2xl` (1536px) — far wider than a normal
     * work laptop's browser window clears, so they were effectively hidden
     * from almost anyone not on an ultra-wide monitor. `lg` (1024px) is the
     * one width tier every one of these secondary columns now shares.
     */
    public function test_the_secondary_columns_show_from_a_normal_laptop_width(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString('lg:table-cell', $html);
        $this->assertStringNotContainsString('xl:table-cell', $html);
        $this->assertStringNotContainsString('2xl:table-cell', $html);
    }

    /**
     * Who took the booking is asked for across the desk all day, and it was
     * waiting for a laptop. It reads on a phone now, heading and value both.
     */
    /**
     * When the booking was taken reads UNDER who took it, in the same cell,
     * on a phone and a laptop alike. Only the screen moves it: the export
     * keeps the service's order.
     */
    public function test_booked_time_reads_under_added_by_in_the_same_cell(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        // Both sort from the Added by heading.
        $heading = $this->cellAround($html, 'Sort by Booked time');
        $this->assertStringContainsString('Sort by Added by', $heading);
        $this->assertSame(1, substr_count($html, 'Sort by Booked time'));

        // And the value sits inside the Added by cell, not a cell of its own.
        $this->assertMatchesRegularExpression('/<td class="[^"]*" data-added-by-cell>\s*<div>[^<]*<\/div>\s*<div class="[^"]*" data-booked-time>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<td[^>]*data-booked-time/', $html);

        // The time reads on its own line under the date.
        $this->assertMatchesRegularExpression('/data-booked-time>\s*<div>\d{2}-[A-Za-z]{3}-\d{2}<\/div>\s*(<!--.*?-->\s*)*<div>\d{2}:\d{2}<\/div>/', $html);

        $keys = array_keys(app(LimoQueueRows::class)->headings());
        $this->assertSame(array_search('comments', $keys, true) + 1, array_search('booked_time', $keys, true));
    }

    /**
     * On a phone, who took the booking and when read under the trip number
     * (the owner's call, 2026-11-17); from sm up it is its own column again.
     */
    public function test_added_by_reads_under_the_number_on_a_phone_and_as_a_column_on_a_laptop(): void
    {
        $this->trip();
        LimoBooking::query()->firstOrFail()->forceFill(['prepared_by' => 'qassim'])->saveQuietly();

        $html = Livewire::test(Bookings::class)->html();

        // The column: off on a phone, on from sm.
        $heading = $this->cellAround($html, 'Sort by Added by');
        $this->assertStringContainsString('hidden sm:table-cell', $heading);
        $this->assertMatchesRegularExpression('/<td class="hidden [^"]*sm:table-cell" data-added-by-cell>\s*<div>\s*qassim\s*<\/div>/', $html);

        // Under the number: only below sm.
        $this->assertMatchesRegularExpression('/<div class="[^"]*sm:hidden" data-added-by-phone>\s*<div class="[^"]*">\s*qassim\s*<\/div>\s*(<!--.*?-->\s*)*<div class="whitespace-nowrap">\d{2}-[A-Za-z]{3}-\d{2}<\/div>\s*(<!--.*?-->\s*)*<div>\d{2}:\d{2}<\/div>/', $html);
    }

    /**
     * The heading's width class comes from the $vis map and each body cell
     * carries its own — two halves of one column, written in two places. If
     * they disagree the table misaligns at that width: every cell after the
     * odd one out sits under the wrong heading, which reads as wrong data
     * rather than as a layout fault.
     */
    public function test_the_type_column_is_hidden_on_a_phone(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString('hidden', $this->cellAround($html, 'Sort by Type'));
        $this->assertStringContainsString('sm:table-cell', $this->cellAround($html, 'Sort by Type'));
    }

    public function test_every_columns_heading_and_cells_appear_at_the_same_width(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $head = $this->widthTiers($html, '<th');
        $body = $this->widthTiers($html, '<td');

        $this->assertNotSame([], $head);
        $this->assertSame($head, $body, 'A heading and its cells appear at different screen widths.');
    }

    /** The class attribute of the element containing the given marker. */
    private function cellAround(string $html, string $marker): string
    {
        $at = strpos($html, $marker);
        $this->assertNotFalse($at, "Not found in the page: {$marker}");

        $open = strrpos(substr($html, 0, $at), '<th');
        $this->assertNotFalse($open);

        return substr($html, (int) $open, $at - (int) $open);
    }

    /**
     * The width tier of every cell of one table row, in order: 'sm', 'md',
     * 'lg' or '' for one that is always on.
     *
     * @return list<string>
     */
    private function widthTiers(string $html, string $tag): array
    {
        $table = (string) strstr($html, '<table id="limo-queue"');
        $row = $tag === '<th'
            ? (string) strstr($table, '<tr>')
            : (string) strstr($table, '<tbody');

        $end = strpos($row, '</tr>');
        $row = $end === false ? $row : substr($row, 0, $end);

        preg_match_all('/<(?:th|td)\s+class="([^"]*)"/', $row, $matches);

        return array_map(static function (string $class): string {
            foreach (['sm', 'md', 'lg'] as $tier) {
                if (str_contains($class, $tier.':table-cell')) {
                    return $tier;
                }
            }

            return '';
        }, $matches[1]);
    }

    /**
     * Which columns show has never been a permission — it is pure CSS keyed
     * to screen width, identical for every account. A Supervisor (Write,
     * never an admin) sees exactly the same set of `lg:table-cell` markers as
     * an admin; a narrower screen was the actual cause of a supervisor
     * reporting "missing" columns, not their role.
     */
    public function test_a_supervisor_sees_the_same_columns_as_an_admin(): void
    {
        $this->trip();
        $adminHtml = Livewire::test(Bookings::class)->html();

        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $supervisorHtml = Livewire::test(Bookings::class)->html();

        $this->assertSame(
            substr_count($adminHtml, 'lg:table-cell'),
            substr_count($supervisorHtml, 'lg:table-cell'),
        );
    }

    /**
     * The owner asked for nothing but the trip and booking numbers under the
     * reference on a phone: Received and Balance keep their own columns, which
     * appear from laptop width.
     */
    public function test_nothing_but_the_numbers_sits_under_the_reference(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringNotContainsString('data-phone-money', $html);
        $this->assertStringContainsString("<td class=\"hidden px-2 py-2 text-end text-emerald-700 lg:table-cell\"", $html);
    }

    /**
     * Each place carries its country's short code above it: KSA over
     * "Dammam", BH over "Bahrain airport". An older trip with no stored
     * country is read from the place's name.
     */
    public function test_each_place_shows_its_country_code_above_it(): void
    {
        $customer = LimoCustomer::query()->create(['name' => 'Uk Roof tiles', 'phone' => '33445566']);
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/16011', 'customer_id' => $customer->id,
            'pickup_at' => '2026-11-05 10:00:00', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 1,
            'reference' => '26004', 'status' => LimoLeg::STATUS_QUEUE, 'start_at' => '2026-11-05 10:00:00',
            // An older trip: no stored country, and the place is misspelt.
            'from_location' => 'Damam', 'to_location' => 'Bahrain airport',
            'rate' => 50, 'net_amount' => 50,
        ]);
        LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 2,
            'reference' => '26005', 'status' => LimoLeg::STATUS_QUEUE, 'start_at' => '2026-11-06 10:00:00',
            'from_location' => 'Riyadh', 'from_country' => 'SA', 'to_location' => 'Dubai Mall', 'to_country' => 'AE',
            'rate' => 140, 'net_amount' => 140,
        ]);

        $html = Livewire::test(Bookings::class)->html();

        preg_match_all('/data-place-country="(pickup|dropoff)">([A-Z]+)</', $html, $codes, PREG_SET_ORDER);
        $pairs = array_map(static fn (array $m): string => $m[1] . ':' . $m[2], $codes);
        sort($pairs);
        $this->assertSame(['dropoff:BH', 'dropoff:UAE', 'pickup:KSA', 'pickup:KSA'], $pairs);
    }

    /**
     * The dashboard Yesterday / Today / Tomorrow cards open the list on one
     * day: the title names the day and arrows step to the day either side.
     */
    public function test_a_single_day_is_titled_and_can_step_to_the_next_or_previous_day(): void
    {
        \Illuminate\Support\Carbon::setTestNow("2026-09-26 10:00:00");
        $today = "2026-09-26";

        $page = Livewire::test(Bookings::class)->set("from", $today)->set("to", $today);
        $page->assertSee(__("Today\x27s Bookings"))
            ->assertSee("data-day-nav", false)
            ->assertSee(__("Yesterday"))
            ->assertSee(__("Tomorrow"));

        $page->call("shiftDay", 1)
            ->assertSet("from", "2026-09-27")
            ->assertSet("to", "2026-09-27")
            ->assertSee(__("Tomorrow\x27s Bookings"))
            ->assertSee("28 Sep 2026");

        $page->call("shiftDay", -1)->call("shiftDay", -1)
            ->assertSet("from", "2026-09-25")
            ->assertSee(__("Yesterday\x27s Bookings"));

        $page->call("shiftDay", -1)
            ->assertSee(__("Bookings for :date", ["date" => "24 Sep 2026"]));

        // A range (or no dates at all) keeps the plain title and no arrows.
        Livewire::test(Bookings::class)
            ->assertDontSee("data-day-nav", false)
            ->set("from", "2026-09-20")->set("to", "2026-09-26")
            ->assertDontSee("data-day-nav", false);

        \Illuminate\Support\Carbon::setTestNow();
    }

    /** Who is driving is checked from the road, so it shows on a phone. */
    public function test_the_driver_column_shows_on_a_phone(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $heading = $this->cellAround($html, 'Sort by Driver');
        $this->assertStringNotContainsString('hidden', (string) strtok($heading, '>'), 'The Driver heading is still hidden on a phone.');
        // The cell carries the same width as its heading (pinned below), and
        // offers Assign when nobody is set.
        $this->assertStringContainsString('Assign driver', $html);
    }

    /**
     * A day page says how many trips run that day, and each arrow how many run
     * on the day it leads to, counted as the dashboard cards count them:
     * cancelled trips and quotations left out.
     */
    public function test_a_day_page_shows_the_trips_on_it_and_on_the_days_either_side(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-09-26 10:00:00');
        $customer = LimoCustomer::query()->create(['name' => 'Helen Friberg', 'phone' => '33112233']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'status' => LimoBooking::STATUS_QUEUE]);
        $leg = static fn (string $at, string $status = LimoLeg::STATUS_QUEUE) => LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id,
            'status' => $status, 'start_at' => $at, 'from_location' => 'A', 'to_location' => 'B',
        ]);
        $leg('2026-09-25 23:30:00');
        $leg('2026-09-26 00:00:00');
        $leg('2026-09-26 23:59:00');
        $leg('2026-09-26 12:00:00', LimoLeg::STATUS_CANCELLED);
        $leg('2026-09-27 08:00:00');
        $leg('2026-09-27 09:00:00');
        $leg('2026-09-27 10:00:00');
        $leg('2026-09-28 08:00:00');

        $html = Livewire::test(Bookings::class)->set('from', '2026-09-26')->set('to', '2026-09-26')->html();

        $this->assertMatchesRegularExpression('/data-day-count>\s*2 trips\s*</', $html);
        $this->assertMatchesRegularExpression('/data-previous-count>\s*1\s*</', $html);
        $this->assertMatchesRegularExpression('/data-next-count>\s*3\s*</', $html);

        \Illuminate\Support\Carbon::setTestNow();
    }

    /** The serial number shows at every width, phone included. */
    public function test_the_serial_number_shows_on_a_phone(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString('<th class="px-2 py-2 text-start">Sl No.</th>', $html);
        // The super admin's delete tick may sit before the number.
        $this->assertMatchesRegularExpression('/<td class="px-2 py-2 text-chrome-600" data-sl-no>(?:(?!<\/td>).)*?>?\s*1\s*<\/td>/s', $html);
    }

    /**
     * Below laptop width the Balance column is hidden, so what is still owed
     * reads under the trip's price (the owner's call, 2026-11-17). A paid
     * booking shows nothing there.
     */
    public function test_the_balance_reads_under_the_price_until_its_column_shows(): void
    {
        $this->trip();
        LimoBooking::query()->firstOrFail()->forceFill(['fare' => 14, 'advance' => 4])->saveQuietly();

        $html = Livewire::test(Bookings::class)->html();
        $this->assertMatchesRegularExpression('/<span class="[^"]*lg:hidden" data-amount-balance\s+title="[^"]*">Balance [^<]*10\.00/', $html);
        $this->assertLessThan(mb_strpos($html, 'data-amount-balance'), mb_strpos($html, 'Price of this trip'));

        LimoBooking::query()->firstOrFail()->forceFill(['advance' => 14])->saveQuietly();
        $this->assertStringNotContainsString('data-amount-balance', Livewire::test(Bookings::class)->html());
    }

    /** The number to ring sits under the name: the customer's own for a person. */
    public function test_a_persons_phone_shows_under_their_name(): void
    {
        $this->trip();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString('href="tel:33112233"', $html);
        $this->assertLessThan(
            mb_strpos($html, 'data-contact-phone'),
            mb_strpos($html, 'Helen Friberg'),
        );
    }

    /** A company is not who rides, so under its name is the passenger's number. */
    public function test_a_companys_row_shows_the_passengers_phone(): void
    {
        $this->trip();
        $company = LimoCustomer::query()->create([
            'name' => 'Travel Gate', 'type' => LimoCustomer::TYPE_COMPANY, 'phone' => '17000000',
        ]);
        LimoBooking::query()->firstOrFail()->forceFill([
            'customer_id' => $company->id, 'pax_contact' => '+973 3999 1111',
        ])->saveQuietly();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString('href="tel:+97339991111"', $html);
        $this->assertStringNotContainsString('tel:17000000', $html);
    }
    /**
     * Extras are inside the trip price, so the list says which: Causeway Plus
     * (the owner noticed a dearer trip with no reason on the list) and others.
     */
    public function test_a_trip_with_extras_shows_them_under_the_price(): void
    {
        $this->trip();
        LimoLeg::query()->where('reference', '15478')->update([
            "extras" => json_encode([
                ["extra_id" => null, "name" => "Causeway Plus", "price" => 30, "qty" => 1],
                ["extra_id" => null, "name" => "Child seat", "price" => 5, "qty" => 2],
            ]),
            "extras_total" => 40, "net_amount" => 54,
        ]);

        $row = app(LimoQueueRows::class)->row(LimoLeg::query()->where('reference', '15478')->firstOrFail());
        $this->assertSame(["Causeway Plus", "Child seat"], array_column($row["extras"], "name"));

        $html = Livewire::test(Bookings::class)->html();
        $this->assertSame(2, substr_count($html, "data-trip-extra"));
        $this->assertStringContainsString("Causeway Plus", $html);
        $this->assertStringContainsString("Child seat × 2", $html);
    }

    public function test_a_trip_without_extras_shows_no_extra_badge(): void
    {
        $this->trip();

        $this->assertStringNotContainsString("data-trip-extra", Livewire::test(Bookings::class)->html());
    }
}
