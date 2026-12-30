<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Limousine\Livewire\PettyCash;
use Modules\Limousine\Models\LimoPettyTopup;
use Modules\Limousine\Services\PettyCash as PettyCashService;
use Tests\TestCase;

/**
 * Office cash top-ups (the owner, 2026-12-30).
 *
 * One bank transfer is one top-up. The same transfer was typed twice a week
 * apart and the office cash read too high, with no way to take the repeat out.
 * So: a reference already on a top-up is refused, and the owner and the
 * accountant can delete a top-up entered by mistake, with a reason.
 */
final class LimoPettyTopUpTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
    }

    private function asOwner(): User
    {
        $user = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'name' => 'Owner O']);
        $this->actingAs($user);

        return $user;
    }

    private function asAccountant(): User
    {
        $user = User::factory()->create(['is_admin' => true, 'is_accountant' => true, 'name' => 'Amal']);
        $this->actingAs($user);

        return $user;
    }

    /** An administrator who is neither the owner nor the accountant. */
    private function asManager(): User
    {
        $user = User::factory()->create(['is_admin' => true, 'name' => 'Desk D']);
        $this->actingAs($user);

        return $user;
    }

    private function petty(): PettyCashService
    {
        return app(PettyCashService::class);
    }

    private function topUp(float $amount, ?string $reference, string $date = '2026-10-15'): LimoPettyTopup
    {
        $topup = $this->petty()->topUp($amount, $date, $reference, 'Amal');
        $this->assertNotNull($topup);

        return $topup;
    }

    public function test_a_reference_already_on_a_top_up_is_refused(): void
    {
        $this->asAccountant();
        $this->topUp(150, 'FT00000AAA11');

        Livewire::test(PettyCash::class)
            ->call('openTopUp')
            ->set('topAmount', '150')
            ->set('topDate', '2026-10-15')
            ->set('topNotes', 'FT00000AAA11')
            ->call('saveTopUp')
            ->assertHasErrors('topNotes')
            ->assertSee('This reference is already on a top-up')
            ->assertSee('15-Oct-2026')
            // The box stays open so the reference can be corrected.
            ->assertSet('toppingUp', true);

        $this->assertSame(1, LimoPettyTopup::query()->count());
        $this->assertSame(150.0, $this->petty()->floatBalance());
    }

    public function test_the_same_reference_typed_another_way_is_still_the_same_reference(): void
    {
        $this->asAccountant();
        $this->topUp(150, 'FT00000AAA11');

        foreach (['ft00000aaa11', ' FT00000AAA11 ', 'FT00000AAA11 -', 'FT00000 AAA11', 'FT-00000-AAA11'] as $typed) {
            Livewire::test(PettyCash::class)
                ->call('openTopUp')
                ->set('topAmount', '150')
                ->set('topDate', '2026-10-22')
                ->set('topNotes', $typed)
                ->call('saveTopUp')
                ->assertHasErrors('topNotes');
        }

        $this->assertSame(1, LimoPettyTopup::query()->count());
    }

    public function test_a_new_reference_and_an_empty_reference_are_added(): void
    {
        $this->asAccountant();
        $this->topUp(150, 'FT00000AAA11');

        Livewire::test(PettyCash::class)
            ->call('openTopUp')
            ->set('topAmount', '160')
            ->set('topDate', '2026-10-15')
            ->set('topNotes', 'FT00000BBB22')
            ->call('saveTopUp')
            ->assertHasNoErrors()
            ->assertSet('toppingUp', false);

        // Cash put in with no bank transfer has no reference: never checked.
        foreach ([1, 2] as $ignored) {
            Livewire::test(PettyCash::class)
                ->call('openTopUp')
                ->set('topAmount', '20')
                ->set('topDate', '2026-10-16')
                ->set('topNotes', '')
                ->call('saveTopUp')
                ->assertHasNoErrors();
        }

        $this->assertSame(4, LimoPettyTopup::query()->count());
        $this->assertSame(350.0, $this->petty()->floatBalance());
    }

    public function test_the_rule_holds_for_any_caller_not_only_the_screen(): void
    {
        $this->topUp(150, 'FT00000AAA11');

        $this->assertNull($this->petty()->topUp(150, '2026-10-22', 'ft00000aaa11', 'Amal'));
        $this->assertNotNull($this->petty()->topUpProblem('FT00000AAA11'));
        $this->assertNull($this->petty()->topUpProblem('FT00000CCC33'));
        $this->assertNull($this->petty()->topUpProblem(null));
        $this->assertSame(1, LimoPettyTopup::query()->count());
    }

    public function test_delete_sits_on_top_up_rows_only_for_the_owner_and_the_accountant(): void
    {
        $this->asOwner();
        $this->topUp(150, 'FT00000AAA11');

        Livewire::withQueryParams(['tab' => 'float', 'floatMonth' => 'all'])->test(PettyCash::class)
            ->assertSeeHtml('data-topup-delete')
            ->assertSee('FT00000AAA11');

        $this->asAccountant();
        Livewire::withQueryParams(['tab' => 'float', 'floatMonth' => 'all'])->test(PettyCash::class)
            ->assertSeeHtml('data-topup-delete');

        // The desk tops up and gives cash, and deletes nothing.
        $this->asManager();
        Livewire::withQueryParams(['tab' => 'float', 'floatMonth' => 'all'])->test(PettyCash::class)
            ->assertSee('FT00000AAA11')
            ->assertDontSeeHtml('data-topup-delete');
    }

    public function test_a_top_up_typed_twice_is_deleted_with_a_reason_and_the_office_cash_goes_down(): void
    {
        $this->topUp(150, 'FT00000AAA11');
        $repeat = LimoPettyTopup::query()->create(['date' => '2026-10-15', 'amount' => 150, 'added_by' => 'Amal', 'notes' => 'FT00000AAA11']);
        $this->topUp(160, 'FT00000BBB22');
        $this->assertSame(460.0, $this->petty()->floatBalance());

        $accountant = $this->asAccountant();

        $page = Livewire::withQueryParams(['tab' => 'float', 'floatMonth' => 'all'])->test(PettyCash::class)
            ->call('openDeleteTopUp', $repeat->id)
            ->assertSeeHtml('data-delete-topup-dialog')
            // Said before the press: the other top-up with this reference stays.
            ->assertSeeHtml('data-delete-topup-twin')
            ->assertSee('Another top-up has the same reference');

        // No reason, no delete.
        $page->call('deleteTopUp')->assertHasErrors('topDeleteReason');
        $this->assertSame(3, LimoPettyTopup::query()->count());

        $page->set('topDeleteReason', 'Same bank transfer typed twice')
            ->call('deleteTopUp')
            ->assertHasNoErrors()
            ->assertRedirect();

        $this->assertNull(LimoPettyTopup::query()->find($repeat->id));
        $this->assertSame(2, LimoPettyTopup::query()->count());
        $this->assertSame(310.0, $this->petty()->floatBalance());

        // Who, what and why are kept.
        $log = ActivityLog::query()->where('action', 'petty_topup_deleted')->first();
        $this->assertNotNull($log);
        $this->assertSame($accountant->id, (int) $log->user_id);
        $this->assertStringContainsString('FT00000AAA11', (string) json_encode($log->getAttributes()));
        $this->assertStringContainsString('Same bank transfer typed twice', (string) json_encode($log->getAttributes()));

        // The one that stayed still holds the reference.
        $this->assertNotNull($this->petty()->topUpProblem('FT00000AAA11'));
    }

    public function test_a_top_up_alone_on_its_reference_says_so_before_it_is_deleted(): void
    {
        $this->asOwner();
        $only = $this->topUp(150, 'FT00000AAA11');

        Livewire::withQueryParams(['tab' => 'float', 'floatMonth' => 'all'])->test(PettyCash::class)
            ->call('openDeleteTopUp', $only->id)
            ->assertSeeHtml('data-delete-topup-alone')
            ->assertDontSeeHtml('data-delete-topup-twin')
            ->set('topDeleteReason', 'Never paid in')
            ->call('deleteTopUp')
            ->assertHasNoErrors();

        $this->assertSame(0, LimoPettyTopup::query()->count());
        // Its reference is free again.
        $this->assertNull($this->petty()->topUpProblem('FT00000AAA11'));
    }

    public function test_nobody_else_deletes_a_top_up(): void
    {
        $topup = $this->topUp(150, 'FT00000AAA11');

        $this->asManager();
        Livewire::withQueryParams(['tab' => 'float'])->test(PettyCash::class)
            ->call('openDeleteTopUp', $topup->id)
            ->assertForbidden();
        Livewire::withQueryParams(['tab' => 'float'])->test(PettyCash::class)
            ->set('topDeleteReason', 'Let me')
            ->call('deleteTopUp')
            ->assertForbidden();

        // A member of staff with no petty cash access at all.
        $this->actingAs(User::factory()->create(['name' => 'Staff S']));
        Livewire::test(PettyCash::class)->assertForbidden();

        $this->assertSame(1, LimoPettyTopup::query()->count());
    }

    public function test_the_browser_cannot_point_the_delete_at_another_top_up(): void
    {
        $this->asOwner();
        $first = $this->topUp(150, 'FT00000AAA11');
        $second = $this->topUp(160, 'FT00000BBB22');

        $page = Livewire::withQueryParams(['tab' => 'float', 'floatMonth' => 'all'])->test(PettyCash::class)
            ->call('openDeleteTopUp', $first->id);

        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $page->set('deletingTopUpId', $second->id);
    }

    public function test_a_top_up_deleted_meanwhile_is_not_deleted_twice(): void
    {
        $this->asOwner();
        $topup = $this->topUp(150, 'FT00000AAA11');

        $page = Livewire::withQueryParams(['tab' => 'float', 'floatMonth' => 'all'])->test(PettyCash::class)
            ->call('openDeleteTopUp', $topup->id);

        // Someone else deleted it from another screen first.
        $this->assertNull($this->petty()->deleteTopUp((int) $topup->id));

        $page->set('topDeleteReason', 'Typed twice')
            ->call('deleteTopUp')
            ->assertHasErrors('topDeleteReason');

        $this->assertSame(0, ActivityLog::query()->where('action', 'petty_topup_deleted')->count());
    }
}
