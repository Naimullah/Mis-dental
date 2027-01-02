<?php

use App\Http\Middleware\AuditAuthentication;
use App\Http\Middleware\AuditRefusedClinicWrites;
use App\Http\Middleware\AuditRefusedTranslationWrites;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureBranchPermission;
use App\Http\Middleware\EnsureClinicPermission;
use App\Http\Middleware\EnsureLocalEmailVerification;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RecordRefusedPatientAccess;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [
            __DIR__.'/../routes/web.php',
            __DIR__.'/../routes/locale.php',
            __DIR__.'/../routes/countries.php',
            __DIR__.'/../routes/currencies.php',
            // Locales management: temporary master-data switch until platform authorization exists.
            __DIR__.'/../routes/locales.php',
            __DIR__.'/../routes/country-locales.php',
            __DIR__.'/../routes/administrative-areas.php',
            __DIR__.'/../routes/license-types.php',
            __DIR__.'/../routes/identity-document-types.php',
            __DIR__.'/../routes/public-holidays.php',
            __DIR__.'/../routes/exchange-rates.php',
            __DIR__.'/../routes/specialties.php',
            __DIR__.'/../routes/medicines.php',
            __DIR__.'/../routes/ingredients.php',
            __DIR__.'/../routes/medicine-ingredients.php',
            __DIR__.'/../routes/measurement-units.php',
            __DIR__.'/../routes/dentist-specialties.php',
            __DIR__.'/../routes/dentist-competencies.php',
            __DIR__.'/../routes/expense-categories.php',
            __DIR__.'/../routes/inventory-categories.php',
            __DIR__.'/../routes/inventory-items.php',
            __DIR__.'/../routes/inventory-lots.php',
            __DIR__.'/../routes/inventory-item-units.php',
            __DIR__.'/../routes/purchase-order-items.php',
            __DIR__.'/../routes/purchase-orders.php',
            __DIR__.'/../routes/goods-receipts.php',
            __DIR__.'/../routes/goods-receipt-items.php',
            __DIR__.'/../routes/stock-transactions.php',
            __DIR__.'/../routes/stock-locations.php',
            __DIR__.'/../routes/stock-transfers.php',
            __DIR__.'/../routes/suppliers.php',
            __DIR__.'/../routes/dental-laboratories.php',
            __DIR__.'/../routes/laboratory-services.php',
            __DIR__.'/../routes/laboratory-cases.php',
            __DIR__.'/../routes/laboratory-invoices.php',
            __DIR__.'/../routes/supplier-invoices.php',
            __DIR__.'/../routes/inventory-reorder-policies.php',
            __DIR__.'/../routes/accounting-periods.php',
            __DIR__.'/../routes/payroll-periods.php',
            __DIR__.'/../routes/payrolls.php',
            __DIR__.'/../routes/payroll-items.php',
            __DIR__.'/../routes/payroll-payments.php',
            __DIR__.'/../routes/expenses.php',
            __DIR__.'/../routes/expense-documents.php',
            __DIR__.'/../routes/expense-payments.php',
            __DIR__.'/../routes/expense-allocations.php',
            __DIR__.'/../routes/recurring-expenses.php',
            __DIR__.'/../routes/payroll-allocations.php',
            __DIR__.'/../routes/journal-entries.php',
            __DIR__.'/../routes/financial-transfers.php',
            __DIR__.'/../routes/document-templates.php',
            __DIR__.'/../routes/notification-templates.php',
            __DIR__.'/../routes/notification-deliveries.php',
            __DIR__.'/../routes/employee-documents.php',
            __DIR__.'/../routes/employee-salary-structures.php',
            __DIR__.'/../routes/chart-of-accounts.php',
            __DIR__.'/../routes/tax-codes.php',
            __DIR__.'/../routes/permissions.php',
            __DIR__.'/../routes/platform-users.php',
            __DIR__.'/../routes/roles.php',
            __DIR__.'/../routes/clinics.php',
            __DIR__.'/../routes/subscription-plans.php',
            __DIR__.'/../routes/teeth.php',
            __DIR__.'/../routes/dental-catalog.php',
            __DIR__.'/../routes/service-categories.php',
            __DIR__.'/../routes/services.php',
            __DIR__.'/../routes/genders.php',
            __DIR__.'/../routes/medical-conditions.php',
            __DIR__.'/../routes/consent-templates.php',
            __DIR__.'/../routes/patient-consents.php',
            __DIR__.'/../routes/patient-reviews.php',
            __DIR__.'/../routes/consent-template-versions.php',
            __DIR__.'/../routes/clinic-rooms.php',
            __DIR__.'/../routes/dentist-schedules.php',
            __DIR__.'/../routes/appointments.php',
            __DIR__.'/../routes/appointment-holds.php',
            __DIR__.'/../routes/examinations.php',
            __DIR__.'/../routes/prescriptions.php',
            __DIR__.'/../routes/dental-findings.php',
            __DIR__.'/../routes/diagnoses.php',
            __DIR__.'/../routes/treatment-plans.php',
            __DIR__.'/../routes/treatment-sessions.php',
            __DIR__.'/../routes/treatment-material-usages.php',
            __DIR__.'/../routes/payment-methods.php',
            __DIR__.'/../routes/financial-accounts.php',
            __DIR__.'/../routes/patient-payments.php',
            __DIR__.'/../routes/payment-allocations.php',
            __DIR__.'/../routes/doctor-compensation-contracts.php',
            __DIR__.'/../routes/doctor-commission-entries.php',
            __DIR__.'/../routes/invoices.php',
            __DIR__.'/../routes/invoice-items.php',
            __DIR__.'/../routes/discounts.php',
            __DIR__.'/../routes/patient-credit-notes.php',
            __DIR__.'/../routes/patient-refunds.php',
            __DIR__.'/../routes/appointment-events.php',
            __DIR__.'/../routes/document-numbering-policies.php',
            __DIR__.'/../routes/finding-codes.php',
            __DIR__.'/../routes/diagnosis-codes.php',
            __DIR__.'/../routes/tooth-status-codes.php',
            __DIR__.'/../routes/patients.php',
            __DIR__.'/../routes/tooth-numbering-systems.php',
            __DIR__.'/../routes/tooth-number-mappings.php',
            __DIR__.'/../routes/tutorials.php',
            __DIR__.'/../routes/announcements.php',
            __DIR__.'/../routes/user-roles.php',
            __DIR__.'/../routes/audit-logs.php',
            __DIR__.'/../routes/role-permissions.php',
        ],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'branch.permission' => EnsureBranchPermission::class,
            'clinic.permission' => EnsureClinicPermission::class,
            'verified' => EnsureLocalEmailVerification::class,
        ]);

        $middleware->trimStrings(except: ['chief_complaint', 'clinical_notes']);
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            EnsureActiveAccount::class,
            RequirePasswordChange::class,
            HandleAppearance::class,
            SetLocale::class,
            HandleInertiaRequests::class,
            AuditAuthentication::class,
            AuditRefusedTranslationWrites::class,
            AuditRefusedClinicWrites::class,
            RecordRefusedPatientAccess::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['review_text', 'revision']);
        $exceptions->dontFlash(['idempotency_key', 'medicine_name_snapshot', 'strength', 'dose', 'route', 'frequency', 'duration', 'quantity', 'quantity_unit', 'instructions']);
        $exceptions->dontFlash(['patient_allergy_id', 'finding_text', 'decision_reason', 'context_fingerprint']);
        $exceptions->dontFlash(['storage_key', 'original_name', 'sha256_hex', 'file']);
        $exceptions->dontFlash(['hold_token', 'hold_token_hash']);
        $exceptions->dontFlash(['base_salary', 'fixed_allowance', 'amount']);
        $exceptions->dontFlash(['document_number', 'document_number_encrypted', 'document_number_hmac', 'verification_code', 'contact_name', 'address_type', 'street_address', 'city_or_locality', 'neighborhood', 'landmark', 'postal_code', 'substance_name', 'reaction', 'dose_text', 'frequency_text', 'medication_name', 'phone_e164']);
        $exceptions->dontFlash(['reversal_reason', 'idempotency_key', 'tax_identifier', 'tax_number', 'tax_number_encrypted', 'evidence_storage_key', 'chief_complaint', 'clinical_notes', 'notes', 'material_specification', 'description', 'note', 'diagnosis_code', 'diagnosis_text', 'account_identifier']);
        $exceptions->render(function (ValidationException $exception, Request $request) {
            if ($request->routeIs('clinic.dental-laboratories.*', 'clinic.suppliers.*', 'clinic.patients.*', 'portal.patient-consents.*', 'portal.patient-reviews.*', 'clinic.patient-reviews.*') && (! $request->expectsJson() || $request->inertia())) {
                return redirect($exception->redirectTo ?? url()->previous())
                    ->withErrors($exception->errors(), $exception->errorBag);
            }
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // The permissions, user account and clinic screens show a translated access-denied page; the status stays 403.
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if ($response->getStatusCode() === 403 && $request->routeIs('clinic.patients.addresses.index', 'clinic.appointment_holds.*', 'clinic.inventory-reorder-policies.*', 'clinic.suppliers.*', 'clinic.inventory-categories.*', 'clinic.inventory-items.*', 'clinic.inventory-lots.*', 'clinic.inventory-item-units.*', 'clinic.purchase-order-items.*', 'clinic.purchase-orders.*', 'clinic.goods-receipts.*', 'clinic.goods-receipt-items.*', 'clinic.stock-transactions.*', 'clinic.stock-locations.*', 'clinic.accounting-periods.*', 'clinic.payroll-periods.*', 'clinic.payrolls.*', 'clinic.payroll-items.*', 'clinic.payroll-payments.*', 'clinic.expenses.*', 'clinic.recurring-expenses.*', 'clinic.payroll-allocations.*', 'clinic.expense-allocations.*', 'clinic.journal-entries.*', 'clinic.financial-transfers.*', 'clinic.exchange-rates.*', 'platform.master-data.exchange-rates.*', 'clinic.laboratory-services.*', 'clinic.laboratory-cases.*', 'clinic.laboratory-case-items.*', 'clinic.laboratory-case-events.*', 'clinic.laboratory-invoices.*', 'clinic.supplier-invoices.*', 'clinic.dental-laboratories.*', 'clinic.salary-structures.*', 'clinic.tax-registrations.*', 'clinic.expense-categories.*', 'clinic.document-templates.*', 'platform.tenants.clinics.employees.documents.*', 'platform.master-data.administrative-areas.*', 'clinic.examinations.*', 'clinic.dental_findings.*', 'clinic.diagnoses.*', 'clinic.treatment_plans.*', 'clinic.treatment_plan_items.*', 'clinic.treatment_sessions.*', 'clinic.treatment_material_usages.*', 'clinic.session_procedures.*', 'clinic.procedure_teeth.*', 'clinic.financial_accounts.*', 'clinic.patient_payments.*', 'clinic.payment_allocations.*', 'clinic.doctor_commission_entries.*', 'clinic.invoices.*', 'platform.master-data.country-languages.*', 'platform.master-data.identity-document-types.*', 'platform.master-data.public-holidays.*', 'platform.master-data.specialties.*', 'platform.master-data.measurement-units.*', 'clinic.invoice_items.*', 'clinic.discounts.*', 'clinic.patient_credit_notes.*', 'clinic.patient_refunds.*', 'clinic.invoice_item_teeth.*', 'platform.payment_methods.*', 'clinic.payment_methods.*')
                && $request->user() && ($request->inertia() || ! $request->expectsJson())) {
                return Inertia::render('errors/forbidden')->toResponse($request)->setStatusCode(403);
            }
            if ($response->getStatusCode() === 403 && $request->routeIs('portal.patient-consents.*', 'portal.patient-reviews.*', 'clinic.patient-reviews.*')
                && $request->user() && ($request->inertia() || ! $request->expectsJson())) {
                return Inertia::render('portal/forbidden')->toResponse($request)->setStatusCode(403);
            }

            if ($response->getStatusCode() === 403 && $request->routeIs('clinic.patients.documents.*', 'clinic.patients.duplicates.*', 'clinic.patients.tooth-events.*', 'clinic.patients.clinical-documents.*', 'clinic.prescriptions.*', 'platform.master-data.medicines.*', 'clinic.medicines.*', 'platform.master-data.ingredients.*', 'clinic.ingredients.*', 'platform.master-data.medicine-ingredients.*', 'clinic.medicine-ingredients.*', 'platform.tenants.tutorial-steps.*', 'platform.tenants.tutorial-progress.*', 'platform.tenants.clinics.subscriptions.payments.*', 'platform.tenants.clinics.announcements.*', 'announcements', 'clinic.notification-deliveries.*', 'clinic.notification-templates.*')
                && $request->user() && ($request->inertia() || ! $request->expectsJson())) {
                return Inertia::render('errors/forbidden')->toResponse($request)->setStatusCode(403);
            }

            // Replace the open screen if access is revoked during an Inertia write.
            $protectedWrite = $request->inertia() && $request->routeIs('clinic.ui-translations.*', 'platform.tenants.clinics.ui-translations.*', 'clinic.consent-templates.*', 'clinic.rooms.*', 'clinic.patients.patient-contacts.*', 'clinic.patients.patient-allergies.*', 'clinic.patients.patient-medications.*', 'platform.master-data.medical-conditions.*', 'platform.master-data.medical-condition-translations.*', 'platform.master-data.finding-codes.*', 'platform.master-data.diagnosis-codes.*', 'platform.master-data.tooth-status-codes.*');
            if ($response->getStatusCode() !== 403 || (! $request->isMethod('GET') && ! $protectedWrite) || ! $request->hasSession()
                || ! $request->user() || $request->expectsJson() && ! $request->inertia()
                || ! $request->is('clinic/*/ui-translations', 'clinic/*/ui-translations/*', 'platform/tenants/clinics/*/ui-translations', 'platform/tenants/clinics/*/ui-translations/*', 'clinic/*/consent-templates', 'clinic/*/consent-templates/*', 'platform/master-data/medical-conditions', 'platform/master-data/medical-conditions/*', 'platform/master-data/finding-codes', 'platform/master-data/finding-codes/*', 'platform/master-data/diagnosis-codes', 'platform/master-data/diagnosis-codes/*', 'platform/master-data/tooth-status-codes', 'platform/master-data/tooth-status-codes/*', 'clinics/*/branches/*/medical-conditions', 'clinics/*/branches/*/rooms', 'clinics/*/branches/*/rooms/*', 'platform/security/permissions', 'platform/security/users', 'platform/tenants/clinic-users', 'platform/tenants/clinics', 'platform/security/roles', 'platform/master-data/service-categories', 'platform/master-data/services', 'platform/tenants/clinic-services', 'platform/tenants/clinics/*/services', 'platform/tenants/clinics/*/services/*/prices', 'platform/master-data/genders', 'platform/master-data/genders/*', 'clinics/*/branches/*/genders', 'clinics/*/branches/*/genders/*', 'patient-registry', 'clinics/*/branches/*/patients', 'clinics/*/branches/*/patients/*')) {
                return $response;
            }

            return Inertia::render('errors/forbidden')->toResponse($request)->setStatusCode(403);
        });
    })->create();
