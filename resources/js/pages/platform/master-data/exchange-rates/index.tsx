import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";

type Rate = { id: number; base_currency_code: string; quote_currency_code: string; exchange_rate: string; rate_date: string; source_name: string; archived: boolean };
type Filters = { q: string; base: string; quote: string; from: string; to: string; state: "live" | "archived" | "all"; sort: "rate_date" | "exchange_rate" | "source_name"; dir: "asc" | "desc" };
type Abilities = { create: boolean; update: boolean; archive: boolean; restore: boolean };

const blank = { base_currency_code: "", quote_currency_code: "", exchange_rate: "", rate_date: "", source_name: "" };
const trim = (rate: string) => rate.replace(/\.?0+$/, "");

export default function ExchangeRates({ rates, currencies, latestDate, filters, abilities, clinicId }: { rates: Paginated<Rate>; currencies: string[]; latestDate: string; filters: Filters; abilities: Abilities; clinicId?: number | null }) {
    const url = clinicId ? `/clinic/${clinicId}/exchange-rates` : "/platform/master-data/exchange-rates";
    const showActions = abilities.update || abilities.archive || abilities.restore;
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Rate | null>(null);
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const form = useForm(blank);
    const navigation = { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) };
    const visit = (changes: Partial<Filters>) => router.get(url, { ...filters, ...changes }, navigation);

    const openEditor = (rate?: Rate) => {
        setEditing(rate ?? null);
        setActionError("");
        form.setData(rate ? { base_currency_code: rate.base_currency_code, quote_currency_code: rate.quote_currency_code, exchange_rate: trim(rate.exchange_rate), rate_date: rate.rate_date, source_name: rate.source_name } : blank);
        form.clearErrors();
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setActionError("");
        const options = { preserveScroll: true, onSuccess: () => openEditor(), onError: (errors: Record<string, string>) => setActionError(errors.rate ?? "") };
        if (editing) form.put(`${url}/${editing.id}`, options);
        else form.post(url, options);
    };
    const act = (rate: Rate, move: "archive" | "restore") => {
        router.patch(`${url}/${rate.id}/${move}`, {}, {
            preserveScroll: true,
            onStart: () => { openEditor(); setLoading(true); },
            onFinish: () => setLoading(false),
            onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? ""),
        });
    };

    const sortable = (field: Filters["sort"], label: string) => (
        <th className="p-2 text-start" aria-sort={filters.sort === field ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
            <button type="button" onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)}</button>
        </th>
    );
    // A currency retired after the rate was entered stays selectable while editing it.
    const codes = [...new Set([...currencies, ...(editing ? [editing.base_currency_code, editing.quote_currency_code] : [])])];
    const currencySelect = (name: "base_currency_code" | "quote_currency_code", label: string) => (
        <label className="block space-y-1 text-sm">
            {t(label)}
            <select name={name} dir="ltr" className={`w-full ${selectClass}`} required value={form.data[name]} onChange={(event) => form.setData(name, event.target.value)}>
                <option value="">{t("Select a currency")}</option>
                {codes.map((code) => <option key={code} value={code}>{code}</option>)}
            </select>
            <InputError message={form.errors[name]} />
        </label>
    );
    const { base_currency_code: base, quote_currency_code: quote, exchange_rate: value } = form.data;

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Exchange rates")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Exchange rates")} description={t("Rates entered by the platform. Nothing is converted or filled in from this list.")} />
                {abilities.create && <Button onClick={() => openEditor()}>{t("Add exchange rate")}</Button>}
            </div>
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by source or currency")} placeholder={t("Search by source or currency")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className={selectClass} dir="ltr" value={filters.base} aria-label={t("Base currency")} onChange={(event) => visit({ base: event.target.value })}>
                    <option value="">{t("Base currency")}</option>
                    {currencies.map((code) => <option key={code} value={code}>{code}</option>)}
                </select>
                <select className={selectClass} dir="ltr" value={filters.quote} aria-label={t("Quote currency")} onChange={(event) => visit({ quote: event.target.value })}>
                    <option value="">{t("Quote currency")}</option>
                    {currencies.map((code) => <option key={code} value={code}>{code}</option>)}
                </select>
                {!clinicId && <select className={selectClass} value={filters.state} aria-label={t("Status")} onChange={(event) => visit({ state: event.target.value as Filters["state"] })}>
                    <option value="live">{t("In use")}</option>
                    <option value="archived">{t("Archived")}</option>
                    <option value="all">{t("All")}</option>
                </select>}
                <Input name="from" type="date" dir="ltr" className="w-auto" defaultValue={filters.from} aria-label={t("From date")} onChange={(event) => visit({ from: event.target.value })} />
                <Input name="to" type="date" dir="ltr" className="w-auto" defaultValue={filters.to} aria-label={t("To date")} onChange={(event) => visit({ to: event.target.value })} />
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={actionError} />
            {rates.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No exchange rates found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {sortable("rate_date", "Date")}
                                <th className="p-2 text-start">{t("Currencies")}</th>
                                {sortable("exchange_rate", "Rate")}
                                {sortable("source_name", "Source")}
                                {showActions && <th className="p-2 text-start">{t("Actions")}</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {rates.data.map((rate) => (
                                <tr key={rate.id} className="border-t align-top">
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{rate.rate_date}</bdi></td>
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{rate.base_currency_code} → {rate.quote_currency_code}</bdi></td>
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">1 {rate.base_currency_code} = {trim(rate.exchange_rate)} {rate.quote_currency_code}</bdi></td>
                                    <td className="p-2">
                                        <bdi>{rate.source_name}</bdi>
                                        {rate.archived && <div className="text-muted-foreground">{t("Archived")}</div>}
                                    </td>
                                    {showActions && <td className="p-2">
                                        <div className="flex flex-wrap gap-2">
                                            {!rate.archived && abilities.update && <Button size="sm" variant="outline" onClick={() => openEditor(rate)}>{t("Edit")}</Button>}
                                            {!rate.archived && abilities.archive && <Button size="sm" variant="ghost" disabled={loading} onClick={() => act(rate, "archive")}>{t("Archive")}</Button>}
                                            {rate.archived && abilities.restore && <Button size="sm" variant="outline" disabled={loading} onClick={() => act(rate, "restore")}>{t("Restore")}</Button>}
                                        </div>
                                    </td>}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {(rates.prev_page_url || rates.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!rates.prev_page_url} onClick={() => rates.prev_page_url && router.get(rates.prev_page_url, {}, navigation)}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{rates.current_page} / {rates.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!rates.next_page_url} onClick={() => rates.next_page_url && router.get(rates.next_page_url, {}, navigation)}>{t("Next")}</Button>
                </nav>
            )}
            {(editing || abilities.create) && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{t(editing ? "Edit exchange rate" : "Add exchange rate")}</h2>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {currencySelect("base_currency_code", "Base currency")}
                        {currencySelect("quote_currency_code", "Quote currency")}
                        <label className="block space-y-1 text-sm">
                            {t("Rate")}
                            <Input name="exchange_rate" inputMode="decimal" dir="ltr" required value={value} onChange={(event) => form.setData("exchange_rate", event.target.value)} />
                            {base && quote && Number(value) > 0 && <span className="block text-muted-foreground"><bdi dir="ltr">1 {base} = {value} {quote}</bdi></span>}
                            <InputError message={form.errors.exchange_rate} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Date")}
                            <Input name="rate_date" type="date" dir="ltr" required max={latestDate} value={form.data.rate_date} onChange={(event) => form.setData("rate_date", event.target.value)} />
                            <InputError message={form.errors.rate_date} />
                        </label>
                    </div>
                    <label className="block space-y-1 text-sm">
                        {t("Source")}
                        <Input name="source_name" dir="auto" required maxLength={180} value={form.data.source_name} onChange={(event) => form.setData("source_name", event.target.value)} />
                        <InputError message={form.errors.source_name} />
                    </label>
                    <div className="flex gap-2">
                        <Button disabled={form.processing}>{t("Save")}</Button>
                        {editing && <Button type="button" variant="outline" onClick={() => openEditor()}>{t("Cancel")}</Button>}
                    </div>
                </form>
            )}
        </div>
    );
}
