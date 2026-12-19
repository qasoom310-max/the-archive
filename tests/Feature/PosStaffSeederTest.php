<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PosStaffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The cashier seeder runs on every upload to the live server. It must never
 * carry a password, and never touch the password of an account that exists.
 */
final class PosStaffSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_the_three_cashiers_in_the_pos_group(): void
    {
        $this->seed(PosStaffSeeder::class);

        foreach (['ramadan', 'faraj', 'osama'] as $name) {
            $user = User::query()->where('name', $name)->sole();

            $this->assertNull($user->email);
            $this->assertFalse((bool) $user->is_admin);
            $this->assertTrue($user->groups()->where('code', 'pos_user')->exists());
            $this->assertNotSame('', (string) $user->password);
        }
    }

    public function test_a_cashier_who_exists_keeps_the_password_they_chose(): void
    {
        $cashier = User::factory()->create([
            'name' => 'faraj',
            'email' => null,
            'password' => Hash::make('chosen-by-the-cashier'),
        ]);

        $this->seed(PosStaffSeeder::class);

        $this->assertTrue(Hash::check('chosen-by-the-cashier', (string) $cashier->fresh()?->password));
        $this->assertSame(1, User::query()->where('name', 'faraj')->count());
    }

    public function test_running_it_again_leaves_every_password_alone(): void
    {
        $this->seed(PosStaffSeeder::class);
        $before = User::query()->whereIn('name', ['ramadan', 'faraj', 'osama'])->pluck('password', 'name')->all();

        $this->seed(PosStaffSeeder::class);
        $after = User::query()->whereIn('name', ['ramadan', 'faraj', 'osama'])->pluck('password', 'name')->all();

        $this->assertSame($before, $after);
    }

    public function test_the_seeder_file_holds_no_password(): void
    {
        $source = (string) file_get_contents(database_path('seeders/PosStaffSeeder.php'));

        $this->assertDoesNotMatchRegularExpression("/'password'\s*=>\s*'/", $source);
    }
}
