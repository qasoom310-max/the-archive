<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Rental\Livewire\FareCarForm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Rental\Models\DeliveryPlace;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\RentalExtra;
use Modules\Rental\Services\FarePriceCalculator;
use Modules\Rental\Services\FarePriceException;
use Tests\TestCase;

/**
 * Rent Car Fares step 2 — the price calculator, with the owner's rules of
 * 2026-12-06: per-day tiers 1/3/7/14, a monthly amount, 24 h days with 2 h
 * grace, one-way delivery fees, shared extras, 10% VAT on everything but the
 * deposit.
 */
final class RentalFarePriceCalculatorTest extends TestCase
{
    use DatabaseMigrations;

    private FarePriceCalculator $calc;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
        $this->calc = new FarePriceCalculator();
    }

    /** @param  array<string, mixed>  $overrides */
    private function car(array $overrides = []): FareCar
    {
        return FareCar::query()->create($overrides + [
            'name_en' => 'Toyota Crown', 'slug' => 'toyota-crown-' . uniqid(),
            'rate_1d' => 20, 'rate_1d_enabled' => true,
            'rate_3d' => 18, 'rate_3d_enabled' => true,
            'rate_7d' => 15, 'rate_7d_enabled' => true,
            'rate_14d' => 12, 'rate_14d_enabled' => true,
            'monthly_amount' => 300, 'monthly_amount_enabled' => true,
            'deposit' => 50,
        ]);
    }

    private function at(string $time = '2026-12-10 10:00'): Carbon
    {
        return Carbon::parse($time, FarePriceCalculator::TIMEZONE);
    }

    public function test_every_tier_boundary_uses_the_agreed_price(): void
    {
        $car = $this->car();
        // days => [tier used, rental amount ex VAT]
        // The cap applies where a longer rental is cheaper: 6, 13 and 29 days.
        $expected = [
            1 => ['rate_1d', 20.0], 2 => ['rate_1d', 40.0],
            3 => ['rate_3d', 54.0], 6 => ['rate_7d', 105.0],
            7 => ['rate_7d', 105.0], 13 => ['rate_14d', 168.0],
            14 => ['rate_14d', 168.0], 29 => ['monthly', 300.0],
            30 => ['monthly', 300.0],
            31 => ['monthly', 320.0],   // 1 month + 1 day at the 1-day price
            45 => ['monthly', 480.0],   // 1 month + 15 days at the 14-day price
            60 => ['monthly', 600.0],   // 2 months
        ];
        foreach ($expected as $days => [$tier, $amount]) {
            $quote = $this->calc->quote($car, $this->at(), $this->at()->addDays($days));
            $this->assertSame($days, $quote->days, "{$days} days");
            $this->assertSame($tier, $quote->tier, "{$days} days");
            $this->assertSame($amount, $quote->subtotal, "{$days} days");
        }
    }

    // ── The cap (owner, 2026-12-06): never dearer than a longer rental ──

    public function test_a_rental_is_charged_the_cheaper_longer_price_and_says_so(): void
    {
        $car = $this->car();
        // days => [charged at, amount]
        foreach ([6 => [7, 105.0], 13 => [14, 168.0], 29 => [30, 300.0], 59 => [60, 600.0]] as $days => [$to, $amount]) {
            $quote = $this->calc->quote($car, $this->at(), $this->at()->addDays($days));

            $this->assertSame($days, $quote->days, "{$days} days");
            $this->assertSame([$days, $to], [$quote->cappedFrom, $quote->cappedTo], "{$days} days");
            $this->assertSame($amount, $quote->subtotal, "{$days} days");
            $this->assertCount(1, $quote->lines);
            $this->assertSame("{$days} days — charged at the {$to}-day price (cheaper)", $quote->lines[0]['label']['en']);
            $this->assertStringContainsString((string) $to, $quote->lines[0]['label']['ar']);
            $this->assertSame([$days, $to], [$quote->toArray()['capped_from'], $quote->toArray()['capped_to']]);
        }

        // Not capped: the plain price stands, and says nothing about a cap.
        $plain = $this->calc->quote($car, $this->at(), $this->at()->addDays(5));
        $this->assertSame([null, null, 90.0], [$plain->cappedFrom, $plain->cappedTo, $plain->subtotal]);
    }

    public function test_per_day_extras_still_count_the_real_days_when_capped(): void
    {
        $seat = RentalExtra::query()->create(['name_en' => 'Child seat', 'price' => 2, 'per' => 'day']);

        $quote = $this->calc->quote($this->car(), $this->at(), $this->at()->addDays(6), extras: [$seat->id => 1]);

        $this->assertSame(7, $quote->cappedTo);
        $this->assertSame(12.0, $quote->lines[1]['amount']); // 6 real days × 2, not 7
        $this->assertSame(117.0, $quote->subtotal);          // 105 + 12
    }

    public function test_a_longer_rental_never_costs_less_for_any_length_up_to_120_days(): void
    {
        $cards = [
            'standard' => [],
            '3-day off' => ['rate_3d_enabled' => false],
            '7-day off' => ['rate_7d_enabled' => false],
            '14-day and month off' => ['rate_14d_enabled' => false, 'monthly_amount_enabled' => false],
            'month off' => ['monthly_amount_enabled' => false],
            'steep discounts' => ['rate_1d' => 50, 'rate_3d' => 20, 'rate_7d' => 8, 'rate_14d' => 6, 'monthly_amount' => 100],
            'odd prices' => ['rate_1d' => 33.333, 'rate_3d' => 31.5, 'rate_7d' => 29.999, 'rate_14d' => 19.75, 'monthly_amount' => 777.777],
            'only daily and month' => ['rate_3d_enabled' => false, 'rate_7d_enabled' => false, 'rate_14d_enabled' => false],
        ];
        foreach ($cards as $name => $overrides) {
            $car = $this->car($overrides);
            $previous = 0.0;
            for ($n = 1; $n <= 120; $n++) {
                $amount = $this->calc->rental($car, $n)['amount'];
                $this->assertGreaterThanOrEqual($previous, $amount, "{$name}: {$n} days ({$amount}) costs less than " . ($n - 1) . " days ({$previous})");
                $previous = $amount;
            }
        }
    }

    public function test_a_month_and_left_over_days_are_two_lines(): void
    {
        $quote = $this->calc->quote($this->car(), $this->at(), $this->at()->addDays(40));

        $this->assertSame(['Monthly price', '7-day price'], array_map(fn (array $l): string => $l['label']['en'], $quote->lines));
        $this->assertSame([1.0, 10.0], array_column($quote->lines, 'qty'));
        $this->assertSame(450.0, $quote->subtotal); // 300 + 10 × 15
    }

    public function test_up_to_two_hours_late_is_free_and_more_is_another_day(): void
    {
        $car = $this->car();

        $this->assertSame(1, $this->calc->quote($car, $this->at(), $this->at())->days);
        $this->assertSame(1, $this->calc->quote($car, $this->at(), $this->at('2026-12-10 13:00'))->days);
        $this->assertSame(1, $this->calc->quote($car, $this->at(), $this->at('2026-12-11 12:00'))->days);
        $this->assertSame(2, $this->calc->quote($car, $this->at(), $this->at('2026-12-11 12:01'))->days);
        $this->assertSame(3, $this->calc->quote($car, $this->at(), $this->at('2026-12-12 12:01'))->days);
    }

    public function test_times_are_read_in_bahrain(): void
    {
        // 07:00 UTC is 10:00 in Bahrain: the same moment, the same price.
        $utc = Carbon::parse('2026-12-10 07:00', 'UTC');
        $quote = $this->calc->quote($this->car(), $utc, $this->at('2026-12-13 10:00'));

        $this->assertSame(3, $quote->days);
    }

    public function test_a_return_before_the_pick_up_is_refused(): void
    {
        $this->expectException(FarePriceException::class);
        $this->calc->quote($this->car(), $this->at(), $this->at('2026-12-09 10:00'));
    }

    public function test_a_switched_off_tier_falls_back_to_the_lower_one(): void
    {
        $noThree = $this->car(['rate_3d_enabled' => false]);
        $quote = $this->calc->quote($noThree, $this->at(), $this->at()->addDays(5));
        $this->assertSame(['rate_1d', 100.0], [$quote->tier, $quote->subtotal]);

        $noFourteen = $this->car(['rate_14d' => null]);
        $quote = $this->calc->quote($noFourteen, $this->at(), $this->at()->addDays(20));
        $this->assertSame(['rate_7d', 300.0], [$quote->tier, $quote->subtotal]);
    }

    public function test_with_nothing_on_below_the_next_higher_tier_is_used(): void
    {
        $onlyWeekly = $this->car(['rate_1d_enabled' => false, 'rate_3d_enabled' => false, 'rate_14d_enabled' => false]);
        $quote = $this->calc->quote($onlyWeekly, $this->at(), $this->at()->addDays(2));

        $this->assertSame(['rate_7d', 30.0], [$quote->tier, $quote->subtotal]);
    }

    public function test_a_car_with_no_daily_price_on_cannot_be_priced(): void
    {
        $monthOnly = $this->car(['rate_1d_enabled' => false, 'rate_3d_enabled' => false, 'rate_7d_enabled' => false, 'rate_14d_enabled' => false]);

        // A whole month still prices from the monthly amount.
        $this->assertSame(300.0, $this->calc->quote($monthOnly, $this->at(), $this->at()->addDays(30))->subtotal);

        $this->expectException(FarePriceException::class);
        $this->calc->quote($monthOnly, $this->at(), $this->at()->addDays(5));
    }

    public function test_with_the_month_off_every_day_is_priced_by_the_tier(): void
    {
        $quote = $this->calc->quote($this->car(['monthly_amount_enabled' => false]), $this->at(), $this->at()->addDays(45));

        $this->assertSame(['rate_14d', 540.0], [$quote->tier, $quote->subtotal]); // 45 × 12
    }

    public function test_delivery_and_collection_each_cost_one_way_fee(): void
    {
        $airport = DeliveryPlace::query()->create(['name_en' => 'Airport', 'name_ar' => 'المطار', 'fee' => 5]);
        $car = $this->car();

        $quote = $this->calc->quote($car, $this->at(), $this->at()->addDays(1), $airport, $airport);

        $this->assertSame(['rental', 'delivery', 'collection'], array_column($quote->lines, 'kind'));
        $this->assertSame('Delivery: Airport', $quote->lines[1]['label']['en']);
        $this->assertStringContainsString('المطار', $quote->lines[1]['label']['ar']);
        $this->assertSame(30.0, $quote->subtotal); // 20 + 5 + 5

        $airport->update(['active' => false]);
        $this->expectException(FarePriceException::class);
        $this->calc->quote($car, $this->at(), $this->at()->addDays(1), $airport->refresh());
    }

    public function test_extras_per_day_per_booking_and_the_cars_own_price(): void
    {
        $seat = RentalExtra::query()->create(['name_en' => 'Child seat', 'price' => 3, 'per' => 'day']);
        $cleaning = RentalExtra::query()->create(['name_en' => 'Cleaning', 'price' => 10, 'per' => 'booking']);
        $insurance = RentalExtra::query()->create(['name_en' => 'Full insurance', 'price' => 5, 'per' => 'day', 'price_per_car' => true]);
        $car = $this->car();
        DB::table('rental_fare_car_extra')->insert(['fare_car_id' => $car->id, 'extra_id' => $insurance->id, 'enabled' => true, 'price_override' => 7]);

        $quote = $this->calc->quote($car->refresh(), $this->at(), $this->at()->addDays(4), extras: [$seat->id => 2, $cleaning->id => 1, $insurance->id => 1]);

        $extras = array_values(array_filter($quote->lines, fn (array $l): bool => $l['kind'] === 'extra'));
        $this->assertSame([24.0, 10.0, 28.0], array_column($extras, 'amount')); // 2 seats × 4 days × 3; once; 4 days × 7
        $this->assertSame(72.0 + 62.0, $quote->subtotal); // rental 4 × 18 = 72
    }

    public function test_an_extra_the_car_switched_off_or_an_inactive_one_is_refused(): void
    {
        $gps = RentalExtra::query()->create(['name_en' => 'GPS', 'price' => 2, 'per' => 'day']);
        $car = $this->car();
        DB::table('rental_fare_car_extra')->insert(['fare_car_id' => $car->id, 'extra_id' => $gps->id, 'enabled' => false]);

        $this->expectException(FarePriceException::class);
        $this->calc->quote($car->refresh(), $this->at(), $this->at()->addDays(2), extras: [$gps->id => 1]);
    }

    public function test_vat_is_on_rental_delivery_and_extras_but_not_the_deposit(): void
    {
        $place = DeliveryPlace::query()->create(['name_en' => 'Juffair', 'fee' => 5]);
        $cleaning = RentalExtra::query()->create(['name_en' => 'Cleaning', 'price' => 10, 'per' => 'booking']);

        $quote = $this->calc->quote($this->car(), $this->at(), $this->at()->addDays(3), $place, extras: [$cleaning->id => 1]);

        $this->assertSame(69.0, $quote->subtotal);    // 54 + 5 + 10
        $this->assertSame(10.0, $quote->vatRate);
        $this->assertSame(6.9, $quote->vatAmount);
        $this->assertSame(75.9, $quote->total);
        $this->assertSame(50.0, $quote->deposit);     // held, no VAT
        $this->assertSame(125.9, $quote->totalWithDeposit());
    }

    public function test_money_is_rounded_to_fils_per_line_and_vat_once(): void
    {
        $car = $this->car(['rate_3d' => 7.777]);

        $quote = $this->calc->quote($car, $this->at(), $this->at()->addDays(3));

        $this->assertSame(23.331, $quote->subtotal);
        $this->assertSame(2.333, $quote->vatAmount);
        $this->assertSame(25.664, $quote->total);
    }

    public function test_the_from_price_is_the_cheapest_per_day_tier_with_vat(): void
    {
        // Cheapest switched-on per-day tier: 12 (14-day), + 10% VAT. The month is NOT spread over 30 days.
        $car = $this->car();
        $this->assertSame(12.0, $car->fromPricePerDay());
        $this->assertSame(13.2, $car->fromPricePerDayInclVat());
        $this->assertSame(330.0, $car->monthlyAmountInclVat());

        $payload = $car->publicPayload()['prices'];
        $this->assertSame([13.2, 330.0], [$payload['from_per_day_incl_vat'], $payload['monthly_incl_vat']]);
    }

    public function test_a_month_only_card_has_no_from_per_day_price_and_shows_the_month(): void
    {
        $monthOnly = $this->car(['rate_1d_enabled' => false, 'rate_3d_enabled' => false, 'rate_7d_enabled' => false, 'rate_14d_enabled' => false]);

        $this->assertNull($monthOnly->fromPricePerDay());
        $this->assertNull($monthOnly->fromPricePerDayInclVat());
        $payload = $monthOnly->publicPayload()['prices'];
        $this->assertNull($payload['from_per_day_incl_vat']);
        $this->assertSame(330.0, $payload['monthly_incl_vat']);

        // The staff list shows the month instead of a dash.
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(\Modules\Rental\Livewire\FareCars::class)
            ->assertSee(__(':amount / month', ['amount' => \App\Erp\Views\ValueFormat::money(300)]));

        $nothing = $this->car(['rate_1d_enabled' => false, 'rate_3d_enabled' => false, 'rate_7d_enabled' => false, 'rate_14d_enabled' => false, 'monthly_amount_enabled' => false]);
        $this->assertNull($nothing->publicPayload()['prices']['monthly_incl_vat']);
    }

    public function test_someone_who_may_only_look_can_check_a_price_on_the_card(): void
    {
        $car = $this->car();
        $airport = DeliveryPlace::query()->create(['name_en' => 'Airport', 'fee' => 5]);
        $this->actingAs(User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares']]));

        Livewire::test(FareCarForm::class, ['id' => $car->id])
            ->set('tab', 'prices')
            ->assertSee('Price check')
            ->set('checkPickup', '2026-12-10T10:00')
            ->set('checkReturn', '2026-12-14T10:00')
            ->set('checkDropOff', $airport->id)
            ->call('priceCheck')
            ->assertSet('checkError', '')
            ->assertSet('checkResult.days', 4)
            ->assertSet('checkResult.subtotal', 77.0)   // 4 × 18 + 5
            ->assertSet('checkResult.total', 84.7)
            ->assertSee(\App\Erp\Views\ValueFormat::money(84.7));
    }

    public function test_the_price_check_says_why_it_cannot_price(): void
    {
        $car = $this->car();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(FareCarForm::class, ['id' => $car->id])
            ->set('tab', 'prices')
            ->set('checkPickup', '2026-12-10T10:00')
            ->set('checkReturn', '2026-12-09T10:00')
            ->call('priceCheck')
            ->assertSet('checkResult', null)
            ->assertSet('checkError', 'The return time is before the pick-up time.');
    }

    // ── From the independent review of step 2 ──

    public function test_the_price_check_result_cannot_be_set_from_the_browser(): void
    {
        $car = $this->car();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        Livewire::test(FareCarForm::class, ['id' => $car->id])->set('checkResult', ['lines' => 'boom']);
    }

    public function test_the_from_price_rounds_exactly_like_a_quote(): void
    {
        // 1.005 + VAT: the quote adds round(0.1005, 3) = 0.101 → 1.106 (not round(1.1055, 3)).
        $car = $this->car(['rate_1d' => 1.005, 'rate_3d_enabled' => false, 'rate_7d_enabled' => false, 'rate_14d_enabled' => false, 'monthly_amount_enabled' => false]);
        $quote = $this->calc->quote($car, $this->at(), $this->at()->addDay());

        $this->assertSame($quote->total, $car->fromPricePerDayInclVat());
    }

    public function test_a_tier_or_month_priced_zero_counts_as_switched_off(): void
    {
        $quote = $this->calc->quote($this->car(['rate_3d' => 0]), $this->at(), $this->at()->addDays(4));
        $this->assertSame(['rate_1d', 80.0], [$quote->tier, $quote->subtotal]);

        $quote = $this->calc->quote($this->car(['monthly_amount' => 0]), $this->at(), $this->at()->addDays(30));
        $this->assertSame(['rate_14d', 360.0], [$quote->tier, $quote->subtotal]);
    }

    public function test_negative_fees_and_extra_prices_are_never_a_discount(): void
    {
        $place = DeliveryPlace::query()->create(['name_en' => 'Airport', 'fee' => -5]);
        $extra = RentalExtra::query()->create(['name_en' => 'Seat', 'price' => -3, 'per' => 'day']);

        $this->assertSame(0.0, $place->refresh()->fee);
        $this->assertSame(0.0, $extra->refresh()->price);
        // Even a row written around the model prices at 0.
        DB::table('rental_delivery_places')->where('id', $place->id)->update(['fee' => -5]);
        $quote = $this->calc->quote($this->car(), $this->at(), $this->at()->addDay(), $place->refresh());
        $this->assertSame(20.0, $quote->subtotal);
    }

    public function test_quote_by_ids_refuses_unknown_places_and_extras(): void
    {
        $car = $this->car(['active' => true]);

        try {
            $this->calc->quoteByIds($car, $this->at(), $this->at()->addDay(), dropOffId: 999);
            $this->fail('An unknown place must be refused.');
        } catch (FarePriceException) {
        }
        $inactive = DeliveryPlace::query()->create(['name_en' => 'Old branch', 'fee' => 3, 'active' => false]);
        try {
            $this->calc->quoteByIds($car, $this->at(), $this->at()->addDay(), collectionId: $inactive->id);
            $this->fail('An inactive place must be refused.');
        } catch (FarePriceException) {
        }

        $this->expectException(FarePriceException::class);
        $this->calc->quoteByIds($car, $this->at(), $this->at()->addDay(), extras: [999 => 1]);
    }

    public function test_extra_quantity_is_capped_and_the_website_needs_an_active_car(): void
    {
        $seat = RentalExtra::query()->create(['name_en' => 'Child seat', 'price' => 2, 'per' => 'booking']);
        $car = $this->car(['active' => false]);

        // Staff may price a switched-off car; quantity is held to 1..10.
        $quote = $this->calc->quote($car, $this->at(), $this->at()->addDay(), extras: [$seat->id => 500]);
        $this->assertSame(20.0, $quote->lines[1]['amount']); // 10 × 2

        // The website (quoteByIds requires an active car by default) may not.
        $this->expectException(FarePriceException::class);
        $this->calc->quoteByIds($car, $this->at(), $this->at()->addDay());
    }

    public function test_line_labels_come_in_arabic_too(): void
    {
        $quote = $this->calc->quote($this->car(), $this->at(), $this->at()->addDays(3));

        $this->assertSame('3-day price', $quote->lines[0]['label']['en']);
        $this->assertNotSame('3-day price', $quote->lines[0]['label']['ar']);
    }
}
