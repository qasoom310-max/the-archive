<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Limousine\Http\Controllers\CouponBalanceController;
use Modules\Limousine\Http\Controllers\CouponVoucherController;
use Modules\Limousine\Http\Controllers\LimoBulkInvoiceController;
use Modules\Limousine\Http\Controllers\LimoCombinedInvoiceController;
use Modules\Limousine\Http\Controllers\LimoBookingImportController;
use Modules\Limousine\Http\Controllers\LimoExpenseImportController;
use Modules\Limousine\Http\Controllers\LimoInvoiceController;
use Modules\Limousine\Http\Controllers\LimoInvoiceExportController;
use Modules\Limousine\Http\Controllers\LimoInvoiceImportController;
use Modules\Limousine\Http\Controllers\LimoLocationImportController;
use Modules\Limousine\Http\Controllers\LimoPettyAdvanceExportController;
use Modules\Limousine\Http\Controllers\LimoPettyCashImportController;
use Modules\Limousine\Http\Controllers\LimoQuotationController;
use Modules\Limousine\Http\Controllers\LimoQuotationExportController;
use Modules\Limousine\Http\Controllers\LimoQuotationImportController;
use Modules\Limousine\Http\Controllers\LimoReceiptExportController;
use Modules\Limousine\Http\Controllers\LimoReceiptImportController;
use Modules\Limousine\Http\Controllers\LimoQueueExportController;
use Modules\Limousine\Http\Controllers\LimoStatementController;
use Modules\Limousine\Http\Controllers\LimoReceiptController;
use Modules\Limousine\Http\Controllers\LimoReportExportController;
use Modules\Limousine\Http\Controllers\PaymentCallbackController;
use Modules\Limousine\Http\Controllers\ServiceOrderController;
use Modules\Limousine\Http\Controllers\ServiceOrderSignController;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Coupons;
use Modules\Limousine\Livewire\CustomerForm;
use Modules\Rental\Livewire\CustomerForm as RentalCustomerForm;
use Modules\Limousine\Livewire\DriverAliases;
use Modules\Limousine\Livewire\DriverForm;
use Modules\Limousine\Livewire\Drivers;
use Modules\Limousine\Livewire\Customers;
use Modules\Limousine\Livewire\LimoEarnings;
use Modules\Limousine\Livewire\CustomerSummary;
use Modules\Limousine\Livewire\ExpenseForm;
use Modules\Limousine\Livewire\Expenses;
use Modules\Limousine\Livewire\PettyAdvancePage;
use Modules\Limousine\Livewire\PettyCash;
use Modules\Limousine\Livewire\InvoiceForm;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Livewire\LimoCrewAlertSettings;
use Modules\Limousine\Livewire\LimoHome;
use Modules\Limousine\Livewire\LimoPortalSettings;
use Modules\Limousine\Livewire\LocationForm;
use Modules\Limousine\Livewire\Locations;
use Modules\Limousine\Livewire\QuotationForm;
use Modules\Limousine\Livewire\Quotations;
use Modules\Limousine\Livewire\ReceiptForm;
use Modules\Limousine\Livewire\Receipts;
use Modules\Limousine\Livewire\Reports;

/*
 * PUBLIC signing links. A customer has no account, so these sit outside `auth`
 * — the URL's own signature is the credential. `signed` middleware rejects any
 * edit to the leg id or the expiry, so one customer's link can never be walked
 * to another customer's trip.
 */
/*
 * The driver's own bill upload, from the link sent with his trip. Public; the
 * signature (trip + driver + 48 hours) is checked in the controller so an
 * expired link gets a plain page, not an error. Uploads are throttled.
 */
// The drivers' how-to guide (Arabic, pictures), linked from both driver pages.
Route::view('/driver-guide', 'limousine::driver-guide')->name('limousine.driver_guide');
Route::get('/d/{code}', [\Modules\Limousine\Http\Controllers\ShortDriverLinkController::class, 'trip'])
    ->where('code', '[0-9a-z.xyA-Z_-]{8,80}')->middleware('throttle:60,1')->name('limousine.driver_trip.short');
Route::get('/b/{code}', [\Modules\Limousine\Http\Controllers\ShortDriverLinkController::class, 'bills'])
    ->where('code', '[0-9a-z.xyA-Z_-]{8,80}')->middleware('throttle:60,1')->name('limousine.driver_bills.short');
Route::get('/driver-trip/{leg}/{driver}', [\Modules\Limousine\Http\Controllers\DriverTripController::class, 'show'])
    ->whereNumber(['leg', 'driver'])->name('limousine.driver_trip.show');
Route::post('/driver-trip/{leg}/{driver}', [\Modules\Limousine\Http\Controllers\DriverTripController::class, 'act'])
    ->whereNumber(['leg', 'driver'])->middleware('throttle:30,1')->name('limousine.driver_trip.act');
// The driver's papers, from his trip page: the welcome paper for the trip and
// his authorization letter (a POST: taking it is recorded, once per period).
Route::get('/driver-trip/{leg}/{driver}/welcome', [\Modules\Limousine\Http\Controllers\DriverPapersController::class, 'welcome'])
    ->whereNumber(['leg', 'driver'])->middleware('throttle:30,1')->name('limousine.driver_trip.welcome');
Route::post('/driver-trip/{leg}/{driver}/authorization', [\Modules\Limousine\Http\Controllers\DriverPapersController::class, 'authorization'])
    ->whereNumber(['leg', 'driver'])->middleware('throttle:30,1')->name('limousine.driver_trip.authorization');
Route::get('/driver-bills/{leg}/{driver}', [\Modules\Limousine\Http\Controllers\DriverBillController::class, 'show'])
    ->whereNumber(['leg', 'driver'])->name('limousine.driver_bills.show');
Route::post('/driver-bills/{leg}/{driver}', [\Modules\Limousine\Http\Controllers\DriverBillController::class, 'upload'])
    ->whereNumber(['leg', 'driver'])->middleware('throttle:30,1')->name('limousine.driver_bills.upload');

Route::middleware('signed')->group(function (): void {
    Route::get('/service-order/{leg}/sign', [ServiceOrderSignController::class, 'show'])
        ->whereNumber('leg')->name('limousine.service_order.sign');
    Route::post('/service-order/{leg}/sign', [ServiceOrderSignController::class, 'store'])
        ->whereNumber('leg')->name('limousine.service_order.submit');
    Route::get('/service-order/{leg}/sign/pdf', [ServiceOrderSignController::class, 'pdf'])
        ->whereNumber('leg')->name('limousine.service_order.customer_pdf');
});

/*
 * PUBLIC payment callback. The WordPress portal calls this server-to-server
 * after Tap confirms a payment, so it sits outside `auth` and its CSRF is
 * excepted in bootstrap/app.php. Its only credential is the HMAC signature the
 * controller verifies (see PaymentCallbackController).
 */
Route::post('/limousine/payment-callback', PaymentCallbackController::class)
    ->name('limousine.payment.callback');

Route::middleware('auth')->group(function (): void {
    // App landing — bookings dashboard.
    Route::get('/app/limousine', LimoHome::class)->name('limousine.home');

    // Abdullah's website chats, questions and lessons (owner, Mac, Via —
    // the component gates it).
    Route::get('/app/limousine/abdullah', \Modules\Limousine\Livewire\AbdullahReview::class)->name('limousine.abdullah.review');

    // Service-order portal connection (admin — the component gates it). Two
    // segments so the core `/app/{module}` wildcard doesn't shadow it.
    Route::get('/app/settings/limo-portal', LimoPortalSettings::class)->name('limousine.portal.settings');

    // Automatic driver-details messages to customers + reminders to
    // operations (admin — the component gates it).
    Route::get('/app/settings/limo-crew-alerts', LimoCrewAlertSettings::class)->name('limousine.crew_alerts.settings');

    // Service Order — the per-trip sheet. Staff download; the customer gets a
    // signing link by email instead.
    Route::get('/app/limousine/service-order/{leg}', ServiceOrderController::class)
        ->whereNumber('leg')->name('limousine.service_order.pdf');

    // Welcome paper for the office: the trip's name and flight, or typed ones.
    Route::get('/app/limousine/welcome-paper/pdf', [\Modules\Limousine\Http\Controllers\DriverPapersController::class, 'staffWelcome'])->name('limousine.welcome_paper.pdf');
    Route::get('/app/limousine/welcome-paper/{leg?}', \Modules\Limousine\Livewire\WelcomePaper::class)
        ->whereNumber('leg')->name('limousine.welcome_paper');

    // Masters.
    // Limousine earnings — drivers, routes and demand (owner only).
    Route::get('/app/limousine/earnings', LimoEarnings::class)->name('limousine.earnings');
    // Outside (commission) drivers and what each is paid per trip (admin only).
    Route::get('/app/limousine/outside-drivers', \Modules\Limousine\Livewire\OutsideDrivers::class)->name('limousine.outside_drivers');
    // Paying outside drivers: what each is owed and every payment made.
    Route::get('/app/limousine/driver-payments', \Modules\Limousine\Livewire\DriverPayments::class)->name('limousine.driver_payments');

    Route::get('/app/limousine/customer', Customers::class)->name('limousine.customer.index');
    // ONE customer page for both apps — the same person hires a car and books a
    // trip, so they get one record with one summary rather than half of each.
    // The Limousine permission key travels with the route, so a user granted
    // Limousine customers and not Rent A Car ones keeps exactly their access.
    Route::get('/app/limousine/customer/new', RentalCustomerForm::class)
        ->defaults('modelKey', 'limousine.customer')
        ->name('limousine.customer.create');
    // Before the {id} form route: the account page, where the office lands
    // from a customer's name on the queue. The form is one button away.
    Route::get('/app/limousine/customer/{id}/summary', CustomerSummary::class)
        ->whereNumber('id')->name('limousine.customer.summary');
    // Everything charged and everything paid, for a date range the caller picks.
    Route::get('/app/limousine/customer/{customer}/statement', LimoStatementController::class)
        ->whereNumber('customer')->name('limousine.customer.statement');
    Route::get('/app/limousine/customer/{customer}/statement/excel', [LimoStatementController::class, 'excel'])
        ->whereNumber('customer')->name('limousine.customer.statement.excel');
    Route::get('/app/limousine/customer/{id}', RentalCustomerForm::class)
        ->whereNumber('id')
        ->defaults('modelKey', 'limousine.customer')
        ->name('limousine.customer.edit');

    // Drivers — the same list Rent A Car uses; see LimoDriver.
    Route::get('/app/limousine/driver', Drivers::class)->name('limousine.driver.index');
    Route::get('/app/limousine/driver/new', DriverForm::class)->name('limousine.driver.create');
    Route::get('/app/limousine/driver/{id}', DriverForm::class)->whereNumber('id')->name('limousine.driver.edit');

    // Saying who the old system's driver LOGINS were. Its own path rather than
    // /driver/names so it can never be read as a driver called "names".
    Route::get('/app/limousine/driver-names', DriverAliases::class)->name('limousine.driver_alias');

    Route::post('/app/limousine/location/import', LimoLocationImportController::class)->name('limousine.location.import');
    Route::get('/app/limousine/location', Locations::class)->name('limousine.location.index');
    Route::get('/app/limousine/location/new', LocationForm::class)->name('limousine.location.create');
    Route::get('/app/limousine/location/{id}', LocationForm::class)->whereNumber('id')->name('limousine.location.edit');

    // Extras sold with a trip (child seat, Causeway Plus…): the price list.
    Route::get('/app/limousine/extra', \Modules\Limousine\Livewire\Extras::class)->name('limousine.extra.index');
    Route::get('/app/limousine/extra/new', \Modules\Limousine\Livewire\ExtraForm::class)->name('limousine.extra.create');
    Route::get('/app/limousine/extra/{id}', \Modules\Limousine\Livewire\ExtraForm::class)->whereNumber('id')->name('limousine.extra.edit');
    // People who bring us jobs, and the commission owed to each.
    Route::get('/app/limousine/agent', \Modules\Limousine\Livewire\Agents::class)->name('limousine.agent.index');
    Route::get('/app/limousine/agent/new', \Modules\Limousine\Livewire\AgentForm::class)->name('limousine.agent.create');
    Route::get('/app/limousine/agent/{id}', \Modules\Limousine\Livewire\AgentForm::class)->whereNumber('id')->name('limousine.agent.edit');
    Route::get('/app/limousine/commissions', \Modules\Limousine\Livewire\Commissions::class)->name('limousine.commissions');

    // Bookings — trips.
    // Queue downloads. Registered BEFORE the `{id}` route, or "export" would be
    // swallowed as a booking id — the numeric constraint already prevents that,
    // but ordering keeps it true if the constraint is ever relaxed.
    Route::get('/app/limousine/booking/export/csv', [LimoQueueExportController::class, 'csv'])->name('limousine.queue.csv');
    Route::get('/app/limousine/booking/export/excel', [LimoQueueExportController::class, 'excel'])->name('limousine.queue.excel');
    Route::get('/app/limousine/booking/export/pdf', [LimoQueueExportController::class, 'pdf'])->name('limousine.queue.pdf');
    Route::get('/app/limousine/booking/export/print', [LimoQueueExportController::class, 'print'])->name('limousine.queue.print');

    Route::post('/app/limousine/booking/import', LimoBookingImportController::class)->name('limousine.booking.import');
    // A trip's WhatsApp message as it stands now, asked by the trip-number
    // button on every press (a page can be older than the trip's driver).
    Route::get('/app/limousine/trip/{leg}/copy-text', \Modules\Limousine\Http\Controllers\TripCopyTextController::class)
        ->whereNumber('leg')->name('limousine.trip.copy_text');
    Route::get('/app/limousine/booking', Bookings::class)->name('limousine.booking.index');
    Route::get('/app/limousine/booking/new', BookingForm::class)->name('limousine.booking.create');
    Route::get('/app/limousine/booking/{id}', BookingForm::class)->whereNumber('id')->name('limousine.booking.edit');

    // Refund coupons — credit from cancelled trips, and how much of each is left.
    Route::get('/app/limousine/coupon', Coupons::class)->name('limousine.coupon.index');
    // The customer's copy, handed over or emailed by the office.
    Route::get('/app/limousine/coupon/{coupon}/pdf', CouponVoucherController::class)
        ->whereNumber('coupon')->name('limousine.coupon.pdf');
    // One paper for everything a customer holds in coupons.
    Route::get('/app/limousine/coupon/customer/{customer}/pdf', CouponBalanceController::class)
        ->whereNumber('customer')->name('limousine.coupon.balance-pdf');

    // Quotations.
    Route::get('/app/limousine/quotation/export/csv', [LimoQuotationExportController::class, 'csv'])->name('limousine.quotation.export.csv');
    Route::get('/app/limousine/quotation/export/excel', [LimoQuotationExportController::class, 'excel'])->name('limousine.quotation.export.excel');
    Route::get('/app/limousine/quotation/export/pdf', [LimoQuotationExportController::class, 'pdf'])->name('limousine.quotation.export.pdf');
    Route::get('/app/limousine/quotation/export/print', [LimoQuotationExportController::class, 'print'])->name('limousine.quotation.export.print');
    Route::post('/app/limousine/quotation/import', LimoQuotationImportController::class)->name('limousine.quotation.import');
    Route::get('/app/limousine/quotation', Quotations::class)->name('limousine.quotation.index');
    Route::get('/app/limousine/quotation/new', QuotationForm::class)->name('limousine.quotation.create');
    // Before the {id} form route, so "download" is never read as a quotation id.
    Route::get('/app/limousine/quotation/{quotation}/download', LimoQuotationController::class)
        ->whereNumber('quotation')->name('limousine.quotation.download');
    Route::get('/app/limousine/quotation/{id}', QuotationForm::class)->whereNumber('id')->name('limousine.quotation.edit');

    // Invoices.
    Route::get('/app/limousine/invoice/export/csv', [LimoInvoiceExportController::class, 'csv'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.invoice.export.csv');
    Route::get('/app/limousine/invoice/export/excel', [LimoInvoiceExportController::class, 'excel'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.invoice.export.excel');
    Route::get('/app/limousine/invoice/export/pdf', [LimoInvoiceExportController::class, 'pdf'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.invoice.export.pdf');
    Route::get('/app/limousine/invoice/export/print', [LimoInvoiceExportController::class, 'print'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.invoice.export.print');
    Route::post('/app/limousine/invoice/import', LimoInvoiceImportController::class)->name('limousine.invoice.import');
    Route::get('/app/limousine/invoice', Invoices::class)->name('limousine.invoice.index');
    Route::get('/app/limousine/invoice/new', InvoiceForm::class)->name('limousine.invoice.create');
    // Bookings whose invoice or receipts may be under the wrong customer.
    Route::get('/app/limousine/invoice/customer-check', \Modules\Limousine\Livewire\CustomerCheck::class)->name('limousine.invoice.customer_check');
    // Before the {id} form route, so "combined" is never read as an invoice id.
    Route::get('/app/limousine/invoice/combined', LimoCombinedInvoiceController::class)
        ->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.invoice.combined');
    // A saved bulk invoice, as the one document the customer is sent.
    Route::get('/app/limousine/invoice/bulk/{bulk}/download', LimoBulkInvoiceController::class)
        ->whereNumber('bulk')->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.invoice.bulk.download');
    // Before the {id} form route, so "download" is never read as an invoice id.
    Route::get('/app/limousine/invoice/{invoice}/download', LimoInvoiceController::class)
        ->whereNumber('invoice')->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.invoice.download');
    Route::get('/app/limousine/invoice/{id}', InvoiceForm::class)->whereNumber('id')->name('limousine.invoice.edit');

    // Receipts.
    Route::get('/app/limousine/receipt/export/csv', [LimoReceiptExportController::class, 'csv'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.receipt.export.csv');
    Route::get('/app/limousine/receipt/export/excel', [LimoReceiptExportController::class, 'excel'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.receipt.export.excel');
    Route::get('/app/limousine/receipt/export/pdf', [LimoReceiptExportController::class, 'pdf'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.receipt.export.pdf');
    Route::get('/app/limousine/receipt/export/combined', [LimoReceiptExportController::class, 'combined'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.receipt.export.combined');
    Route::get('/app/limousine/receipt/export/print', [LimoReceiptExportController::class, 'print'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.receipt.export.print');
    Route::post('/app/limousine/receipt/import', LimoReceiptImportController::class)->name('limousine.receipt.import');
    Route::get('/app/limousine/receipt', Receipts::class)->name('limousine.receipt.index');
    Route::get('/app/limousine/receipt/new', ReceiptForm::class)->name('limousine.receipt.create');
    // Before the {id} form route, so "download" is never read as a receipt id.
    Route::get('/app/limousine/receipt/{receipt}/download', LimoReceiptController::class)
        ->whereNumber('receipt')->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('limousine.receipt.download');
    Route::get('/app/limousine/receipt/{id}', ReceiptForm::class)->whereNumber('id')->name('limousine.receipt.edit');

    // Expenses.
    // Petty cash: the float, and each driver advance's whole life.
    Route::get('/app/limousine/petty_cash/export/csv', [LimoPettyAdvanceExportController::class, 'csv'])->name('limousine.petty_cash.export.csv');
    Route::get('/app/limousine/petty_cash/export/excel', [LimoPettyAdvanceExportController::class, 'excel'])->name('limousine.petty_cash.export.excel');
    Route::get('/app/limousine/petty_cash/export/pdf', [LimoPettyAdvanceExportController::class, 'pdf'])->name('limousine.petty_cash.export.pdf');
    Route::get('/app/limousine/petty_cash/export/print', [LimoPettyAdvanceExportController::class, 'print'])->name('limousine.petty_cash.export.print');
    // One driver's cash statement, for the audit.
    foreach (['csv', 'excel', 'pdf', 'print'] as $format) {
        Route::get('/app/limousine/petty_cash/driver-statement/' . $format, [\Modules\Limousine\Http\Controllers\DriverStatementExportController::class, $format])->name('limousine.petty_cash.driver_statement.' . $format);
    }
    Route::post('/app/limousine/petty_cash/import', LimoPettyCashImportController::class)->name('limousine.petty_cash.import');
    Route::get('/app/limousine/petty_cash', PettyCash::class)->name('limousine.petty_cash.index');
    // One driver's petty cash on one page: what he holds, his bills, closing.
    Route::get('/app/limousine/petty_cash/driver/{driver}', \Modules\Limousine\Livewire\PettyDriverAccount::class)
        ->whereNumber('driver')->name('limousine.petty_cash.driver');
    // The slip of one closing, to print and sign.
    Route::get('/app/limousine/petty_cash/closing/{closing}', \Modules\Limousine\Http\Controllers\PettyClosingSlipController::class)
        ->whereNumber('closing')->name('limousine.petty_cash.closing');
    Route::get('/app/limousine/petty_cash/{id}', PettyAdvancePage::class)
        ->whereNumber('id')->name('limousine.petty_cash.show');

    // Money to pay: who is waiting for money from us, paying one name with its
    // proof, and the one-time Start clean. The owner and the accountant only;
    // every page and action checks that itself.
    Route::get('/app/limousine/money_to_pay', \Modules\Limousine\Livewire\MoneyToPay::class)->name('limousine.money_to_pay.index');
    Route::get('/app/limousine/money_to_pay/pay', \Modules\Limousine\Livewire\MoneyPay::class)->name('limousine.money_to_pay.pay');
    Route::get('/app/limousine/money_to_pay/start-clean', \Modules\Limousine\Livewire\MoneyStartClean::class)->name('limousine.money_to_pay.start_clean');
    // Monday's pay list: the owner's one yes, then the accountant pays each name.
    Route::get('/app/limousine/money_to_pay/pay-list', \Modules\Limousine\Livewire\MoneyPayList::class)->name('limousine.money_to_pay.pay_list');
    // The history of one name: its trips day by day and every payment made to it.
    Route::get('/app/limousine/money_to_pay/history', \Modules\Limousine\Livewire\MoneyHistory::class)->name('limousine.money_to_pay.history');
    // Your money: what the owner may take out today. The owner only; the page checks that itself.
    Route::get('/app/limousine/your_money', \Modules\Limousine\Livewire\YourMoneyPage::class)->name('limousine.your_money');
    // The photo or file of a transfer: posted straight here, kept on the private disk.
    Route::post('/app/limousine/money_to_pay/proof', [\Modules\Limousine\Http\Controllers\PaymentProofController::class, 'store'])
        ->middleware('throttle:30,1')->name('limousine.money_to_pay.proof.upload');
    Route::get('/app/limousine/money_to_pay/payment/{payout}/proof', [\Modules\Limousine\Http\Controllers\PaymentProofController::class, 'show'])
        ->whereNumber('payout')->name('limousine.money_to_pay.proof');

    Route::post('/app/limousine/expense/import', LimoExpenseImportController::class)->name('limousine.expense.import');
    Route::get('/app/limousine/expense', Expenses::class)->name('limousine.expense.index');
    Route::get('/app/limousine/expense/new', ExpenseForm::class)->name('limousine.expense.create');
    // The quarterly VAT report on expenses (BHD; Bahrain VAT apart from foreign VAT).
    Route::get('/app/limousine/expense/vat-report', \Modules\Limousine\Livewire\ExpenseVat::class)->name('limousine.expense.vat');
    Route::get('/app/limousine/expense/vat-report/export', \Modules\Limousine\Http\Controllers\ExpenseVatExportController::class)->name('limousine.expense.vat.export');
    // Scan a bill with the phone: upload + read, then a screen to check and save.
    Route::get('/app/limousine/expense/scan', \Modules\Limousine\Livewire\ExpenseScan::class)->name('limousine.expense.scan');
    // Bills drivers sent through their trip link, waiting for the office.
    Route::get('/app/limousine/expense/driver-bills', \Modules\Limousine\Livewire\DriverBills::class)->name('limousine.expense.driver_bills');
    Route::get('/app/limousine/driver-trips', \Modules\Limousine\Livewire\DriverTripReport::class)->name('limousine.driver_trips');
    Route::get('/app/limousine/trip-record/{leg}', \Modules\Limousine\Livewire\TripRecord::class)
        ->whereNumber('leg')->name('limousine.trip_record');
    // The office checks each ended trip's dashboard photos, KM and fuel.
    Route::get('/app/limousine/trip-photo-checks', \Modules\Limousine\Livewire\TripPhotoChecks::class)->name('limousine.trip_photo_checks');
    Route::get('/app/limousine/trip-run/{run}/{stage}/photo', [\Modules\Limousine\Http\Controllers\DriverTripController::class, 'photo'])
        ->whereNumber('run')->whereIn('stage', ['start', 'end'])->name('limousine.trip_run.photo');
    Route::get('/app/limousine/expense/driver-bill/{bill}/photo', [\Modules\Limousine\Http\Controllers\DriverBillController::class, 'photo'])
        ->whereNumber('bill')->name('limousine.expense.driver_bill.photo');
    Route::post('/app/limousine/expense/scan', [\Modules\Limousine\Http\Controllers\ExpenseBillController::class, 'scan'])
        ->middleware('throttle:20,1')->name('limousine.expense.scan.upload');
    Route::get('/app/limousine/expense/{expense}/bill', [\Modules\Limousine\Http\Controllers\ExpenseBillController::class, 'show'])
        ->whereNumber('expense')->name('limousine.expense.bill');
    Route::get('/app/limousine/expense/{id}', ExpenseForm::class)->whereNumber('id')->name('limousine.expense.edit');

    // Reports (+ CSV export declared before the page so it isn't shadowed).
    Route::get('/app/limousine/reports/bookings/export', LimoReportExportController::class)->name('limousine.reports.export');
    Route::get('/app/limousine/reports', Reports::class)->name('limousine.reports');
});
