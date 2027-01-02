<?php

namespace App\Models\Permissions;

use App\Enums\PermissionSensitivity;
use App\Models\Roles\Role;
use Database\Factories\Permissions\PermissionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @property PermissionSensitivity $sensitivity */
class Permission extends Model
{
    /** @use HasFactory<PermissionFactory> */
    use HasFactory;

    use SoftDeletes;

    public const VIEW_CATALOG = 'platform.permissions.view';

    public const MANAGE_TRANSLATIONS = 'platform.permissions.translations.manage';

    public const MANAGE_DEFINITIONS = 'platform.permissions.definitions.manage';

    public const MANAGE_MASTER_DATA = 'platform.master_data.manage';

    public const MANAGE_USERS = 'platform.users.manage';

    public const MANAGE_ROLES = 'platform.roles.manage';

    public const VIEW_ROLES = 'platform.roles.view';

    public const CREATE_ROLES = 'platform.roles.create';

    public const UPDATE_ROLES = 'platform.roles.update';

    public const MANAGE_USER_ROLES = 'platform.user_roles.manage';

    public const VIEW_AUDIT_LOGS = 'platform.audit_logs.view';

    public const VIEW_CLINIC_AUDIT_LOGS = 'clinic.audit_logs.view';

    public const VIEW_CLINIC_SUBSCRIPTIONS = 'platform.clinic_subscriptions.view';

    public const MANAGE_CLINIC_SUBSCRIPTIONS = 'platform.clinic_subscriptions.manage';

    public const VIEW_PLAN_ENTITLEMENTS = 'platform.plan_entitlements.view';

    public const MANAGE_PLAN_ENTITLEMENTS = 'platform.plan_entitlements.manage';

    public const VIEW_SUBSCRIPTION_PLANS = 'platform.subscription_plans.view';

    public const EDIT_SUBSCRIPTION_PLANS = 'platform.subscription_plans.edit';

    public const CHANGE_SUBSCRIPTION_PLAN_STATUS = 'platform.subscription_plans.status';

    public const VIEW_CLINICS = 'platform.clinics.view';

    public const MANAGE_CLINIC_TRANSLATIONS = 'platform.clinics.translations.manage';

    public const VIEW_CLINIC_SETTINGS = 'platform.clinic_settings.view';

    public const MANAGE_CLINIC_SETTINGS = 'platform.clinic_settings.manage';

    public const VIEW_CLINIC_LEGAL_ENTITIES = 'platform.clinic_legal_entities.view';

    public const MANAGE_CLINIC_LEGAL_ENTITIES = 'platform.clinic_legal_entities.manage';

    public const VIEW_LEGAL_ENTITY_TAX_REGISTRATIONS = 'platform.legal_entity_tax_registrations.view';

    public const MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS = 'platform.legal_entity_tax_registrations.manage';

    public const VIEW_CLINIC_ADDRESSES = 'platform.clinic_addresses.view';

    public const MANAGE_CLINIC_ADDRESSES = 'platform.clinic_addresses.manage';

    public const VIEW_CLINIC_CONTACTS = 'platform.clinic_contacts.view';

    public const MANAGE_CLINIC_CONTACTS = 'platform.clinic_contacts.manage';

    public const VIEW_CLINIC_LICENSES = 'platform.clinic_licenses.view';

    public const MANAGE_CLINIC_LICENSES = 'platform.clinic_licenses.manage';

    public const VERIFY_CLINIC_LICENSES = 'platform.clinic_licenses.verify';

    public const EXPORT_COUNTRIES = 'platform.countries.export';
    public const VIEW_TOOTH_SURFACES = 'platform.tooth_surfaces.view';
    public const CREATE_TOOTH_SURFACES = 'platform.tooth_surfaces.create';
    public const UPDATE_TOOTH_SURFACES = 'platform.tooth_surfaces.update';
    public const MANAGE_SURFACE_TRANSLATIONS = 'platform.tooth_surfaces.translations.manage';
    public const MANAGE_TEETH = 'platform.teeth.manage';
    public const CREATE_TOOTH_MAPPINGS = 'platform.tooth_number_mappings.create';

    public const VIEW_TEETH = 'platform.teeth.view';

    public const MANAGE_TOOTH_TRANSLATIONS = 'platform.teeth.translations.manage';

    public const VIEW_TOOTH_NUMBERING = 'platform.tooth_numbering.view';

    public const MANAGE_TOOTH_NUMBERING = 'platform.tooth_numbering.manage';

    public const MANAGE_TOOTH_NUMBERING_TRANSLATIONS = 'platform.tooth_numbering.translations.manage';

    public const MANAGE_CLINICS = 'platform.clinics.manage';

    public const CREATE_CLINICS = 'platform.clinics.create';

    public const UPDATE_CLINICS = 'platform.clinics.update';

    public const MANAGE_TUTORIALS = 'platform.tutorials.manage';

    public const VIEW_TUTORIAL_STEP_TRANSLATIONS = 'platform.tutorial_step_translations.view';

    public const CREATE_TUTORIAL_STEP_TRANSLATIONS = 'platform.tutorial_step_translations.create';

    public const UPDATE_TUTORIAL_STEP_TRANSLATIONS = 'platform.tutorial_step_translations.update';

    public const VIEW_TUTORIAL_STEPS = 'platform.tutorial_steps.view';

    public const CREATE_TUTORIAL_STEPS = 'platform.tutorial_steps.create';

    public const UPDATE_TUTORIAL_STEPS = 'platform.tutorial_steps.update';

    public const ARCHIVE_TUTORIAL_STEPS = 'platform.tutorial_steps.archive';

    public const RESTORE_TUTORIAL_STEPS = 'platform.tutorial_steps.restore';

    public const VIEW_TUTORIAL_PROGRESS = 'platform.tutorial_progress.view';

    public const CREATE_TUTORIAL_PROGRESS = 'platform.tutorial_progress.create';

    public const UPDATE_TUTORIAL_PROGRESS = 'platform.tutorial_progress.update';

    public const ARCHIVE_TUTORIAL_PROGRESS = 'platform.tutorial_progress.archive';

    public const RESTORE_TUTORIAL_PROGRESS = 'platform.tutorial_progress.restore';

    public const VIEW_BRANCH_ADDRESSES = 'platform.branch_addresses.view';

    public const MANAGE_BRANCH_ADDRESSES = 'platform.branch_addresses.manage';

    public const VIEW_BRANCH_ADDRESSES_SCOPED = 'clinic.branch_addresses.view';

    public const MANAGE_BRANCH_ADDRESSES_SCOPED = 'clinic.branch_addresses.manage';

    public const VIEW_BRANCH_LICENSES_SCOPED = 'clinic.branch_licenses.view';

    public const MANAGE_BRANCH_LICENSES_SCOPED = 'clinic.branch_licenses.manage';

    public const VERIFY_BRANCH_LICENSES_SCOPED = 'clinic.branch_licenses.verify';

    public const VIEW_BRANCH_CONTACTS = 'platform.branch_contacts.view';

    public const MANAGE_BRANCH_CONTACTS = 'platform.branch_contacts.manage';

    public const VIEW_BRANCH_WORKING_HOURS = 'platform.branch_working_hours.view';

    public const MANAGE_BRANCH_WORKING_HOURS = 'platform.branch_working_hours.manage';

    public const VIEW_EMPLOYEE_SALARY_STRUCTURES = 'clinic.employee_salary_structures.view';

    public const VIEW_SENSITIVE_EMPLOYEE_SALARY_STRUCTURES = 'clinic.employee_salary_structures.view_sensitive';

    public const CREATE_EMPLOYEE_SALARY_STRUCTURES = 'clinic.employee_salary_structures.create';

    public const UPDATE_EMPLOYEE_SALARY_STRUCTURES = 'clinic.employee_salary_structures.update';

    public const APPROVE_EMPLOYEE_SALARY_STRUCTURES = 'clinic.employee_salary_structures.approve';

    public const DELETE_EMPLOYEE_SALARY_STRUCTURES = 'clinic.employee_salary_structures.delete';

    public const RESTORE_EMPLOYEE_SALARY_STRUCTURES = 'clinic.employee_salary_structures.restore';

    public const VIEW_EXPENSE_CATEGORIES = 'clinic.expense_categories.view';

    public const CREATE_EXPENSE_CATEGORIES = 'clinic.expense_categories.create';

    public const UPDATE_EXPENSE_CATEGORIES = 'clinic.expense_categories.update';

    public const VIEW_INVENTORY_CATEGORIES = 'clinic.inventory_categories.view';

    public const CREATE_INVENTORY_CATEGORIES = 'clinic.inventory_categories.create';

    public const UPDATE_INVENTORY_CATEGORIES = 'clinic.inventory_categories.update';

    /** Table 123 inventory items. */
    public const VIEW_INVENTORY_LOTS = 'clinic.inventory_lots.view';

    public const CREATE_INVENTORY_LOTS = 'clinic.inventory_lots.create';

    public const UPDATE_INVENTORY_LOTS = 'clinic.inventory_lots.update';

    public const ARCHIVE_INVENTORY_LOTS = 'clinic.inventory_lots.archive';

    public const RESTORE_INVENTORY_LOTS = 'clinic.inventory_lots.restore';

    public const VIEW_INVENTORY_ITEMS = 'clinic.inventory_items.view';

    public const CREATE_INVENTORY_ITEMS = 'clinic.inventory_items.create';

    public const UPDATE_INVENTORY_ITEMS = 'clinic.inventory_items.update';

    public const VIEW_INVENTORY_ITEM_TRANSLATIONS = 'clinic.inventory_item_translations.view';

    public const CREATE_INVENTORY_ITEM_TRANSLATIONS = 'clinic.inventory_item_translations.create';

    public const UPDATE_INVENTORY_ITEM_TRANSLATIONS = 'clinic.inventory_item_translations.update';

    public const VIEW_INVENTORY_ITEM_UNITS = 'clinic.inventory_item_units.view';

    public const CREATE_INVENTORY_ITEM_UNITS = 'clinic.inventory_item_units.create';

    public const UPDATE_INVENTORY_ITEM_UNITS = 'clinic.inventory_item_units.update';

    public const VIEW_SUPPLIERS = 'clinic.suppliers.view';

    public const CREATE_SUPPLIERS = 'clinic.suppliers.create';

    public const UPDATE_SUPPLIERS = 'clinic.suppliers.update';

    public const VIEW_SUPPLIER_INVOICES = 'clinic.supplier_invoices.view';

    public const CREATE_SUPPLIER_INVOICES = 'clinic.supplier_invoices.create';

    public const UPDATE_SUPPLIER_INVOICES = 'clinic.supplier_invoices.update';

    public const APPROVE_SUPPLIER_INVOICES = 'clinic.supplier_invoices.approve';

    public const VOID_SUPPLIER_INVOICES = 'clinic.supplier_invoices.void';

    public const VIEW_SUPPLIER_INVOICE_ITEMS = 'clinic.supplier_invoice_items.view';

    public const CREATE_SUPPLIER_INVOICE_ITEMS = 'clinic.supplier_invoice_items.create';

    public const UPDATE_SUPPLIER_INVOICE_ITEMS = 'clinic.supplier_invoice_items.update';

    public const VIEW_SUPPLIER_PAYMENTS = 'clinic.supplier_payments.view';

    public const CREATE_SUPPLIER_PAYMENTS = 'clinic.supplier_payments.create';

    public const UPDATE_SUPPLIER_PAYMENTS = 'clinic.supplier_payments.update';

    public const POST_SUPPLIER_PAYMENTS = 'clinic.supplier_payments.post';

    public const REVERSE_SUPPLIER_PAYMENTS = 'clinic.supplier_payments.reverse';

    public const VIEW_DENTAL_LABORATORIES = 'clinic.dental_laboratories.view';

    public const CREATE_DENTAL_LABORATORIES = 'clinic.dental_laboratories.create';

    public const UPDATE_DENTAL_LABORATORIES = 'clinic.dental_laboratories.update';

    public const VIEW_LABORATORY_SERVICES = 'clinic.laboratory_service_catalog.view';

    public const CREATE_LABORATORY_SERVICES = 'clinic.laboratory_service_catalog.create';

    public const UPDATE_LABORATORY_SERVICES = 'clinic.laboratory_service_catalog.update';

    public const VIEW_LABORATORY_SERVICE_TRANSLATIONS = 'clinic.laboratory_service_translations.view';

    public const CREATE_LABORATORY_SERVICE_TRANSLATIONS = 'clinic.laboratory_service_translations.create';

    public const UPDATE_LABORATORY_SERVICE_TRANSLATIONS = 'clinic.laboratory_service_translations.update';

    public const VIEW_LABORATORY_CASES = 'clinic.laboratory_cases.view';

    public const CREATE_LABORATORY_CASES = 'clinic.laboratory_cases.create';

    public const UPDATE_LABORATORY_CASES = 'clinic.laboratory_cases.update';

    public const VIEW_LABORATORY_CASE_ITEMS = 'clinic.laboratory_case_items.view';

    public const CREATE_LABORATORY_CASE_ITEMS = 'clinic.laboratory_case_items.create';

    public const UPDATE_LABORATORY_CASE_ITEMS = 'clinic.laboratory_case_items.update';

    public const VIEW_LABORATORY_CASE_EVENTS = 'clinic.laboratory_case_events.view';

    public const VIEW_LABORATORY_CASE_TEETH = 'clinic.laboratory_case_teeth.view';

    public const CREATE_LABORATORY_CASE_TEETH = 'clinic.laboratory_case_teeth.create';

    public const UPDATE_LABORATORY_CASE_TEETH = 'clinic.laboratory_case_teeth.update';

    public const VIEW_LABORATORY_PAYMENTS = 'clinic.laboratory_payments.view';

    public const CREATE_LABORATORY_PAYMENTS = 'clinic.laboratory_payments.create';

    public const UPDATE_LABORATORY_PAYMENTS = 'clinic.laboratory_payments.update';

    public const POST_LABORATORY_PAYMENTS = 'clinic.laboratory_payments.post';

    public const REVERSE_LABORATORY_PAYMENTS = 'clinic.laboratory_payments.reverse';

    public const VIEW_LABORATORY_INVOICES = 'clinic.laboratory_invoices.view';

    public const CREATE_LABORATORY_INVOICES = 'clinic.laboratory_invoices.create';

    public const UPDATE_LABORATORY_INVOICES = 'clinic.laboratory_invoices.update';

    public const APPROVE_LABORATORY_INVOICES = 'clinic.laboratory_invoices.approve';

    public const VOID_LABORATORY_INVOICES = 'clinic.laboratory_invoices.void';

    public const VIEW_LABORATORY_INVOICE_ITEMS = 'clinic.laboratory_invoice_items.view';

    public const CREATE_LABORATORY_INVOICE_ITEMS = 'clinic.laboratory_invoice_items.create';

    public const UPDATE_LABORATORY_INVOICE_ITEMS = 'clinic.laboratory_invoice_items.update';

    public const VIEW_PURCHASE_ORDER_ITEMS = 'clinic.purchase_order_items.view';

    public const CREATE_PURCHASE_ORDER_ITEMS = 'clinic.purchase_order_items.create';

    public const UPDATE_PURCHASE_ORDER_ITEMS = 'clinic.purchase_order_items.update';

    public const ARCHIVE_PURCHASE_ORDER_ITEMS = 'clinic.purchase_order_items.archive';

    public const RESTORE_PURCHASE_ORDER_ITEMS = 'clinic.purchase_order_items.restore';

    public const VIEW_GOODS_RECEIPTS = 'clinic.goods_receipts.view';

    public const CREATE_GOODS_RECEIPTS = 'clinic.goods_receipts.create';

    public const UPDATE_GOODS_RECEIPTS = 'clinic.goods_receipts.update';

    public const POST_GOODS_RECEIPTS = 'clinic.goods_receipts.post';

    public const REVERSE_GOODS_RECEIPTS = 'clinic.goods_receipts.reverse';

    /** Table 159. Update also covers removing a line from a draft receipt. */
    public const VIEW_GOODS_RECEIPT_ITEMS = 'clinic.goods_receipt_items.view';

    public const CREATE_GOODS_RECEIPT_ITEMS = 'clinic.goods_receipt_items.create';

    public const UPDATE_GOODS_RECEIPT_ITEMS = 'clinic.goods_receipt_items.update';

    public const VIEW_STOCK_TRANSACTION_LINES = 'clinic.stock_transaction_lines.view';

    public const CREATE_STOCK_TRANSACTION_LINES = 'clinic.stock_transaction_lines.create';

    public const UPDATE_STOCK_TRANSACTION_LINES = 'clinic.stock_transaction_lines.update';

    public const VIEW_STOCK_TRANSACTIONS = 'clinic.stock_transactions.view';

    public const CREATE_STOCK_TRANSACTIONS = 'clinic.stock_transactions.create';

    public const UPDATE_STOCK_TRANSACTIONS = 'clinic.stock_transactions.update';

    public const POST_STOCK_TRANSACTIONS = 'clinic.stock_transactions.post';

    public const REVERSE_STOCK_TRANSACTIONS = 'clinic.stock_transactions.reverse';

    public const VIEW_PURCHASE_ORDERS = 'clinic.purchase_orders.view';

    public const CREATE_PURCHASE_ORDERS = 'clinic.purchase_orders.create';

    public const UPDATE_PURCHASE_ORDERS = 'clinic.purchase_orders.update';

    public const APPROVE_PURCHASE_ORDERS = 'clinic.purchase_orders.approve';

    public const CANCEL_PURCHASE_ORDERS = 'clinic.purchase_orders.cancel';

    public const ARCHIVE_PURCHASE_ORDERS = 'clinic.purchase_orders.archive';

    public const RESTORE_PURCHASE_ORDERS = 'clinic.purchase_orders.restore';

    /** Table 125 stock locations, branch scoped. */
    public const VIEW_STOCK_LOCATIONS = 'clinic.stock_locations.view';

    public const CREATE_STOCK_LOCATIONS = 'clinic.stock_locations.create';

    public const UPDATE_STOCK_LOCATIONS = 'clinic.stock_locations.update';

    /** Table 160 stock transfers, branch scoped. */
    public const VIEW_STOCK_TRANSFERS = 'clinic.stock_transfers.view';

    public const CREATE_STOCK_TRANSFERS = 'clinic.stock_transfers.create';

    public const UPDATE_STOCK_TRANSFERS = 'clinic.stock_transfers.update';

    public const APPROVE_STOCK_TRANSFERS = 'clinic.stock_transfers.approve';

    public const CANCEL_STOCK_TRANSFERS = 'clinic.stock_transfers.cancel';

    public const VIEW_INVENTORY_REORDER_POLICIES = 'clinic.inventory_reorder_policies.view';

    public const CREATE_INVENTORY_REORDER_POLICIES = 'clinic.inventory_reorder_policies.create';

    public const UPDATE_INVENTORY_REORDER_POLICIES = 'clinic.inventory_reorder_policies.update';

    public const VIEW_ACCOUNTING_PERIODS = 'clinic.accounting_periods.view';

    public const CREATE_ACCOUNTING_PERIODS = 'clinic.accounting_periods.create';

    public const UPDATE_ACCOUNTING_PERIODS = 'clinic.accounting_periods.update';

    public const VIEW_PAYROLL_PERIODS = 'clinic.payroll_periods.view';

    public const CREATE_PAYROLL_PERIODS = 'clinic.payroll_periods.create';

    public const UPDATE_PAYROLL_PERIODS = 'clinic.payroll_periods.update';

    public const VIEW_PAYROLLS = 'clinic.payrolls.view';

    public const VIEW_SENSITIVE_PAYROLLS = 'clinic.payrolls.view_sensitive';

    public const CREATE_PAYROLLS = 'clinic.payrolls.create';

    public const UPDATE_PAYROLLS = 'clinic.payrolls.update';

    public const APPROVE_PAYROLLS = 'clinic.payrolls.approve';

    public const PAY_PAYROLLS = 'clinic.payrolls.pay';

    public const REVERSE_PAYROLLS = 'clinic.payrolls.reverse';

    public const VIEW_PAYROLL_ITEMS = 'clinic.payroll_items.view';

    public const CREATE_PAYROLL_ITEMS = 'clinic.payroll_items.create';

    public const UPDATE_PAYROLL_ITEMS = 'clinic.payroll_items.update';

    public const VIEW_PAYROLL_PAYMENTS = 'clinic.payroll_payments.view';

    public const CREATE_PAYROLL_PAYMENTS = 'clinic.payroll_payments.create';

    public const UPDATE_PAYROLL_PAYMENTS = 'clinic.payroll_payments.update';

    public const POST_PAYROLL_PAYMENTS = 'clinic.payroll_payments.post';

    public const REVERSE_PAYROLL_PAYMENTS = 'clinic.payroll_payments.reverse';

    public const VIEW_EXPENSE_PAYMENTS = 'clinic.expense_payments.view';

    public const CREATE_EXPENSE_PAYMENTS = 'clinic.expense_payments.create';

    public const UPDATE_EXPENSE_PAYMENTS = 'clinic.expense_payments.update';

    public const POST_EXPENSE_PAYMENTS = 'clinic.expense_payments.post';

    public const REVERSE_EXPENSE_PAYMENTS = 'clinic.expense_payments.reverse';

    public const VIEW_EXPENSE_BRANCH_ALLOCATIONS = 'clinic.expense_branch_allocations.view';

    public const CREATE_EXPENSE_BRANCH_ALLOCATIONS = 'clinic.expense_branch_allocations.create';

    public const UPDATE_EXPENSE_BRANCH_ALLOCATIONS = 'clinic.expense_branch_allocations.update';

    public const VIEW_EXPENSE_DOCUMENTS = 'clinic.expense_documents.view';

    public const CREATE_EXPENSE_DOCUMENTS = 'clinic.expense_documents.create';

    public const UPDATE_EXPENSE_DOCUMENTS = 'clinic.expense_documents.update';

    public const VIEW_EXPENSES = 'clinic.expenses.view';

    public const CREATE_EXPENSES = 'clinic.expenses.create';

    public const UPDATE_EXPENSES = 'clinic.expenses.update';

    public const APPROVE_EXPENSES = 'clinic.expenses.approve';

    public const VOID_EXPENSES = 'clinic.expenses.void';

    public const VIEW_RECURRING_EXPENSES = 'clinic.recurring_expenses.view';

    public const CREATE_RECURRING_EXPENSES = 'clinic.recurring_expenses.create';

    public const UPDATE_RECURRING_EXPENSES = 'clinic.recurring_expenses.update';

    public const VIEW_PAYROLL_BRANCH_ALLOCATIONS = 'clinic.payroll_branch_allocations.view';

    public const CREATE_PAYROLL_BRANCH_ALLOCATIONS = 'clinic.payroll_branch_allocations.create';

    public const UPDATE_PAYROLL_BRANCH_ALLOCATIONS = 'clinic.payroll_branch_allocations.update';

    public const VIEW_JOURNAL_ENTRIES = 'clinic.journal_entries.view';

    public const CREATE_JOURNAL_ENTRIES = 'clinic.journal_entries.create';

    public const UPDATE_JOURNAL_ENTRIES = 'clinic.journal_entries.update';

    public const POST_JOURNAL_ENTRIES = 'clinic.journal_entries.post';

    public const REVERSE_JOURNAL_ENTRIES = 'clinic.journal_entries.reverse';

    public const VIEW_JOURNAL_ENTRY_LINES = 'clinic.journal_entry_lines.view';

    public const CREATE_JOURNAL_ENTRY_LINES = 'clinic.journal_entry_lines.create';

    public const UPDATE_JOURNAL_ENTRY_LINES = 'clinic.journal_entry_lines.update';

    public const VIEW_FINANCIAL_TRANSFERS = 'clinic.financial_transfers.view';

    public const CREATE_FINANCIAL_TRANSFERS = 'clinic.financial_transfers.create';

    public const UPDATE_FINANCIAL_TRANSFERS = 'clinic.financial_transfers.update';

    public const POST_FINANCIAL_TRANSFERS = 'clinic.financial_transfers.post';

    public const REVERSE_FINANCIAL_TRANSFERS = 'clinic.financial_transfers.reverse';

    public const VIEW_NOTIFICATION_DELIVERIES = 'clinic.notification_deliveries.view';

    public const CREATE_NOTIFICATION_DELIVERIES = 'clinic.notification_deliveries.create';

    public const UPDATE_NOTIFICATION_DELIVERIES = 'clinic.notification_deliveries.update';

    public const VIEW_NOTIFICATION_TEMPLATES = 'clinic.notification_templates.view';

    public const CREATE_NOTIFICATION_TEMPLATES = 'clinic.notification_templates.create';

    public const UPDATE_NOTIFICATION_TEMPLATES = 'clinic.notification_templates.update';

    public const ARCHIVE_NOTIFICATION_TEMPLATES = 'clinic.notification_templates.archive';

    public const RESTORE_NOTIFICATION_TEMPLATES = 'clinic.notification_templates.restore';

    public const VIEW_DOCUMENT_TEMPLATES = 'clinic.document_templates.view';

    public const CREATE_DOCUMENT_TEMPLATES = 'clinic.document_templates.create';

    public const UPDATE_DOCUMENT_TEMPLATES = 'clinic.document_templates.update';

    public const VIEW_DOCTOR_COMPENSATION_CONTRACTS = 'clinic.doctor_compensation_contracts.view';

    public const CREATE_DOCTOR_COMPENSATION_CONTRACTS = 'clinic.doctor_compensation_contracts.create';

    public const UPDATE_DOCTOR_COMPENSATION_CONTRACTS = 'clinic.doctor_compensation_contracts.update';

    public const VIEW_BRANCH_SERVICE_PRICES = 'clinic.branch_service_prices.view';

    public const CREATE_BRANCH_SERVICE_PRICES = 'clinic.branch_service_prices.create';

    public const UPDATE_BRANCH_SERVICE_PRICES = 'clinic.branch_service_prices.update';

    public const VIEW_CHART_OF_ACCOUNTS = 'clinic.chart_of_accounts.view';

    public const CREATE_CHART_OF_ACCOUNTS = 'clinic.chart_of_accounts.create';

    public const UPDATE_CHART_OF_ACCOUNTS = 'clinic.chart_of_accounts.update';

    public const VIEW_CLINIC_UI_TRANSLATIONS_SCOPED = 'clinic.ui_translations.view';

    public const CREATE_CLINIC_UI_TRANSLATIONS_SCOPED = 'clinic.ui_translations.create';

    public const UPDATE_CLINIC_UI_TRANSLATIONS_SCOPED = 'clinic.ui_translations.update';

    public const REVIEW_CLINIC_UI_TRANSLATIONS_SCOPED = 'clinic.ui_translations.review';

    public const DELETE_CLINIC_UI_TRANSLATIONS_SCOPED = 'clinic.ui_translations.delete';

    public const RESTORE_CLINIC_UI_TRANSLATIONS_SCOPED = 'clinic.ui_translations.restore';

    public const VIEW_CLINIC_UI_TRANSLATIONS = 'platform.clinic_ui_translations.view';

    public const EDIT_CLINIC_UI_TRANSLATIONS = 'platform.clinic_ui_translations.edit';

    public const REVIEW_CLINIC_UI_TRANSLATIONS = 'platform.clinic_ui_translations.review';

    public const VIEW_BRANCH_SUPPORTED_LOCALES = 'platform.branch_supported_locales.view';

    public const MANAGE_BRANCH_SUPPORTED_LOCALES = 'platform.branch_supported_locales.manage';

    public const VIEW_CLINIC_SUPPORTED_LOCALES = 'platform.clinic_supported_locales.view';

    public const MANAGE_CLINIC_SUPPORTED_LOCALES = 'platform.clinic_supported_locales.manage';

    public const VIEW_BRANCH_SETTINGS = 'platform.branch_settings.view';

    public const MANAGE_BRANCH_SETTINGS = 'platform.branch_settings.manage';

    public const VIEW_BRANCH_TRANSLATIONS = 'platform.branch_translations.view';

    public const MANAGE_BRANCH_TRANSLATIONS = 'platform.branch_translations.manage';

    public const VIEW_BRANCH_MEMBERSHIPS = 'platform.user_branch_memberships.view';

    public const MANAGE_BRANCH_MEMBERSHIPS = 'platform.user_branch_memberships.manage';

    public const VIEW_BRANCH_ROLES = 'platform.user_branch_roles.view';

    public const MANAGE_BRANCH_ROLES = 'platform.user_branch_roles.manage';

    public const VIEW_CROSS_BORDER_APPROVALS = 'platform.cross_border_approvals.view';

    public const SUBMIT_CROSS_BORDER_APPROVALS = 'platform.cross_border_approvals.submit';

    public const DECIDE_CROSS_BORDER_APPROVALS = 'platform.cross_border_approvals.decide';

    public const VIEW_SUBSCRIPTION_PLAN_PRICES = 'platform.subscription_plan_prices.view';

    public const MANAGE_SUBSCRIPTION_PLAN_PRICES = 'platform.subscription_plan_prices.manage';

    public const VIEW_SUBSCRIPTION_EVENTS = 'platform.subscription_events.view';

    public const VIEW_SUBSCRIPTION_PLAN_TRANSLATIONS = 'platform.subscription_plan_translations.view';

    public const MANAGE_SUBSCRIPTION_PLAN_TRANSLATIONS = 'platform.subscription_plan_translations.manage';

    public const VIEW_POSITIONS = 'platform.positions.view';

    public const MANAGE_POSITIONS = 'platform.positions.manage';

    public const VIEW_SERVICE_CATEGORIES = 'platform.service_categories.view';

    public const VIEW_MEDICAL_CONDITIONS = 'platform.medical_conditions.view';

    public const CREATE_MEDICAL_CONDITIONS = 'platform.medical_conditions.create';

    public const UPDATE_MEDICAL_CONDITIONS = 'platform.medical_conditions.update';

    public const DELETE_MEDICAL_CONDITIONS = 'platform.medical_conditions.delete';

    public const RESTORE_MEDICAL_CONDITIONS = 'platform.medical_conditions.restore';

    public const VIEW_BRANCH_MEDICAL_CONDITIONS = 'clinic.medical_conditions.view';

    public const VIEW_MEDICAL_CONDITION_TRANSLATIONS = 'platform.medical_condition_translations.view';

    public const CREATE_MEDICAL_CONDITION_TRANSLATIONS = 'platform.medical_condition_translations.create';

    public const UPDATE_MEDICAL_CONDITION_TRANSLATIONS = 'platform.medical_condition_translations.update';

    public const VIEW_GENDERS = 'platform.genders.view';

    public const MANAGE_GENDERS = 'platform.genders.manage';

    public const VIEW_BRANCH_GENDERS = 'clinic.genders.view';

    public const VIEW_CLINIC_DASHBOARD = 'clinic.dashboard.view';

    public const VIEW_CLINIC_BRANCH_DASHBOARD = 'clinic.branch.dashboard.view';

    public const VIEW_CLINIC_USERS_SCOPED = 'clinic.users.view';

    public const CREATE_CLINIC_USERS_SCOPED = 'clinic.users.create';

    public const UPDATE_CLINIC_USERS_SCOPED = 'clinic.users.update';

    public const UPDATE_CLINIC_USER_STATUS_SCOPED = 'clinic.users.status';

    public const VIEW_CLINIC_BRANCHES_SCOPED = 'clinic.branches.view';

    public const VIEW_CLINIC_MEMBERSHIPS_SCOPED = 'clinic.memberships.view';

    public const MANAGE_CLINIC_MEMBERSHIPS_SCOPED = 'clinic.memberships.manage';

    public const MANAGE_CLINIC_MEMBERSHIP_ROLES_SCOPED = 'clinic.memberships.roles.manage';

    public const VIEW_CLINIC_SETTINGS_SCOPED = 'clinic.settings.view';

    public const UPDATE_CLINIC_SETTINGS_SCOPED = 'clinic.settings.update';

    public const VIEW_TAX_REGISTRATIONS_SCOPED = 'clinic.legal_entity_tax_registrations.view';

    public const CREATE_TAX_REGISTRATIONS_SCOPED = 'clinic.legal_entity_tax_registrations.create';

    public const UPDATE_TAX_REGISTRATIONS_SCOPED = 'clinic.legal_entity_tax_registrations.update';

    public const VIEW_PATIENTS = 'clinic.patients.view';

    public const VIEW_SENSITIVE_PATIENT_DATA = 'clinic.patients.view_sensitive';

    public const CREATE_PATIENTS = 'clinic.patients.create';

    public const UPDATE_PATIENTS = 'clinic.patients.update';

    public const REVIEW_PATIENT_DUPLICATES = 'clinic.patient_duplicate_reviews.manage';

    public const VIEW_PATIENT_DUPLICATE_REVIEWS = 'clinic.patient_duplicate_reviews.view';

    public const CREATE_PATIENT_DUPLICATE_REVIEWS = 'clinic.patient_duplicate_reviews.create';

    public const UPDATE_PATIENT_DUPLICATE_REVIEWS = 'clinic.patient_duplicate_reviews.update';

    public const VIEW_PATIENT_ADDRESSES = 'clinic.patient_addresses.view';

    public const MANAGE_PATIENT_ADDRESSES = 'clinic.patient_addresses.manage';

    public const VIEW_PATIENT_DOCUMENTS = 'clinic.patient_identity_documents.view';

    public const MANAGE_PATIENT_DOCUMENTS = 'clinic.patient_identity_documents.manage';

    public const CREATE_PATIENT_DOCUMENTS = 'clinic.patient_identity_documents.create';

    public const UPDATE_PATIENT_DOCUMENTS = 'clinic.patient_identity_documents.update';

    public const VIEW_CLINICAL_PATIENT_DOCUMENTS = 'clinic.patient_documents.view';

    public const CREATE_CLINICAL_PATIENT_DOCUMENTS = 'clinic.patient_documents.create';

    public const UPDATE_CLINICAL_PATIENT_DOCUMENTS = 'clinic.patient_documents.update';

    public const DOWNLOAD_CLINICAL_PATIENT_DOCUMENTS = 'clinic.patient_documents.download';

    public const DOWNLOAD_HISTORICAL_CLINICAL_PATIENT_DOCUMENTS = 'clinic.patient_documents.download_historical';

    public const VIEW_PATIENT_DOCUMENT_TEETH = 'clinic.patient_document_teeth.view';

    public const CREATE_PATIENT_DOCUMENT_TEETH = 'clinic.patient_document_teeth.create';

    public const UPDATE_PATIENT_DOCUMENT_TEETH = 'clinic.patient_document_teeth.update';

    public const VERIFY_PATIENT_CONTACT = 'clinic.patient_communication_methods.verify';

    public const VIEW_PATIENT_ALLERGIES = 'clinic.patient_allergies.view';

    public const CREATE_PATIENT_ALLERGIES = 'clinic.patient_allergies.create';

    public const UPDATE_PATIENT_ALLERGIES = 'clinic.patient_allergies.update';

    public const VIEW_CONSENT_TEMPLATES = 'clinic.consent_templates.view';

    public const CREATE_CONSENT_TEMPLATES = 'clinic.consent_templates.create';

    public const UPDATE_CONSENT_TEMPLATES = 'clinic.consent_templates.update';

    public const ARCHIVE_CONSENT_TEMPLATES = 'clinic.consent_templates.archive';

    public const RESTORE_CONSENT_TEMPLATES = 'clinic.consent_templates.restore';

    public const VIEW_CONSENT_TEMPLATE_VERSIONS = 'clinic.consent_template_versions.view';

    public const CREATE_CONSENT_TEMPLATE_VERSIONS = 'clinic.consent_template_versions.create';

    public const UPDATE_CONSENT_TEMPLATE_VERSIONS = 'clinic.consent_template_versions.update';

    public const VIEW_PATIENT_REVIEWS = 'portal.patient_reviews.view';

    public const CREATE_PATIENT_REVIEWS = 'portal.patient_reviews.create';

    public const UPDATE_PATIENT_REVIEWS = 'portal.patient_reviews.update';

    public const DELETE_PATIENT_REVIEWS = 'portal.patient_reviews.delete';

    public const RESTORE_PATIENT_REVIEWS = 'portal.patient_reviews.restore';

    public const MODERATE_PATIENT_REVIEWS = 'clinic.patient_reviews.moderate';

    public const VIEW_PATIENT_CONSENTS = 'portal.patient_consents.view';

    public const CREATE_PATIENT_CONSENTS = 'portal.patient_consents.create';

    public const UPDATE_PATIENT_CONSENTS = 'portal.patient_consents.update';

    public const VOID_PATIENT_CONSENTS = 'portal.patient_consents.void';

    public const VIEW_CLINIC_ROOMS = 'clinic.clinic_rooms.view';

    public const VIEW_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.view';

    public const CREATE_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.create';

    public const UPDATE_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.update';

    public const ARCHIVE_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.archive';

    public const RESTORE_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.restore';

    public const CREATE_CLINIC_ROOMS = 'clinic.clinic_rooms.create';

    public const UPDATE_CLINIC_ROOMS = 'clinic.clinic_rooms.update';

    public const ARCHIVE_CLINIC_ROOMS = 'clinic.clinic_rooms.archive';

    public const RESTORE_CLINIC_ROOMS = 'clinic.clinic_rooms.restore';

    public const VIEW_DENTIST_SCHEDULES = 'clinic.dentist_schedules.view';

    public const CREATE_DENTIST_SCHEDULES = 'clinic.dentist_schedules.create';

    public const UPDATE_DENTIST_SCHEDULES = 'clinic.dentist_schedules.update';

    public const ARCHIVE_DENTIST_SCHEDULES = 'clinic.dentist_schedules.archive';

    public const RESTORE_DENTIST_SCHEDULES = 'clinic.dentist_schedules.restore';

    public const VIEW_FINDING_CODES = 'platform.finding_codes.view';

    public const CREATE_FINDING_CODES = 'platform.finding_codes.create';

    public const UPDATE_FINDING_CODES = 'platform.finding_codes.update';

    public const DELETE_FINDING_CODES = 'platform.finding_codes.delete';

    public const RESTORE_FINDING_CODES = 'platform.finding_codes.restore';

    public const VIEW_BRANCH_FINDING_CODES = 'clinic.finding_codes.view';

    public const VIEW_DIAGNOSIS_CODES = 'platform.diagnosis_codes.view';

    public const CREATE_DIAGNOSIS_CODES = 'platform.diagnosis_codes.create';

    public const UPDATE_DIAGNOSIS_CODES = 'platform.diagnosis_codes.update';

    public const DELETE_DIAGNOSIS_CODES = 'platform.diagnosis_codes.delete';

    public const RESTORE_DIAGNOSIS_CODES = 'platform.diagnosis_codes.restore';

    public const VIEW_BRANCH_DIAGNOSIS_CODES = 'clinic.diagnosis_codes.view';

    public const VIEW_TOOTH_STATUS_CODES = 'platform.tooth_status_codes.view';

    public const CREATE_TOOTH_STATUS_CODES = 'platform.tooth_status_codes.create';

    public const UPDATE_TOOTH_STATUS_CODES = 'platform.tooth_status_codes.update';

    public const DELETE_TOOTH_STATUS_CODES = 'platform.tooth_status_codes.delete';

    public const RESTORE_TOOTH_STATUS_CODES = 'platform.tooth_status_codes.restore';

    public const VIEW_BRANCH_TOOTH_STATUS_CODES = 'clinic.tooth_status_codes.view';

    public const VIEW_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.view';

    public const CREATE_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.create';

    public const UPDATE_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.update';

    public const ARCHIVE_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.archive';

    public const RESTORE_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.restore';

    public const VIEW_PRESCRIPTION_ITEMS = 'clinic.prescription_items.view';

    public const CREATE_PRESCRIPTION_ITEMS = 'clinic.prescription_items.create';

    public const UPDATE_PRESCRIPTION_ITEMS = 'clinic.prescription_items.update';

    public const VIEW_PRESCRIPTION_SAFETY_REVIEWS = 'clinic.prescription_safety_reviews.view';

    public const CREATE_PRESCRIPTION_SAFETY_REVIEWS = 'clinic.prescription_safety_reviews.create';

    public const UPDATE_PRESCRIPTION_SAFETY_REVIEWS = 'clinic.prescription_safety_reviews.update';

    public const OVERRIDE_PRESCRIPTION_SAFETY_REVIEWS = 'clinic.prescription_safety_reviews.override';

    public const VIEW_PRESCRIPTIONS = 'clinic.prescriptions.view';

    public const CREATE_PRESCRIPTIONS = 'clinic.prescriptions.create';

    public const UPDATE_PRESCRIPTIONS = 'clinic.prescriptions.update';

    public const SIGN_PRESCRIPTIONS = 'clinic.prescriptions.sign';

    public const CANCEL_PRESCRIPTIONS = 'clinic.prescriptions.cancel';

    public const PRINT_PRESCRIPTIONS = 'clinic.prescriptions.print';

    public const VIEW_PATIENT_TOOTH_EVENTS = 'clinic.patient_tooth_events.view';

    public const CREATE_PATIENT_TOOTH_EVENTS = 'clinic.patient_tooth_events.create';

    public const VIEW_EXAMINATIONS = 'clinic.examinations.view';

    public const CREATE_EXAMINATIONS = 'clinic.examinations.create';

    public const UPDATE_EXAMINATIONS = 'clinic.examinations.update';

    public const SIGN_EXAMINATIONS = 'clinic.examinations.sign';

    public const AMEND_EXAMINATIONS = 'clinic.examinations.amend';

    public const VIEW_DENTAL_FINDINGS = 'clinic.dental_findings.view';

    public const CREATE_DENTAL_FINDINGS = 'clinic.dental_findings.create';

    public const UPDATE_DENTAL_FINDINGS = 'clinic.dental_findings.update';

    public const WITHDRAW_DENTAL_FINDINGS = 'clinic.dental_findings.withdraw';

    public const VIEW_DIAGNOSES = 'clinic.diagnoses.view';

    public const CREATE_DIAGNOSES = 'clinic.diagnoses.create';

    public const CONFIRM_DIAGNOSES = 'clinic.diagnoses.confirm';

    public const RESOLVE_DIAGNOSES = 'clinic.diagnoses.resolve';

    public const VOID_DIAGNOSES = 'clinic.diagnoses.void';

    public const VIEW_TREATMENT_PLANS = 'clinic.treatment_plans.view';

    public const CREATE_TREATMENT_PLANS = 'clinic.treatment_plans.create';

    public const UPDATE_TREATMENT_PLANS = 'clinic.treatment_plans.update';

    public const PROPOSE_TREATMENT_PLANS = 'clinic.treatment_plans.propose';

    public const ACCEPT_TREATMENT_PLANS = 'clinic.treatment_plans.accept';

    public const REJECT_TREATMENT_PLANS = 'clinic.treatment_plans.reject';

    public const PROGRESS_TREATMENT_PLANS = 'clinic.treatment_plans.progress';

    public const CANCEL_TREATMENT_PLANS = 'clinic.treatment_plans.cancel';

    public const REVISE_TREATMENT_PLANS = 'clinic.treatment_plans.revise';

    public const VIEW_TREATMENT_PLAN_ITEMS = 'clinic.treatment_plan_items.view';

    public const CREATE_TREATMENT_PLAN_ITEMS = 'clinic.treatment_plan_items.create';

    public const UPDATE_TREATMENT_PLAN_ITEMS = 'clinic.treatment_plan_items.update';

    public const PROGRESS_TREATMENT_PLAN_ITEMS = 'clinic.treatment_plan_items.progress';

    public const CANCEL_TREATMENT_PLAN_ITEMS = 'clinic.treatment_plan_items.cancel';

    public const VIEW_TREATMENT_PLAN_ITEM_TEETH = 'clinic.treatment_plan_item_teeth.view';

    public const CREATE_TREATMENT_PLAN_ITEM_TEETH = 'clinic.treatment_plan_item_teeth.create';

    public const UPDATE_TREATMENT_PLAN_ITEM_TEETH = 'clinic.treatment_plan_item_teeth.update';

    public const VIEW_TREATMENT_MATERIAL_USAGES = 'clinic.treatment_material_usages.view';

    public const CREATE_TREATMENT_MATERIAL_USAGES = 'clinic.treatment_material_usages.create';

    public const UPDATE_TREATMENT_MATERIAL_USAGES = 'clinic.treatment_material_usages.update';

    public const POST_TREATMENT_MATERIAL_USAGES = 'clinic.treatment_material_usages.post';

    public const REVERSE_TREATMENT_MATERIAL_USAGES = 'clinic.treatment_material_usages.reverse';

    public const VIEW_TREATMENT_SESSIONS = 'clinic.treatment_sessions.view';

    public const CREATE_TREATMENT_SESSIONS = 'clinic.treatment_sessions.create';

    public const UPDATE_TREATMENT_SESSIONS = 'clinic.treatment_sessions.update';

    public const PROGRESS_TREATMENT_SESSIONS = 'clinic.treatment_sessions.progress';

    public const SIGN_TREATMENT_SESSIONS = 'clinic.treatment_sessions.sign';

    public const CANCEL_TREATMENT_SESSIONS = 'clinic.treatment_sessions.cancel';

    public const VIEW_SESSION_PROCEDURES = 'clinic.session_procedures.view';

    public const CREATE_SESSION_PROCEDURES = 'clinic.session_procedures.create';

    public const UPDATE_SESSION_PROCEDURES = 'clinic.session_procedures.update';

    public const PERFORM_SESSION_PROCEDURES = 'clinic.session_procedures.perform';

    public const SIGN_SESSION_PROCEDURES = 'clinic.session_procedures.sign';

    public const VOID_SESSION_PROCEDURES = 'clinic.session_procedures.void';

    public const VIEW_ADMINISTRATIVE_AREA_TRANSLATIONS = 'platform.administrative_area_translations.view';

    public const CREATE_ADMINISTRATIVE_AREA_TRANSLATIONS = 'platform.administrative_area_translations.create';

    public const UPDATE_ADMINISTRATIVE_AREA_TRANSLATIONS = 'platform.administrative_area_translations.update';

    public const VIEW_ADMINISTRATIVE_AREAS = 'platform.administrative_areas.view';

    public const CREATE_ADMINISTRATIVE_AREAS = 'platform.administrative_areas.create';

    public const UPDATE_ADMINISTRATIVE_AREAS = 'platform.administrative_areas.update';

    public const ARCHIVE_ADMINISTRATIVE_AREAS = 'platform.administrative_areas.archive';

    public const RESTORE_ADMINISTRATIVE_AREAS = 'platform.administrative_areas.restore';

    public const EXPORT_ADMINISTRATIVE_AREAS = 'platform.administrative_areas.export';

    public const VIEW_COUNTRY_LOCALES = 'platform.country_locales.view';

    public const CREATE_COUNTRY_LOCALES = 'platform.country_locales.create';

    public const UPDATE_COUNTRY_LOCALES = 'platform.country_locales.update';

    public const VIEW_IDENTITY_DOCUMENT_TYPES = 'platform.identity_document_types.view';

    public const CREATE_IDENTITY_DOCUMENT_TYPES = 'platform.identity_document_types.create';

    public const UPDATE_IDENTITY_DOCUMENT_TYPES = 'platform.identity_document_types.update';

    public const VIEW_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS = 'platform.identity_document_type_translations.view';

    public const CREATE_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS = 'platform.identity_document_type_translations.create';

    public const UPDATE_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS = 'platform.identity_document_type_translations.update';

    public const VIEW_PUBLIC_HOLIDAYS = 'platform.public_holidays.view';

    public const CREATE_PUBLIC_HOLIDAYS = 'platform.public_holidays.create';

    public const UPDATE_PUBLIC_HOLIDAYS = 'platform.public_holidays.update';

    public const CONFIRM_PUBLIC_HOLIDAYS = 'platform.public_holidays.confirm';

    public const CANCEL_PUBLIC_HOLIDAYS = 'platform.public_holidays.cancel';

    public const VIEW_CLINIC_EXCHANGE_RATES = 'clinic.exchange_rates.view';

    public const VIEW_EXCHANGE_RATES = 'platform.exchange_rates.view';

    public const CREATE_EXCHANGE_RATES = 'platform.exchange_rates.create';

    public const UPDATE_EXCHANGE_RATES = 'platform.exchange_rates.update';

    public const ARCHIVE_EXCHANGE_RATES = 'platform.exchange_rates.archive';

    public const RESTORE_EXCHANGE_RATES = 'platform.exchange_rates.restore';

    public const VIEW_MEDICINES = 'platform.medicines.view';

    public const CREATE_MEDICINES = 'platform.medicines.create';

    public const UPDATE_MEDICINES = 'platform.medicines.update';

    public const DELETE_MEDICINES = 'platform.medicines.delete';

    public const RESTORE_MEDICINES = 'platform.medicines.restore';

    public const VIEW_BRANCH_MEDICINES = 'clinic.medicines.view';

    public const VIEW_INGREDIENTS = 'platform.ingredients.view';

    public const CREATE_INGREDIENTS = 'platform.ingredients.create';

    public const UPDATE_INGREDIENTS = 'platform.ingredients.update';

    public const DELETE_INGREDIENTS = 'platform.ingredients.delete';

    public const RESTORE_INGREDIENTS = 'platform.ingredients.restore';

    public const VIEW_BRANCH_INGREDIENTS = 'clinic.ingredients.view';

    public const VIEW_MEDICINE_INGREDIENTS = 'platform.medicine_ingredients.view';

    public const CREATE_MEDICINE_INGREDIENTS = 'platform.medicine_ingredients.create';

    public const UPDATE_MEDICINE_INGREDIENTS = 'platform.medicine_ingredients.update';

    public const REMOVE_MEDICINE_INGREDIENTS = 'platform.medicine_ingredients.remove';

    public const RESTORE_MEDICINE_INGREDIENTS = 'platform.medicine_ingredients.restore';

    public const VIEW_BRANCH_MEDICINE_INGREDIENTS = 'clinic.medicine_ingredients.view';

    public const VIEW_SPECIALTIES = 'platform.specialties.view';

    public const CREATE_SPECIALTIES = 'platform.specialties.create';

    public const UPDATE_SPECIALTIES = 'platform.specialties.update';

    /** Table 122 measurement units. */
    public const VIEW_MEASUREMENT_UNITS = 'platform.measurement_units.view';

    public const CREATE_MEASUREMENT_UNITS = 'platform.measurement_units.create';

    public const UPDATE_MEASUREMENT_UNITS = 'platform.measurement_units.update';

    public const VIEW_PAYMENT_METHODS = 'platform.payment_methods.view';

    public const CREATE_PAYMENT_METHODS = 'platform.payment_methods.create';

    public const UPDATE_PAYMENT_METHODS = 'platform.payment_methods.update';

    public const ARCHIVE_PAYMENT_METHODS = 'platform.payment_methods.archive';

    public const RESTORE_PAYMENT_METHODS = 'platform.payment_methods.restore';

    public const BRANCH_VIEW_PAYMENT_METHODS = 'clinic.payment_methods.view';

    public const VIEW_DOCTOR_COMMISSION_ENTRIES = 'clinic.doctor_commission_entries.view';

    public const CREATE_DOCTOR_COMMISSION_ENTRIES = 'clinic.doctor_commission_entries.create';

    public const UPDATE_DOCTOR_COMMISSION_ENTRIES = 'clinic.doctor_commission_entries.update';

    public const APPROVE_DOCTOR_COMMISSION_ENTRIES = 'clinic.doctor_commission_entries.approve';

    public const PAY_DOCTOR_COMMISSION_ENTRIES = 'clinic.doctor_commission_entries.pay';

    public const REVERSE_DOCTOR_COMMISSION_ENTRIES = 'clinic.doctor_commission_entries.reverse';

    public const VIEW_PAYMENT_ALLOCATIONS = 'clinic.payment_allocations.view';

    public const CREATE_PAYMENT_ALLOCATIONS = 'clinic.payment_allocations.create';

    public const UPDATE_PAYMENT_ALLOCATIONS = 'clinic.payment_allocations.update';

    public const VIEW_PATIENT_PAYMENTS = 'clinic.patient_payments.view';

    public const CREATE_PATIENT_PAYMENTS = 'clinic.patient_payments.create';

    public const UPDATE_PATIENT_PAYMENTS = 'clinic.patient_payments.update';

    public const POST_PATIENT_PAYMENTS = 'clinic.patient_payments.post';

    public const REVERSE_PATIENT_PAYMENTS = 'clinic.patient_payments.reverse';

    public const VIEW_REVERSAL_REASON_PATIENT_PAYMENTS = 'clinic.patient_payments.view_reversal_reason';

    public const VIEW_INVOICES = 'clinic.invoices.view';

    public const CREATE_INVOICES = 'clinic.invoices.create';

    public const UPDATE_INVOICES = 'clinic.invoices.update';

    public const ISSUE_INVOICES = 'clinic.invoices.issue';

    public const VOID_INVOICES = 'clinic.invoices.void';

    public const VIEW_DISCOUNTS = 'clinic.discounts.view';

    public const CREATE_DISCOUNTS = 'clinic.discounts.create';

    public const UPDATE_DISCOUNTS = 'clinic.discounts.update';

    public const APPROVE_DISCOUNTS = 'clinic.discounts.approve';

    public const VIEW_PATIENT_CREDIT_NOTES = 'clinic.patient_credit_notes.view';

    public const CREATE_PATIENT_CREDIT_NOTES = 'clinic.patient_credit_notes.create';

    public const UPDATE_PATIENT_CREDIT_NOTES = 'clinic.patient_credit_notes.update';

    public const APPROVE_PATIENT_CREDIT_NOTES = 'clinic.patient_credit_notes.approve';

    public const VIEW_PATIENT_REFUNDS = 'clinic.patient_refunds.view';

    public const CREATE_PATIENT_REFUNDS = 'clinic.patient_refunds.create';

    public const UPDATE_PATIENT_REFUNDS = 'clinic.patient_refunds.update';

    public const APPROVE_PATIENT_REFUNDS = 'clinic.patient_refunds.approve';

    public const PAY_PATIENT_REFUNDS = 'clinic.patient_refunds.pay';

    public const VIEW_INVOICE_ITEMS = 'clinic.invoice_items.view';

    public const CREATE_INVOICE_ITEMS = 'clinic.invoice_items.create';

    public const UPDATE_INVOICE_ITEMS = 'clinic.invoice_items.update';

    public const VIEW_FINANCIAL_ACCOUNTS = 'clinic.financial_accounts.view';

    public const CREATE_FINANCIAL_ACCOUNTS = 'clinic.financial_accounts.create';

    public const UPDATE_FINANCIAL_ACCOUNTS = 'clinic.financial_accounts.update';

    public const ARCHIVE_FINANCIAL_ACCOUNTS = 'clinic.financial_accounts.archive';

    public const RESTORE_FINANCIAL_ACCOUNTS = 'clinic.financial_accounts.restore';

    public const REVEAL_FINANCIAL_ACCOUNTS = 'clinic.financial_accounts.reveal';

    public const VIEW_INVOICE_ITEM_TEETH = 'clinic.invoice_item_teeth.view';

    public const CREATE_INVOICE_ITEM_TEETH = 'clinic.invoice_item_teeth.create';

    public const UPDATE_INVOICE_ITEM_TEETH = 'clinic.invoice_item_teeth.update';

    public const VIEW_PROCEDURE_TEETH = 'clinic.procedure_teeth.view';

    public const CREATE_PROCEDURE_TEETH = 'clinic.procedure_teeth.create';

    public const UPDATE_PROCEDURE_TEETH = 'clinic.procedure_teeth.update';

    public const VIEW_APPOINTMENT_HOLDS = 'clinic.appointment_holds.view';

    public const CREATE_APPOINTMENT_HOLDS = 'clinic.appointment_holds.create';

    public const UPDATE_APPOINTMENT_HOLDS = 'clinic.appointment_holds.update';

    public const VIEW_APPOINTMENTS = 'clinic.appointments.view';

    public const CREATE_APPOINTMENTS = 'clinic.appointments.create';

    public const UPDATE_APPOINTMENTS = 'clinic.appointments.update';

    public const CANCEL_APPOINTMENTS = 'clinic.appointments.cancel';

    public const ARCHIVE_APPOINTMENTS = 'clinic.appointments.archive';

    public const RESTORE_APPOINTMENTS = 'clinic.appointments.restore';

    public const REASON_APPOINTMENTS = 'clinic.appointments.reason';

    public const VIEW_APPOINTMENT_EVENTS = 'clinic.appointment_events.view';

    public const VIEW_PATIENT_MEDICAL_CONDITIONS = 'clinic.patient_medical_conditions.view';

    public const CREATE_PATIENT_MEDICAL_CONDITIONS = 'clinic.patient_medical_conditions.create';

    public const UPDATE_PATIENT_MEDICAL_CONDITIONS = 'clinic.patient_medical_conditions.update';

    public const VIEW_PATIENT_MEDICATIONS = 'clinic.patient_medications.view';

    public const CREATE_PATIENT_MEDICATIONS = 'clinic.patient_medications.create';

    public const UPDATE_PATIENT_MEDICATIONS = 'clinic.patient_medications.update';

    public const VIEW_PATIENT_BRANCH_REQUESTS = 'clinic.patient_branch_requests.view';

    public const VIEW_PATIENT_BRANCH_REQUEST_EVENTS = 'clinic.patient_branch_request_events.view';

    public const CREATE_PATIENT_BRANCH_REQUESTS = 'clinic.patient_branch_requests.create';

    public const UPDATE_PATIENT_BRANCH_REQUESTS = 'clinic.patient_branch_requests.update';

    public const REVIEW_PATIENT_BRANCH_REQUESTS = 'clinic.patient_branch_requests.review';

    public const VIEW_PATIENT_BRANCH_ACCESS = 'clinic.patient_branch_access.view';

    public const GRANT_PATIENT_BRANCH_ACCESS = 'clinic.patient_branch_access.grant';

    public const REVOKE_PATIENT_BRANCH_ACCESS = 'clinic.patient_branch_access.revoke';

    public const VIEW_CLINIC_REPORTS = 'clinic.reports.view';

    public const CREATE_CLINIC_REPORTS = 'clinic.reports.create';

    public const UPDATE_CLINIC_REPORTS = 'clinic.reports.update';

    public const DELETE_CLINIC_REPORTS = 'clinic.reports.delete';

    public const EXPORT_CLINIC_REPORTS = 'clinic.reports.export';

    public const MANAGE_SERVICE_CATEGORIES = 'platform.service_categories.manage';

    public const MANAGE_SERVICE_CATEGORY_TRANSLATIONS = 'platform.service_category_translations.manage';

    public const VIEW_SERVICES = 'platform.services.view';

    public const MANAGE_SERVICES = 'platform.services.manage';

    public const MANAGE_SERVICE_TRANSLATIONS = 'platform.service_translations.manage';

    public const VIEW_CLINIC_SERVICES = 'platform.clinic_services.view';

    public const MANAGE_CLINIC_SERVICES = 'platform.clinic_services.manage';

    public const MANAGE_CLINIC_SERVICE_TRANSLATIONS = 'platform.clinic_service_translations.manage';

    public const VIEW_CLINIC_SERVICE_PRICES = 'platform.clinic_service_prices.view';

    public const MANAGE_CLINIC_SERVICE_PRICES = 'platform.clinic_service_prices.manage';

    public const VIEW_DEPARTMENTS = 'platform.departments.view';

    public const MANAGE_DEPARTMENTS = 'platform.departments.manage';

    public const VIEW_ANNOUNCEMENTS = 'platform.announcements.view';

    public const MANAGE_ANNOUNCEMENTS = 'platform.announcements.manage';

    public const CREATE_ANNOUNCEMENT_POSTS = 'platform.announcements.create';

    public const UPDATE_ANNOUNCEMENT_POSTS = 'platform.announcements.update';

    public const VIEW_ANNOUNCEMENT_TRANSLATIONS = 'platform.announcement_translations.view';

    public const CREATE_ANNOUNCEMENT_TRANSLATIONS = 'platform.announcement_translations.create';

    public const UPDATE_ANNOUNCEMENT_TRANSLATIONS = 'platform.announcement_translations.update';

    public const REMOVE_ANNOUNCEMENT_TRANSLATIONS = 'platform.announcement_translations.remove';

    public const RESTORE_ANNOUNCEMENT_TRANSLATIONS = 'platform.announcement_translations.restore';

    public const VIEW_SUBSCRIPTION_PAYMENTS = 'platform.subscription_payments.view';

    public const CREATE_SUBSCRIPTION_PAYMENTS = 'platform.subscription_payments.create';

    public const UPDATE_SUBSCRIPTION_PAYMENTS = 'platform.subscription_payments.update';

    public const VIEW_CLINIC_USERS = 'platform.clinic_users.view';

    public const MANAGE_CLINIC_USERS = 'platform.clinic_users.manage';

    public const VIEW_EMPLOYEES = 'platform.employees.view';

    public const MANAGE_EMPLOYEES = 'platform.employees.manage';

    public const VIEW_EMPLOYEE_ASSIGNMENTS = 'platform.employee_assignments.view';

    public const MANAGE_EMPLOYEE_ASSIGNMENTS = 'platform.employee_assignments.manage';

    public const VIEW_EMPLOYEE_DOCUMENTS = 'platform.employee_documents.view';

    public const MANAGE_EMPLOYEE_DOCUMENTS = 'platform.employee_documents.manage';

    public const VIEW_DENTISTS = 'platform.dentists.view';

    public const MANAGE_DENTISTS = 'platform.dentists.manage';

    public const VIEW_DENTIST_ASSIGNMENTS = 'platform.dentist_assignments.view';

    public const MANAGE_DENTIST_ASSIGNMENTS = 'platform.dentist_assignments.manage';

    public const VIEW_DENTIST_SPECIALTIES = 'platform.dentist_specialties.view';

    public const MANAGE_DENTIST_SPECIALTIES = 'platform.dentist_specialties.manage';

    public const VIEW_DENTIST_SERVICE_COMPETENCIES = 'platform.dentist_service_competencies.view';

    public const CREATE_DENTIST_SERVICE_COMPETENCIES = 'platform.dentist_service_competencies.create';

    public const UPDATE_DENTIST_SERVICE_COMPETENCIES = 'platform.dentist_service_competencies.update';

    public const MANAGE_DENTIST_SERVICE_COMPETENCIES = 'platform.dentist_service_competencies.manage';

    public const VIEW_DEPARTMENT_TRANSLATIONS = 'platform.department_translations.view';

    public const MANAGE_DEPARTMENT_TRANSLATIONS = 'platform.department_translations.manage';

    public const VIEW_POSITION_TRANSLATIONS = 'platform.position_translations.view';

    public const MANAGE_POSITION_TRANSLATIONS = 'platform.position_translations.manage';

    public const VIEW_BRANCH_CLOSURES = 'platform.branch_closures.view';

    public const MANAGE_BRANCH_CLOSURES = 'platform.branch_closures.manage';

    public const VIEW_BRANCH_LICENSES = 'platform.branch_licenses.view';

    public const MANAGE_BRANCH_LICENSES = 'platform.branch_licenses.manage';

    public const VERIFY_BRANCH_LICENSES = 'platform.branch_licenses.verify';

    public $timestamps = false;

    /** @return HasMany<PermissionTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(PermissionTranslation::class);
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            Role::class,
            'role_permissions',
            'permission_id',
            'role_id'
        );
    }

    protected function casts(): array
    {
        return ['sensitivity' => PermissionSensitivity::class];
    }
}
