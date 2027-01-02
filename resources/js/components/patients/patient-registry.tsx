import { useState } from "react";
import PatientDuplicateReviews from "./patient-duplicate-reviews";
import { usePatientAction } from "./use-patient-action";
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
    }[];
};
const select = "block w-full rounded-md border bg-background p-2";
const formGrid = "grid gap-3 sm:grid-cols-2 lg:grid-cols-3 items-end";
const section = "space-y-4 rounded-xl border p-4";
const item = "space-y-2 border-t pt-3 break-words";
const heading = "text-lg font-semibold";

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
    const { can, addresses = [] } = registry;
    const types: Record<string, string> = {
        current: t("Current address"),
        permanent: t("Permanent address"),
        mailing: t("Mailing address"),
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
                <PatientDuplicateReviews
                    key={path}
                    reviews={registry.reviews ?? []}
                    base={base}
                    url={path + "/duplicate-reviews"}
                    canOpen={mutable && can.openReview}
                    canDecide={can.decideReview}
                />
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
                <DocumentPanel registry={registry} docUrl={path + "/identity-documents"} mutable={mutable} />
            )}
        </>
    );
}

const pageSize = 5;

function DocumentPanel({
    registry,
    docUrl,
    mutable,
}: {
    registry: Registry;
    docUrl: string;
    mutable: boolean;
}) {
    const { t, direction } = useTrans();
    const { can, documents = [], types = [] } = registry;
    const { busy, error, saved, submit } = usePatientAction();
    const [query, setQuery] = useState("");
    const [status, setStatus] = useState("");
    const [sort, setSort] = useState("primary");
    const [page, setPage] = useState(1);

    // Keep searches local to this patient's masked list and out of request URLs.
    const term = query.trim().toLowerCase();
    const filtered = documents.filter((row) => {
        if (status === "primary" && !row.is_primary) return false;
        if (status === "verified" && !row.verified_at) return false;
        if (status === "unverified" && row.verified_at) return false;
        return [row.name, row.issuing_country_code].some((value) =>
            value.toLowerCase().includes(term),
        );
    });
    if (sort !== "primary") {
        filtered.sort((a, b) =>
            sort === "newest"
                ? b.issued_on.localeCompare(a.issued_on)
                : a.issued_on.localeCompare(b.issued_on),
        );
    }
    const pages = Math.ceil(filtered.length / pageSize);
    const current = Math.min(page, Math.max(pages, 1));
    const visible = filtered.slice((current - 1) * pageSize, current * pageSize);
    const number = (
        <label className="min-w-0">
            {t("Document number")}
            <Input type="password" dir="ltr" name="document_number" required autoComplete="off" maxLength={100} />
        </label>
    );

    return (
        <section className={section} dir={direction} aria-labelledby="patient-documents-title" aria-busy={busy}>
            <h2 id="patient-documents-title" className={heading}>{t("Identity documents")}</h2>
            <p className="text-sm text-muted-foreground">
                {t("No identity document is ever required to register a patient.")}
            </p>
            {mutable && can.document && (types.length ? (
                <form className={formGrid} onSubmit={(event) => submit(event, docUrl)}>
                    <label className="min-w-0">
                        {t("Document type")}
                        <select name="document_type_id" required className={select} defaultValue="">
                            <option value="">—</option>
                            {types.map((type) => (
                                <option key={type.id} value={type.id}>
                                    {type.country_code} · {type.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    {number}
                    <label className="min-w-0">
                        {t("Issue date")}
                        <Input name="issued_on" type="date" required dir="ltr" />
                    </label>
                    <label className="min-w-0">
                        {t("Expiry date")}
                        <Input name="expires_on" type="date" dir="ltr" />
                    </label>
                    <Button disabled={busy}>{t("Add document")}</Button>
                </form>
            ) : <p>{t("No document types found.")}</p>)}
            {busy && <p role="status">{t("Loading…")}</p>}
            {error && <p role="alert" className="text-destructive">{error}</p>}
            {saved && <p role="status">{t("Changes saved.")}</p>}
            {documents.length > 0 && (
                <div className={formGrid}>
                    <label className="min-w-0">
                        {t("Search by document type or country code")}
                        <Input
                            type="search"
                            autoComplete="off"
                            maxLength={120}
                            value={query}
                            onChange={(event) => { setQuery(event.target.value); setPage(1); }}
                        />
                    </label>
                    <label className="min-w-0">
                        {t("Status")}
                        <select
                            className={select}
                            value={status}
                            onChange={(event) => { setStatus(event.target.value); setPage(1); }}
                        >
                            <option value="">{t("All statuses")}</option>
                            <option value="primary">{t("Primary")}</option>
                            <option value="verified">{t("Verified")}</option>
                            <option value="unverified">{t("Unverified")}</option>
                        </select>
                    </label>
                    <label className="min-w-0">
                        {t("Sort by")}
                        <select
                            className={select}
                            value={sort}
                            onChange={(event) => { setSort(event.target.value); setPage(1); }}
                        >
                            <option value="primary">{t("Primary first")}</option>
                            <option value="newest">{t("Issue date")} · {t("Newest first")}</option>
                            <option value="oldest">{t("Issue date")} · {t("Oldest first")}</option>
                        </select>
                    </label>
                </div>
            )}
            {!filtered.length && (
                <p role="status">{documents.length ? t("No documents found.") : t("No documents recorded.")}</p>
            )}
            {visible.map((row) => (
                <article key={row.id} className={item}>
                    <strong>
                        <bdi>
                            {row.issuing_country_code} · {row.name} · <bdi dir="ltr">{row.masked}</bdi>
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
                    {mutable && can.updateDocument && !row.verified_at && (
                        <form
                            className={formGrid}
                            onSubmit={(e) =>
                                submit(e, docUrl + "/" + row.id + "/verify", "patch")
                            }
                        >
                            {number}
                            <Button disabled={busy} variant="outline">
                                {t("Confirm original document")}
                            </Button>
                        </form>
                    )}
                    {mutable && can.updateDocument && row.verified_at && !row.is_primary && (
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
            {pages > 1 && (
                <nav aria-label={t("Identity documents")} className="flex flex-wrap items-center justify-between gap-2">
                    <Button variant="outline" disabled={current === 1} onClick={() => setPage(current - 1)}>
                        {t("Previous")}
                    </Button>
                    <bdi dir="ltr" aria-live="polite">{current} / {pages}</bdi>
                    <Button variant="outline" disabled={current === pages} onClick={() => setPage(current + 1)}>
                        {t("Next")}
                    </Button>
                </nav>
            )}
        </section>
    );
}
