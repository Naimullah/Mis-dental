import { Head, Link, router } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

const types = {
    current: "Current address",
    permanent: "Permanent address",
    mailing: "Mailing address",
};
type Address = {
    id: number;
    patient_id: number;
    patient_no: string;
    address_type: keyof typeof types;
    country_code: string;
    area: string;
    city_or_locality: string;
    neighborhood: string | null;
    street_address: string;
    landmark: string | null;
    postal_code: string | null;
    valid_from: string;
    valid_to: string | null;
};
type Props = {
    branchName: string;
    url: string;
    patientsUrl: string;
    filters: Record<string, string>;
    areas: { id: number; country_code: string; name: string }[];
    addresses: { data: Address[]; current_page: number; last_page: number };
};
const select = "h-10 w-full rounded-md border bg-background px-3";

export default function PatientAddresses({
    branchName,
    url,
    patientsUrl,
    filters,
    areas,
    addresses,
}: Props) {
    const { direction, t } = useTrans();
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    function visit(changes: Record<string, string>) {
        router.get(
            url,
            { ...filters, page: "1", ...changes },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => {
                    setBusy(true);
                    setErrors([]);
                },
                onError: (messages: Record<string, string>) =>
                    setErrors(Object.values(messages)),
                onFinish: () => setBusy(false),
            },
        );
    }
    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        visit(
            Object.fromEntries(new FormData(event.currentTarget)) as Record<
                string,
                string
            >,
        );
    }

    return (
        <main
            dir={direction}
            aria-busy={busy}
            className="mx-auto w-full max-w-6xl space-y-6 p-4 md:p-8"
        >
            <Head title={t("Patient addresses")} />
            <header>
                <p className="text-sm text-muted-foreground">{branchName}</p>
                <h1 className="text-2xl font-semibold">
                    {t("Patient addresses")}
                </h1>
            </header>
            {busy && <p role="status">{t("Loading…")}</p>}
            {errors.length > 0 && (
                <ul
                    role="alert"
                    className="rounded-md border border-destructive p-3 text-destructive"
                >
                    {errors.map((error, index) => (
                        <li key={index}>{error}</li>
                    ))}
                </ul>
            )}
            <form
                className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-4"
                onSubmit={search}
            >
                <label>
                    {t("Patient number or city")}
                    <Input
                        name="q"
                        maxLength={160}
                        defaultValue={filters.q ?? ""}
                    />
                </label>
                <label>
                    {t("Address type")}
                    <select
                        name="type"
                        className={select}
                        defaultValue={filters.type ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {Object.entries(types).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                </label>
                <label>
                    {t("Validity")}
                    <select
                        name="state"
                        className={select}
                        defaultValue={filters.state ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        <option value="in_use">{t("In use")}</option>
                        <option value="ended">{t("Ended")}</option>
                    </select>
                </label>
                <label>
                    {t("Administrative area")}
                    <select
                        name="area"
                        className={select}
                        defaultValue={filters.area ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {areas.map((area) => (
                            <option key={area.id} value={area.id}>
                                {area.country_code} · {area.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label>
                    {t("Sort")}
                    <select
                        name="sort"
                        className={select}
                        defaultValue={filters.sort ?? "valid_from"}
                    >
                        <option value="valid_from">{t("Valid from")}</option>
                        <option value="patient_no">
                            {t("Patient number")}
                        </option>
                        <option value="city_or_locality">
                            {t("City or locality")}
                        </option>
                    </select>
                </label>
                <label>
                    {t("Order")}
                    <select
                        name="dir"
                        className={select}
                        defaultValue={filters.dir ?? "desc"}
                    >
                        <option value="desc">{t("Descending")}</option>
                        <option value="asc">{t("Ascending")}</option>
                    </select>
                </label>
                <Button disabled={busy} variant="outline">
                    {t("Search")}
                </Button>
            </form>
            {addresses.data.length === 0 ? (
                <p className="rounded-xl border p-8 text-center text-muted-foreground">
                    {t("No addresses recorded.")}
                </p>
            ) : (
                <div className="divide-y rounded-xl border">
                    {addresses.data.map((row) => (
                        <article
                            key={row.id}
                            className="space-y-1 break-words p-4"
                        >
                            <p className="font-semibold">
                                <Link
                                    className="underline"
                                    href={`${patientsUrl}/${row.patient_id}?section=addresses`}
                                >
                                    <bdi>{row.patient_no}</bdi>
                                </Link>{" "}
                                · {t(types[row.address_type])}
                            </p>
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
                            <p className="text-sm text-muted-foreground">
                                <bdi>{row.valid_from}</bdi> —{" "}
                                <bdi>{row.valid_to ?? t("In use")}</bdi>
                            </p>
                        </article>
                    ))}
                </div>
            )}
            {addresses.last_page > 1 && (
                <nav
                    className="flex items-center justify-center gap-3"
                    aria-label={t("Pagination")}
                >
                    <Button
                        variant="outline"
                        disabled={busy || addresses.current_page <= 1}
                        onClick={() =>
                            visit({ page: String(addresses.current_page - 1) })
                        }
                    >
                        {t("Previous")}
                    </Button>
                    <span dir="ltr">
                        {addresses.current_page} / {addresses.last_page}
                    </span>
                    <Button
                        variant="outline"
                        disabled={
                            busy ||
                            addresses.current_page >= addresses.last_page
                        }
                        onClick={() =>
                            visit({ page: String(addresses.current_page + 1) })
                        }
                    >
                        {t("Next")}
                    </Button>
                </nav>
            )}
        </main>
    );
}
