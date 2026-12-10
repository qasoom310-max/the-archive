<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Views\ValueFormat;
use Illuminate\Support\Facades\App;
use Tests\TestCase;

/**
 * A payment by transfer is a BANK transfer. "Transfer" alone is also a kind
 * of limousine trip, and in Arabic the two need different words (the owner,
 * 2026-12-10: "تحويل بنكي for payments").
 */
final class PaymentMethodLabelTest extends TestCase
{
    public function test_a_transfer_payment_reads_as_a_bank_transfer(): void
    {
        $this->assertSame('Bank transfer', ValueFormat::paymentMethod('transfer'));
        $this->assertSame('Card', ValueFormat::paymentMethod('credit_card'));
        $this->assertSame('Online (Tap)', ValueFormat::paymentMethod('online'));
        $this->assertSame('', ValueFormat::paymentMethod(null));

        App::setLocale('ar');
        $this->assertSame('تحويل بنكي', ValueFormat::paymentMethod('transfer'));
        $this->assertSame('نقدًا', ValueFormat::paymentMethod('cash'));
        // The trip type keeps its own word.
        $this->assertNotSame('تحويل بنكي', __('Transfer'));
    }
}
