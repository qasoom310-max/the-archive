<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Assistant\Brain;

use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Beta\Messages\BetaTextBlockParam;
use Anthropic\Beta\Messages\BetaToolUseBlock;
use Anthropic\Client;

/**
 * Claude, through the official Anthropic PHP SDK.
 *
 * Tuned for a chat on shared hosting: effort `low` keeps each round quick (the
 * work is routing a short request to the right tool, not deep reasoning), and a
 * tight timeout stops one slow call holding a PHP worker. Server-side refusal
 * fallbacks are on, so a policy decline is retried on the fallback model inside
 * the same call rather than surfacing as a dead end.
 */
final class ClaudeBrain implements Brain
{
    private const TIMEOUT_SECONDS = 25.0;

    private const MAX_TOKENS = 4096;

    /**
     * Put this between the part of a system prompt that is the same on every
     * call and the part that changes (the time, a counter). Everything before
     * it — the tools and that steady part — is then cached by Anthropic and
     * re-read at a tenth of the price on the next calls (prompt caching). A
     * prompt without the marker is sent as before, uncached.
     */
    public const PER_TURN = "\n\n[[per-turn context]]\n";

    /** Which line of the AI spending page this call is counted on. */
    private string $feature = 'whatsapp';

    /** The same brain, counted under another feature (e.g. the website chat). */
    public function forFeature(string $feature): self
    {
        $copy = clone $this;
        $copy->feature = $feature;

        return $copy;
    }

    public function respond(string $apiKey, string $model, string $system, array $messages, array $tools): BrainReply
    {
        $client = new Client(apiKey: $apiKey, requestOptions: ['timeout' => self::TIMEOUT_SECONDS, 'maxRetries' => 1]);

        $systemParam = $system;
        if (str_contains($system, self::PER_TURN)) {
            [$steady, $perTurn] = explode(self::PER_TURN, $system, 2);
            $systemParam = [
                BetaTextBlockParam::with(text: $steady, cacheControl: ['type' => 'ephemeral']),
                BetaTextBlockParam::with(text: $perTurn),
            ];
        }

        $send = fn (string|array $systemValue) => $client->beta->messages->create(
            maxTokens: self::MAX_TOKENS,
            messages: $messages,
            model: $model,
            system: $systemValue,
            tools: $tools,
            outputConfig: ['effort' => 'low'],
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        try {
            $message = $send($systemParam);
        } catch (\Throwable $e) {
            // Caching is a saving, never a reason to fail: if the cached form
            // is refused, send the plain text once, as before.
            if ($systemParam === $system) {
                throw $e;
            }
            \Illuminate\Support\Facades\Log::warning('Prompt caching refused, sent uncached', ['error' => $e->getMessage()]);
            $message = $send(str_replace(self::PER_TURN, "\n\n", $system));
        }
        \App\Erp\Ai\AiUsage::record($this->feature, $message);

        $text = '';
        $calls = [];

        foreach ($message->content as $block) {
            if ($block instanceof BetaTextBlock) {
                $text .= $block->text;
            } elseif ($block instanceof BetaToolUseBlock) {
                $calls[] = ['id' => $block->id, 'name' => $block->name, 'input' => $block->input];
            }
        }

        return new BrainReply(
            stopReason: (string) ($message->stopReason ?? ''),
            text: trim($text),
            toolCalls: $calls,
            content: array_values($message->content),
        );
    }
}
