<?php

declare(strict_types=1);

use App\Erp\Branding\DocumentBrand;
use App\Erp\Mail\CustomerMailer;
use App\Erp\Settings\Setting;
use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Hashtag Limo's own look on its documents, and no email to its customers
 * (the owner, 2026-12-21).
 *
 * Only in the Hashtag Limo database (the database's name, or its company
 * name, contains "hashtag"); every other database is left exactly as it is.
 *
 *  - Documents print in the colours of hashtaglimo.com: black with the lime
 *    green of its "#" ({@see DocumentBrand}).
 *  - Emails to customers are put on hold ({@see CustomerMailer::HOLD_KEY}),
 *    the automatic ones and the Send buttons alike, until the owner says so.
 *  - Company name, phone, email, website, address and logo are filled in from
 *    the website ONLY where this database still has none (a name of
 *    "OpenERP" counts as none). Anything somebody typed is kept.
 */
return new class extends Migration
{
    private const LOGO = 'company/hashtag-limo.png';

    public function up(): void
    {
        if (! Schema::hasTable('ir_config_parameter') || ! $this->isHashtag()) {
            return;
        }

        Setting::setMany([
            DocumentBrand::BAND_KEY => '#111111',
            DocumentBrand::ACCENT_KEY => '#82BC00',
            DocumentBrand::DARK_KEY => '#111111',
            CustomerMailer::HOLD_KEY => true,
            'mail.customer_documents' => false,
        ]);

        $filled = [];
        $details = [
            'company.phone' => '+973 3999 1806',
            'company.email' => 'info@hashtaglimo.com',
            'company.website' => 'hashtaglimo.com',
            'company.address' => '2771 Jabal Al Khadera, Ishbiliyah Dist., Riyadh 13226 - 7683, Kingdom of Saudi Arabia',
        ];

        $name = trim((string) Setting::get('company.name', ''));
        if ($name === '' || strcasecmp($name, 'OpenERP') === 0) {
            Setting::set('company.name', 'Hashtag Limo');
            $filled[] = 'company.name';
        }

        foreach ($details as $key => $value) {
            if (trim((string) Setting::get($key, '')) === '') {
                Setting::set($key, $value);
                $filled[] = $key;
            }
        }

        if ($this->placeLogo()) {
            $filled[] = 'company.logo';
        }

        Log::info('Hashtag Limo: document colours set, customer emails on hold.', ['filled' => $filled]);
    }

    public function down(): void
    {
        // The colours and the hold are settings the owner changes on screen;
        // nothing to undo here.
    }

    /** Put the website's logo in place when this database has none on disk. */
    private function placeLogo(): bool
    {
        $current = Setting::get('company.logo');
        $disk = Storage::disk('public');

        if (is_string($current) && $current !== '' && $disk->exists($current)) {
            return false;
        }

        $source = resource_path('brand/hashtag-limo.png');
        if (! is_file($source)) {
            return false;
        }

        $disk->put(self::LOGO, (string) file_get_contents($source));
        Setting::set('company.logo', self::LOGO);

        return true;
    }

    private function isHashtag(): bool
    {
        $names = [(string) Setting::get('company.name', '')];

        try {
            $manager = app(WorkspaceManager::class);
            $id = $manager->activeTenantId();
            $workspace = $id !== null ? $manager->find($id) : null;
            if ($workspace !== null) {
                $names[] = (string) $workspace->name;
            }
        } catch (Throwable) {
            // No workspace list to read (a fresh install): the company name decides.
        }

        foreach ($names as $name) {
            if (str_contains(strtolower($name), 'hashtag')) {
                return true;
            }
        }

        return false;
    }
};
