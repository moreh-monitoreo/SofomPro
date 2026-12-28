<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\LoanProductController;
use App\Http\Controllers\Admin\PaymentCorrectionController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\PostalCodeController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\OverdueController;
use App\Http\Controllers\PipelineController;
use App\Http\Controllers\PortfolioController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\AuthSiteController;
use App\Http\Controllers\AccountStatementController;
use App\Http\Controllers\CashController;
use App\Http\Controllers\ComplaintController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PldController;
use App\Http\Controllers\PldSettingsController;
use App\Http\Controllers\PldProgramController;
use App\Http\Controllers\ComplianceCommitteeController;
use App\Http\Controllers\CollectionController;
use App\Http\Controllers\ExpedienteController;
use App\Http\Controllers\KycFormController;
use App\Http\Controllers\ContactRequestController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LoansController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RequestCreditController;
use App\Http\Controllers\StripeController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\RequestsController;
use App\Http\Controllers\StatisticsController;
use App\Http\Controllers\DocumentTypeController;
use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
})->name('site.index');
Route::get('quienes-somos', [AuthSiteController::class, 'whoami'])->name('site.whoami');
Route::get('prestamo-personal', [AuthSiteController::class, 'personalloan'])->name('site.personalloan');
Route::get('prestamo-garantia', [AuthSiteController::class, 'loanguarantee'])->name('site.loanguarantee');
Route::get('contacto', [AuthSiteController::class, 'contact'])->name('site.contact');
Route::post('contacto', [ContactRequestController::class, 'store'])->middleware('throttle:5,1')->name('site.contact.store');
Route::get('aviso-de-privacidad', [AuthSiteController::class, 'privacy'])->name('site.privacy');
Route::get('prestamo-personal/solicitar', [AuthSiteController::class, 'requestcredit'])->name('site.requestcredit');

Route::get('postal-codes/{code}', [PostalCodeController::class, 'show'])->middleware('throttle:60,1')->name('postal-codes.show')->where('code', '[0-9]{5}');

Route::prefix('request-credit')->middleware('throttle:60,1')->group(function () {
    Route::post('customer', [RequestCreditController::class, 'createcustomer']);

    Route::middleware('request.owner')->group(function () {
        Route::post('customer/{customer}/address', [RequestCreditController::class, 'addaddress']);
        Route::post('customer/{customer}', [RequestCreditController::class, 'updatecustomer']);
        Route::post('customer/{customer}/employment', [RequestCreditController::class, 'createemployment']);
        Route::post('customer/{customer}/employment/update', [RequestCreditController::class, 'updateemployment']);
        Route::post('customer/{customer}/loan', [RequestCreditController::class, 'storeloan']);
        Route::post('customer/{customer}/references', [RequestCreditController::class, 'references']);
        Route::post('customer/{customer}/documents', [RequestCreditController::class, 'documents']);
    });
});

Route::middleware(['auth', 'two-factor'])->group(function () {
    Route::get('dashboard', [HomeController::class, 'index'])->name('dashboard');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar'])->name('profile.update-avatar');

    Route::post('/create-checkout-session', [StripeController::class, 'createCheckoutSession']);

    Route::get('receipts/{loan}/{detail}', [ReceiptController::class, 'download'])->name('loans.payments.receipt')->whereNumber(['loan', 'detail']);
    Route::get('statements/{statement}', [AccountStatementController::class, 'download'])->name('statements.download')->whereNumber('statement');

    // Facturas: descarga (dueño o equipo) y datos fiscales del cliente (el propio cliente o el equipo)
    Route::get('invoices/{invoice}/{format}', [InvoiceController::class, 'download'])->name('invoices.download')->whereNumber('invoice');
    Route::put('customers/{customer}/fiscal', [InvoiceController::class, 'updateFiscal'])->name('customers.fiscal')->whereNumber('customer');

    // Quejas y aclaraciones del propio cliente (UNE)
    Route::post('my/complaints', [ComplaintController::class, 'storeOwn'])->middleware('throttle:10,1')->name('my.complaints.store');
    Route::get('customers/{customer}/loans/{loan}/payments', [CustomerController::class, 'payments'])->name('loans.show.payments');
});

Route::middleware(['auth', 'two-factor', 'role:'.implode('|', User::STAFF_ROLES)])->group(function () {
    Route::get('loans', [LoansController::class, 'index'])->name('loans.index');
    Route::get('loans/{id}', [LoansController::class, 'show'])->name('loans.show')->where('id', '[0-9]+');
    Route::put('loans/{id}', [LoansController::class, 'update'])->name('loans.update')->where('id', '[0-9]+');
    Route::get('loans/{id}/payments', [LoansController::class, 'payments'])->name('loans.payments.index')->where('id', '[0-9]+');
    Route::post('loans/{id}/payments', [LoansController::class, 'createpayments'])->name('loans.payments.store')->where('id', '[0-9]+');
    Route::post('loans/{id}/documents', [LoansController::class, 'documents'])->name('loans.documents.store')->where('id', '[0-9]+');
    Route::get('loans/{id}/documents/{documentId}', [LoansController::class, 'showDocument'])->name('loans.documents.show')->whereNumber(['id', 'documentId']);
    Route::delete('loans/{id}/documents/{documentId}', [LoansController::class, 'destroyDocument'])->name('loans.documents.destroy')->whereNumber(['id', 'documentId']);
    Route::post('loans/{id}/documents/pdf', [LoansController::class, 'convertPdfs'])->name('loans.documents.pdf')->whereNumber('id');
    Route::get('loans/{id}/expediente', [ExpedienteController::class, 'download'])->middleware('role:'.implode('|', User::APPROVER_ROLES))->name('loans.expediente.download')->whereNumber('id');
    // PLD: formatos de conocimiento del cliente (normal y reforzado) y captura de la debida diligencia reforzada
    Route::get('loans/{id}/kyc/{kind}', [KycFormController::class, 'download'])->name('loans.kyc.download')->whereNumber('id');
    Route::post('loans/{id}/kyc/enhanced', [KycFormController::class, 'storeEnhanced'])->middleware('role:'.implode('|', KycFormController::ENHANCED_ROLES))->name('loans.kyc.enhanced')->whereNumber('id');
    Route::get('loans/{id}/plan-funerario', [LoansController::class, 'planFunerario'])->name('loans.plan-funerario')->where('id', '[0-9]+');
    Route::post('loans/{id}/account/invitation', [LoansController::class, 'inviteAccount'])->name('loans.account.invitation')->where('id', '[0-9]+');
    Route::get('loans/history', [LoansController::class, 'history'])->name('loans.history');
    Route::post('loans/{id}/preview', [PortfolioController::class, 'preview'])->name('loans.preview')->whereNumber('id');
    Route::post('loans/{id}/validation', [PortfolioController::class, 'startValidation'])->name('loans.validation')->whereNumber('id');
    Route::post('loans/{id}/validate', [PortfolioController::class, 'validateRequest'])->middleware('role:'.implode('|', User::VALIDATOR_ROLES))->name('loans.validate')->whereNumber('id');
    Route::post('loans/{id}/disburse', [PortfolioController::class, 'disburse'])->middleware('role:'.implode('|', User::APPROVER_ROLES))->name('loans.disburse')->whereNumber('id');
    Route::post('loans/{id}/payments/receive', [PortfolioController::class, 'receivePayment'])->name('loans.payments.receive')->whereNumber('id');
    Route::get('loans/{id}/payoff', [PortfolioController::class, 'payoff'])->name('loans.payoff')->whereNumber('id');
    Route::post('loans/{id}/payments/{detail}/register', [PortfolioController::class, 'registerPayment'])->name('loans.payments.register')->whereNumber(['id', 'detail']);

    Route::get('pipeline', [PipelineController::class, 'index'])->name('pipeline.index');
    Route::get('portfolio/overdue', [OverdueController::class, 'index'])->name('portfolio.overdue');
    Route::get('portfolio/overdue/export', [OverdueController::class, 'export'])->name('portfolio.overdue.export');
    Route::post('loans/{id}/collection', [CollectionController::class, 'store'])->name('loans.collection.store')->whereNumber('id');
    Route::post('portfolio/overdue/assign', [CollectionController::class, 'assign'])->middleware('role:'.implode('|', User::APPROVER_ROLES))->name('portfolio.overdue.assign');

    Route::get('customers/{id}', [CustomerController::class, 'show'])->name('customers.show');

    Route::get('requests', [RequestsController::class, 'index'])->name('requests.index');
    Route::post('requests/search', [RequestsController::class, 'search'])->name('requests.search');

    Route::get('statistics/payments', [StatisticsController::class, 'payments'])->name('statistics.payments');
    Route::get('reports', [ReportController::class, 'index'])->middleware('role:'.implode('|', User::APPROVER_ROLES))->name('reports.index');
    Route::get('reports/aging/export', [ReportController::class, 'exportAging'])->middleware('role:'.implode('|', User::APPROVER_ROLES))->name('reports.aging.export');
    Route::get('reports/credit-bureau/export', [ReportController::class, 'exportCreditReport'])->middleware('role:'.implode('|', User::APPROVER_ROLES))->name('reports.credit-bureau.export');
    Route::get('reports/reserves/export', [ReportController::class, 'exportReserves'])->middleware('role:'.implode('|', User::APPROVER_ROLES))->name('reports.reserves.export');
    Route::middleware('role:'.implode('|', User::APPROVER_ROLES))->prefix('reports/accounting')->name('reports.accounting.')->group(function () {
        Route::get('/', [\App\Http\Controllers\AccountingController::class, 'index'])->name('index');
        Route::get('contpaq', [\App\Http\Controllers\AccountingController::class, 'exportContpaq'])->name('contpaq');
        Route::get('entries/export', [\App\Http\Controllers\AccountingController::class, 'exportEntries'])->name('entries.export');
        Route::get('trial-balance/export', [\App\Http\Controllers\AccountingController::class, 'exportTrialBalance'])->name('trial-balance.export');
        Route::get('statements/export', [\App\Http\Controllers\AccountingController::class, 'exportStatements'])->name('statements.export');
        Route::post('entries', [\App\Http\Controllers\AccountingController::class, 'storeEntry'])->name('entries.store');
        Route::delete('entries/{entry}', [\App\Http\Controllers\AccountingController::class, 'destroyEntry'])->name('entries.destroy')->whereNumber('entry');
    });
    Route::middleware('role:'.implode('|', [...User::APPROVER_ROLES, 'Oficial de cumplimiento']))->prefix('reports/regulatory')->name('reports.regulatory.')->group(function () {
        Route::get('/', [\App\Http\Controllers\RegulatoryController::class, 'index'])->name('index');
        Route::get('reco/export', [\App\Http\Controllers\RegulatoryController::class, 'exportReco'])->name('reco.export');
    });
    Route::middleware('role:'.implode('|', User::APPROVER_ROLES))->prefix('reports/settings')->name('reports.settings.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ReportSettingsController::class, 'index'])->name('index');
        Route::put('reserves', [\App\Http\Controllers\ReportSettingsController::class, 'updateReserves'])->name('reserves.update');
        Route::post('reserves/validate', [\App\Http\Controllers\ReportSettingsController::class, 'validateReserves'])->name('reserves.validate');
        Route::put('accounting', [\App\Http\Controllers\ReportSettingsController::class, 'updateAccounting'])->name('accounting.update');
        Route::post('accounting/validate', [\App\Http\Controllers\ReportSettingsController::class, 'validateAccounting'])->name('accounting.validate');
    });

    // Quejas y aclaraciones (UNE): todo el equipo registra; responde Gerente, Administrador u Oficial de cumplimiento
    Route::get('complaints', [ComplaintController::class, 'index'])->name('complaints.index');
    Route::post('complaints', [ComplaintController::class, 'store'])->name('complaints.store');
    Route::post('complaints/{complaint}/respond', [ComplaintController::class, 'respond'])
        ->middleware('role:'.implode('|', [...User::APPROVER_ROLES, 'Oficial de cumplimiento']))->name('complaints.respond')->whereNumber('complaint');
    Route::get('complaints/export', [ComplaintController::class, 'export'])
        ->middleware('role:'.implode('|', [...User::APPROVER_ROLES, 'Oficial de cumplimiento']))->name('complaints.export');

    // PLD: cualquiera del equipo puede reportar una operación interna preocupante; lo demás es del oficial
    Route::post('loans/{id}/pld-alerts', [PldController::class, 'storeInternal'])->name('pld.alerts.internal')->whereNumber('id');
    Route::middleware('role:'.implode('|', User::COMPLIANCE_ROLES))->prefix('pld')->name('pld.')->group(function () {
        Route::get('/', [PldController::class, 'index'])->name('index');
        Route::post('matches/{match}/resolve', [PldController::class, 'resolveMatch'])->name('matches.resolve')->whereNumber('match');
        Route::post('alerts/{alert}/resolve', [PldController::class, 'resolveAlert'])->name('alerts.resolve')->whereNumber('alert');
        Route::post('lists/refresh', [PldController::class, 'refreshLists'])->name('lists.refresh');
        Route::post('lists/uif', [PldController::class, 'uploadUif'])->name('lists.uif');
        Route::get('alerts/export', [PldController::class, 'exportAlerts'])->name('alerts.export');
        Route::post('customers/{customer}/kyc-review', [PldController::class, 'reviewKyc'])->name('kyc.review')->whereNumber('customer');
        Route::get('settings', [PldSettingsController::class, 'index'])->name('settings.index');
        Route::put('settings', [PldSettingsController::class, 'update'])->name('settings.update');
        Route::post('settings/validate', [PldSettingsController::class, 'validateSettings'])->name('settings.validate');
        Route::get('committee', [ComplianceCommitteeController::class, 'index'])->name('committee.index');
        Route::post('committee', [ComplianceCommitteeController::class, 'store'])->name('committee.store');
        Route::post('committee/{member}/remove', [ComplianceCommitteeController::class, 'remove'])->name('committee.remove')->whereNumber('member');
        Route::post('committee/{member}/notified', [ComplianceCommitteeController::class, 'notified'])->name('committee.notified')->whereNumber('member');
        Route::post('committee/sessions', [ComplianceCommitteeController::class, 'storeSession'])->name('committee.sessions.store');
        Route::get('committee/sessions/{session}/minutes', [ComplianceCommitteeController::class, 'minutes'])->name('committee.sessions.minutes')->whereNumber('session');
        Route::post('alerts/{alert}/reported', [PldController::class, 'markReported'])->name('alerts.reported')->whereNumber('alert');
        Route::get('alerts/{alert}/receipt', [PldController::class, 'receipt'])->name('alerts.receipt')->whereNumber('alert');
        Route::post('customers/{customer}/lift-suspension', [PldController::class, 'liftSuspension'])->name('customers.lift')->whereNumber('customer');
        Route::get('quarters/{period}/export', [PldController::class, 'exportQuarter'])->name('quarters.export');
        Route::post('quarters/{period}/filed', [PldController::class, 'fileQuarter'])->name('quarters.filed');
        Route::get('program', [PldProgramController::class, 'index'])->name('program.index');
        Route::post('program/documents', [PldProgramController::class, 'storeDocument'])->name('program.documents.store');
        Route::get('program/documents/{document}', [PldProgramController::class, 'downloadDocument'])->name('program.documents.download')->whereNumber('document');
        Route::post('program/trainings', [PldProgramController::class, 'storeTraining'])->name('program.trainings.store');
        Route::get('program/trainings/{training}/evidence', [PldProgramController::class, 'downloadEvidence'])->name('program.trainings.evidence')->whereNumber('training');
    });

    Route::middleware('role:'.implode('|', User::APPROVER_ROLES))->prefix('invoices')->name('invoices.')->group(function () {
        Route::get('/', [InvoiceController::class, 'index'])->name('index');
        Route::post('process', [InvoiceController::class, 'process'])->name('process');
        Route::post('{invoice}/retry', [InvoiceController::class, 'retry'])->name('retry')->whereNumber('invoice');
    });

    Route::middleware('role:'.implode('|', User::APPROVER_ROLES))->prefix('cash')->name('cash.')->group(function () {
        Route::get('/', [CashController::class, 'index'])->name('index');
        Route::get('export', [CashController::class, 'export'])->name('export');
        Route::post('close', [CashController::class, 'close'])->name('close');
        Route::post('reconcile', [CashController::class, 'reconcile'])->name('reconcile');
    });

    Route::get('document-types', [DocumentTypeController::class, 'index'])->name('document-types.index');
    Route::post('document-types', [DocumentTypeController::class, 'store'])->name('document-types.store');
    Route::put('document-types/{id}', [DocumentTypeController::class, 'update'])->name('document-types.update');
    Route::delete('document-types/{id}', [DocumentTypeController::class, 'destroy'])->name('document-types.destroy');
});

Route::middleware(['auth', 'two-factor', 'role:Administrator'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('loan-products', [LoanProductController::class, 'index'])->name('loan-products.index');
    Route::get('audit', [AuditLogController::class, 'index'])->name('audit.index');
    Route::put('loan-products/{type}', [LoanProductController::class, 'update'])->name('loan-products.update');
    Route::post('payments/{detail}/revert', [PaymentCorrectionController::class, 'revert'])->name('payments.revert')->whereNumber('detail');
    Route::post('movements/{movement}/revert', [PaymentCorrectionController::class, 'revertMovement'])->name('movements.revert')->whereNumber('movement');

    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::post('users', [UserController::class, 'store'])->name('users.store');
    Route::put('users/{user}', [UserController::class, 'update'])->name('users.update')->whereNumber('user');
    Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate')->whereNumber('user');
    Route::post('users/{user}/reactivate', [UserController::class, 'reactivate'])->name('users.reactivate')->whereNumber('user');
    Route::post('users/{user}/two-factor/reset', [UserController::class, 'resetTwoFactor'])->name('users.two-factor.reset')->whereNumber('user');
    Route::post('users/{user}/invitation', [UserController::class, 'invite'])->name('users.invite')->whereNumber('user');
});

Route::middleware('auth')->prefix('two-factor')->name('two-factor.')->group(function () {
    Route::get('setup', [TwoFactorController::class, 'setup'])->name('setup');
    Route::post('setup', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1')->name('confirm');
    Route::get('challenge', [TwoFactorController::class, 'challenge'])->name('challenge');
    Route::post('challenge', [TwoFactorController::class, 'verify'])->middleware('throttle:6,1')->name('verify');
    Route::get('recovery-codes', [TwoFactorController::class, 'codes'])->name('codes');
    Route::post('recovery-codes', [TwoFactorController::class, 'regenerate'])->middleware(['two-factor', 'throttle:6,1'])->name('regenerate');
});

Route::post('stripe/webhook', [StripeWebhookController::class, 'handle'])->name('stripe.webhook');
Route::get('/success', [StripeController::class, 'success']);
Route::get('/cancel', [StripeController::class, 'cancel']);

require __DIR__.'/auth.php';
