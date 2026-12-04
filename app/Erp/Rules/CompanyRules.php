<?php

declare(strict_types=1);

namespace App\Erp\Rules;

/**
 * Wanaan's company rules — the text every ERP user reads and accepts.
 *
 * The wording lives in code, not in an editable table, on purpose: a rule a
 * person accepted must never change under them. Every change to a rule, a fine
 * or a section therefore goes with a new VERSION, and everyone is asked to
 * read and accept again (RuleAcceptance keeps who accepted which version, and
 * when). Old versions stay readable in git history.
 *
 * Grown section by section: add a section here, bump VERSION, add the Arabic
 * for every new string to lang/ar.json, and write a What's new entry.
 *
 * The fines are written within the Bahrain Labour Law (Law No. 36 of 2012) for
 * employed staff: a fine only after an investigation and written notice, never
 * more than five days' wage in a month, and damage recovered from wages only up
 * to the legal limits. Outside (commission) drivers are not employees; their
 * charges come off their commission in full.
 */
final class CompanyRules
{
    /** Bump on ANY change to the text or the amounts below. */
    public const VERSION = '2026-12-05';

    /**
     * Fingerprint of the full English AND Arabic text of VERSION. The Arabic
     * is the binding text and lives in lang/ar.json, which can change without
     * this file changing — CompanyRulesTest fails whenever the text no longer
     * matches this, so nobody can alter what people agreed to without a new
     * VERSION (and a new round of agreeing).
     */
    public const TEXT_HASH = '563bca4329ca85bae7621baba553c29bdad04dbf';

    /**
     * Every user-facing string of the rules (English source text), for the
     * test that each one has its Arabic.
     *
     * @return list<string>
     */
    public static function strings(): array
    {
        $strings = [];
        foreach (self::sections() as $section) {
            array_push($strings, $section['title'], $section['intro'], ...$section['rules']);
        }
        foreach (self::vehicleFines() as $fine) {
            $strings[] = $fine['offence'];
        }
        foreach (self::lossOfUseRates() as $rate) {
            $strings[] = $rate['class'];
        }

        return $strings;
    }

    /** sha1 of the English and Arabic text as people read it today. */
    public static function textHash(): string
    {
        $text = [];
        foreach (self::sections() as $section) {
            foreach ([$section['title'], $section['intro'], ...$section['rules']] as $s) {
                $text[] = [$s, (string) __($s, [], 'ar')];
            }
        }
        foreach (self::vehicleFines() as $fine) {
            $text[] = [$fine['offence'], (string) __($fine['offence'], [], 'ar'), $fine['driver'], $fine['customer']];
        }
        foreach (self::lossOfUseRates() as $rate) {
            $text[] = [$rate['class'], (string) __($rate['class'], [], 'ar'), $rate['per_day']];
        }

        return sha1((string) json_encode($text, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Fines for the state a company car is handed back in: [offence, driver, customer] in BHD.
     *
     * @return list<array{offence: string, driver: int, customer: int}>
     */
    public static function vehicleFines(): array
    {
        return [
            ['offence' => 'Smoking in the car', 'driver' => 10, 'customer' => 30],
            ['offence' => 'A drink or food left in the car, or the car handed back dirty', 'driver' => 15, 'customer' => 50],
            ['offence' => 'Any dirt or stain on the roof lining (the fabric ceiling inside the car)', 'driver' => 50, 'customer' => 80],
        ];
    }

    /**
     * The company's standard figure for the rental income it loses each day a
     * car stands in the garage after the driver's 3 days: [class, BHD per day].
     *
     * @return list<array{class: string, per_day: int}>
     */
    public static function lossOfUseRates(): array
    {
        return [
            ['class' => 'Small car', 'per_day' => 5],
            ['class' => 'SUV', 'per_day' => 20],
            ['class' => 'Luxury car', 'per_day' => 30],
        ];
    }

    /**
     * Every section in reading order. Each rule is one plain sentence or two,
     * English source text (translated through lang/ar.json).
     *
     * @return list<array{key: string, title: string, intro: string, rules: list<string>}>
     */
    public static function sections(): array
    {
        return [
            [
                'key' => 'about',
                'title' => 'About these rules',
                'intro' => 'These rules apply to everyone who works for Wanaan and everyone who has a user on the Wanaan ERP. They sit alongside your employment contract and the Bahrain Labour Law (Law No. 36 of 2012). Where a rule here and the law differ, the law applies.',
                'rules' => [
                    'Read every section and press "I have read and agree" at the bottom of this page. When the rules change you will be asked to read and agree again.',
                    'If the English and the Arabic text ever differ, the Arabic text applies.',
                    'If something here is not clear, ask your manager before you act, not after.',
                ],
            ],
            [
                'key' => 'duties',
                'title' => 'Your duties on the ERP',
                'intro' => 'Having a user on the Wanaan ERP means you have duties in it. Doing them every working day is part of your job, not extra work.',
                'rules' => [
                    'Your duties are listed under My tasks. Finish them every working day before your closing time.',
                    'Enter every payment, trip, expense and change in the ERP on the same day it happens, exactly as it happened.',
                    'Never enter false, back-dated or made-up information, and never delete or change a record to hide a mistake. Tell your manager instead.',
                    'Your user is for you only. Never give your password to anyone or let anyone work under your name. Everything done under your user is presumed to be done by you, unless you show otherwise.',
                    'Customer names, phone numbers, prices and company figures are confidential. Do not copy, send or show them to anyone outside the company. Personal data is also protected by the Personal Data Protection Law (Law No. 30 of 2018).',
                    'Answer messages from your manager and from Abdullah about your open tasks the same day.',
                ],
            ],
            [
                'key' => 'discipline',
                'title' => 'Warnings and termination',
                'intro' => 'Not doing your duties has consequences. Every step below is taken only after the company has looked into what happened and heard your side.',
                'rules' => [
                    'First time a duty is left undone without a good reason: a verbal warning, written down in your file.',
                    'Second time: a written warning that you sign.',
                    'Third time: a final written warning.',
                    'After a final written warning, leaving your duties undone again may end your employment, with notice or without it, as the Bahrain Labour Law allows.',
                    'Serious misconduct may end your employment straight away, without notice, in the cases Article 107 of the Bahrain Labour Law sets out, for example: a forged identity or forged certificates, an act that causes the company a serious material loss, ignoring safety instructions after a written warning, and being absent without a lawful reason for the periods the law sets.',
                    'False records, taking company or customer money and sharing confidential data are serious misconduct. They are dealt with through the steps above, or under Article 107 where the law allows it.',
                    'Every warning and every penalty is given to you in writing. You have the right to give your side before a penalty is decided.',
                ],
            ],
            [
                'key' => 'vehicle_care',
                'title' => 'Company cars: cleanliness and fines',
                'intro' => 'A company car must go back exactly as clean as it came out. The fines below apply to drivers; customers are charged the higher amount when the charge is written in the service order or rental agreement they signed.',
                'rules' => [
                    'No smoking in any company car, by anyone, at any time.',
                    'Check the car, including the back seats and the roof lining, before you hand it back. Anything found after you is presumed to be yours, unless your photos show otherwise.',
                    'The roof lining is fabric and very hard to clean. Do not touch it with dirty hands and never put anything against it.',
                    'Photos taken at the start and the end of each trip are the proof of the car\'s state. Take them every time.',
                    'For employed drivers, these fines are applied through the company\'s penalties schedule, as the Labour Law requires: only after an investigation and written notice, and never more than five days\' wage taken from wages in any month. Outside (commission) drivers are charged as their agreement with the company sets.',
                ],
            ],
            [
                'key' => 'damage',
                'title' => 'Damage to a company car',
                'intro' => 'Damage happens. Hiding it is what turns it into a disciplinary matter.',
                'rules' => [
                    'Report any damage to the office straight away, with photos, before you drive on if it is safe to stop.',
                    'The company gives you a written damage notice. Your 3 days start from the date on that notice.',
                    'Within those 3 days you may have the car repaired at your own cost, only at the garage the company names. A repair at any other garage is not accepted.',
                    'If the damage was caused by your fault or negligence and the car is not repaired within the 3 days, the company has it repaired and you pay the actual repair cost shown on the garage invoice.',
                    'You also pay for the rental income the company loses for every day the car stays in the garage after your 3 days, at the daily rates below. For employed drivers this is never taken from wages; it is settled by agreement or through the courts.',
                    'For employed drivers, the repair cost is recovered from wages only after an investigation, and never more than five days\' wage in any month, as the Labour Law sets. Any amount above that is settled by agreement or through the courts. Outside (commission) drivers are charged as their agreement with the company sets.',
                    'Damage from a road accident that the police report shows was not your fault is not charged to you.',
                ],
            ],
            [
                'key' => 'customers',
                'title' => 'Charges to customers',
                'intro' => 'Customers pay the customer amounts in the fines table when they smoke in, dirty or stain a car.',
                'rules' => [
                    'Tell the customer about these charges when you book, before the trip or the rental starts.',
                    'A customer can only be charged when the charge is written in the service order or rental agreement they signed.',
                    'Take photos as proof before you raise a charge, and record it on the booking in the ERP.',
                ],
            ],
        ];
    }
}
