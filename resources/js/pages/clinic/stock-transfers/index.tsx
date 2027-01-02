import { Head, router } from "@inertiajs/react";
import { ArrowDown, ArrowUp, ArrowLeftRight, Plus } from "lucide-react";
import { useState } from "react";
import Heading from "@/components/heading";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Status = "requested" | "approved" | "shipped" | "received" | "cancelled";
type Action = "archive" | "restore" | "cancel" | "approve" | "ship" | "receive";
type Line = { item_id: number; name: string; lot_id?: number | null; lot_code?: string | null; quantity: string; base_unit_code: string };
type Transfer = {
    id: number;
    transfer_no: string;
    status: Status;
    from_location_id: number;
    to_location_id: number;
    from: string;
    from_branch: string;
    to: string;
    to_branch: string;
    outgoing: boolean;
    incoming?: boolean;
    items?: Line[];
    available?: Line[];
};
type Location = { id: number; name: string; branch: string; own: boolean };
type Filters = {
    q: string;
    status: Status | "all" | "archived";
    direction: "all" | "out" | "in";
    sort: "id" | "transfer_no" | "status";
    dir: "asc" | "desc";
};
type Props = {
    clinic: { id: number; name: string };
    branch: { id: number; name: string };
    transfers: Paginated<Transfer>;
    locations: Location[];
    abilities: Record<"view" | "create" | "update" | "approve" | "cancel", boolean> & {post?: boolean};
    filters: Filters;
};

const selectClass = "block h-9 w-full min-w-0 rounded-md border bg-background px-2 text-sm";
const field = (data: FormData, name: string) => {
    const value = data.get(name);
    return typeof value === "string" ? value : "";
};

export default function StockTransfers({ clinic, branch, transfers, locations, abilities, filters }: Props) {
    const { t, direction } = useTrans();
    const base = `/clinics/${clinic.id}/branches/${branch.id}/stock-transfers`;
    const archived = filters.status === "archived";
    const states = {
        requested: t("Requested"), approved: t("Approved"), shipped: t("Shipped"),
        received: t("Received"), cancelled: t("Cancelled"),
    };
    const actions = { approve: t("Approve"), ship: t("Ship"), receive: t("Receive"), cancel: t("Cancel transfer"), archive: t("Archive"), restore: t("Restore") };
    const [editor, setEditor] = useState<Transfer | "new" | null>(null);
    const [confirm, setConfirm] = useState<{ id: number; action: Action } | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const editing = editor && editor !== "new" ? editor : null;
    const close = () => { setEditor(null); setConfirm(null); setErrors({}); };
    const options = {
        preserveScroll: true,
        onStart: () => { setBusy(true); setErrors({}); },
        onFinish: () => setBusy(false),
        onError: (messages: Record<string, string>) => setErrors(messages),
        onSuccess: close,
    };
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, options);
    const submit = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        const fields = {
            from_location_id: field(data, "from_location_id"),
            to_location_id: field(data, "to_location_id"),
        };
        if (editing) router.put(`${base}/${editing.id}`, fields, options);
        else router.post(base, { ...fields, transfer_no: field(data, "transfer_no") }, options);
    };
    const change = (id: number, action: Action) => {
        const path = `${base}/${id}`;
        if (action === "archive") router.delete(path, options);
        if (action === "restore") router.post(`${path}/restore`, {}, options);
        if (["cancel", "approve", "ship", "receive"].includes(action)) router.patch(`${path}/${action}`, {}, options);
    };
    const ask = (id: number, action: Action) => (
        <Button size="sm" variant="outline" disabled={busy} onClick={() => { close(); setConfirm({ id, action }); }}>
            {actions[action]}
        </Button>
    );
    const place = (name: "from_location_id" | "to_location_id", label: string) => (
        <label className="min-w-0">{label}
            <select className={selectClass} name={name} required defaultValue={editing?.[name] ?? ""} aria-invalid={!!errors[name]}>
                <option value="">{t("Choose a location")}</option>
                {locations.map((location) => <option key={location.id} value={location.id}>{location.name} — {location.branch}</option>)}
            </select>
        </label>
    );
    const unavailable = (label: string) => <Button size="sm" disabled aria-describedby="transfer-help">{label}</Button>;
    return (
        <div dir={direction} aria-busy={busy} className="module-index">
            <Head title={t("Stock transfers")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Stock transfers")} description={`${clinic.name} · ${branch.name}`} />
                {abilities.create && !archived && !editor && (
                    <Button disabled={busy} onClick={() => { close(); setEditor("new"); }}>
                        <Plus />{t("New stock transfer")}
                    </Button>
                )}
            </div>
            {busy && <p role="status">{t("Loading…")}</p>}
            {Object.keys(errors).length > 0 && <ul role="alert" className="space-y-1 text-sm text-destructive">
                {Object.entries(errors).map(([field, message]) => <li key={field}>{message}</li>)}
            </ul>}
            {editor && (
                <form key={editing?.id ?? "new"} onSubmit={submit} className="space-y-4 rounded-xl border p-4">
                    <h3 className="font-semibold">{editing ? <>{t("Edit transfer")} · <bdi>{editing.transfer_no}</bdi></> : t("New stock transfer")}</h3>
                    {locations.length < 2 && <p role="status" className="text-sm">{t("A transfer needs two active stock locations.")}</p>}
                    <fieldset disabled={busy} className="grid min-w-0 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        {!editing && <label>{t("Transfer number")}
                            <Input name="transfer_no" dir="ltr" maxLength={40} required aria-invalid={!!errors.transfer_no} />
                        </label>}
                        {place("from_location_id", t("From location"))}
                        {place("to_location_id", t("To location"))}
                    </fieldset>
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={busy} type="submit">{t("Save")}</Button>
                        <Button disabled={busy} type="button" variant="ghost" onClick={close}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
            <form className="flex flex-wrap items-end gap-3 text-sm" onSubmit={(event) => {
                event.preventDefault();
                visit({ q: field(new FormData(event.currentTarget), "q") });
            }}>
                <label className="grow">{t("Transfer number or location")}
                    <Input name="q" type="search" dir="auto" defaultValue={filters.q} maxLength={100} disabled={busy} />
                </label>
                <Button type="submit" disabled={busy} variant="outline">{t("Search")}</Button>
                <label>{t("Status")}
                    <select className={selectClass} disabled={busy} value={filters.status}
                        onChange={(e) => visit({ status: e.target.value as Filters["status"] })}>
                        <option value="all">{t("All")}</option>
                        {Object.entries(states).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label>{t("Direction")}
                    <select className={selectClass} disabled={busy} value={filters.direction}
                        onChange={(e) => visit({ direction: e.target.value as Filters["direction"] })}>
                        <option value="all">{t("All")}</option>
                        <option value="out">{t("Outgoing")}</option>
                        <option value="in">{t("Incoming")}</option>
                    </select>
                </label>
                <label>{t("Sort by")}
                    <select className={selectClass} disabled={busy} value={filters.sort}
                        onChange={(e) => visit({ sort: e.target.value as Filters["sort"] })}>
                        <option value="id">{t("Newest")}</option>
                        <option value="transfer_no">{t("Transfer number")}</option>
                        <option value="status">{t("Status")}</option>
                    </select>
                </label>
                <Button type="button" variant="outline" disabled={busy} aria-label={filters.dir === "asc" ? t("Descending") : t("Ascending")}
                    onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? <ArrowUp /> : <ArrowDown />}
                </Button>
            </form>
            {!transfers.data.length ? (
                <div className="grid justify-items-center gap-2 rounded-xl border border-dashed py-12 text-muted-foreground">
                    <ArrowLeftRight />{t("No stock transfers found.")}
                </div>
            ) : (
                <ul className="divide-y rounded-xl border">
                    {transfers.data.map((transfer) => {
                        const requested = transfer.status === "requested";
                        const lines = transfer.items ?? [];
                        const available = (transfer.available ?? []).filter(option => !lines.some(line =>
                            line.item_id === option.item_id && line.lot_id === option.lot_id));
                        const describe = (line: Line) => [line.name, line.lot_code, line.quantity + " " + line.base_unit_code].filter(Boolean).join(" · ");
                        return <li key={transfer.id} className="flex flex-wrap items-center justify-between gap-4 p-4">
                            <div className="min-w-0 space-y-1 wrap-anywhere">
                                <div className="flex flex-wrap items-center gap-2">
                                    <strong><bdi>{transfer.transfer_no}</bdi></strong>
                                    <span className="rounded-md bg-muted px-2 py-1 text-xs">{archived ? t("Archived") : states[transfer.status]}</span>
                                </div>
                                <p className="text-sm">{t("From location")}: <bdi>{transfer.from}</bdi> — <bdi>{transfer.from_branch}</bdi></p>
                                <p className="text-sm">{t("To location")}: <bdi>{transfer.to}</bdi> — <bdi>{transfer.to_branch}</bdi></p>
                                {lines.map((line, i) => <p key={i}><bdi>{describe(line)}</bdi></p>)}
                                {!archived && requested && transfer.outgoing && abilities.update && available.length > 0 &&
                                    <form className="flex flex-wrap gap-2 items-end" onSubmit={(event) => {
                                        event.preventDefault();
                                        const data = new FormData(event.currentTarget);
                                        const chosen = available[Number(field(data, "item"))];
                                        if (!chosen || busy) return;
                                        router.post(base + "/" + transfer.id + "/items", {
                                            item_id: chosen.item_id, lot_id: chosen.lot_id ?? null,
                                            quantity_base: field(data, "quantity_base"),
                                        }, options);
                                    }}>
                                        <label>{t("Item")}<select name="item" required className={selectClass} defaultValue="">
                                            <option value=""/>
                                            {available.map((line, i) => <option key={i} value={i}>{describe(line)}</option>)}
                                        </select></label>
                                        <label>{t("Quantity")}<Input inputMode="decimal" required name="quantity_base" /></label>
                                        <Button disabled={busy} size="sm">{t("Add item")}</Button>
                                    </form>}
                            </div>
                            <div className="flex min-w-0 flex-wrap items-center gap-2">
                                {confirm?.id === transfer.id ? <>
                                    <span className="text-sm">{actions[confirm.action]} · <bdi>{transfer.transfer_no}</bdi></span>
                                    <Button size="sm" disabled={busy} onClick={() => change(transfer.id, confirm.action)}>{t("Confirm")}</Button>
                                    <Button size="sm" variant="ghost" disabled={busy} onClick={close}>{t("Cancel")}</Button>
                                </> : archived ? abilities.update && ask(transfer.id, "restore") : <>
                                    {requested && !lines.length && abilities.update && <Button size="sm" disabled={busy} variant="outline"
                                        onClick={() => { close(); setEditor(transfer); window.scrollTo({ top: 0 }); }}>{t("Edit")}</Button>}
                                    {requested && abilities.approve && transfer.outgoing && (lines.length ? ask(transfer.id, "approve") : unavailable(t("Approve")))}
                                    {transfer.status === "approved" && abilities.post && transfer.outgoing && ask(transfer.id, "ship")}
                                    {transfer.status === "shipped" && abilities.post && transfer.incoming && ask(transfer.id, "receive")}
                                    {(requested || transfer.status === "approved") && abilities.cancel && ask(transfer.id, "cancel")}
                                    {requested && abilities.update && ask(transfer.id, "archive")}
                                </>}
                            </div>
                        </li>;
                    })}
                </ul>
            )}
            {!archived && transfers.data.some((row) => row.status !== "received" && row.status !== "cancelled") &&
                <p id="transfer-help" className="text-sm text-muted-foreground">{t("Add at least one line before posting.")}</p>}
            {transfers.last_page > 1 && <nav aria-label={t("Pagination")} className="flex items-center gap-3">
                <Button variant="outline" disabled={busy || !transfers.prev_page_url} onClick={() => transfers.prev_page_url && router.get(transfers.prev_page_url, {}, options)}>{t("Previous")}</Button>
                <bdi dir="ltr">{transfers.current_page} / {transfers.last_page}</bdi>
                <Button variant="outline" disabled={busy || !transfers.next_page_url} onClick={() => transfers.next_page_url && router.get(transfers.next_page_url, {}, options)}>{t("Next")}</Button>
            </nav>}
        </div>
    );
}
