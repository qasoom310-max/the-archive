<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\Release;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/**
 * A page left open across a deploy learns a newer ERP is live: the page says
 * which release it was loaded with, and every answer says which one is live.
 */
final class ReleaseReloadTest extends TestCase
{
    use DatabaseMigrations;

    private string $file;

    private ?string $before = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = base_path('RELEASE');
        $this->before = is_file($this->file) ? (string) file_get_contents($this->file) : null;
        Release::forget();
    }

    protected function tearDown(): void
    {
        $this->before === null ? @unlink($this->file) : file_put_contents($this->file, $this->before);
        Release::forget();
        parent::tearDown();
    }

    public function test_every_answer_and_the_page_carry_the_live_release(): void
    {
        file_put_contents($this->file, "1a5341fdd7ef62a5f6b61bc2f5eebd7fc43e2f3a\n");

        $this->head('/up')->assertHeader('X-App-Release', '1a5341fdd7ef62a5f6b61bc2f5eebd7fc43e2f3a');

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get('/')
            ->assertOk()
            ->assertHeader('X-App-Release', '1a5341fdd7ef62a5f6b61bc2f5eebd7fc43e2f3a')
            ->assertSee('<meta name="app-release" content="1a5341fdd7ef62a5f6b61bc2f5eebd7fc43e2f3a">', false);
    }

    public function test_without_a_release_file_nothing_is_announced(): void
    {
        @unlink($this->file);

        $this->head('/up')->assertHeaderMissing('X-App-Release');
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get('/')
            ->assertSee('<meta name="app-release" content="">', false);
    }

    public function test_only_a_commit_id_is_ever_read_from_the_file(): void
    {
        file_put_contents($this->file, "abc123\"><script>x</script>\n");

        $this->assertMatchesRegularExpression('/^[0-9a-f]+$/i', Release::id());
    }
}
