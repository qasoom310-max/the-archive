<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use App\Erp\Activity\ActivityLogger;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\Rental\Models\DeliveryPlace;
use Modules\Rental\Models\FareCar;

/**
 * The office's Marketing Manager writes a car's SEO and GEO text (owner,
 * 2026-12-06). The whole round trip, in one place:
 *
 *   1. someone who may change Rent Car Fares asks ({@see request()}) → requested
 *   2. the office reads what to write from ({@see factsFor()}): card facts only,
 *      never suppliers, their prices, profit or fleet plates
 *   3. the office posts a draft ({@see acceptDraft()}) → draft. It is stored
 *      apart and never touches the live text; only the SEO/GEO fields are taken
 *   4. a person approves it into the live fields ({@see approve()}) → approved,
 *      or discards it ({@see discard()}). Nothing is ever approved by itself.
 */
final class FareSeoDrafts
{
    public const NONE = 'none';

    public const REQUESTED = 'requested';

    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    /** The text fields a draft may carry, with their longest length. Nothing else is taken. */
    public const TEXT_FIELDS = [
        'seo_title_en' => 255, 'seo_title_ar' => 255,
        'seo_description_en' => 500, 'seo_description_ar' => 500,
        'focus_keyword' => 255,
        'long_description_en' => 20000, 'long_description_ar' => 20000,
        'image_alt_en' => 255, 'image_alt_ar' => 255,
        'summary_en' => 1000, 'summary_ar' => 1000,
    ];

    /**
     * The office hears the same refusal for a car that does not exist and for one
     * nobody asked about, so a key cannot learn which ids exist.
     */
    public const NOT_WAITING = 'No car is waiting for an SEO draft with that number. It may not exist, or nobody asked (or it was already reviewed); ask again in the ERP first.';

    public function __construct(private readonly ActivityLogger $activity)
    {
    }

    public const MAX_FAQ = 10;

    public const MAX_AREAS = 30;

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [
            self::NONE => 'No SEO request',
            self::REQUESTED => 'Waiting for the Marketing Manager',
            self::DRAFT => 'SEO draft ready to review',
            self::APPROVED => 'SEO approved',
        ];
    }

    public function request(FareCar $car, User $by): void
    {
        $car->forceFill([
            'seo_status' => self::REQUESTED,
            'seo_requested_at' => Carbon::now(),
            'seo_requested_by' => $by->id,
        ])->save();
    }

    /**
     * What the writer works from: the card's facts and its current text.
     * Built field by field — never from the model's attributes — so nothing
     * internal can slip in.
     *
     * @return array<string, mixed>
     */
    public function factsFor(FareCar $car): array
    {
        $public = $car->publicPayload();
        unset($public['images']);

        return [
            'id' => $car->id,
            'requested_at' => $car->seo_requested_at?->toIso8601String(),
            'slug_locked' => $car->isPublished(),
            'facts' => $public,
            'delivery_places' => DeliveryPlace::query()->where('active', true)->orderBy('sort')->orderBy('id')->get()
                ->map(fn (DeliveryPlace $p): array => ['en' => $p->name_en, 'ar' => $p->name_ar])->all(),
        ];
    }

    /**
     * Take the office's draft, or say why not. Only the SEO/GEO fields are
     * read; anything else in the request is refused outright.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>  what was wrong (empty when taken)
     */
    public function acceptDraft(FareCar $car, array $input): array
    {
        if (! in_array($car->seo_status, [self::REQUESTED, self::DRAFT], true)) {
            return [self::NOT_WAITING];
        }
        $allowed = [...array_keys(self::TEXT_FIELDS), 'slug', 'faq', 'areas_served'];
        $unknown = array_values(array_diff(array_keys($input), $allowed));
        if ($unknown !== []) {
            return ['Only SEO and GEO fields may be sent; not: ' . implode(', ', $unknown) . '.'];
        }

        $rules = [
            'slug' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'faq' => ['nullable', 'array', 'max:' . self::MAX_FAQ],
            'faq.*' => ['array:q_en,a_en,q_ar,a_ar'],
            'faq.*.q_en' => ['nullable', 'string', 'max:500'],
            'faq.*.a_en' => ['nullable', 'string', 'max:2000'],
            'faq.*.q_ar' => ['nullable', 'string', 'max:500'],
            'faq.*.a_ar' => ['nullable', 'string', 'max:2000'],
            'areas_served' => ['nullable', 'array', 'max:' . self::MAX_AREAS],
            'areas_served.*' => ['string', 'max:120'],
        ];
        foreach (self::TEXT_FIELDS as $field => $max) {
            $rules[$field] = ['nullable', 'string', 'max:' . $max];
        }
        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            return array_values($validator->errors()->all());
        }

        $draft = [];
        foreach (array_keys(self::TEXT_FIELDS) as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            if ($value !== '') {
                $draft[$field] = $value;
            }
        }
        // A suggested address only while the car has never been on the website.
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($slug !== '' && ! $car->isPublished()) {
            $draft['slug'] = $slug;
        }
        if (isset($input['faq']) && is_array($input['faq'])) {
            $faq = [];
            foreach ($input['faq'] as $row) {
                $clean = [];
                foreach (['q_en', 'a_en', 'q_ar', 'a_ar'] as $key) {
                    $clean[$key] = trim((string) ($row[$key] ?? ''));
                }
                if ($clean['q_en'] !== '' || $clean['q_ar'] !== '') {
                    $faq[] = $clean;
                }
            }
            $draft['faq'] = $faq;
        }
        if (isset($input['areas_served']) && is_array($input['areas_served'])) {
            $draft['areas_served'] = array_values(array_filter(array_map(fn (mixed $a): string => trim((string) $a), $input['areas_served']), fn (string $a): bool => $a !== ''));
        }
        if ($draft === []) {
            return ['The draft is empty.'];
        }

        // Only the SEO columns, without touching updated_at: a draft is not a
        // change to what the website shows. Compare-and-set: if a person
        // approved, discarded or re-asked in the meantime, the draft is refused.
        $updated = DB::table($car->getTable())->where('id', $car->id)
            ->whereIn('seo_status', [self::REQUESTED, self::DRAFT])
            ->update([
                'seo_draft' => json_encode($draft, JSON_UNESCAPED_UNICODE),
                'seo_status' => self::DRAFT,
                'seo_draft_at' => Carbon::now(),
            ]);

        return $updated === 1 ? [] : [self::NOT_WAITING];
    }

    /** Copy the draft into the live fields. Returns false when there is no draft. */
    public function approve(FareCar $car, User $by): bool
    {
        $draft = $car->seo_draft;
        if ($car->seo_status !== self::DRAFT || ! is_array($draft) || $draft === []) {
            return false;
        }

        $live = array_intersect_key($draft, array_flip([...array_keys(self::TEXT_FIELDS), 'faq', 'areas_served']));
        // The address only if the car has still never been published and nobody else has it.
        if (isset($draft['slug']) && ! $car->isPublished()
            && ! FareCar::query()->where('slug', $draft['slug'])->whereKeyNot($car->id)->exists()) {
            $live['slug'] = $draft['slug'];
        }

        // Compare-and-set on the draft we read: if the office posted a newer draft
        // (or someone else approved or discarded) in the meantime, nothing changes.
        $before = array_intersect_key($car->getAttributes(), $live);
        $taken = DB::transaction(function () use ($car, $live, $by): bool {
            $claimed = FareCar::query()->whereKey($car->id)->where('seo_status', self::DRAFT)
                ->where('seo_draft_at', $car->getRawOriginal('seo_draft_at'))
                ->update(['seo_status' => self::APPROVED]);
            if ($claimed !== 1) {
                return false;
            }
            $car->forceFill($live + [
                'seo_status' => self::APPROVED,
                'seo_draft' => null,
                'seo_draft_at' => null,
                'seo_reviewed_at' => Carbon::now(),
                'seo_reviewed_by' => $by->id,
            ])->save();

            return true;
        });
        if (! $taken) {
            return false;
        }

        $this->activity->logFor($car, 'updated', 'SEO draft from the Marketing Manager approved. ' . $this->changes($before, $live), $by);

        return true;
    }

    public function discard(FareCar $car, User $by): void
    {
        $draft = is_array($car->seo_draft) ? $car->seo_draft : [];
        $car->forceFill([
            'seo_status' => self::NONE,
            'seo_draft' => null,
            'seo_draft_at' => null,
            'seo_reviewed_at' => Carbon::now(),
            'seo_reviewed_by' => $by->id,
        ])->save();

        $this->activity->logFor($car, 'updated', 'SEO draft from the Marketing Manager discarded (fields: ' . (implode(', ', array_keys($draft)) ?: 'none') . ').', $by);
    }

    /**
     * "field: «before» → «after»" for the audit trail, each value cut short.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function changes(array $before, array $after): string
    {
        $show = static function (mixed $value): string {
            $text = is_array($value) ? (string) json_encode($value, JSON_UNESCAPED_UNICODE) : (string) ($value ?? '');
            $text = trim($text) === '' ? '—' : trim($text);

            return mb_strlen($text) > 300 ? mb_substr($text, 0, 300) . '…' : $text;
        };
        $lines = [];
        foreach ($after as $field => $value) {
            $lines[] = $field . ': «' . $show($before[$field] ?? null) . '» → «' . $show($value) . '»';
        }

        return implode('; ', $lines);
    }
}
