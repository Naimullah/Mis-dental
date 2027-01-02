import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Status = "scheduled" | "current" | "ended" | "withdrawn";

export type Version = {
    id: number;
    locale_code: string;
    version_code: string;
    text_hash: string;
    effective_from: string;
    effective_to: string | null;
    status: Status;
};

type Locale = {
    code: string;
    english_name: string;
    native_name: string | null;
    text_direction: string;
};

type Props = {
    template: {
        id: number;
        consent_code: string;
        consent_type: string;
        archived: boolean;
    };
    versions: Paginated<Version>;
    filters: {
        q?: string;
        locale?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    locales: Locale[];
    base: string;
    backUrl: string;
    today: string;
    abilities: { create: boolean; update: boolean };
};

const empty = {
    locale_code: "",
    version_code: "",
    effective_from: "",
    content: "",
};

/**
 * Versions are published once and never edited: the only follow-up action is to end one. The wording is typed
 * here but is never shown again, and the storage key is never sent to the browser.
 */
export default function ConsentTemplateVersions({
    template,
    versions,
    filters,
    locales,
    base,
    backUrl,
    today,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [publishing, setPublishing] = useState(false);
    const [ending, setEnding] = useState<number | null>(null);
    const [endDate, setEndDate] = useState("");
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const form = useForm(empty);
    const select = "rounded border bg-background p-2";

    const statusLabel: Record<Status, string> = {
        scheduled: t("Scheduled"),
        current: t("Current"),
        ended: t("Ended"),
        withdrawn: t("Withdrawn"),
    };

    function visit(query: Record<string, string | number | undefined>) {
        router.get(base, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    }

    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const values = Object.fromEntries(
            new FormData(event.currentTarget).entries(),
        ) as Record<string, string>;
        visit(
            Object.fromEntries(
                Object.entries(values).filter(([, v]) => v !== ""),
            ),
        );
    }

    function publish(event: FormEvent) {
        event.preventDefault();
        form.post(base, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setPublishing(false);
            },
        });
    }

    function end(version: Version, date: string, done?: () => void) {
        setError("");
        router.patch(
            `${base}/${version.id}/end`,
            { effective_to: date },
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onSuccess: () => done?.(),
                onError: (errors) => setError(Object.values(errors).join(" ")),
                onFinish: () => setLoading(false),
            },
        );
    }

    const localeName = (code: string) =>
        locales.find((locale) => locale.code === code)?.english_name ?? code;

    return (
        <main
            className="module-index"
            dir={direction}
            aria-busy={loading}
        >
            <Head title={t("Consent template versions")} />
            <Link className="underline" href={backUrl}>
                {t("Back to consent templates")}
            </Link>
            <div className="flex flex-wrap items-start justify-between gap-2">
                <Heading
                    title={t("Consent template versions")}
                    description={`${template.consent_code} · ${template.consent_type}`}
                />
                {abilities.create && !publishing && (
                    <Button onClick={() => setPublishing(true)}>
                        {t("Publish version")}
                    </Button>
                )}
            </div>
            {template.archived && (
                <p role="status">
                    {t("An archived template cannot take new versions.")}
                </p>
            )}

            {publishing && abilities.create && (
                <form
                    onSubmit={publish}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                >
                    <label className="grid gap-1">
                        {t("Language")}
                        <select
                            className={select}
                            value={form.data.locale_code}
                            onChange={(event) =>
                                form.setData("locale_code", event.target.value)
                            }
                        >
                            <option value="">{t("Select a language")}</option>
                            {locales.map((locale) => (
                                <option key={locale.code} value={locale.code}>
                                    {locale.english_name}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.locale_code} />
                    </label>
                    <label className="grid gap-1">
                        {t("Version code")}
                        <Input
                            dir="ltr"
                            maxLength={40}
                            value={form.data.version_code}
                            onChange={(event) =>
                                form.setData("version_code", event.target.value)
                            }
                        />
                        <InputError message={form.errors.version_code} />
                    </label>
                    <label className="grid gap-1">
                        {t("Start date")}
                        <Input
                            type="date"
                            value={form.data.effective_from}
                            onChange={(event) =>
                                form.setData(
                                    "effective_from",
                                    event.target.value,
                                )
                            }
                        />
                        <InputError message={form.errors.effective_from} />
                    </label>
                    <label className="grid gap-1">
                        {t("Consent text")}
                        <textarea
                            className="min-h-40 rounded border bg-background p-2"
                            dir="auto"
                            maxLength={50000}
                            value={form.data.content}
                            onChange={(event) =>
                                form.setData("content", event.target.value)
                            }
                        />
                        <span className="text-sm text-muted-foreground">
                            {t(
                                "The text cannot be changed after publishing. Publish a new version to correct it.",
                            )}
                        </span>
                        <InputError message={form.errors.content} />
                    </label>
                    <InputError
                        message={
                            (form.errors as Record<string, string | undefined>)
                                .request ??
                            (form.errors as Record<string, string | undefined>)
                                .template
                        }
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {t("Publish")}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => {
                                form.reset();
                                form.clearErrors();
                                setPublishing(false);
                            }}
                        >
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}

            <form className="flex flex-wrap items-end gap-3" onSubmit={search}>
                <label className="grid gap-1">
                    {t("Search")}
                    <Input
                        name="q"
                        dir="ltr"
                        maxLength={40}
                        defaultValue={filters.q ?? ""}
                        placeholder={t("Search by version code")}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Language")}
                    <select
                        className={select}
                        name="locale"
                        defaultValue={filters.locale ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {locales.map((locale) => (
                            <option key={locale.code} value={locale.code}>
                                {locale.english_name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select
                        className={select}
                        name="sort"
                        defaultValue={filters.sort ?? "effective_from"}
                    >
                        <option value="effective_from">
                            {t("Start date")}
                        </option>
                        <option value="effective_to">{t("End date")}</option>
                        <option value="version_code">
                            {t("Version code")}
                        </option>
                        <option value="locale_code">{t("Language")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Order")}
                    <select
                        className={select}
                        name="dir"
                        defaultValue={filters.dir ?? "desc"}
                    >
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Rows per page")}
                    <select
                        className={select}
                        name="per_page"
                        defaultValue={versions.per_page}
                    >
                        {[10, 25, 50, 100].map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                </label>
                <Button type="submit" disabled={loading}>
                    {t("Search")}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    disabled={loading}
                    onClick={() => visit({})}
                >
                    {t("Reset")}
                </Button>
            </form>

            {loading && <p role="status">{t("Loading...")}</p>}
            <InputError message={error} />

            {!loading && versions.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">
                    {t("No versions published.")}
                </p>
            ) : (
                <ul className="divide-y rounded-xl border" aria-live="polite">
                    {versions.data.map((row) => (
                        <li key={row.id} className="space-y-2 p-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="space-y-1">
                                    <b className="block" dir="ltr">
                                        <bdi>{row.version_code}</bdi>
                                    </b>
                                    <span className="block text-sm">
                                        {localeName(row.locale_code)} ·{" "}
                                        <bdi>{row.locale_code}</bdi>
                                    </span>
                                    <span className="block text-sm text-muted-foreground">
                                        {statusLabel[row.status]} ·{" "}
                                        {t("Start date")}:{" "}
                                        <bdi>{row.effective_from}</bdi>
                                        {row.effective_to && (
                                            <>
                                                {" · "}
                                                {t("End date")}:{" "}
                                                <bdi>{row.effective_to}</bdi>
                                            </>
                                        )}
                                    </span>
                                    <code
                                        className="block text-xs text-muted-foreground"
                                        dir="ltr"
                                        title={row.text_hash}
                                    >
                                        {row.text_hash.slice(0, 12)}…
                                    </code>
                                </span>
                                {abilities.update &&
                                    (row.status === "current" ||
                                        row.status === "scheduled") && (
                                        <span className="flex flex-wrap gap-2">
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => {
                                                    setEndDate("");
                                                    setEnding(row.id);
                                                }}
                                            >
                                                {t("End version")}
                                            </Button>
                                            {row.status === "scheduled" && (
                                                <Button
                                                    size="sm"
                                                    variant="destructive"
                                                    onClick={() => {
                                                        if (
                                                            window.confirm(
                                                                t(
                                                                    "Withdraw this version? It will never take effect. This cannot be undone.",
                                                                ),
                                                            )
                                                        ) {
                                                            end(
                                                                row,
                                                                row.effective_from,
                                                            );
                                                        }
                                                    }}
                                                >
                                                    {t("Withdraw")}
                                                </Button>
                                            )}
                                        </span>
                                    )}
                            </div>
                            {ending === row.id && (
                                <form
                                    className="flex flex-wrap items-end gap-2"
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        end(row, endDate, () =>
                                            setEnding(null),
                                        );
                                    }}
                                >
                                    <label className="grid gap-1">
                                        {t("End date")}
                                        <Input
                                            type="date"
                                            required
                                            min={
                                                row.effective_from > today
                                                    ? row.effective_from
                                                    : today
                                            }
                                            value={endDate}
                                            onChange={(event) =>
                                                setEndDate(event.target.value)
                                            }
                                        />
                                    </label>
                                    <Button type="submit" disabled={loading}>
                                        {t("End version")}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setEnding(null)}
                                    >
                                        {t("Cancel")}
                                    </Button>
                                </form>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                <Button
                    variant="outline"
                    disabled={loading || versions.current_page <= 1}
                    onClick={() =>
                        visit({ ...filters, page: versions.current_page - 1 })
                    }
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: versions.current_page,
                        pages: versions.last_page,
                    })}
                </span>
                <Button
                    variant="outline"
                    disabled={
                        loading || versions.current_page >= versions.last_page
                    }
                    onClick={() =>
                        visit({ ...filters, page: versions.current_page + 1 })
                    }
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
