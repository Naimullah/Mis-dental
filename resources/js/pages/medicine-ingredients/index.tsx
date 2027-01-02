import { Head } from "@inertiajs/react";
import { useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Link = { medicine_id: number; ingredient_id: number; code: string; generic_name: string; name: string; deleted_at?: string | null; version?: string; eligible?: number };
type Listing = { data: Link[]; current_page: number; last_page: number; total: number };
type Filters = { q?: string; status?: string; sort?: string };
type Props = {
    medicines: { id: number; code: string; generic_name: string }[];
    ingredients: { id: number; name: string }[];
    path: string; initial: Listing; filters: Filters; abilities: Record<string, boolean> };
type Editor = { kind: "create" } | { kind: "replace" | "remove" | "restore"; row: Link };
const labels = { create: "Link ingredient", replace: "Replace ingredient", remove: "Remove link", restore: "Restore link" };
const methods = { create: "POST", replace: "PUT", remove: "DELETE", restore: "PATCH" };
const control = "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const button = "h-auto max-w-full whitespace-normal";

async function request(path: string, method = "GET", data?: object) {
    const csrf = document.cookie.split("; ").find((cookie) => cookie.startsWith("XSRF-TOKEN="))?.slice(11);
    const response = await fetch(path, {
        method, cache: "no-store",
        headers: { Accept: "application/json", "Content-Type": "application/json", "X-XSRF-TOKEN": decodeURIComponent(csrf ?? "") },
        body: data ? JSON.stringify(data) : undefined,
    });
    if (response.redirected || [401, 403, 419].includes(response.status)) throw new Error("Access denied");
    if (response.status === 422) {
        const { errors } = await response.json();
        throw new Error((Object.values(errors ?? {}).flat()[0] as string) || "Check the medicine and ingredient.");
    }
    if (!response.ok) throw new Error("Could not load or save medicine ingredients.");
    return response.json();
}

export default function MedicineIngredients({ path, initial, filters, abilities: can, medicines, ingredients }: Props) {
    const { t, direction } = useTrans();
    const [listing, setListing] = useState(initial);
    const [query, setQuery] = useState(filters.q ?? "");
    const [status, setStatus] = useState(filters.status ?? "current");
    const [sort, setSort] = useState(filters.sort ?? "medicine");
    const [editor, setEditor] = useState<Editor>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [saved, setSaved] = useState(false);
    const lock = useRef(false);
    const top = useRef<HTMLDivElement>(null);

    function edit(value?: Editor) {
        setError("");
        setSaved(false);
        setEditor(value);
        top.current?.scrollIntoView?.();
    }

    async function run(work: () => Promise<void>) {
        if (lock.current) return;
        lock.current = true;
        setBusy(true);
        setError("");
        setSaved(false);
        try {
            await work();
        } catch (e) {
            setError(e instanceof Error && !(e instanceof TypeError) ? e.message : "Could not load or save medicine ingredients.");
        } finally {
            lock.current = false;
            setBusy(false);
        }
    }

    async function load(page: number) {
        const params = new URLSearchParams({ q: query.trim(), status, sort, page: String(page) });
        setListing(await request(path + "?" + params));
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!editor) return;
        const form = new FormData(event.currentTarget);
        const data = editor.kind === "create"
            ? { medicine_id: form.get("medicine_id"), ingredient_id: form.get("ingredient_id") }
            : { version: editor.row.version, ...(editor.kind === "replace" ? { replacement_id: form.get("replacement_id") } : {}) };
        const target = editor.kind === "create" ? path : path + "/" + editor.row.medicine_id + "/" + editor.row.ingredient_id
            + (editor.kind === "restore" ? "/restore" : "");
        void run(async () => {
            await request(target, methods[editor.kind], data);
            setEditor(undefined);
            setSaved(true);
            await load(1);
        });
    }

    const current = editor && editor.kind !== "create" ? editor.row : undefined;
    if (error === "Access denied") return <main className="p-6" dir={direction}><p role="alert">{t(error)}</p></main>;

    return <main dir={direction} className="module-index text-sm wrap-anywhere">
        <Head title={t("Medicine ingredients")} />
        <div ref={top} className="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 className="text-2xl font-semibold">{t("Medicine ingredients")}</h1>
                <p className="text-muted-foreground">{t(can.view ? "Shared medicine catalog" : "Active medicines")}</p>
            </div>
            {can.create && !editor && <Button disabled={busy} className={button} onClick={() => edit({ kind: "create" })}>{t(labels.create)}</Button>}
        </div>
        {busy && <p role="status">{t("Loading…")}</p>}
        {error && <p role="alert" className="text-destructive">{t(error)}</p>}
        {saved && <p role="status">{t("Link saved.")}</p>}
        {editor ? <form onSubmit={submit} autoComplete="off">
            <fieldset disabled={busy} className="grid min-w-0 gap-4 rounded-xl border p-5 sm:grid-cols-2">
                <legend className="px-2 text-lg font-semibold">{t(labels[editor.kind])}</legend>
                {current && <p className="sm:col-span-2"><bdi>{current.code} · {current.generic_name}</bdi> — <bdi>{current.name}</bdi></p>}
                {editor.kind === "create" && <label className="min-w-0">{t("Medicine")}
                    <select className={control} name="medicine_id" required defaultValue="">
                        <option value="">{t("Select medicine")}</option>
                        {medicines.map(m => <option key={m.id} value={m.id}>{m.code} · {m.generic_name}</option>)}
                    </select>
                </label>}
                {editor.kind === "create" || editor.kind === "replace" ? <label className="min-w-0">{t("Ingredient")}
                    <select className={control} name={current ? "replacement_id" : "ingredient_id"} required defaultValue="">
                        <option value="">{t("Select ingredient")}</option>
                        {ingredients.filter(i => i.id !== current?.ingredient_id).map(i => <option key={i.id} value={i.id}>{i.name}</option>)}
                    </select>
                </label> : <p className="sm:col-span-2">{t(editor.kind === "remove"
                    ? "Remove this link and keep its history?" : "Restore this link?")}</p>}
                <div className="flex flex-wrap gap-2 sm:col-span-2">
                    <Button type="submit" className={button}>{t(editor.kind === "create" || editor.kind === "replace" ? "Save" : labels[editor.kind])}</Button>
                    <Button type="button" variant="outline" onClick={() => edit()}>{t("Cancel")}</Button>
                </div>
            </fieldset>
        </form> : <>
            <form onSubmit={(e) => { e.preventDefault(); void run(() => load(1)); }}>
                <fieldset disabled={busy} className="grid min-w-0 items-end gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-4">
                    <label>{t("Medicine or ingredient")}<Input className="mt-1" dir="auto" type="search" maxLength={180} value={query}
                        onChange={(e) => setQuery(e.target.value)} /></label>
                    {can.view && <label>{t("Status")}<select className={control} value={status} onChange={(e) => setStatus(e.target.value)}>
                        <option value="current">{t("Current")}</option>
                        <option value="removed">{t("Removed")}</option>
                    </select></label>}
                    <label>{t("Sort")}<select className={control} value={sort} onChange={(e) => setSort(e.target.value)}>
                        <option value="medicine">{t("Medicine")}</option>
                        <option value="ingredient">{t("Ingredient")}</option>
                    </select></label>
                    <Button type="submit">{t("Search")}</Button>
                </fieldset>
            </form>
            {!listing.data.length && !busy && <p role="status" className="py-12 text-center text-muted-foreground">{t("No medicine ingredients found.")}</p>}
            {listing.data.length > 0 && <div className="divide-y rounded-xl border">
                {listing.data.map((row) => <article key={row.medicine_id + ":" + row.ingredient_id} className="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div className="min-w-0">
                        <h2 className="font-semibold"><bdi>{row.generic_name}</bdi> · <bdi>{row.code}</bdi></h2>
                        <p><bdi>{row.name}</bdi></p>
                        {can.view && !row.eligible && <p className="text-muted-foreground">{t("Inactive or archived")}</p>}
                    </div>
                    {can.view && <div className="flex flex-wrap items-center gap-2">
                        {row.deleted_at && <span className="rounded-md bg-muted px-2 py-1 text-xs">{t("Removed")}</span>}
                        {row.deleted_at ? can.restore && !!row.eligible && <Button className={button} disabled={busy} variant="outline"
                            onClick={() => edit({ kind: "restore", row })}>{t(labels.restore)}</Button> : <>
                            {can.replace && !!row.eligible && <Button className={button} disabled={busy} variant="outline" onClick={() => edit({ kind: "replace", row })}>{t(labels.replace)}</Button>}
                            {can.remove && <Button className={button} disabled={busy} variant="outline"
                                onClick={() => edit({ kind: "remove", row })}>{t(labels.remove)}</Button>}
                        </>}
                    </div>}
                </article>)}
            </div>}
            {listing.last_page > 1 && <nav className="flex flex-wrap items-center justify-between gap-2">
                <Button variant="outline" disabled={busy || listing.current_page <= 1} onClick={() => run(() => load(listing.current_page - 1))}>{t("Previous")}</Button>
                <bdi>{listing.current_page} / {listing.last_page}</bdi>
                <Button variant="outline" disabled={busy || listing.current_page >= listing.last_page} onClick={() => run(() => load(listing.current_page + 1))}>{t("Next")}</Button>
            </nav>}
        </>}
    </main>;
}
