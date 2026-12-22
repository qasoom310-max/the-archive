<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A read-only key for the AI office app. Always on MAIN, like the sign-in
 * tokens, whatever database a request has entered. Issued and revoked only
 * from the command line ({@see \App\Erp\Office\OfficeTokens}).
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property list<int> $workspace_ids
 * @property string|null $ring_url
 * @property bool $may_write_fare_seo
 * @property bool $may_write_ad_calendar
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 */
final class OfficeToken extends Model
{
    /** @var list<string> */
    protected $fillable = ['name', 'token_hash', 'workspace_ids', 'last_used_at', 'revoked_at'];

    /**
     * The one write an office key may ever do, when switched on for it
     * (`office:key fare-seo`): post an SEO draft for a Rent Car Fares card a
     * person asked for. Column-guarded, so an ERP not yet migrated says no.
     */
    public function mayWriteFareSeo(): bool
    {
        return ! $this->isRevoked() && ($this->getAttribute('may_write_fare_seo') ?? false) === true;
    }

    /**
     * Where the Rent Car Fares page rings this key's office the moment someone
     * asks for a car's SEO (`office:key ring`), or null. Only a key that may
     * send the drafts has one. Column-guarded, so an ERP not yet migrated says none.
     */
    public function fareSeoRingUrl(): ?string
    {
        $url = $this->getAttribute('ring_url');

        return $this->mayWriteFareSeo() && is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * The second write a key may be switched on for (`office:key ad-calendar`):
     * add selling windows to the ad calendar and edit the ones the office
     * added. Never the owner's events, never a closure, never a delete.
     * Column-guarded, so an ERP not yet migrated says no.
     */
    public function mayWriteAdCalendar(): bool
    {
        return ! $this->isRevoked() && ($this->getAttribute('may_write_ad_calendar') ?? false) === true;
    }

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    public function getConnectionName(): string
    {
        return Workspace::$landlordConnection;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'workspace_ids' => 'array',
            'may_write_fare_seo' => 'boolean',
            'may_write_ad_calendar' => 'boolean',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function mayRead(Workspace $workspace): bool
    {
        return in_array((int) $workspace->id, array_map('intval', $this->workspace_ids), true);
    }
}
