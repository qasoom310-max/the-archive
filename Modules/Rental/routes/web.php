<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Rental\Http\Controllers\RentalAgreementPdfController;
use Modules\Rental\Http\Controllers\RentalAgreementPrintController;
use Modules\Rental\Http\Controllers\RentalCustomerImportController;
use Modules\Rental\Http\Controllers\RentalInvoiceController;
use Modules\Rental\Http\Controllers\RentalInvoiceExportController;
use Modules\Rental\Http\Controllers\RentalInvoiceImportController;
use Modules\Rental\Http\Controllers\RentalMaintenanceExportController;
use Modules\Rental\Http\Controllers\RentalMaintenanceImportController;
use Modules\Rental\Http\Controllers\RentalOrderExportController;
use Modules\Rental\Http\Controllers\RentalOrderImportController;
use Modules\Rental\Http\Controllers\RentalQuotationController;
use Modules\Rental\Http\Controllers\RentalQuotationExportController;
use Modules\Rental\Http\Controllers\RentalQuotationImportController;
use Modules\Rental\Http\Controllers\RentalReceiptController;
use Modules\Rental\Http\Controllers\RentalReceiptExportController;
use Modules\Rental\Http\Controllers\RentalReceiptImportController;
use Modules\Rental\Http\Controllers\RentalReplacementExportController;
use Modules\Rental\Http\Controllers\RentalReplacementImportController;
use Modules\Rental\Http\Controllers\RentalDriverImportController;
use Modules\Rental\Http\Controllers\RentalReportExportController;
use Modules\Rental\Http\Controllers\RentalFleetExportController;
use Modules\Rental\Http\Controllers\RentalSalesExportController;
use Modules\Rental\Http\Controllers\RentalSalesImportController;
use Modules\Rental\Http\Controllers\RentalVehicleImportController;
use Modules\Rental\Http\Controllers\TravelPermitController;
use Modules\Rental\Http\Controllers\VehicleDocumentController;
use Modules\Rental\Http\Controllers\WebBookingController;
use Modules\Rental\Livewire\BranchForm;
use Modules\Rental\Livewire\WebBookings;
use Modules\Rental\Livewire\WebBookingSettings;
use Modules\Rental\Livewire\Branches;
use Modules\Rental\Livewire\CarInstallments;
use Modules\Rental\Livewire\CustomerForm;
use Modules\Rental\Livewire\DepositRefunds;
use Modules\Rental\Livewire\Customers;
use Modules\Rental\Livewire\DriverForm;
use Modules\Rental\Livewire\Drivers;
use Modules\Rental\Livewire\InvoiceForm;
use Modules\Rental\Livewire\Invoices;
use Modules\Rental\Livewire\MaintenanceForm;
use Modules\Rental\Livewire\MaintenanceRecords;
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Livewire\Orders;
use Modules\Rental\Livewire\QuotationForm;
use Modules\Rental\Livewire\Quotations;
use Modules\Rental\Livewire\ReceiptForm;
use Modules\Rental\Livewire\Receipts;
use Modules\Rental\Livewire\RentalHome;
use Modules\Rental\Livewire\ReplacementForm;
use Modules\Rental\Livewire\Replacements;
use Modules\Rental\Livewire\Reports;
use Modules\Rental\Livewire\FleetEarnings;
use Modules\Rental\Livewire\Sales;
use Modules\Rental\Livewire\TravelPermits;
use Modules\Rental\Livewire\VehicleForm;
use Modules\Rental\Livewire\Vehicles;
use Modules\Rental\Livewire\DeliveryPlaceForm;
use Modules\Rental\Livewire\DeliveryPlaces;
use Modules\Rental\Livewire\ExtraForm;
use Modules\Rental\Livewire\Extras;
use Modules\Rental\Http\Controllers\FareCatalogueApiController;
use Modules\Rental\Livewire\FareCatalogueSettings;
use Modules\Rental\Livewire\FareCarForm;
use Modules\Rental\Livewire\FareCars;
use Modules\Rental\Livewire\SupplierForm;
use Modules\Rental\Livewire\Suppliers;

/**
 * The website posts a booking here the moment a customer places one. Public,
 * outside `auth`, and CSRF-excepted in bootstrap/app.php — its only credential
 * is the HMAC signature the controller verifies. Throttled because it faces the
 * open internet and a signature is checked, not guessed at, per request.
 */
Route::post('/rental/web-booking', WebBookingController::class)
    ->middleware('throttle:120,1')
    ->name('rental.web_booking.receive');

/*
 * The website car catalogue (Rent Car Fares step 3), read by the WordPress
 * plugin server-to-server. Outside `auth` (no session); the path-bound HMAC
 * signature, checked against this workspace's catalogue secret, is the only
 * credential. api/v1/* is CSRF-excepted in bootstrap/app.php. Every visitor
 * arrives from the one WordPress server, so the limits are per site, not per
 * person; the plugin caches the catalogue (ETag) and asks quotes on demand.
 * Contract: CLAUDE.md "Rent Car Fares — website API".
 */
Route::get('/api/v1/workspaces/{ws}/rent-cars', [FareCatalogueApiController::class, 'index'])
    ->where('ws', '[0-9]+')->middleware('throttle:60,1')->name('api.rent_cars.index');
Route::get('/api/v1/workspaces/{ws}/rent-cars/{slug}', [FareCatalogueApiController::class, 'show'])
    ->where(['ws' => '[0-9]+', 'slug' => '[a-z0-9-]+'])->middleware('throttle:120,1')->name('api.rent_cars.show');
Route::get('/api/v1/workspaces/{ws}/rent-cars/{slug}/availability', [FareCatalogueApiController::class, 'availability'])
    ->where(['ws' => '[0-9]+', 'slug' => '[a-z0-9-]+'])->middleware('throttle:300,1')->name('api.rent_cars.availability');
Route::post('/api/v1/workspaces/{ws}/rent-cars/{slug}/quote', [FareCatalogueApiController::class, 'quote'])
    ->where(['ws' => '[0-9]+', 'slug' => '[a-z0-9-]+'])->middleware('throttle:300,1')->name('api.rent_cars.quote');
// Step 4: a customer's booking request (REQUEST mode). Lower limit: each one
// raises an order and emails; the service also caps each phone / email.
Route::post('/api/v1/workspaces/{ws}/rent-cars/{slug}/booking-request', [FareCatalogueApiController::class, 'bookingRequest'])
    ->where(['ws' => '[0-9]+', 'slug' => '[a-z0-9-]+'])->middleware('throttle:30,1')->name('api.rent_cars.booking_request');

Route::middleware('auth')->group(function (): void {
    // App landing — the operations dashboard (fleet availability KPIs).
    Route::get('/app/rental', RentalHome::class)->name('rental.home');

    // Deposits still held, soonest to go back first (accountant / super-admin).
    Route::get('/app/rental/refunds', DepositRefunds::class)->name('rental.refunds');

    // Orders — bespoke list (status tabs + date search) and contract form.
    Route::get('/app/rental/order/export/csv', [RentalOrderExportController::class, 'csv'])->name('rental.order.export.csv');
    Route::get('/app/rental/order/export/excel', [RentalOrderExportController::class, 'excel'])->name('rental.order.export.excel');
    Route::get('/app/rental/order/export/pdf', [RentalOrderExportController::class, 'pdf'])->name('rental.order.export.pdf');
    Route::get('/app/rental/order/export/print', [RentalOrderExportController::class, 'print'])->name('rental.order.export.print');
    Route::post('/app/rental/order/import', RentalOrderImportController::class)->name('rental.order.import');
    Route::get('/app/rental/order', Orders::class)->name('rental.order.index');
    Route::get('/app/rental/order/new', OrderForm::class)->name('rental.order.create');
    // Printable Car Hire Agreement overlay (distinct path from the {id} editor).
    Route::get('/app/rental/order/{id}/agreement', RentalAgreementPrintController::class)
        ->whereNumber('id')->name('rental.order.agreement');
    // Self-contained agreement PDF (emailed to the customer; downloadable here).
    Route::get('/app/rental/order/{id}/agreement/pdf', RentalAgreementPdfController::class)
        ->whereNumber('id')->name('rental.order.agreement.pdf');
    Route::get('/app/rental/order/{id}', OrderForm::class)->whereNumber('id')->name('rental.order.edit');

    // Quotations — estimates that convert into orders.
    Route::get('/app/rental/quotation/export/csv', [RentalQuotationExportController::class, 'csv'])->name('rental.quotation.export.csv');
    Route::get('/app/rental/quotation/export/excel', [RentalQuotationExportController::class, 'excel'])->name('rental.quotation.export.excel');
    Route::get('/app/rental/quotation/export/pdf', [RentalQuotationExportController::class, 'pdf'])->name('rental.quotation.export.pdf');
    Route::get('/app/rental/quotation/export/print', [RentalQuotationExportController::class, 'print'])->name('rental.quotation.export.print');
    Route::post('/app/rental/quotation/import', RentalQuotationImportController::class)->name('rental.quotation.import');
    Route::get('/app/rental/quotation', Quotations::class)->name('rental.quotation.index');
    Route::get('/app/rental/quotation/new', QuotationForm::class)->name('rental.quotation.create');
    // Before the {id} form route, so "download" is never read as a quotation id.
    Route::get('/app/rental/quotation/{quotation}/download', RentalQuotationController::class)
        ->whereNumber('quotation')->name('rental.quotation.download');
    Route::get('/app/rental/quotation/{id}', QuotationForm::class)->whereNumber('id')->name('rental.quotation.edit');

    // Invoices — bills (one-click from an order, or standalone).
    Route::get('/app/rental/invoice/export/csv', [RentalInvoiceExportController::class, 'csv'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.invoice.export.csv');
    Route::get('/app/rental/invoice/export/excel', [RentalInvoiceExportController::class, 'excel'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.invoice.export.excel');
    Route::get('/app/rental/invoice/export/pdf', [RentalInvoiceExportController::class, 'pdf'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.invoice.export.pdf');
    Route::get('/app/rental/invoice/export/print', [RentalInvoiceExportController::class, 'print'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.invoice.export.print');
    Route::post('/app/rental/invoice/import', RentalInvoiceImportController::class)->name('rental.invoice.import');
    Route::get('/app/rental/invoice', Invoices::class)->name('rental.invoice.index');
    Route::get('/app/rental/invoice/new', InvoiceForm::class)->name('rental.invoice.create');
    // Before the {id} form route, so "download" is never read as an invoice id.
    Route::get('/app/rental/invoice/{invoice}/download', RentalInvoiceController::class)
        ->whereNumber('invoice')->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.invoice.download');
    Route::get('/app/rental/invoice/{id}', InvoiceForm::class)->whereNumber('id')->name('rental.invoice.edit');

    // Receipts — payments against invoices.
    Route::get('/app/rental/receipt/export/csv', [RentalReceiptExportController::class, 'csv'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.receipt.export.csv');
    Route::get('/app/rental/receipt/export/excel', [RentalReceiptExportController::class, 'excel'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.receipt.export.excel');
    Route::get('/app/rental/receipt/export/pdf', [RentalReceiptExportController::class, 'pdf'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.receipt.export.pdf');
    Route::get('/app/rental/receipt/export/print', [RentalReceiptExportController::class, 'print'])->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.receipt.export.print');
    Route::post('/app/rental/receipt/import', RentalReceiptImportController::class)->name('rental.receipt.import');
    Route::get('/app/rental/receipt', Receipts::class)->name('rental.receipt.index');
    Route::get('/app/rental/receipt/new', ReceiptForm::class)->name('rental.receipt.create');
    // Before the {id} form route, so "download" is never read as a receipt id.
    Route::get('/app/rental/receipt/{receipt}/download', RentalReceiptController::class)
        ->whereNumber('receipt')->middleware(\App\Http\Middleware\ConvertDocumentCurrency::class)->name('rental.receipt.download');
    Route::get('/app/rental/receipt/{id}', ReceiptForm::class)->whereNumber('id')->name('rental.receipt.edit');

    // Replacements — swap a customer's car for another.
    Route::get('/app/rental/replacement/export/csv', [RentalReplacementExportController::class, 'csv'])->name('rental.replacement.export.csv');
    Route::get('/app/rental/replacement/export/excel', [RentalReplacementExportController::class, 'excel'])->name('rental.replacement.export.excel');
    Route::get('/app/rental/replacement/export/pdf', [RentalReplacementExportController::class, 'pdf'])->name('rental.replacement.export.pdf');
    Route::get('/app/rental/replacement/export/print', [RentalReplacementExportController::class, 'print'])->name('rental.replacement.export.print');
    Route::post('/app/rental/replacement/import', RentalReplacementImportController::class)->name('rental.replacement.import');
    Route::get('/app/rental/replacement', Replacements::class)->name('rental.replacement.index');
    Route::get('/app/rental/replacement/new', ReplacementForm::class)->name('rental.replacement.create');
    Route::get('/app/rental/replacement/{id}', ReplacementForm::class)->whereNumber('id')->name('rental.replacement.edit');

    // Maintenance — service / repair records.
    Route::get('/app/rental/maintenance/export/csv', [RentalMaintenanceExportController::class, 'csv'])->name('rental.maintenance.export.csv');
    Route::get('/app/rental/maintenance/export/excel', [RentalMaintenanceExportController::class, 'excel'])->name('rental.maintenance.export.excel');
    Route::get('/app/rental/maintenance/export/pdf', [RentalMaintenanceExportController::class, 'pdf'])->name('rental.maintenance.export.pdf');
    Route::get('/app/rental/maintenance/export/print', [RentalMaintenanceExportController::class, 'print'])->name('rental.maintenance.export.print');
    Route::post('/app/rental/maintenance/import', RentalMaintenanceImportController::class)->name('rental.maintenance.import');
    Route::get('/app/rental/maintenance', MaintenanceRecords::class)->name('rental.maintenance.index');
    Route::get('/app/rental/maintenance/new', MaintenanceForm::class)->name('rental.maintenance.create');
    Route::get('/app/rental/maintenance/{id}', MaintenanceForm::class)->whereNumber('id')->name('rental.maintenance.edit');

    // Reports — summary / orders / vehicles / customers (+ CSV export). The
    // export route is declared before the page so it isn't shadowed.
    Route::get('/app/rental/reports/orders/export', RentalReportExportController::class)->name('rental.reports.export');
    Route::get('/app/rental/reports', Reports::class)->name('rental.reports');

    // Fleet earnings — the car-by-car scorecard (owner only). The export is
    // declared before the page so it isn't shadowed, and is gated the same way.
    Route::get('/app/rental/fleet/export', RentalFleetExportController::class)->name('rental.fleet.export');
    Route::get('/app/rental/fleet', FleetEarnings::class)->name('rental.fleet');

    // Sales — booking-revenue matrix by car/month + seasonal analysis.
    Route::get('/app/rental/sales/export', RentalSalesExportController::class)->name('rental.sales.export');
    Route::post('/app/rental/sales/import', RentalSalesImportController::class)->name('rental.sales.import');
    Route::get('/app/rental/sales', Sales::class)->name('rental.sales');

    // Masters. `new` is declared before the numeric {id} so it isn't
    // captured as an id (same convention as the other modules).
    Route::get('/app/rental/branch', Branches::class)->name('rental.branch.index');
    Route::get('/app/rental/branch/new', BranchForm::class)->name('rental.branch.create');
    Route::get('/app/rental/branch/{id}', BranchForm::class)->whereNumber('id')->name('rental.branch.edit');

    Route::post('/app/rental/customer/import', RentalCustomerImportController::class)->name('rental.customer.import');
    Route::get('/app/rental/customer', Customers::class)->name('rental.customer.index');
    Route::get('/app/rental/customer/new', CustomerForm::class)->name('rental.customer.create');
    Route::get('/app/rental/customer/{id}', CustomerForm::class)->whereNumber('id')->name('rental.customer.edit');

    Route::post('/app/rental/vehicle/import', RentalVehicleImportController::class)->name('rental.vehicle.import');
    Route::get('/app/rental/vehicle', Vehicles::class)->name('rental.vehicle.index');
    Route::get('/app/rental/vehicle/new', VehicleForm::class)->name('rental.vehicle.create');
    Route::get('/app/rental/vehicle/{id}', VehicleForm::class)->whereNumber('id')->name('rental.vehicle.edit');
    // Travel authorizations: the letter that lets a named driver take a
    // company car to another Gulf country. PDF only.
    Route::get('/app/rental/travel-permit', TravelPermits::class)->name('rental.travel_permit.index');
    Route::get('/app/rental/travel-permit/{permit}/pdf', [TravelPermitController::class, 'pdf'])
        ->whereNumber('permit')->name('rental.travel_permit.pdf');
    Route::post('/app/rental/travel-permit/artwork', [TravelPermitController::class, 'storeArtwork'])
        ->middleware('throttle:20,1')->name('rental.travel_permit.artwork.store');
    Route::get('/app/rental/travel-permit/artwork/{kind}', [TravelPermitController::class, 'artwork'])
        ->whereIn('kind', ['stamp', 'signature'])->name('rental.travel_permit.artwork');

    // A car's papers by year: add, open one, download a year or all as a ZIP.
    Route::post('/app/rental/vehicle/{vehicle}/documents', [VehicleDocumentController::class, 'store'])
        ->whereNumber('vehicle')->middleware('throttle:30,1')->name('rental.vehicle.documents.store');
    Route::get('/app/rental/vehicle/{vehicle}/documents.zip', [VehicleDocumentController::class, 'zip'])
        ->whereNumber('vehicle')->name('rental.vehicle.documents.zip');
    Route::get('/app/rental/vehicle-document/{document}', [VehicleDocumentController::class, 'show'])
        ->whereNumber('document')->name('rental.vehicle.documents.show');

    // Bookings taken on the website. The slug matches the model key's resource
    // (rental.web_booking), which is what ModuleMenu turns into this URL for
    // the app dropdown — see App\Erp\Navigation\ModuleMenu::resourceSlug().
    Route::get('/app/rental/web_booking', WebBookings::class)->name('rental.web_booking.index');

    // Two segments, so the /app/{module} wildcard cannot shadow it — the same
    // shape as the limousine portal's own settings route.
    Route::get('/app/settings/web-bookings', WebBookingSettings::class)->name('rental.web_booking.settings');
    // The website car catalogue's connection (Rent Car Fares step 3).
    Route::get('/app/settings/rent-car-catalogue', FareCatalogueSettings::class)->name('rental.fare_catalogue.settings');

    // Rent Car Fares (2026-12-06): the cars the website sells, run from the
    // ERP only. Slugs match the model keys' resources (rental.fare_car,
    // rental.delivery_place, rental.supplier) so ModuleMenu links here.
    Route::get('/app/rental/fare_car', FareCars::class)->name('rental.fare_car.index');
    Route::get('/app/rental/fare_car/new', FareCarForm::class)->name('rental.fare_car.create');
    Route::get('/app/rental/fare_car/{id}', FareCarForm::class)->whereNumber('id')->name('rental.fare_car.edit');
    Route::get('/app/rental/delivery_place', DeliveryPlaces::class)->name('rental.delivery_place.index');
    Route::get('/app/rental/delivery_place/new', DeliveryPlaceForm::class)->name('rental.delivery_place.create');
    Route::get('/app/rental/delivery_place/{id}', DeliveryPlaceForm::class)->whereNumber('id')->name('rental.delivery_place.edit');
    Route::get('/app/rental/supplier', Suppliers::class)->name('rental.supplier.index');
    Route::get('/app/rental/supplier/new', SupplierForm::class)->name('rental.supplier.create');
    Route::get('/app/rental/supplier/{id}', SupplierForm::class)->whereNumber('id')->name('rental.supplier.edit');
    // The shared extras list (rental.extra), 2026-12-06.
    Route::get('/app/rental/extra', Extras::class)->name('rental.extra.index');
    Route::get('/app/rental/extra/new', ExtraForm::class)->name('rental.extra.create');
    Route::get('/app/rental/extra/{id}', ExtraForm::class)->whereNumber('id')->name('rental.extra.edit');

    // Car installments (2026-12-24): how each owned car was bought and what is
    // still to pay. The slug matches the model key rental.car_installments, so
    // the tab in the menu leads here. Owner and accountant only.
    Route::get('/app/rental/car_installments', CarInstallments::class)->name('rental.car_installments.index');

    Route::post('/app/rental/driver/import', RentalDriverImportController::class)->name('rental.driver.import');
    Route::get('/app/rental/driver', Drivers::class)->name('rental.driver.index');
    Route::get('/app/rental/driver/new', DriverForm::class)->name('rental.driver.create');
    Route::get('/app/rental/driver/{id}', DriverForm::class)->whereNumber('id')->name('rental.driver.edit');
});
