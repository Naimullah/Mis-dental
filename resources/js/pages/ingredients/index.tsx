import { Head } from "@inertiajs/react";
import { useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Ingredient = { id: number; name: string; deleted_at?: string | null };
type Listing = { data: Ingredient[]; current_page: number; last_page: number; total: number };
type Filters = { q?: string; status?: string; sort?: string };
type Props = { path: string; initial: Listing; filters: Filters; abilities: Record<string, boolean> };
type Editor = { kind: "create" } | { kind: "update" | "delete" | "restore"; row: Ingredient };
const labels = { create: "Add ingredient", update: "Edit ingredient", delete: "Archive ingredient", restore: "Restore ingredient" };
const methods = { create: "POST", update: "PUT", delete: "DELETE", restore: "PATCH" };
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
        throw new Error((Object.values(errors ?? {}).flat()[0] as string) || "Check the ingredient fields.");
    }
    if (!response.ok) throw new Error("Could not load or save ingredients.");
    return response.json();
}

export default function Ingredients({ path, initial, filters, abilities: can }: Props) {
    const { t, direction } = useTrans();
    const [listing, setListing] = useState(initial);
    const [query, setQuery] = useState(filters.q ?? "");
    const [status, setStatus] = useState(filters.status ?? "current");
    const [sort, setSort] = useState(filters.sort ?? "name");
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
            setError(e instanceof Error && !(e instanceof TypeError) ? e.message : "Could not load or save ingredients.");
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
        const data = editor.kind === "delete" || editor.kind === "restore" ? {} : {
            name: form.get("name"),
        };
        const target = editor.kind === "create" ? path : path + "/" + editor.row.id + (editor.kind === "restore" ? "/restore" : "");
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
        <Head title={t("Ingredients")} />
        <div ref={top} className="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 className="text-2xl font-semibold">{t("Ingredients")}</h1>
                <p className="text-muted-foreground">{t(can.view ? "Shared ingredient catalog" : "Active ingredients")}</p>
            </div>
            {can.create && !editor && <Button disabled={busy} className={button} onClick={() => edit({ kind: "create" })}>{t(labels.create)}</Button>}
        </div>
        {busy && <p role="status">{t("Loading…")}</p>}
        {error && <p role="alert" className="text-destructive">{t(error)}</p>}
        {saved && <p role="status">{t("Ingredient saved.")}</p>}
        {editor ? <form onSubmit={submit} autoComplete="off">
            <fieldset disabled={busy} className="grid min-w-0 gap-4 rounded-xl border p-5 sm:grid-cols-2">
                <legend className="px-2 text-lg font-semibold">{t(labels[editor.kind])}</legend>
                {current && editor.kind !== "update" && <p className="sm:col-span-2"><bdi>{current.name}</bdi></p>}
                {editor.kind === "create" || editor.kind === "update" ? <>
                    <label className="sm:col-span-2">{t("Ingredient name")}<Input name="name" dir="auto" className="mt-1" maxLength={180}
                        required defaultValue={current?.name ?? ""} /></label>
                </> : <p className="sm:col-span-2">{t(editor.kind === "delete"
                    ? "Archive this ingredient and keep its name reserved?" : "Restore this ingredient to the catalog?")}</p>}
                <div className="flex flex-wrap gap-2 sm:col-span-2">
                    <Button type="submit" className={button}>{t(editor.kind === "create" || editor.kind === "update" ? "Save" : labels[editor.kind])}</Button>
                    <Button type="button" variant="outline" onClick={() => edit()}>{t("Cancel")}</Button>
                </div>
            </fieldset>
        </form> : <>
            <form onSubmit={(e) => { e.preventDefault(); void run(() => load(1)); }}>
                <fieldset disabled={busy} className="grid min-w-0 items-end gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-4">
                    <label>{t("Ingredient name")}<Input className="mt-1" dir="auto" type="search" maxLength={180} value={query}
                        onChange={(e) => setQuery(e.target.value)} /></label>
                    {can.view && <label>{t("Status")}<select className={control} value={status} onChange={(e) => setStatus(e.target.value)}>
                        <option value="current">{t("Current")}</option>
                        <option value="archived">{t("Archived")}</option>
                    </select></label>}
                    <label>{t("Sort")}<select className={control} value={sort} onChange={(e) => setSort(e.target.value)}>
                        <option value="name">{t("Name ascending")}</option><option value="descending">{t("Name descending")}</option>
                        <option value="newest">{t("Newest first")}</option>
                    </select></label>
                    <Button type="submit">{t("Search")}</Button>
                </fieldset>
            </form>
            {!listing.data.length && !busy && <p role="status" className="py-12 text-center text-muted-foreground">{t("No ingredients found.")}</p>}
            {listing.data.length > 0 && <div className="divide-y rounded-xl border">
                {listing.data.map((row) => <article key={row.id} className="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div className="min-w-0">
                        <h2 className="font-semibold"><bdi>{row.name}</bdi></h2>
                    </div>
                    {can.view && <div className="flex flex-wrap items-center gap-2">
                        {row.deleted_at && <span className="rounded-md bg-muted px-2 py-1 text-xs">{t("Archived")}</span>}
                        {row.deleted_at ? can.restore && <Button className={button} disabled={busy} variant="outline"
                            onClick={() => edit({ kind: "restore", row })}>{t(labels.restore)}</Button> : <>
                            {can.update && <Button disabled={busy} variant="outline" onClick={() => edit({ kind: "update", row })}>{t("Edit")}</Button>}
                            {can.delete && <Button className={button} disabled={busy} variant="outline"
                                onClick={() => edit({ kind: "delete", row })}>{t(labels.delete)}</Button>}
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
