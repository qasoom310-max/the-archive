<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Modules\Limousine\Services\CouponSender;
use Modules\Limousine\Support\CouponBalance;
use Throwable;

/**
 * The box that emails a customer their coupon balance: one paper for
 * everything they hold ({@see CouponSender::sendBalance()}).
 *
 * A small component of its own, placed on the Coupons page, the bookings list
 * and the rental orders list, and opened with the `open-coupon-balance-send`
 * event. Being its own component matters on the two lists: the yellow "saved"
 * bar there carries the reference the office forwards to the customer, and it
 * goes away the moment the list itself answers a button. This box opens and
 * sends without the list being asked anything, so the bar stays.
 *
 * Nothing is sent by itself (the owner's choice, 2026-12-24): the address is
 * offered filled in, the person looks at it and presses Send.
 */
final class CouponBalanceSend extends Component
{
    /** Whose balance is being sent. Set by open(), never by the browser. */
    #[Locked]
    public ?int $customerId = null;

    /**
     * Where it goes: offered from where their paper last went, else the
     * customer's own address, and editable, because the address on file is
     * often whoever placed the booking and not whoever paid.
     */
    public string $email = '';

    /** Where it went, once sent: the box then says so and offers Close. */
    #[Locked]
    public string $sentTo = '';

    #[On('open-coupon-balance-send')]
    public function open(int $customerId): void
    {
        $this->guard();

        // On the rental orders list too, where coupons may not exist at all.
        $holding = CouponBalance::installed() ? CouponBalance::ofCustomer($customerId) : null;
        if ($holding === null) {
            return;
        }

        $this->resetErrorBag();
        $this->customerId = $customerId;
        $this->sentTo = '';
        $this->email = app(CouponSender::class)->suggestedBalanceEmail($holding);
    }

    public function close(): void
    {
        $this->customerId = null;
        $this->email = '';
        $this->sentTo = '';
        $this->resetErrorBag();
    }

    public function send(): void
    {
        $this->guard();

        if ($this->customerId === null) {
            return;
        }

        $holding = CouponBalance::ofCustomer($this->customerId);
        if ($holding === null) {
            $this->close();

            return;
        }

        // An address pasted with a space after it is still that address.
        $this->email = trim($this->email);

        $this->validate(
            ['email' => ['required', 'email', 'max:255']],
            [],
            ['email' => __('Email')],
        );

        try {
            $result = app(CouponSender::class)->sendBalance($holding, $this->email);
        } catch (Throwable $e) {
            // Mail leans on something outside the app, so a failure is said
            // where the person is looking and does not arrive as a 500.
            $this->addError('email', __('Could not send: :reason', ['reason' => $e->getMessage()]));

            return;
        }

        $this->sentTo = $result['email'];
        // The Coupons page redraws its "sent" mark.
        $this->dispatch('coupon-balance-sent', customerId: $this->customerId);
    }

    /**
     * Whoever may write a limousine booking or a rental order: those are the
     * two places a balance is used, and the person who used it is the one who
     * sends the customer what is left. Checked on every action: this box is
     * on pages whose own check is about something else.
     */
    private function guard(): void
    {
        abort_unless($this->viewerMaySend(), 403);
    }

    private function viewerMaySend(): bool
    {
        $access = app(AccessControl::class);
        $user = Auth::user();

        return $access->allows($user, AccessControl::COUPON_OPENED_WITH, Permission::Write)
            || $access->allows($user, 'rental.order', Permission::Write);
    }

    public function render(): View
    {
        $holding = $this->customerId !== null && $this->viewerMaySend()
            ? CouponBalance::ofCustomer($this->customerId)
            : null;

        return view('limousine::coupon-balance-send', ['holding' => $holding]);
    }
}
