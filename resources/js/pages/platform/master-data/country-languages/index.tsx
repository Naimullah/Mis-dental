import { Head, router } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import ModuleTable from "@/components/module-table";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Link = {
    country_code: string;
    country_name: string;
    country_active: boolean;
    locale_code: string;
    locale_name: string;
    text_direction: "LTR" | "RTL";
    locale_active: boolean;
    is_default: boolean;
};

type Props = {
    links: Paginated<Link>;
    filters: {
        q?: string;
        locale?: string;
        default?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    countries: { iso2: string; english_name: string }[];
    locales: { code: string; english_name: string; is_active: boolean }[];
    abilities: Record<"view" | "create" | "update", boolean>;
    writeBase: string;
    base: string;
};

/** Fields that show their own message beside the add form; any other message goes in the banner. */
const FIELDS = ["locale_code", "is_default"];

/**
 * Languages used in each country (not translations of country names). Every link is listed, searchable, filterable
 * and paged; a language is added with its own form and each row has one button per action. Codes and names stay left
 * to right inside right-to-left pages.
 */
export default function CountryLanguages({
    links,
    filters,
    countries,
    locales,
    abilities,
    writeBase,
    base,
}: Props) {
    const { t, direction } = useTrans();
    const [loading, setLoading] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [country, setCountry] = useState("");
    const [locale, setLocale] = useState("");
    const [asDefault, setAsDefault] = useState(false);
    const select = "rounded border bg-background p-2";
    const banner = Object.entries(errors)
        .filter(([name]) => !FIELDS.includes(name))
        .map(([, message]) => message);
    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => {
            setErrors({});
            setLoading(true);
        },
        onError: (failed: Record<string, string>) => setErrors(failed),
        onFinish: () => setLoading(false),
    };
    const current = () =>
        Object.fromEntries(
            Object.entries({ ...filters, page: links.current_page }).filter(
                ([, value]) => value !== undefined && value !== "",
            ),
        ) as Record<string, string | number>;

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
        const values = Object.fromEntries(new FormData(event.currentTarget).entries()) as Record<
            string,
            string
        >;
        visit(Object.fromEntries(Object.entries(values).filter(([, value]) => value !== "")));
    }

    function add(event: FormEvent) {
        event.preventDefault();
        router.post(
            `${writeBase}/${country}/locales`,
            { locale_code: locale, is_default: asDefault },
            {
                ...options,
                onSuccess: () => {
                    setLocale("");
                    setAsDefault(false);
                },
                // The country is named by the address, so show its problem beside the country field.
                onError: (failed: Record<string, string>) => setErrors(failed),
            },
        );
    }

    const path = (link: Link) => `${writeBase}/${link.country_code}/locales/${link.locale_code}`;

    function setDefault(link: Link, value: boolean) {
        router.patch(`${path(link)}/default`, { is_default: value }, options);
    }

    function remove(link: Link) {
        if (window.confirm(t("Remove this language from the country?"))) {
            router.delete(path(link), options);
        }
    }

    const enabled = locales.filter((item) => item.is_active);

    return (
        <main className="module-index" dir={direction} aria-busy={loading}>
            <Head title={t("Country languages")} />
            <Heading
                title={t("Country languages")}
                description={t("Languages used in each country. This does not translate country names.")}
            />

            {abilities.create && (
                <form onSubmit={add} className="flex flex-wrap items-end gap-3 rounded border p-3" autoComplete="off">
                    <label className="grid gap-1">
                        {t("Country")}
                        <select
                            name="country"
                            className={select}
                            value={country}
                            onChange={(event) => setCountry(event.target.value)}
                        >
                            <option value="">{t("Select a country")}</option>
                            {countries.map((item) => (
                                <option key={item.iso2} value={item.iso2}>
                                    {`${item.iso2} — ${item.english_name}`}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="grid gap-1">
                        {t("Language")}
                        <select
                            name="locale_code"
                            className={select}
                            dir="ltr"
                            value={locale}
                            onChange={(event) => setLocale(event.target.value)}
                        >
                            <option value="">{t("Select a language")}</option>
                            {enabled.map((item) => (
                                <option key={item.code} value={item.code}>
                                    {`${item.code} — ${item.english_name}`}
                                </option>
                            ))}
                        </select>
                        <InputError message={errors.locale_code} />
                    </label>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            name="is_default"
                            checked={asDefault}
                            onChange={(event) => setAsDefault(event.target.checked)}
                        />
                        {t("Make default")}
                    </label>
                    <Button type="submit" disabled={loading || country === "" || locale === ""}>
                        {t("Add language")}
                    </Button>
                    <InputError message={errors.is_default} />
                </form>
            )}

            {banner.length > 0 && (
                <div role="alert" className="rounded border border-destructive p-3 text-destructive">
                    {banner.join(" · ")}
                </div>
            )}

            <form className="flex flex-wrap items-end gap-3" onSubmit={search} role="search">
                <label className="grid gap-1">
                    {t("Search")}
                    <Input
                        name="q"
                        dir="auto"
                        maxLength={100}
                        defaultValue={filters.q ?? ""}
                        placeholder={t("Country or language")}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Language")}
                    <select className={select} name="locale" dir="ltr" defaultValue={filters.locale ?? ""}>
                        <option value="">{t("All")}</option>
                        {locales.map((item) => (
                            <option key={item.code} value={item.code}>
                                {`${item.code} — ${item.english_name}`}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Default")}
                    <select className={select} name="default" defaultValue={filters.default ?? "all"}>
                        <option value="all">{t("All")}</option>
                        <option value="yes">{t("Default languages")}</option>
                        <option value="no">{t("Other languages")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select className={select} name="sort" defaultValue={filters.sort ?? "country"}>
                        <option value="country">{t("Country")}</option>
                        <option value="locale">{t("Language")}</option>
                        <option value="default">{t("Default")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Order")}
                    <select className={select} name="dir" defaultValue={filters.dir ?? "asc"}>
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Rows per page")}
                    <select className={select} name="per_page" defaultValue={links.per_page}>
                        {[10, 25, 50, 100].map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                </label>
                <Button type="submit" disabled={loading}>
                    {t("Search")}
                </Button>
                <Button type="button" variant="outline" disabled={loading} onClick={() => visit({})}>
                    {t("Reset")}
                </Button>
            </form>

            {loading && <p role="status">{t("Loading...")}</p>}

            {!loading && links.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">{t("No country languages found.")}</p>
            ) : (
                <ModuleTable
                    headings={[
                        t("Country"),
                        t("Language"),
                        t("Default"),
                        t("Language state"),
                        ...(abilities.update ? [t("Actions")] : []),
                    ]}
                >
                    {links.data.map((link) => (
                        <tr key={`${link.country_code}-${link.locale_code}`}>
                            <td>
                                <bdi dir="ltr">{link.country_code}</bdi> <bdi>{link.country_name}</bdi>
                                {!link.country_active && (
                                    <span className="block text-sm text-muted-foreground">{t("Inactive country")}</span>
                                )}
                            </td>
                            <td>
                                <bdi dir="ltr">{link.locale_code}</bdi> <bdi>{link.locale_name}</bdi>
                            </td>
                            <td>{link.is_default ? t("Default") : "—"}</td>
                            <td>{link.locale_active ? t("Enabled") : t("Disabled")}</td>
                            {abilities.update && (
                                <td>
                                    <div className="flex flex-wrap gap-2">
                                        {link.is_default ? (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={loading}
                                                onClick={() => setDefault(link, false)}
                                            >
                                                {t("Clear default")}
                                            </Button>
                                        ) : (
                                            link.locale_active && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    disabled={loading}
                                                    onClick={() => setDefault(link, true)}
                                                >
                                                    {t("Set default")}
                                                </Button>
                                            )
                                        )}
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={loading}
                                            onClick={() => remove(link)}
                                        >
                                            {t("Remove")}
                                        </Button>
                                    </div>
                                </td>
                            )}
                        </tr>
                    ))}
                </ModuleTable>
            )}

            <div className="module-pagination flex flex-wrap items-center gap-4">
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || links.current_page <= 1}
                    onClick={() => visit({ ...current(), page: links.current_page - 1 })}
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", { page: links.current_page, pages: links.last_page })}
                </span>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || links.current_page >= links.last_page}
                    onClick={() => visit({ ...current(), page: links.current_page + 1 })}
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
