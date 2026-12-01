<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AbdullahChatSource;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

final class AbdullahChatStatsTest extends TestCase
{
    public function test_it_counts_chats_inside_a_zip_without_printing_their_content(): void
    {
        Storage::fake('local');
        $chat = json_encode(['messages' => [
            ['from' => 'Ahmed Secret', 'messageType' => 'text', 'text' => 'مرحبا اريد سيارة', 'date' => '2022-03-01T10:00:00'],
            ['from' => 'Wanaan', 'text' => 'Hello, the price is 25', 'date' => '2024-11-05T09:00:00'],
        ]]);
        $tmp = tempnam(sys_get_temp_dir(), 'z');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('Ahmed Secret 33445566/chat.json', (string) $chat);
        $zip->addFromString('Ahmed Secret 33445566/photo.jpg', 'x');
        $zip->close();
        Storage::disk('local')->put(AbdullahChatSource::FOLDER . '/abc.zip', (string) file_get_contents($tmp));
        @unlink($tmp);

        $this->artisan('abdullah:chat-stats')
            ->expectsOutputToContain('Messages found: 2 (with Arabic letters: 1)')
            ->expectsOutputToContain('Dates: 2022-03 to 2024-11')
            ->expectsOutputToContain('Text messages per chat: min 2, middle 2, max 2 (1 chats)')
            ->expectsOutputToContain('Messages by year: 2022: 1, 2024: 1')
            ->doesntExpectOutputToContain('Ahmed')
            ->doesntExpectOutputToContain('33445566')
            ->doesntExpectOutputToContain('مرحبا')
            ->assertSuccessful();
    }

    public function test_it_reads_the_message_body_field_name(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put(AbdullahChatSource::FOLDER . '/a.json', (string) json_encode([
            ['displayName' => 'Customer', 'messageTime' => 1700000000, 'messageType' => 'chat', 'messageBody' => 'hi', 'messageId' => 'x1'],
            ['displayName' => 'Customer', 'messageTime' => 1700000100, 'messageType' => 'image', 'messageBody' => '', 'messageId' => 'x2'],
        ]));

        $this->artisan('abdullah:chat-stats')
            ->expectsOutputToContain('Messages found: 1')
            ->expectsOutputToContain('Message types: chat 1, image 1')
            ->doesntExpectOutputToContain('Customer,')
            ->assertSuccessful();
    }
}
