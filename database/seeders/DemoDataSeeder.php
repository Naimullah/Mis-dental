<?php

namespace Database\Seeders;

use Database\Seeders\Access\ClinicRolePermissionSeeder;
use Database\Seeders\Access\DemoRoleUsersSeeder;
use Database\Seeders\Prescriptions\DemoPrescriptionSeeder;
use Database\Seeders\Prescriptions\DemoPrescriptionItemSeeder;
use Database\Seeders\Prescriptions\DemoPrescriptionSafetyReviewSeeder;
use Database\Seeders\Patients\DemoPatientDocumentSeeder;
use Database\Seeders\Patients\DemoPatientDocumentToothSeeder;
use Database\Seeders\Clinics\DemoCrossBorderApprovalSeeder;
use Database\Seeders\Patients\DemoPatientBranchRequestSeeder;
use Database\Seeders\Reference\DemoMedicineSeeder;
use Database\Seeders\Reference\DemoIngredientSeeder;
use Database\Seeders\Reference\DemoMedicineIngredientSeeder;
use Database\Seeders\Appointments\DemoAppointmentHoldSeeder;
use Database\Seeders\Appointments\DemoAppointmentSeeder;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\Clinics\ClinicStructureSeeder;
use Database\Seeders\Content\DemoClinicContentSeeder;
use Database\Seeders\Content\DemoNotificationTemplateSeeder;
use Database\Seeders\Content\DemoNotificationDeliverySeeder;
use Database\Seeders\Content\PlatformContentSeeder;
use Database\Seeders\DentalFindings\DemoDentalFindingSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Database\Seeders\Diagnoses\DemoDiagnosisAccessSeeder;
use Database\Seeders\Diagnoses\DemoDiagnosisSeeder;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Database\Seeders\DocumentNumberingPolicies\DemoDocumentNumberingPolicySeeder;
use Database\Seeders\Examinations\DemoExaminationSeeder;
use Database\Seeders\FindingCodes\FindingCodeSeeder;
use Database\Seeders\Patients\DemoPatientAddressSeeder;
use Database\Seeders\Patients\DemoPatientDuplicateReviewSeeder;
use Database\Seeders\Patients\DemoPatientIdentityDocumentSeeder;
use Database\Seeders\Patients\DemoPatientMedicationSeeder;
use Database\Seeders\Patients\DemoPatientSeeder;
use Database\Seeders\Patients\DemoPatientToothEventSeeder;
use Database\Seeders\Reference\ReferenceDataSeeder;
use Database\Seeders\Services\ServiceCatalogSeeder;
use Database\Seeders\Staff\StaffSeeder;
use Database\Seeders\Subscriptions\SubscriptionSeeder;
use Database\Seeders\ToothStatusCodes\ToothStatusCodeSeeder;
use Database\Seeders\Finance\DemoAccountBalanceSeeder;
use Database\Seeders\Finance\DemoPatientCreditNoteSeeder;
use Database\Seeders\Finance\DemoPatientRefundSeeder;
use Database\Seeders\Finance\DemoFinancialAccountSeeder;
use Database\Seeders\Finance\DemoInvoiceItemSeeder;
use Database\Seeders\Finance\DemoInvoiceItemToothSeeder;
use Database\Seeders\Finance\DemoInvoiceSeeder;
use Database\Seeders\Finance\DemoPatientPaymentSeeder;
use Database\Seeders\Finance\PaymentMethodSeeder;
use Database\Seeders\TreatmentPlans\DemoSessionProcedureSeeder;
use Database\Seeders\TreatmentPlans\DemoTreatmentPlanItemSeeder;
use Database\Seeders\TreatmentPlans\DemoTreatmentPlanSeeder;
use Database\Seeders\TreatmentPlans\DemoTreatmentSessionSeeder;
use Illuminate\Database\Seeder;

/**
 * Everything from steps 1-7 plus role grants and per-role demo logins, in dependency order. Local/testing demo data.
 * Prerequisite: php artisan permissions:sync --apply and roles:sync --apply, a platform_admin user,
 * ROLE_PERMISSION_OWNER_ID and SEED_DEMO_USERS_PASSWORD in .env.
 * Run with: php artisan db:seed --class="Database\Seeders\DemoDataSeeder"
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ReferenceDataSeeder::class,
            ServiceCatalogSeeder::class,
            ClinicStructureSeeder::class,
            SubscriptionSeeder::class,
            DemoClinicRoomSeeder::class,
            StaffSeeder::class,
            DemoDentistScheduleSeeder::class,
            DemoPatientSeeder::class,
            DemoAppointmentSeeder::class,
            DemoAppointmentHoldSeeder::class,
            DemoExaminationSeeder::class,
            DemoDocumentNumberingPolicySeeder::class,
            FindingCodeSeeder::class,
            DiagnosisCodeSeeder::class,
            ToothStatusCodeSeeder::class,
            DemoDentalFindingSeeder::class,
            DemoDiagnosisSeeder::class,
            DemoTreatmentPlanSeeder::class,
            DemoTreatmentPlanItemSeeder::class,
            DemoTreatmentSessionSeeder::class,
            DemoSessionProcedureSeeder::class,
            DemoFinancialAccountSeeder::class,
            DemoInvoiceSeeder::class,
            DemoInvoiceItemSeeder::class,
            DemoInvoiceItemToothSeeder::class,
            PaymentMethodSeeder::class,
            DemoPatientPaymentSeeder::class,
            DemoAccountBalanceSeeder::class,
            DemoPatientCreditNoteSeeder::class,
            DemoPatientRefundSeeder::class,
            DemoPatientAddressSeeder::class,
            DemoPatientDuplicateReviewSeeder::class,
            DemoPatientToothEventSeeder::class,
            DemoPatientIdentityDocumentSeeder::class,
            DemoPatientMedicationSeeder::class,
            PlatformContentSeeder::class,
            DemoClinicContentSeeder::class,
            DemoNotificationTemplateSeeder::class,
            DemoNotificationDeliverySeeder::class,
            ClinicRolePermissionSeeder::class,
            DemoRoleUsersSeeder::class,
            DemoPrescriptionSeeder::class,
            DemoPrescriptionItemSeeder::class,
            DemoPrescriptionSafetyReviewSeeder::class,
            DemoPatientDocumentSeeder::class,
            DemoPatientDocumentToothSeeder::class,
            DemoMedicineSeeder::class,
            DemoIngredientSeeder::class,
            DemoMedicineIngredientSeeder::class,
            DemoDiagnosisAccessSeeder::class,
            DemoCrossBorderApprovalSeeder::class,
            DemoPatientBranchRequestSeeder::class,
        ]);
    }
}
