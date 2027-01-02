import { Head } from "@inertiajs/react";
import { useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Template = { id: number; event_code: string; channel: string; locale_code: string;
    subject: string; body_template: string; is_active: boolean; deleted_at?: string | null };
type Listing = { data: Template[]; current_page: number; last_page: number; total: number };
type Filters = { q?: string; status?: string; channel?: string; sort?: string };
type Props = {
    events: string[]; channels: string[]; locales: { code: string; native_name?: string; english_name: string }[];
    path: string; initial: Listing; filters: Filters; abilities: Record<string, boolean> };
type Editor = { kind: "create" } | { kind: "update" | "archive" | "restore"; row: Template };
const labels = { create: "Add template", update: "Edit template", archive: "Archive template", restore: "Restore template" };
const methods = { create: "POST", update: "PUT", archive: "DELETE", restore: "PATCH" };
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
        throw new Error((Object.values(errors ?? {}).flat()[0] as string) || "Check the notification template fields.");
    }
    if (!response.ok) throw new Error("Could not load or save notification templates.");
    return response.json();
}

export default function NotificationTemplates({ path, initial, filters, abilities: can, events, channels, locales }: Props) {
    const { t, direction } = useTrans();
    const [listing, setListing] = useState(initial);
    const [query, setQuery] = useState(filters.q ?? "");
    const [status, setStatus] = useState(filters.status ?? "current");
    const [sort, setSort] = useState(filters.sort ?? "event");
    const [channel, setChannel] = useState(filters.channel ?? "");
    const [subject, setSubject] = useState("");
    const [body, setBody] = useState("");
    const [editor, setEditor] = useState<Editor>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [saved, setSaved] = useState(false);
    const lock = useRef(false);
    const top = useRef<HTMLDivElement>(null);

    function edit(value?: Editor) {
        setError("");
        setSaved(false);
        const row = value && value.kind !== "create" ? value.row : undefined;
        setSubject(row?.subject ?? "");
        setBody(row?.body_template ?? "");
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
            setError(e instanceof Error && !(e instanceof TypeError) ? e.message : "Could not load or save notification templates.");
        } finally {
            lock.current = false;
            setBusy(false);
        }
    }

    async function load(page: number) {
        const params = new URLSearchParams({ q: query.trim(), status, channel, sort, page: String(page) });
        setListing(await request(path + "?" + params));
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!editor) return;
        const form = new FormData(event.currentTarget);
        const data = editor.kind === "archive" || editor.kind === "restore" ? {} : {
            event_code: form.get("event_code"), channel: form.get("channel"), locale_code: form.get("locale_code"),
            subject, body_template: body, is_active: form.has("is_active"),
        };
        const target = editor.kind === "create" ? path : path + "/" + editor.row.id + (editor.kind === "restore" ? "/restore" : "");
        void run(async () => {
            await request(target, methods[editor.kind], data);
            setEditor(undefined);
            setSaved(true);
            await load(1);
        });
    }

    const names: Record<string, string> = {
        appointment_reminder: t("Appointment reminder"), appointment_confirmed: t("Appointment confirmed"),
        appointment_cancelled: t("Appointment cancelled"), email: t("Email"), sms: t("SMS"), whatsapp: t("WhatsApp"),
    };
    const options = (values: string[]) => values.map(v => <option key={v} value={v}>{names[v] ?? v}</option>);
    const samples: Record<string, string> = { clinic_name: t("Demo clinic"), appointment_date: "2027-01-15", appointment_time: "09:30" };
    const preview = (value: string) => value.replace(/\{\{(clinic_name|appointment_date|appointment_time)\}\}/g, (_, key) => samples[key]);
    const current = editor && editor.kind !== "create" ? editor.row : undefined;
    if (error === "Access denied") return <main className="p-6" dir={direction}><p role="alert">{t(error)}</p></main>;

    return <main dir={direction} className="module-index text-sm wrap-anywhere">
        <Head title={t("Notification templates")} />
        <div ref={top} className="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 className="text-2xl font-semibold">{t("Notification templates")}</h1>
                <p className="text-muted-foreground">{t("Manage messages by event, channel and language.")}</p>
            </div>
            {can.create && !editor && <Button disabled={busy} className={button} onClick={() => edit({ kind: "create" })}>{t(labels.create)}</Button>}
        </div>
        {busy && <p role="status">{t("Loading…")}</p>}
        {error && <p role="alert" className="text-destructive">{t(error)}</p>}
        {saved && <p role="status">{t("Template saved.")}</p>}
        {editor ? <form onSubmit={submit} autoComplete="off">
            <fieldset disabled={busy} className="grid min-w-0 gap-4 rounded-xl border p-5 sm:grid-cols-2">
                <legend className="px-2 text-lg font-semibold">{t(labels[editor.kind])}</legend>
                {editor.kind === "create" || editor.kind === "update" ? <>
                    <label className="min-w-0">{t("Event")}<select className={control} name="event_code" required defaultValue={current?.event_code}>{options(events)}</select></label>
                    <label className="min-w-0">{t("Channel")}<select className={control} name="channel" required defaultValue={current?.channel}>{options(channels)}</select></label>
                    <label className="min-w-0">{t("Language")}<select className={control} name="locale_code" required defaultValue={current?.locale_code ?? ""}>
                        <option value="">{t("Select language")}</option>
                        {locales.map(l => <option key={l.code} value={l.code}>{l.native_name || l.english_name}</option>)}
                    </select></label>
                    <label className="flex items-center gap-2"><input name="is_active" type="checkbox" defaultChecked={current?.is_active ?? false} />{t("Active")}</label>
                    <label className="sm:col-span-2">{t("Subject")}<Input dir="auto" name="subject" required maxLength={160} value={subject}
                        onChange={e => setSubject(e.target.value)} /></label>
                    <label className="sm:col-span-2">{t("Message")}<textarea className={control} name="body_template" rows={4} dir="auto" required
                        value={body} onChange={e => setBody(e.target.value)} /></label>
                    <p className="text-muted-foreground sm:col-span-2">{t("Available placeholders")} <bdi dir="ltr">{"{{clinic_name}} · {{appointment_date}} · {{appointment_time}}"}</bdi></p>
                    <section className="min-w-0 rounded-lg bg-muted p-4 sm:col-span-2">
                        <h2 className="mb-2 text-sm text-muted-foreground">{t("Preview with sample data")}</h2>
                        <p dir="auto" className="font-semibold">{preview(subject)}</p>
                        <p dir="auto" className="whitespace-pre-wrap">{preview(body)}</p>
                    </section>
                </> : <div className="sm:col-span-2">
                    <p><bdi>{current?.subject}</bdi> · <bdi>{current?.locale_code}</bdi></p>
                    <p>{t(editor.kind === "archive" ? "Archive this template?" : "Restore this template as inactive?")}</p>
                </div>}
                <div className="flex flex-wrap gap-2 sm:col-span-2">
                    <Button type="submit" className={button}>{t(editor.kind === "create" || editor.kind === "update" ? "Save" : labels[editor.kind])}</Button>
                    <Button type="button" variant="outline" onClick={() => edit()}>{t("Cancel")}</Button>
                </div>
            </fieldset>
        </form> : <>
            <form onSubmit={(e) => { e.preventDefault(); void run(() => load(1)); }}>
                <fieldset disabled={busy} className="grid min-w-0 items-end gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-5">
                    <label>{t("Search templates")}<Input className="mt-1" dir="auto" type="search" maxLength={180} value={query}
                        onChange={(e) => setQuery(e.target.value)} /></label>
                    {can.view && <label>{t("Status")}<select className={control} value={status} onChange={(e) => setStatus(e.target.value)}>
                        <option value="current">{t("Current")}</option>
                        <option value="active">{t("Active")}</option>
                        <option value="inactive">{t("Inactive")}</option>
                        <option value="archived">{t("Archived")}</option>
                    </select></label>}
                    <label>{t("Channel")}<select className={control} value={channel} onChange={e => setChannel(e.target.value)}>
                        <option value="">{t("All channels")}</option>{options(channels)}
                    </select></label>
                    <label>{t("Sort")}<select className={control} value={sort} onChange={(e) => setSort(e.target.value)}>
                        <option value="event">{t("Event")}</option><option value="subject">{t("Subject")}</option>
                        <option value="newest">{t("Newest first")}</option>
                    </select></label>
                    <Button type="submit">{t("Search")}</Button>
                </fieldset>
            </form>
            {!listing.data.length && !busy && <p role="status" className="py-12 text-center text-muted-foreground">{t("No notification templates found.")}</p>}
            {listing.data.length > 0 && <div className="divide-y rounded-xl border">
                {listing.data.map((row) => <article key={row.id} className="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div className="min-w-0">
                        <h2 className="font-semibold"><bdi>{row.subject}</bdi></h2>
                        <p className="text-muted-foreground">{names[row.event_code] ?? row.event_code} · {names[row.channel] ?? row.channel} · <bdi>{row.locale_code}</bdi></p>
                        <p dir="auto" className="mt-2 whitespace-pre-wrap">{row.body_template}</p>
                        {!row.deleted_at && <p className="mt-2 font-medium">{t(row.is_active ? "Active" : "Inactive")}</p>}
                    </div>
                    {can.view && <div className="flex flex-wrap items-center gap-2">
                        {row.deleted_at && <span className="rounded-md bg-muted px-2 py-1 text-xs">{t("Archived")}</span>}
                        {row.deleted_at ? can.restore && <Button className={button} disabled={busy} variant="outline"
                            onClick={() => edit({ kind: "restore", row })}>{t(labels.restore)}</Button> : <>
                            {can.update && <Button disabled={busy} variant="outline" onClick={() => edit({ kind: "update", row })}>{t("Edit")}</Button>}
                            {can.archive && !row.is_active && <Button className={button} disabled={busy} variant="outline"
                                onClick={() => edit({ kind: "archive", row })}>{t(labels.archive)}</Button>}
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
