import { Head, Link, router } from "@inertiajs/react";
import { useEffect, useState } from "react";
import Heading from "@/components/heading";
import PatientRegistry, { type Registry } from "@/components/patients/patient-registry";
import InputError from "@/components/input-error";
import ContactMethods from "@/components/patients/contact-methods";
import type {
    ContactFilters,
    ContactPage,
} from "@/components/patients/contact-methods";
import History, { type MedicalHistory } from "@/components/patients/medical-history";
import PatientAllergies from "@/components/patients/patient-allergies";
import type {
    PatientAllergyFilters,
    PatientAllergyPage,
} from "@/components/patients/patient-allergies";
import PatientContacts from "@/components/patients/patient-contacts";
import type {
    PatientContactFilters,
    PatientContactPage,
} from "@/components/patients/patient-contacts";
import { Button } from "@/components/ui/button";
import { useTrans } from "@/lib/i18n";
import {
    demographicLabels,
    precisionLabels,
    statusLabels,
} from "./patient-fields";
import type { Context, Patient } from "./patient-fields";

type Action = "deactivate" | "reactivate" | "mark-deceased";

export default function PatientProfile({
    base,
    canUpdate,
    canViewSensitive,
    patient,
    isHomeBranch = true,
    branchAccessUrl,
    toothEventsUrl,
    clinicalDocumentsUrl,
    contactMethods,
    registry,
    contactFilters = {},
    patientContacts,
    patientContactFilters = {},
    patientAllergies,
    patientAllergyFilters = {},
    canViewAllergies = false,
    canCreateAllergies = false,
    canUpdateAllergies = false,
    medicalHistory,
    section,
    medicationsUrl,
}: Context & {
    patient: Patient;
    isHomeBranch?: boolean;
    branchAccessUrl?: string | null;
    toothEventsUrl?: string | null;
    clinicalDocumentsUrl?: string | null;
    contactMethods?: ContactPage;
    registry?: Registry | null;
    contactFilters?: ContactFilters;
    patientContacts?: PatientContactPage;
    patientContactFilters?: PatientContactFilters;
    patientAllergies?: PatientAllergyPage;
    patientAllergyFilters?: PatientAllergyFilters;
    canViewAllergies?: boolean;
    canCreateAllergies?: boolean;
    canUpdateAllergies?: boolean;
    medicalHistory?: MedicalHistory | null;
    section?: string | null;
    medicationsUrl?: string | null;
}) {
    const { t, direction } = useTrans();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const path = `${base}/${patient.id}`;
    useEffect(() => {
        if (!section) return;
        const headings: Record<string, string> = {
            reviews: "patient-reviews-title",
            addresses: "patient-addresses-title",
            documents: "patient-documents-title",
            methods: "contact-methods-title",
            contacts: "patient-contacts-title",
            conditions: "patient-conditions-title",
            allergies: "patient-allergies-title",
        };
        const heading = document.getElementById(headings[section]);
        if (!heading) return;
        const frame = requestAnimationFrame(() => {
            heading.tabIndex = -1;
            heading.focus({ preventScroll: true });
            heading.scrollIntoView({ block: "start" });
        });
        return () => cancelAnimationFrame(frame);
    }, [path, section]);
    const mutable =
        patient.status === "active" || patient.status === "inactive";

    function transition(action: Action) {
        if (
            action === "mark-deceased" &&
            !window.confirm(
                t("Mark this patient as deceased? This action is permanent."),
            )
        ) {
            return;
        }
        setError("");
        router.patch(
            `${path}/${action}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onError: (errors) =>
                    setError(errors.status ?? Object.values(errors).join(" ")),
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <main className="space-y-5 p-4 md:p-6" dir={direction}>
            <Head title={t("Patient profile")} />
            <Link className="underline" href={base}>
                {t("Back to patients")}
            </Link>
            <Heading title={t("Patient profile")} />
            {clinicalDocumentsUrl && (
                <Button asChild variant="outline">
                    <Link href={clinicalDocumentsUrl}>{t("Clinical documents")}</Link>
                </Button>
            )}
            {toothEventsUrl && (
                <Button asChild variant="outline">
                    <Link href={toothEventsUrl}>{t("Tooth history")}</Link>
                </Button>
            )}
            {branchAccessUrl && (
                <Button asChild variant="outline">
                    <Link href={branchAccessUrl}>
                        {t("Patient branch access")}
                    </Link>
                </Button>
            )}
            <dl className="grid gap-3 sm:grid-cols-2">
                <div>
                    <dt>{t("Patient number")}</dt>
                    <dd>
                        <bdi>{patient.patient_no}</bdi>
                    </dd>
                </div>
                <div>
                    <dt>{t("Status")}</dt>
                    <dd>{t(statusLabels[patient.status])}</dd>
                </div>
                {canViewSensitive &&
                    Object.entries(demographicLabels).map(([field, label]) => {
                        const value =
                            patient[field as keyof typeof demographicLabels];
                        return (
                            <div key={field}>
                                <dt>{t(label)}</dt>
                                <dd>
                                    <bdi>
                                        {field === "birth_date_precision" &&
                                        value
                                            ? t(
                                                  precisionLabels[
                                                      value as keyof typeof precisionLabels
                                                  ],
                                              )
                                            : (value ?? "—")}
                                    </bdi>
                                </dd>
                            </div>
                        );
                    })}
            </dl>
            {canUpdate && mutable && (
                <div className="flex flex-wrap gap-2">
                    {canViewSensitive && (
                        <Button asChild variant="outline">
                            <Link href={`${path}/edit`}>
                                {t("Edit patient")}
                            </Link>
                        </Button>
                    )}
                    {isHomeBranch &&
                        (patient.status === "active" ? (
                            <Button
                                variant="outline"
                                disabled={busy}
                                onClick={() => transition("deactivate")}
                            >
                                {t("Deactivate")}
                            </Button>
                        ) : (
                            <Button
                                variant="outline"
                                disabled={busy}
                                onClick={() => transition("reactivate")}
                            >
                                {t("Reactivate")}
                            </Button>
                        ))}
                    {isHomeBranch && (
                        <Button
                            variant="destructive"
                            disabled={busy}
                            onClick={() => transition("mark-deceased")}
                        >
                            {t("Mark deceased")}
                        </Button>
                    )}
                </div>
            )}
            <InputError message={error} />
            {canViewSensitive && contactMethods && (
                <ContactMethods
                    path={path}
                    contacts={contactMethods}
                    canVerify={!!registry?.can.verify}
                    filters={contactFilters}
                    editable={canUpdate && mutable}
                />
            )}
            {canViewSensitive && registry && <PatientRegistry key={path} registry={registry} path={path} base={base} mutable={mutable} />}
            {canViewSensitive && patientContacts && (
                <PatientContacts
                    path={path}
                    contacts={patientContacts}
                    filters={patientContactFilters}
                    editable={canUpdate && mutable}
                />
            )}
            {canViewSensitive && medicalHistory && <History key={path} path={path} history={medicalHistory} mutable={mutable} />}
            <PatientAllergies
                path={path}
                allergies={canViewAllergies ? patientAllergies : undefined}
                filters={patientAllergyFilters}
                canCreate={canCreateAllergies && mutable}
                canUpdate={canUpdateAllergies && mutable}
            />
            {medicationsUrl && (
                <section className="border-t pt-4">
                    <h2 className="text-lg font-semibold">
                        {t("Medications")}
                    </h2>
                    <Link className="underline" href={medicationsUrl}>
                        {t("Open medications")}
                    </Link>
                </section>
            )}
        </main>
    );
}
