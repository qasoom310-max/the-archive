<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Settings\AbdullahWebsite;
use App\Models\AbdullahChatSource;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Abdullah on the website, step 1: the owner uploads WhatsApp chat history
 * (in pieces, joined on the last one) to the private disk.
 */
final class AbdullahWebsiteTest extends TestCase
{
    use DatabaseMigrations;

    private function owner(): User
    {
        return User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
    }

    /** @return array<string, mixed> */
    private function piece(string $upload, int $index, int $total, string $name, string $content): array
    {
        return [
            'upload' => $upload, 'index' => $index, 'total' => $total, 'name' => $name,
            'chunk' => UploadedFile::fake()->createWithContent('piece', $content),
        ];
    }

    public function test_pieces_are_joined_into_one_private_file(): void
    {
        Storage::fake('local');
        $this->actingAs($this->owner());
        $id = (string) Str::uuid();

        $this->postJson(route('abdullah.chat-upload'), $this->piece($id, 0, 2, 'Chat with Ahmed.txt', "12/01/2023, 10:00 - Ahmed: Hi\n"))
            ->assertOk()->assertJson(['ok' => true]);
        $this->postJson(route('abdullah.chat-upload'), $this->piece($id, 1, 2, 'Chat with Ahmed.txt', "12/01/2023, 10:01 - Wanaan: Hello\n"))
            ->assertOk()->assertJson(['done' => true]);

        $source = AbdullahChatSource::query()->sole();
        $this->assertSame('Chat with Ahmed.txt', $source->original_name);
        $this->assertStringStartsWith('abdullah-chats/', $source->path);
        Storage::disk('local')->assertExists($source->path);
        $this->assertSame("12/01/2023, 10:00 - Ahmed: Hi\n12/01/2023, 10:01 - Wanaan: Hello\n", Storage::disk('local')->get($source->path));
        $this->assertSame([], Storage::disk('local')->allFiles('abdullah-chats/tmp'));

        Livewire::test(AbdullahWebsite::class)->assertSee('Chat with Ahmed.txt')->assertSeeHtml('data-chat-source');
    }

    public function test_only_txt_or_zip_is_accepted(): void
    {
        Storage::fake('local');
        $this->actingAs($this->owner());

        $this->postJson(route('abdullah.chat-upload'), $this->piece((string) Str::uuid(), 0, 1, 'photo.jpg', 'xx'))->assertStatus(422);
        $this->postJson(route('abdullah.chat-upload'), $this->piece((string) Str::uuid(), 0, 1, 'fake.zip', 'not a zip'))->assertStatus(422);
        $this->postJson(route('abdullah.chat-upload'), $this->piece((string) Str::uuid(), 0, 1, 'fake.json', 'hello'))->assertStatus(422);
        $this->postJson(route('abdullah.chat-upload'), $this->piece((string) Str::uuid(), 0, 1, 'chats.xlsx', 'PK..'))->assertStatus(422);
        $this->assertSame(0, AbdullahChatSource::query()->count());

        $this->postJson(route('abdullah.chat-upload'), $this->piece((string) Str::uuid(), 0, 1, 'chats.json', "\xEF\xBB\xBF [{\"from\":\"customer\",\"text\":\"مرحبا\"}]"))->assertOk();
        $this->postJson(route('abdullah.chat-upload'), $this->piece((string) Str::uuid(), 0, 1, 'chats.csv', "date,from,text\n2023-01-01,customer,hi\n"))->assertOk();
        $this->assertSame(2, AbdullahChatSource::query()->count());
    }

    public function test_only_the_owner_can_open_or_upload(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        $this->get('/app/settings/abdullah/website')->assertForbidden();
        $this->postJson(route('abdullah.chat-upload'), $this->piece((string) Str::uuid(), 0, 1, 'a.txt', 'hi'))->assertForbidden();
    }

    public function test_deleting_removes_the_file(): void
    {
        Storage::fake('local');
        $this->actingAs($this->owner());
        Storage::disk('local')->put('abdullah-chats/x.txt', 'hi');
        $source = AbdullahChatSource::query()->create(['original_name' => 'x.txt', 'path' => 'abdullah-chats/x.txt', 'size' => 2]);

        Livewire::test(AbdullahWebsite::class)->call('remove', $source->id);

        $this->assertSame(0, AbdullahChatSource::query()->count());
        Storage::disk('local')->assertMissing('abdullah-chats/x.txt');
    }
}
