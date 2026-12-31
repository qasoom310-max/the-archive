<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Exceptions\RecordInUseException;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use App\Models\Concerns\HasReference;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Limousine\Services\PettyCash;

/**
 * A limousine running expense (fuel, driver pay, …). Engine-driven CRUD.
 *
 * @property int $id
 * @property string|null $reference
 * @property Carbon|null $date
 * @property string $category
 * @property float $amount the total paid: before VAT + VAT
 * @property float $net_amount the amount before VAT, as typed
 * @property int $vat_rate 0, 10 or 15 (percent)
 * @property float $vat_amount worked out from the two above
 * @property string|null $payee
 * @property int|null $booking_id
 * @property Carbon|null $original_received_at when the office confirmed it holds the paper bill
 * @property string|null $original_received_by
 * @property int|null $driver_id the driver whose bill this is; null for an office bill
 * @property-read LimoDriver|null $driver
 * @property-read string $driver_name
 * @property-read LimoDriverBill|null $driverBill the photo the driver sent from his phone, when that is where this bill came from
 * @property-read string $scan_from "Driver" or "Office" for the list; empty when it was typed by hand
 * @property-read string $scan_approver who in the office answered for the figures
 * @property string|null $notes
 * @property string|null $bill_path the photo this expense was scanned from (private disk)
 * @property string|null $bill_no the number printed on the scanned bill
 * @property string|null $bill_no_key that number as letters and digits only, for spotting the same bill again
 * @property string|null $bill_hash sha256 of the scanned photo (the very same photo is never saved twice)
 * @property string $bill_currency the currency printed on the bill; 'BHD' means nothing was converted
 * @property float|null $bill_amount the amount before VAT in that currency (null for BHD)
 * @property float|null $bill_rate BHD value of 1 unit of that currency, as used for the conversion
 */
final class LimoExpense extends Model implements DefinesIrModel
{
    use HasReference;

    protected $table = 'limo_expenses';

    /** @var list<string> */
    protected $fillable = ['reference', 'date', 'category', 'amount', 'net_amount', 'vat_rate', 'vat_amount', 'payee', 'booking_id', 'driver_id', 'notes'];

    /** @var array<string, mixed> */
    protected $attributes = ['category' => 'fuel', 'amount' => 0, 'net_amount' => 0, 'vat_rate' => 0, 'vat_amount' => 0];

    /** The VAT rates a bill can carry: none, Bahrain's 10%, Saudi Arabia's 15%. */
    public const VAT_RATES = [0, 10, 15];

    /**
     * The currencies a scanned bill can be in, with the BHD value of one unit
     * used when the live rate cannot be fetched. These are the long-standing
     * dollar pegs (the Kuwaiti dinar floats a little, so its figure is only
     * close). The rate actually used is always shown and can be corrected.
     */
    public const BILL_CURRENCIES = [
        'BHD' => 1.0,
        'SAR' => 0.10027,
        'KWD' => 1.225,
        'AED' => 0.10238,
        'OMR' => 0.9779,
        'QAR' => 0.1033,
        'USD' => 0.376,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'float',
            'net_amount' => 'float',
            'vat_rate' => 'integer',
            'vat_amount' => 'float',
            'booking_id' => 'integer',
            'driver_id' => 'integer',
            'original_received_at' => 'datetime',
            'bill_amount' => 'float',
            'bill_rate' => 'float',
        ];
    }

    /**
     * @return BelongsTo<LimoDriver, $this>
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(LimoDriver::class, 'driver_id');
    }

    /** The driver's name for the list; empty for an office bill. */
    public function getDriverNameAttribute(): string
    {
        return (string) ($this->driver->name ?? '');
    }

    /**
     * The photo the driver sent through his trip link, when this expense was
     * saved from one. Its absence on an expense that has a photo means the
     * bill was scanned in the office.
     *
     * @return HasOne<LimoDriverBill, $this>
     */
    public function driverBill(): HasOne
    {
        return $this->hasOne(LimoDriverBill::class, 'expense_id');
    }

    public const SCAN_DRIVER = 'driver';

    public const SCAN_OFFICE = 'office';

    /**
     * Where the photo of this bill came from, so a driver's own photo is never
     * mistaken for a scan made in the office: the Driver column alone says
     * whose bill it is, not who put it in.
     *
     * Null when the expense was typed by hand and carries no photo.
     *
     * @return array{from: string, by: string, at: Carbon|null, approved_by: string, approved_at: Carbon|null}|null
     */
    public function scanSource(): ?array
    {
        $bill = $this->driverBill;
        if ($bill instanceof LimoDriverBill) {
            return [
                'from' => self::SCAN_DRIVER,
                'by' => (string) ($bill->driver->name ?? $this->driver_name),
                'at' => $bill->created_at,
                // The person who pressed Save on the driver's photo. Bills
                // checked before the name was kept fall back to who holds the paper.
                'approved_by' => (string) ($bill->handler->name ?? $this->original_received_by ?? ''),
                'approved_at' => $bill->handled_at ?? $this->original_received_at,
            ];
        }

        if ((string) $this->getAttribute('bill_path') === '') {
            return null;
        }

        // An office scan records who holds the paper at the moment of the
        // scan, so that name is the scanner's. A paper confirmed days later
        // (petty cash) names someone else: then nobody is named.
        $received = $this->original_received_at;
        $created = $this->getAttribute('created_at');
        $atTheScan = $received instanceof Carbon && $created instanceof Carbon && abs($received->diffInMinutes($created)) <= 5;

        return [
            'from' => self::SCAN_OFFICE,
            'by' => $atTheScan ? (string) $this->original_received_by : '',
            'at' => $created instanceof Carbon ? $created : null,
            'approved_by' => '',
            'approved_at' => null,
        ];
    }

    /** "Scanned by" in the list: the driver's own phone, or the office. Empty when typed by hand. */
    public function getScanFromAttribute(): string
    {
        return match ($this->scanSource()['from'] ?? null) {
            self::SCAN_DRIVER => __('Driver'),
            self::SCAN_OFFICE => __('Office'),
            default => '',
        };
    }

    /**
     * "Approved by" in the list: who in the office answered for the figures.
     * On a driver's photo, the person who checked and saved it; on an office
     * scan, the person who scanned it.
     */
    public function getScanApproverAttribute(): string
    {
        $scan = $this->scanSource();
        if ($scan === null) {
            return '';
        }

        return $scan['from'] === self::SCAN_DRIVER ? $scan['approved_by'] : $scan['by'];
    }

    public function referencePrefix(): string
    {
        return 'EXP';
    }

    /**
     * The total is never typed: it is the amount before VAT plus the VAT the
     * chosen rate gives. Worked out here, on every save, so the form, an
     * import and petty cash can never disagree about it.
     *
     * Code that predates VAT (petty cash, the importer) writes `amount` alone.
     * That figure is then taken as the amount before VAT with no VAT, which
     * leaves the total exactly what was written.
     */
    /**
     * New expenses are numbered RF/L/EXP123, RF/L/EXP124… (the owner's
     * format). The L is for Limousine: another app's expenses get their own
     * letter and their own series.
     */
    public const REFERENCE_PREFIX = 'RF/L/EXP';

    /** The short-lived earlier spelling. Still counted, so no number repeats. */
    private const EARLIER_PREFIXES = ['Rf/Exp'];

    /** The first number when no expense carries the new format yet. */
    public const REFERENCE_START = 123;

    /**
     * The next reference: one more than the highest RF/L/EXP number on file,
     * never below REFERENCE_START. Older EXP/00001-style references are left
     * as they are and do not count.
     */
    public static function nextReference(): string
    {
        $highest = self::REFERENCE_START - 1;
        foreach ([self::REFERENCE_PREFIX, ...self::EARLIER_PREFIXES] as $prefix) {
            foreach (self::query()->where('reference', 'like', $prefix.'%')->pluck('reference') as $reference) {
                // LIKE ignores case on some databases; the prefix must match exactly.
                if (! str_starts_with((string) $reference, $prefix)) {
                    continue;
                }
                $digits = substr((string) $reference, strlen($prefix));
                if (ctype_digit($digits)) {
                    $highest = max($highest, (int) $digits);
                }
            }
        }

        return self::REFERENCE_PREFIX.($highest + 1);
    }

    /**
     * False when the caller decides the petty cash itself (Scan a bill asks;
     * settling already holds it as a receipt). Not a column.
     */
    public bool $countOnPettyCash = true;

    /** What we pay the people who bring us jobs. Only Accounts record it. */
    public const CATEGORY_COMMISSION = 'commission';

    protected static function booted(): void
    {
        // Commission is paid by Accounts only (the owner, 2026-12-03): customer
        // service types the figure on the trip, Accounts pays it, and paying
        // writes this expense. Nobody else files or moves money under it.
        self::saving(static function (LimoExpense $expense): void {
            $touches = $expense->category === self::CATEGORY_COMMISSION || $expense->getOriginal('category') === self::CATEGORY_COMMISSION;
            $user = Auth::user();
            if ($touches && $expense->isDirty(['category', 'amount', 'net_amount'])
                && $user instanceof User && ! $user->canConfirmPayments()) {
                throw ValidationException::withMessages([
                    'form.category' => __('Only Accounts record commission: they pay it from the Commissions page.'),
                ]);
            }
        });

        // A bill saved for a driver comes off the cash he holds, by itself,
        // once the office holds its original paper — also when a driver is
        // chosen later on an older bill, or the paper arrives later.
        self::saved(static function (LimoExpense $expense): void {
            if (! $expense->countOnPettyCash || $expense->driver_id === null
                || ! ($expense->wasRecentlyCreated || $expense->wasChanged('driver_id') || $expense->wasChanged('original_received_at'))
                || ! Schema::hasColumn('limo_petty_lines', 'locked_at')) {
                return;
            }

            app(PettyCash::class)->countForDriver($expense);
        });

        // Numbered before the row is written, so HasReference (which only
        // fills a blank reference) leaves it alone. A reference given by an
        // import is kept.
        self::creating(static function (LimoExpense $expense): void {
            if (trim((string) $expense->reference) === '') {
                $expense->reference = self::nextReference();
            }
        });

        // A scanned receipt counted against a driver's petty cash: if its
        // amount is corrected, his account follows, until a closing locks it.
        self::saved(static function (LimoExpense $expense): void {
            if ($expense->wasChanged('amount') && Schema::hasColumn('limo_petty_lines', 'locked_at')) {
                LimoPettyLine::query()
                    ->where('expense_id', $expense->id)
                    ->whereNull('locked_at')
                    ->update(['amount' => $expense->amount]);
            }
        });

        // ...and if its DATE is corrected, the bill on his cash follows, so
        // his statement shows the day on the paper and not the day it was
        // first read as (found 2026-12-31: a year read as 2025 was corrected
        // in Expenses and stayed under 2025 on his statement). After a
        // closing too: a closing locks money, and the date is not money.
        self::saved(static function (LimoExpense $expense): void {
            if (! $expense->wasChanged('date') || $expense->date === null || ! Schema::hasColumn('limo_petty_lines', 'expense_id')) {
                return;
            }

            // Through the model, so the date is stored the way every other bill's is.
            foreach (LimoPettyLine::query()->where('expense_id', $expense->id)->get() as $line) {
                $line->forceFill(['date' => $expense->date])->saveQuietly();
            }
        });

        // Deleted in Expenses: the bill comes off the driver's cash too. It
        // used to stay there without its number, still counted, and a closing
        // wrote it back into Expenses (found 2026-12-31: copies deleted here
        // were still on a driver's cash). A bill inside a closed petty cash
        // cannot go: the closing's figures hold it, so the delete is refused
        // with the reason, before anything is removed.
        self::deleting(static function (LimoExpense $expense): void {
            if (! Schema::hasColumn('limo_petty_lines', 'locked_at')) {
                return;
            }
            $line = LimoPettyLine::query()->where('expense_id', $expense->id)->whereNotNull('locked_at')->with('advance.driver')->first();
            if ($line === null) {
                return;
            }

            throw new RecordInUseException((string) __(':bill is inside a closed petty cash (:cash, :driver), so it was not deleted. Undo that closing on his petty cash page first.', [
                'bill' => (string) $expense->reference,
                'cash' => (string) ($line->advance->reference ?? '—'),
                'driver' => (string) ($line->advance->driver->name ?? '—'),
            ]));
        });

        self::deleted(static function (LimoExpense $expense): void {
            if (! Schema::hasColumn('limo_petty_lines', 'expense_id')) {
                return;
            }
            foreach (LimoPettyLine::query()->where('expense_id', $expense->id)->with('advance.driver')->get() as $line) {
                app(PettyCash::class)->dropDeletedExpenseBill($line, (string) $expense->reference);
            }
        });

        self::saving(static function (LimoExpense $expense): void {
            $rate = (int) $expense->vat_rate;
            if (! in_array($rate, self::VAT_RATES, true)) {
                $rate = 0;
            }
            $expense->vat_rate = $rate;

            $wroteTotalOnly = $expense->isDirty('amount') && ! $expense->isDirty('net_amount') && ! $expense->isDirty('vat_rate');
            if ($wroteTotalOnly && $rate === 0) {
                $expense->net_amount = (float) $expense->amount;
            }

            $net = round(max(0.0, (float) $expense->net_amount), 3);
            $expense->net_amount = $net;
            $expense->vat_amount = round($net * $rate / 100, 3);
            $expense->amount = round($net + $expense->vat_amount, 3);
        });
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function vatOptions(): array
    {
        return [
            ['value' => '0', 'label' => 'No VAT'],
            ['value' => '10', 'label' => 'VAT 10%'],
            ['value' => '15', 'label' => 'VAT 15%'],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function categoryOptions(): array
    {
        return [
            ['value' => 'fuel', 'label' => 'Fuel'],
            // The road costs petty cash settles into — one slot per default
            // petty category, so a driver's receipt lands here under the same
            // name it was entered as.
            ['value' => 'wash', 'label' => 'Car wash & cleaning'],
            ['value' => 'parking', 'label' => 'Parking'],
            ['value' => 'tolls', 'label' => 'Tolls'],
            ['value' => 'insurance', 'label' => 'Insurance'],
            ['value' => 'spare_parts', 'label' => 'Spare parts'],
            ['value' => 'food', 'label' => 'Food'],
            ['value' => 'office', 'label' => 'Office expenses'],
            ['value' => 'driver_pay', 'label' => 'Driver pay'],
            ['value' => 'maintenance', 'label' => 'Maintenance'],
            ['value' => 'salaries', 'label' => 'Salaries'],
            ['value' => 'rent', 'label' => 'Rent'],
            ['value' => 'fees', 'label' => 'Fees'],
            // Written by Accounts' "Mark paid" on the Commissions page; only
            // Accounts may file an expense under it (see booted()).
            ['value' => self::CATEGORY_COMMISSION, 'label' => 'Commission'],
            ['value' => 'other', 'label' => 'Other'],
        ];
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'limousine.expense',
            name: 'Expense',
            class: self::class,
            table: 'limo_expenses',
            module: 'limousine',
            fields: [
                new FieldDefinition('reference', 'Reference', 'char', readonly: true, sequence: 10),
                new FieldDefinition('date', 'Date', 'date', sequence: 20),
                new FieldDefinition('category', 'Category', 'selection', selection: self::categoryOptions(), sequence: 30),
                new FieldDefinition('net_amount', 'Amount before VAT', 'float', sequence: 36),
                new FieldDefinition('vat_rate', 'VAT', 'selection', selection: self::vatOptions(), sequence: 37),
                new FieldDefinition('vat_amount', 'VAT amount', 'float', readonly: true, sequence: 38),
                new FieldDefinition('amount', 'Total', 'float', readonly: true, sequence: 40),
                new FieldDefinition('payee', 'Paid to', 'char', sequence: 50),
                new FieldDefinition('driver_id', 'Driver', 'many2one', relation: 'limousine.driver', sequence: 55),
                new FieldDefinition('notes', 'Notes', 'text', sequence: 60),
            ],
            views: [
                new ViewDefinition('Expenses', 'list', [
                    'columns' => [
                        ['field' => 'reference', 'label' => 'Reference', 'sortable' => true],
                        ['field' => 'date', 'label' => 'Date', 'format' => 'date', 'sortable' => true, 'nowrap' => true],
                        ['field' => 'category', 'label' => 'Category', 'format' => 'badge', 'sortable' => true],
                        ['field' => 'payee', 'label' => 'Paid to'],
                        // An accessor through the driver; sorts by the id behind it.
                        ['field' => 'driver_name', 'label' => 'Driver', 'sort_field' => 'driver_id'],
                        // The driver's own phone or a scan in the office: the
                        // Driver column says whose bill, this says who put it in.
                        ['field' => 'scan_from', 'label' => 'Scanned by', 'sortable' => false],
                        ['field' => 'scan_approver', 'label' => 'Approved by', 'sortable' => false],
                        ['field' => 'net_amount', 'label' => 'Before VAT', 'format' => 'money', 'align' => 'right', 'sortable' => true, 'sum' => true, 'nowrap' => true],
                        ['field' => 'vat_amount', 'label' => 'VAT', 'format' => 'money', 'align' => 'right', 'sortable' => true, 'sum' => true, 'nowrap' => true],
                        ['field' => 'amount', 'label' => 'Total', 'format' => 'money', 'align' => 'right', 'sortable' => true, 'sum' => true, 'nowrap' => true],
                    ],
                    'default_sort' => [['field' => 'id', 'dir' => 'desc']],
                    'per_page' => 20,
                    'searchable' => ['reference', 'payee'],
                    'eager' => ['driver', 'driverBill.driver', 'driverBill.handler'],
                    // "Whose bills are these": one dropdown, since drivers are many.
                    'filters_dynamic' => [
                        [
                            'as' => 'select',
                            'name' => 'driver',
                            'label' => 'Driver',
                            'field' => 'driver_id',
                            'optionsFrom' => ['model' => LimoDriver::class, 'value' => 'id', 'label' => 'name', 'orderBy' => 'name'],
                        ],
                    ],
                    'open' => '/app/limousine/expense/{id}',
                ]),
                new ViewDefinition('Expense', 'form', [
                    'cols' => 2,
                    'fields' => [
                        ['field' => 'date', 'label' => 'Date', 'widget' => 'date'],
                        ['field' => 'category', 'label' => 'Category', 'widget' => 'select', 'options' => self::categoryOptions()],
                        ['field' => 'net_amount', 'label' => 'Amount before VAT (BHD)', 'widget' => 'number', 'help' => 'Type the amount on the bill without VAT. The VAT and the total are worked out for you.'],
                        ['field' => 'vat_rate', 'label' => 'VAT', 'widget' => 'select', 'options' => self::vatOptions(), 'required' => true],
                        ['field' => 'vat_amount', 'label' => 'VAT amount (BHD)', 'widget' => 'number', 'readonly' => true],
                        ['field' => 'amount', 'label' => 'Total with VAT (BHD)', 'widget' => 'number', 'readonly' => true],
                        ['field' => 'payee', 'label' => 'Paid to', 'widget' => 'text'],
                        [
                            'field' => 'driver_id', 'label' => 'Driver', 'widget' => 'select',
                            'help' => 'The driver who handed this bill in. Leave empty for an office bill.',
                            'optionsFrom' => ['model' => LimoDriver::class, 'value' => 'id', 'label' => 'name', 'orderBy' => 'name'],
                        ],
                        ['field' => 'notes', 'label' => 'Notes', 'widget' => 'textarea'],
                    ],
                ]),
            ],
        );
    }
}
