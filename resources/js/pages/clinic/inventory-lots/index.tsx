import { Head, router } from "@inertiajs/react";
import { ArrowDown, ArrowUp, ArrowUpDown, Boxes, Plus } from "lucide-react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Item = { id: number; sku: string; name: string; expiry_tracking: boolean };
type Location = { id: number; code: string; name: string; branch: string; today: string; create: boolean; update: boolean };
type Lot = {
    id: number;
    lot_code: string;
    item_name: string;
    sku: string;
    expiry_tracking: boolean;
    manufacturer: string | null;
    expiry_date: string | null;
    received_on: string | null;
    location_ids: number[];
    editable: boolean;
};
type Filters = { q: string; status: "live" | "archived"; location: string; sort: "lot_code" | "expiry_date" | "received_on"; dir: "asc" | "desc" };
type Props = {
    clinic: { id: number; name: string };
    abilities: { create: boolean; update: boolean; archive: boolean; restore: boolean };
    items: Item[];
    locations: Location[];
    lots: Paginated<Lot>;
    filters: Filters;
};
const selectClass = "h-9 min-w-0 max-w-full rounded-md border bg-background px-3 text-sm";
const blank = { item_id: "", lot_code: "", manufacturer: "", received_on: "", expiry_date: "", location_ids: [] as number[] };

export default function InventoryLots({ clinic, abilities, items, locations, lots, filters }: Props) {
    const { t, direction } = useTrans();
    const url = `/clinic/${clinic.id}/inventory-lots`;
    const archived = filters.status === "archived";
    const [editor, setEditor] = useState<Lot | "new" | null>(null);
    const [form, setForm] = useState(blank);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [confirm, setConfirm] = useState<Lot | null>(null);
    const editing = editor && editor !== "new" ? editor : null;
    const needsExpiry = editing ? editing.expiry_tracking : items.find((item) => item.id === Number(form.item_id))?.expiry_tracking;
    const available = locations.filter((location) => editing ? location.update : location.create);
    const actions = archived ? abilities.restore : abilities.update || abilities.archive;
    const close = () => { setEditor(null); setConfirm(null); setErrors({}); };
    const open = (lot?: Lot) => {
        close();
        setForm(lot ? {
            item_id: "", lot_code: lot.lot_code, manufacturer: lot.manufacturer ?? "",
            received_on: lot.received_on ?? "", expiry_date: lot.expiry_date ?? "", location_ids: lot.location_ids,
        } : blank);
        setEditor(lot ?? "new");
        window.scrollTo({ top: 0, behavior: "smooth" });
    };
    const options = {
        preserveScroll: true,
        onStart: () => { setBusy(true); setErrors({}); },
        onFinish: () => setBusy(false),
        onError: (messages: Record<string, string>) => setErrors(messages),
        onSuccess: close,
    };
    const visit = (changes: Partial<Filters>) => router.get(url, { ...filters, ...changes }, options);
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        const { item_id, lot_code, ...fields } = form;
        if (editing) router.put(`${url}/${editing.id}`, fields, options);
        else router.post(url, { ...fields, item_id, lot_code }, options);
    };
    const move = (lot: Lot) => {
        if (archived) router.post(`${url}/${lot.id}/restore`, {}, options);
        else router.delete(`${url}/${lot.id}`, options);
    };
    const sort = (key: Filters["sort"], label: string) => {
        const current = filters.sort === key;
        const Icon = !current ? ArrowUpDown : filters.dir === "asc" ? ArrowUp : ArrowDown;
        return (
            <th className="p-3 text-start" aria-sort={!current ? "none" : filters.dir === "asc" ? "ascending" : "descending"}>
                <button className="inline-flex items-center gap-1 whitespace-nowrap" disabled={busy}
                    onClick={() => visit({ sort: key, dir: current && filters.dir === "asc" ? "desc" : "asc" })}>
                    {t(label)}<Icon className="size-3.5" aria-hidden />
                </button>
            </th>
        );
    };
    const moveLabel = archived ? t("Restore") : t("Archive");
    return (
        <div dir={direction} aria-busy={busy} className="module-index min-w-0 space-y-5">
            <Head title={t("Inventory lots")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Inventory lots")} description={clinic.name} />
                {abilities.create && !archived && !editor && <Button disabled={busy} onClick={() => open()}><Plus aria-hidden />{t("Add lot")}</Button>}
            </div>
            {busy && <p role="status">{t("Loading…")}</p>}
            {editor && (
                <form onSubmit={save} className="space-y-4 rounded-xl border bg-card p-4">
                    <h2 className="font-semibold">{editing ? t("Edit lot") : t("Add lot")}</h2>
                    <fieldset disabled={busy} className="grid min-w-0 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        {editing ? <p className="break-words sm:col-span-2"><bdi>{editing.item_name}</bdi> · <bdi dir="ltr">{editing.lot_code}</bdi></p> : <>
                            <label className="grid min-w-0 gap-1">{t("Inventory item")}
                                <select name="item_id" required className={selectClass} value={form.item_id} onChange={(e) => setForm({ ...form, item_id: e.target.value })}>
                                    <option value="">{t("Choose a lot-tracked item.")}</option>
                                    {items.map((item) => <option key={item.id} value={item.id}>{item.sku} · {item.name}</option>)}
                                </select>
                                {!items.length && <span>{t("No active lot-tracked items.")}</span>}
                                <InputError message={errors.item_id} />
                            </label>
                            <label className="grid gap-1">{t("Lot code")}
                                <Input name="lot_code" dir="ltr" required maxLength={40} value={form.lot_code} onChange={(e) => setForm({ ...form, lot_code: e.target.value })} />
                                <InputError message={errors.lot_code} />
                            </label>
                        </>}
                        <label className="grid gap-1">{t("Manufacturer")}
                            <Input name="manufacturer" dir="auto" maxLength={160} value={form.manufacturer} onChange={(e) => setForm({ ...form, manufacturer: e.target.value })} />
                            <InputError message={errors.manufacturer} />
                        </label>
                        <label className="grid gap-1">{t("Received on")}
                            <Input name="received_on" type="date" dir="ltr" max={form.expiry_date || undefined} value={form.received_on} onChange={(e) => setForm({ ...form, received_on: e.target.value })} />
                            <InputError message={errors.received_on} />
                        </label>
                        <label className="grid gap-1">{t("Expiry date")}{needsExpiry && " *"}
                            <Input name="expiry_date" type="date" dir="ltr" required={needsExpiry} min={form.received_on || undefined} value={form.expiry_date} onChange={(e) => setForm({ ...form, expiry_date: e.target.value })} />
                            <InputError message={errors.expiry_date} />
                        </label>
                        <fieldset className="col-span-full grid gap-2 sm:grid-cols-2">
                            <legend className="mb-2 font-medium">{t("Stock locations")}</legend>
                            {available.length === 0 && <p className="text-muted-foreground">{t("No available locations. You can save the lot without an assignment.")}</p>}
                            {available.map((s) => <label key={s.id} className="flex items-center gap-2">
                                <input type="checkbox" checked={form.location_ids.includes(s.id)}
                                    onChange={(e) => setForm({ ...form, location_ids: e.target.checked ? [...form.location_ids, s.id] : form.location_ids.filter((id) => id !== s.id) })} />
                                <bdi>{s.branch} · {s.code} · {s.name}</bdi>
                            </label>)}
                            <InputError message={errors.location_ids} />
                        </fieldset>
                    </fieldset>
                    <div className="flex gap-2">
                        <Button disabled={busy || (!editing && !items.length)}>{t("Save")}</Button>
                        <Button type="button" disabled={busy} variant="outline" onClick={close}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
            {Object.entries(errors).filter(([field]) => !editor || !["manufacturer", "expiry_date", "received_on", "location_ids", ...(editing ? [] : ["item_id", "lot_code"])].includes(field))
                .map(([field, message]) => <InputError role="alert" key={field} message={message} />)}
            <form className="flex flex-wrap gap-2" onSubmit={(e) => { e.preventDefault(); visit({ q: String(new FormData(e.currentTarget).get("q") ?? "") }); }}>
                <Input name="q" dir="auto" type="search" maxLength={100} defaultValue={filters.q} className="w-full sm:w-72"
                    aria-label={t("Search lots, items or manufacturers")} placeholder={t("Search lots, items or manufacturers")} />
                <Button variant="outline" disabled={busy}>{t("Search")}</Button>
                <select className={selectClass} aria-label={t("Status")} disabled={busy} value={filters.status}
                    onChange={(e) => visit({ status: e.target.value as Filters["status"], location: "" })}>
                    <option value="live">{t("Current lots")}</option><option value="archived">{t("Archived")}</option>
                </select>
                {!archived && locations.length > 0 && <select className={selectClass} aria-label={t("Stock locations")} disabled={busy} value={filters.location}
                    onChange={(e) => visit({ location: e.target.value })}>
                    <option value="">{t("All locations")}</option>
                    {locations.map((s) => <option key={s.id} value={s.id}>{s.branch} · {s.code} · {s.name}</option>)}
                </select>}
            </form>
            {!lots.data.length ? <div role="status" className="grid justify-items-center gap-3 rounded-xl border border-dashed py-12 text-muted-foreground">
                <Boxes className="size-7" aria-hidden />{t("No inventory lots found.")}
            </div> : <div className="overflow-x-auto rounded-xl border">
                <table className="w-full text-start text-sm">
                    <thead className="bg-muted/50 text-start">
                        <tr>{sort("lot_code", "Lot code")}<th className="p-3 text-start">{t("Inventory item")}</th>
                            <th className="p-3 text-start">{t("Manufacturer")}</th>
                            {sort("received_on", "Received on")}{sort("expiry_date", "Expiry date")}
                            {!archived && <th className="p-3 text-start">{t("Stock locations")}</th>}
                            {actions && <th className="p-3 text-start">{t("Actions")}</th>}
                        </tr>
                    </thead>
                    <tbody>{lots.data.map((lot) => (
                        <tr className="border-t align-top" key={lot.id}>
                            <td className="p-3 font-medium"><bdi dir="ltr">{lot.lot_code}</bdi></td>
                            <td className="p-3"><bdi>{lot.item_name}</bdi><div className="text-xs text-muted-foreground"><bdi dir="ltr">{lot.sku}</bdi></div></td>
                            <td className="p-3"><bdi>{lot.manufacturer || "—"}</bdi></td>
                            <td className="whitespace-nowrap p-3"><bdi dir="ltr">{lot.received_on || "—"}</bdi></td>
                            <td className="whitespace-nowrap p-3"><bdi dir="ltr">{lot.expiry_date || "—"}</bdi></td>
                            {!archived && <td className="p-3">
                                {!lot.location_ids.length && "—"}
                                {locations.filter((s) => lot.location_ids.includes(s.id)).map((s) => <div key={s.id}>
                                    <bdi>{s.branch} · {s.name}</bdi>
                                    {lot.expiry_date && lot.expiry_date < s.today && <strong className="ms-2 text-destructive">{t("Expired")}</strong>}
                                </div>)}
                            </td>}
                            {actions && <td className="p-3"><div className="flex flex-wrap gap-1">
                                {!archived && lot.editable && <Button size="sm" variant="outline" disabled={busy} onClick={() => open(lot)}>{t("Edit")}</Button>}
                                {(archived ? abilities.restore : abilities.archive) && (confirm?.id === lot.id ? <>
                                    <Button size="sm" disabled={busy} onClick={() => move(lot)}>{t("Confirm")}</Button>
                                    <Button size="sm" variant="ghost" disabled={busy} onClick={close}>{t("Cancel")}</Button>
                                </> : <Button size="sm" variant="ghost" disabled={busy} onClick={() => { close(); setConfirm(lot); }}>{moveLabel}</Button>)}
                            </div></td>}
                        </tr>
                    ))}</tbody>
                </table>
            </div>}
            {lots.last_page > 1 && <nav aria-label={t("Pagination")} className="flex flex-wrap items-center gap-3">
                <Button variant="outline" disabled={busy || !lots.prev_page_url} onClick={() => lots.prev_page_url && router.get(lots.prev_page_url, {}, options)}>{t("Previous")}</Button>
                <bdi dir="ltr">{lots.current_page} / {lots.last_page}</bdi>
                <Button variant="outline" disabled={busy || !lots.next_page_url} onClick={() => lots.next_page_url && router.get(lots.next_page_url, {}, options)}>{t("Next")}</Button>
            </nav>}
        </div>
    );
}
