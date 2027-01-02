import { Head } from "@inertiajs/react";
import { useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Delivery = {
    id: number; channel: string; recipient_masked: string; locale_code_snapshot: string | null;
    status: string; attempted_at: string; delivered_at: string | null; error_code: string | null;
};
type Listing = { data: Delivery[]; current_page: number; last_page: number; total: number };
type Filters = { id?: string; status?: string; channel?: string; sort?: string };
type Props = {
    path: string; branchName: string; events: string[]; channels: string[];
    initial: Listing; filters: Filters; abilities: Record<string, boolean>;
};
const labels = {
    queue: "Queue delivery", accept: "Simulate acceptance", confirm: "Simulate delivery",
    fail: "Simulate failure", cancel: "Cancel delivery",
};
type Action = Exclude<keyof typeof labels, "queue">;
type Editor = { kind: "queue"; key: string } | { kind: Action; row: Delivery };
const statuses = ["queued", "sent", "delivered", "failed", "cancelled"];
const errors = ["unreachable", "rejected", "timeout"];
const actions: Record<string, Action[]> = { queued: ["accept", "fail", "cancel"], sent: ["confirm", "fail"] };
const control = "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const button = "h-auto max-w-full whitespace-normal";

async function request(path: string, method = "GET", data?: object) {
    const csrf = document.cookie.split("; ").find((cookie) => cookie.startsWith("XSRF-TOKEN="))?.slice(11);
    const response = await fetch(path, {
        method, cache: "no-store",
        headers: { Accept: "application/json", "Content-Type": "application/json", "X-XSRF-TOKEN": decodeURIComponent(csrf ?? "") },
        body: data ? JSON.stringify(data) : undefined,
    });
    if (response.redirected || [401, 403, 404, 419].includes(response.status)) throw new Error("Access denied");
    if (response.status === 422) {
        const { errors } = await response.json();
        throw new Error((Object.values(errors ?? {}).flat()[0] as string) || "Check the delivery fields.");
    }
    if (!response.ok) throw new Error("Could not load or save deliveries.");
    return response.json();
}

export default function NotificationDeliveries({ path, branchName, initial, filters, abilities: can, channels, events }: Props) {
    const { t, direction } = useTrans();
    const [listing, setListing] = useState(initial);
    const [editor, setEditor] = useState<Editor>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [saved, setSaved] = useState<number>();
    const top = useRef<HTMLDivElement>(null);
    const lock = useRef(false);
    const applied = useRef(new URLSearchParams(Object.entries(filters).filter(([,v]) => !!v)));
    const names: Record<string, string> = {
        appointment_reminder: t("Appointment reminder"), appointment_confirmed: t("Appointment confirmed"),
        appointment_cancelled: t("Appointment cancelled"), email: t("Email"), sms: t("SMS"), whatsapp: t("WhatsApp"),
        queued: t("Queued"), sent: t("Sent"), delivered: t("Delivered"), failed: t("Failed"), cancelled: t("Cancelled"),
        timeout: t("Timeout"), rejected: t("Rejected"), unreachable: t("Unreachable"),
    };
    const options = (values: string[]) => values.map(v => <option key={v} value={v}>{names[v] ?? v}</option>);

    function edit(value?: Editor) {
        setError("");
        setSaved(undefined);
        setEditor(value);
        top.current?.scrollIntoView?.();
    }

    async function run(work: () => Promise<void>) {
        if (lock.current) return;
        lock.current = true;
        setBusy(true);
        setError("");
        setSaved(undefined);
        try {
            await work();
        } catch (e) {
            setError(e instanceof Error && !(e instanceof TypeError) ? e.message : "Could not load or save deliveries.");
        } finally {
            lock.current = false;
            setBusy(false);
        }
    }

    async function load(page: number, params = applied.current) {
        const query = new URLSearchParams(params);
        query.set("page", String(page));
        const result = await request(path + "?" + query);
        applied.current = params;
        setListing(result);
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!editor) return;
        const data = Object.fromEntries(new FormData(event.currentTarget));
        let target = path;
        if (editor.kind === "queue") {
            data.request_key = editor.key;
        } else {
            target += "/" + editor.row.id + "/" + (editor.kind === "cancel" ? "cancel" : "simulate-" + editor.kind);
        }
        void run(async () => {
            const result = await request(target, editor.kind === "queue" ? "POST" : "PATCH", data);
            setEditor(undefined);
            setSaved(result.id);
            await load(1);
        });
    }

    if (error === "Access denied") return <main className="p-6" dir={direction}><p role="alert">{t(error)}</p></main>;
    return <main dir={direction} className="module-index text-sm wrap-anywhere">
        <Head title={t("Notification deliveries")} />
        <div ref={top} className="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p className="text-muted-foreground"><bdi>{branchName}</bdi></p>
                <h1 className="text-2xl font-semibold">{t("Notification deliveries")}</h1>
            </div>
            {can.queue && !editor && <Button disabled={busy} className={button}
                onClick={() => edit({ kind: "queue", key: crypto.randomUUID() })}>{t(labels.queue)}</Button>}
        </div>
        <p className="rounded-lg bg-muted p-3">{t("Live sending is disabled. Provider outcomes are simulated.")}</p>
        {busy && <p role="status">{t("Loading…")}</p>}
        {error && <p role="alert" className="text-destructive">{t(error)}</p>}
        {saved && <p role="status">{t("Delivery recorded")} <bdi>#{saved}</bdi></p>}
        {editor ? <form onSubmit={submit} autoComplete="off">
            <fieldset disabled={busy} className="grid min-w-0 gap-4 rounded-xl border p-5 sm:grid-cols-2">
                <legend className="px-2 text-lg font-semibold">{t(labels[editor.kind])}</legend>
                {editor.kind !== "queue" && <p className="sm:col-span-2"><bdi>#{editor.row.id}</bdi> · {names[editor.row.channel]} · <bdi>{editor.row.recipient_masked}</bdi></p>}
                {(editor.kind === "queue" || editor.kind === "accept") && <label className="sm:col-span-2">{t("Appointment number")}
                    <Input name="appointment_no" required maxLength={40} dir="ltr" />
                </label>}
                {editor.kind === "queue" && <>
                    <label className="min-w-0">{t("Event")}<select className={control} name="event_code" required>{options(events)}</select></label>
                    <label className="min-w-0">{t("Channel")}<select className={control} name="channel" required>{options(channels)}</select></label>
                    <p className="text-muted-foreground sm:col-span-2">{t("Uses the verified primary contact and the patient’s preferred language.")}</p>
                </>}
                {editor.kind === "fail" && <label>{t("Failure code")}<select name="error_code" className={control} required>{options(errors)}</select></label>}
                <div className="flex flex-wrap gap-2 sm:col-span-2">
                    <Button type="submit" className={button}>{t(labels[editor.kind])}</Button>
                    <Button type="button" variant="outline" onClick={() => edit()}>{t("Back")}</Button>
                </div>
            </fieldset>
        </form> : <>
            <form onSubmit={e => {
                e.preventDefault();
                const params = new URLSearchParams();
                new FormData(e.currentTarget).forEach((value, key) => { if (value) params.set(key, String(value)); });
                void run(() => load(1, params));
            }}>
                <fieldset disabled={busy} className="grid min-w-0 items-end gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-5">
                    <label>{t("Delivery ID")}<Input dir="ltr" type="number" min={1} name="id" defaultValue={applied.current.get("id") ?? ""} /></label>
                    <label>{t("Status")}<select name="status" className={control} defaultValue={applied.current.get("status") ?? ""}>
                        <option value="">{t("All statuses")}</option>{options(statuses)}
                    </select></label>
                    <label>{t("Channel")}<select name="channel" className={control} defaultValue={applied.current.get("channel") ?? ""}>
                        <option value="">{t("All channels")}</option>{options(channels)}
                    </select></label>
                    <label>{t("Sort")}<select name="sort" className={control} defaultValue={applied.current.get("sort") ?? "newest"}>
                        <option value="newest">{t("Newest first")}</option><option value="oldest">{t("Oldest first")}</option>
                    </select></label>
                    <Button type="submit">{t("Search")}</Button>
                </fieldset>
            </form>
            {!listing.data.length && !busy && <p role="status" className="py-12 text-center">{t("No deliveries found.")}</p>}
            {listing.data.length > 0 && <div className="divide-y rounded-xl border">
                {listing.data.map(row => <article key={row.id} className="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div className="min-w-0">
                        <h2 className="font-semibold"><bdi>#{row.id}</bdi> · {names[row.channel]} · <bdi>{row.recipient_masked}</bdi> · <bdi>{row.locale_code_snapshot}</bdi></h2>
                        <p>{names[row.status]} {row.error_code && names[row.error_code]}</p>
                        <p className="text-muted-foreground">{t("Attempted")} <bdi>{row.attempted_at} UTC</bdi></p>
                        {row.delivered_at && <p>{t("Delivered")} <bdi>{row.delivered_at} UTC</bdi></p>}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {actions[row.status]?.filter(action => can[action]).map(action =>
                            <Button key={action} className={button} disabled={busy} variant="outline"
                                onClick={() => edit({ kind: action, row })}>{t(labels[action])}</Button>)}
                    </div>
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
