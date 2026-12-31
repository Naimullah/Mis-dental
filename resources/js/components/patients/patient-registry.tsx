import { Link, router } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import { useTrans } from "@/lib/i18n";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";

type Choice = { id: number; country_code: string; name: string };
export type Registry = {
    can: Record<string, boolean>;
    areas?: Choice[];
    types?: Choice[];
    addresses?: {
        id: number;
        address_type: string;
        country_code: string;
        area: string;
        city_or_locality: string;
        street_address: string;
        neighborhood?: string;
        landmark?: string;
        postal_code?: string;
        valid_from: string;
        valid_to: string | null;
    }[];
    documents?: {
        id: number;
        name: string;
        issuing_country_code: string;
        masked: string;
        issued_on: string;
        expires_on: string | null;
        verified_at: string | null;
        is_primary: boolean;
    }[];
    reviews?: {
        id: number;
        other_id: number;
        patient_no: string;
        result: string | null;
        reviewed_at: string | null;
        notes: string | null;
    }[];
};
const select = "block w-full rounded-md border bg-background p-2";
const formGrid = "grid gap-3 sm:grid-cols-2 lg:grid-cols-3 items-end";
const section = "space-y-4 rounded-xl border p-4";
const item = "space-y-2 border-t pt-3 break-words";
const heading = "text-lg font-semibold";

function usePatientAction() {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [saved, setSaved] = useState("");
    function submit(
        event: FormEvent<HTMLFormElement>,
        url: string,
        method: "post" | "patch" = "post",
    ) {
        event.preventDefault();
        const form = event.currentTarget;
        const data = Object.fromEntries(new FormData(form)) as Record<string, string>;
        form.querySelectorAll<HTMLInputElement>("input[type=password]").forEach((input) => {
            input.value = "";
        });
        setError("");
        setSaved("");
        setBusy(true);
        router[method](url, data, {
            preserveScroll: true,
            onError: (errors) => setError(Object.values(errors).join(" ")),
            onFinish: () => setBusy(false),
            onSuccess: () => {
                form.reset();
                setSaved(url);
            },
        });
    }
    return { busy, error, saved, submit };
}

export function Verification({
    url,
    verified,
    canVerify,
}: {
    url: string;
    verified: boolean;
    canVerify: boolean;
}) {
    const { t } = useTrans();
    const { busy, error, saved, submit } = usePatientAction();
    if (verified) return <p className="text-sm font-semibold">{t("Verified")}</p>;
    if (!canVerify) return <p className="text-sm text-muted-foreground">{t("Unverified")}</p>;
    return (
        <div className="space-y-2">
            <form onSubmit={(e) => submit(e, url + "/send-code")}>
                <Button disabled={busy} size="sm" variant="outline">
                    {t("Send verification code")}
                </Button>
            </form>
            {saved.endsWith("/send-code") && (
                <p role="status">{t("Code sent. It expires in 10 minutes.")}</p>
            )}
            <form
                className="flex flex-wrap items-end gap-2"
                onSubmit={(e) => submit(e, url + "/verify")}
            >
                <label>
                    {t("Verification code")}
                    <Input
                        type="password"
                        dir="ltr"
                        name="verification_code"
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        pattern="[0-9]{6}"
                        maxLength={6}
                        required
                    />
                </label>
                <Button disabled={busy} size="sm">
                    {t("Verify")}
                </Button>
            </form>
            {error && (
                <p role="alert" className="text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}

export default function PatientRegistry({
    registry,
    path,
    base,
    mutable,
}: {
    registry: Registry;
    path: string;
    base: string;
    mutable: boolean;
}) {
    const { t } = useTrans();
    const { busy, error, saved, submit } = usePatientAction();
    const { can, addresses = [], documents = [], reviews = [] } = registry;
    const types: Record<string, string> = {
        current: t("Current address"),
        permanent: t("Permanent address"),
        mailing: t("Mailing address"),
    };
    const results: Record<string, string> = {
        duplicate: t("Duplicate"),
        distinct: t("Different patients"),
        inconclusive: t("Inconclusive"),
    };
    const choices = (rows: Choice[] = []) =>
        rows.map((row) => (
            <option key={row.id} value={row.id}>
                {row.country_code} · {row.name}
            </option>
        ));
    const field = (
        name: string,
        label: string,
        required = false,
        maxLength = 160,
        type = "text",
    ) => (
        <label>
            {label}
            <Input
                name={name}
                type={type}
                required={required}
                maxLength={maxLength}
                autoComplete="off"
            />
        </label>
    );
    const number = () => field("document_number", t("Document number"), true, 100, "password");
    const docUrl = path + "/identity-documents";
    const reviewUrl = path + "/duplicate-reviews";
    return (
        <>
            {busy && <p role="status">{t("Loading…")}</p>}
            {error && (
                <p role="alert" className="text-destructive">
                    {error}
                </p>
            )}
            {saved && <p role="status">{t("Changes saved.")}</p>}
            {can.review && (
                <section className={section}>
                    <h2 id="patient-reviews-title" className={heading}>{t("Duplicate reviews")}</h2>
                    <p>{t("Review decisions do not merge patients.")}</p>
                    {mutable && (
                        <form className={formGrid} onSubmit={(e) => submit(e, reviewUrl)}>
                            {field("patient_no", t("Other patient number"), true, 40)}
                            <Button disabled={busy}>{t("Open review")}</Button>
                        </form>
                    )}
                    {!reviews.length && <p>{t("No duplicate reviews.")}</p>}
                    {reviews.map((row) => (
                        <article key={row.id} className={item}>
                            <Link
                                className="font-semibold underline"
                                href={base + "/" + row.other_id}
                            >
                                <bdi>{row.patient_no}</bdi>
                            </Link>
                            {row.result ? (
                                <p>
                                    {results[row.result]} · <bdi>{row.reviewed_at}</bdi>{" "}
                                    <bdi>{row.notes}</bdi>
                                </p>
                            ) : (
                                <form
                                    className={formGrid}
                                    onSubmit={(e) => submit(e, reviewUrl + "/" + row.id, "patch")}
                                >
                                    <label>
                                        {t("Decision")}
                                        <select
                                            name="result"
                                            className={select}
                                            required
                                            defaultValue=""
                                        >
                                            <option value="">—</option>
                                            {Object.entries(results).map(([v, label]) => (
                                                <option key={v} value={v}>
                                                    {label}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                    {field("notes", t("Notes"), false, 1000)}
                                    <Button disabled={busy}>{t("Record decision")}</Button>
                                </form>
                            )}
                        </article>
                    ))}
                </section>
            )}
            {can.addresses && (
                <section className={section}>
                    <h2 id="patient-addresses-title" className={heading}>{t("Address history")}</h2>
                    {mutable && can.address && (
                        <>
                            <p>
                                {t("Saving an address ends the address of the same type that is in use.")}
                            </p>
                            <form
                                className={formGrid}
                                onSubmit={(e) => submit(e, path + "/addresses")}
                            >
                                <label>
                                    {t("Address type")}
                                    <select
                                        className={select}
                                        name="address_type"
                                        required
                                        defaultValue=""
                                    >
                                        <option value="">—</option>
                                        {Object.entries(types).map(([v, label]) => (
                                            <option key={v} value={v}>
                                                {label}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <label>
                                    {t("Administrative area")}
                                    <select
                                        className={select}
                                        name="administrative_area_id"
                                        required
                                        defaultValue=""
                                    >
                                        <option value="">—</option>
                                        {choices(registry.areas)}
                                    </select>
                                </label>
                                {field("city_or_locality", t("City or locality"), true)}
                                {field("street_address", t("Street address"), true, 1000)}
                                {field("neighborhood", t("Neighborhood"))}
                                {field("landmark", t("Landmark"))}
                                {field("postal_code", t("Postal code"), false, 40)}
                                <Button disabled={busy}>{t("Save address")}</Button>
                            </form>
                        </>
                    )}
                    {!addresses.length && <p>{t("No addresses recorded.")}</p>}
                    {addresses.map((row) => (
                        <article key={row.id} className={item}>
                            <strong>{types[row.address_type]}</strong>
                            <p>
                                <bdi>
                                    {[
                                        row.street_address,
                                        row.neighborhood,
                                        row.landmark,
                                        row.city_or_locality,
                                        row.area,
                                        row.postal_code,
                                        row.country_code,
                                    ]
                                        .filter(Boolean)
                                        .join(", ")}
                                </bdi>
                            </p>
                            <p>
                                <bdi>{row.valid_from}</bdi> —{" "}
                                <bdi>{row.valid_to ?? t("In use")}</bdi>
                            </p>
                            {!row.valid_to && mutable && can.address && (
                                <form
                                    onSubmit={(e) =>
                                        submit(e, path + "/addresses/" + row.id + "/end", "patch")
                                    }
                                >
                                    <Button disabled={busy} variant="outline">
                                        {t("End address")}
                                    </Button>
                                </form>
                            )}
                        </article>
                    ))}
                </section>
            )}
            {can.documents && (
                <section className={section}>
                    <h2 id="patient-documents-title" className={heading}>{t("Identity documents")}</h2>
                    {mutable && can.document && (
                        <form className={formGrid} onSubmit={(e) => submit(e, docUrl)}>
                            <label>
                                {t("Document type")}
                                <select
                                    name="document_type_id"
                                    required
                                    className={select}
                                    defaultValue=""
                                >
                                    <option value="">—</option>
                                    {choices(registry.types)}
                                </select>
                            </label>
                            {number()}
                            {field("issued_on", t("Issue date"), true, 10, "date")}
                            {field("expires_on", t("Expiry date"), false, 10, "date")}
                            <Button disabled={busy}>{t("Add document")}</Button>
                        </form>
                    )}
                    {!documents.length && <p>{t("No documents recorded.")}</p>}
                    {documents.map((row) => (
                        <article key={row.id} className={item}>
                            <strong>
                                <bdi>
                                    {row.issuing_country_code} · {row.name} · {row.masked}
                                </bdi>{" "}
                                {row.is_primary ? t("Primary") : ""}
                            </strong>
                            <p>
                                {t("Issue date")} <bdi>{row.issued_on}</bdi>{" "}
                                {row.expires_on && (
                                    <>
                                        {t("Expiry date")} <bdi>{row.expires_on}</bdi>
                                    </>
                                )}
                            </p>
                            <p>
                                {row.verified_at ? t("Verified") : t("Unverified")}{" "}
                                <bdi>{row.verified_at}</bdi>
                            </p>
                            {mutable && can.document && !row.verified_at && (
                                <form
                                    className={formGrid}
                                    onSubmit={(e) =>
                                        submit(e, docUrl + "/" + row.id + "/verify", "patch")
                                    }
                                >
                                    {number()}
                                    <Button disabled={busy} variant="outline">
                                        {t("Confirm original document")}
                                    </Button>
                                </form>
                            )}
                            {mutable && can.document && row.verified_at && !row.is_primary && (
                                <form
                                    onSubmit={(e) =>
                                        submit(e, docUrl + "/" + row.id + "/primary", "patch")
                                    }
                                >
                                    <Button disabled={busy} variant="outline">
                                        {t("Make primary")}
                                    </Button>
                                </form>
                            )}
                        </article>
                    ))}
                </section>
            )}
        </>
    );
}
