<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Limousine\Models\LimoPayout;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The photo or file that proves a payment on the Money to pay page.
 *
 * The file is posted straight here (not through Livewire's temporary-upload
 * pipeline, which is unreliable on the host) and kept on the PRIVATE disk,
 * the way Expenses keeps bill photos. Where it was stored is parked for a
 * while under a random token tied to the person who uploaded it; the pay page
 * hands that token back, so the file's path comes from the server and never
 * from the browser. It is shown again only to the people who may open the
 * page: the owner and the accountant.
 */
final class PaymentProofController extends Controller
{
    public const CACHE_MINUTES = 240;

    public static function cacheKey(string $token): string
    {
        return 'limo-pay-proof:' . $token;
    }

    /**
     * What was parked under a token by this person, or null.
     *
     * @return array{path: string, name: string, mime: string}|null
     */
    public static function parked(string $token, ?int $userId): ?array
    {
        if ($userId === null || preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }

        $held = Cache::get(self::cacheKey($token));
        if (! is_array($held) || ($held['user'] ?? null) !== $userId || ! is_string($held['path'] ?? null)) {
            return null;
        }

        return [
            'path' => $held['path'],
            'name' => is_string($held['name'] ?? null) ? $held['name'] : '',
            'mime' => is_string($held['mime'] ?? null) ? $held['mime'] : '',
        ];
    }

    /** A proof that was uploaded and then replaced or taken off before saving. */
    public static function discard(string $token, ?int $userId): void
    {
        $held = self::parked($token, $userId);
        if ($held === null) {
            return;
        }

        Storage::disk(LimoPayout::PROOF_DISK)->delete($held['path']);
        Cache::forget(self::cacheKey($token));
    }

    public function store(Request $request): JsonResponse
    {
        $this->guard();

        $request->validate([
            // A photo of the transfer, or the PDF the bank gives. No SVG, no HTML.
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:12288'],
        ]);

        $file = $request->file('file');
        abort_if($file === null || is_array($file), 422);

        $path = $file->store(LimoPayout::PROOF_FOLDER, LimoPayout::PROOF_DISK);
        abort_if($path === false, 500);

        $name = mb_substr(trim($file->getClientOriginalName()), 0, 190);
        $token = Str::random(40);
        Cache::put(self::cacheKey($token), [
            'user' => (int) Auth::id(),
            'path' => $path,
            'name' => $name,
            'mime' => (string) $file->getMimeType(),
        ], now()->addMinutes(self::CACHE_MINUTES));

        return response()->json(['token' => $token, 'name' => $name]);
    }

    /** The proof kept with a saved payment. */
    public function show(int $payout): StreamedResponse
    {
        $this->guard();

        $record = LimoPayout::query()->findOrFail($payout);
        $path = (string) $record->proof_path;
        abort_if($path === '' || ! Storage::disk(LimoPayout::PROOF_DISK)->exists($path), 404);

        // A plain name of our own: the uploaded one is the sender's text.
        $name = str_replace('/', '-', (string) ($record->reference ?? 'payment')) . '.' . strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return Storage::disk(LimoPayout::PROOF_DISK)->response($path, $name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The owner and the accountant, nobody else. */
    private function guard(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canConfirmPayments(), 403);
    }
}
