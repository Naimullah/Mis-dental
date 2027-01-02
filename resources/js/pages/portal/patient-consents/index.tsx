import Heading from "@/components/heading";
import ModuleTable from "@/components/module-table";
import { Head, router, useForm } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { FileText } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

const states = {
    draft: "Draft",
    given: "Given",
    withdrawn: "Withdrawn",
    voided: "Voided",
};
const titles = {
    create: "New consent draft",
    edit: "Edit draft",
    review: "Review consent",
    withdraw: "Withdraw consent",
    void: "Void consent",
};
type Row = {
    id: number;
    code: string;
    version_code: string;
    locale_code: string;
    consent_status: keyof typeof states;
    editable: boolean;
    signer_name: string;
    signer_relationship: string;
    is_guardian: boolean;
    given_at: string | null;
    withdrawn_at: string | null;
};
type Version = {
    id: number;
    consent_code: string;
    version_code: string;
    locale_code: string;
};
type Props = {
    reviewLinks?: { name: string; url: string }[];
    base: string;
    consents: Paginated<Row>;
    versions: Version[];
    filters: { q?: string; status?: string; dir?: string; per_page?: number };
    abilities: { create: boolean; update: boolean; void: boolean };
};
type Editor = { action: "create" } | { action: "edit" | "review" | "withdraw" | "void"; row: Row };
type Wording = Pick<
    Row,
    "signer_name" | "signer_relationship" | "is_guardian" | "locale_code" | "version_code"
> & { text: string; confirmation?: string };
const relationships: Record<string, string> = {
    self: "Self",
    parent: "Parent",
    guardian: "Guardian",
};
const select = "h-10 min-w-0 max-w-full rounded-md border bg-background px-2 text-sm";

function Sheet({
    base,
    versions,
    editor,
    close,
}: {
    base: string;
    versions: Version[];
    editor: Editor;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const row = editor.action === "create" ? null : editor.row;
    const action = editor.action;
    const draft = action === "create" || action === "edit";
    const url = row ? base + "/" + row.id : base;
    const [review, setReview] = useState<Wording | null>(null);
    const [custom, setCustom] = useState(
        !!row && !Object.hasOwn(relationships, row.signer_relationship),
    );
    const [failure, setFailure] = useState("");
    const form = useForm({
        template_version_id: "",
        signer_name: row?.signer_name ?? "",
        signer_relationship: row?.signer_relationship ?? "self",
        is_guardian: row?.is_guardian ?? false,
        accepted: false,
        reason: "",
    });
    const { data, setData, processing, errors } = form;
    useEffect(() => {
        if (action !== "review") return;
        const controller = new AbortController();
        async function load() {
            try {
                const response = await fetch(url + "/wording", {
                    headers: { Accept: "application/json" },
                    cache: "no-store",
                    signal: controller.signal,
                });
                if (controller.signal.aborted) return;
                if (response.status === 403 || response.status === 401) {
                    window.location.replace(base);
                    return;
                }
                if (!response.ok) throw new Error();
                const wording: Wording = await response.json();
                if (!controller.signal.aborted) setReview(wording);
            } catch {
                if (!controller.signal.aborted)
                    setFailure("Consent wording could not be verified.");
            }
        }
        void load();
        return () => controller.abort();
    }, [action, url, base]);
    const submitLabel = draft
        ? "Save draft"
        : action === "review"
          ? "Give consent"
          : titles[action];
    const canSign = action === "review" && !!review?.confirmation && !failure;
    function submit() {
        if (processing || (action === "review" && (!canSign || !data.accepted))) return;
        form.transform(
            ({
                signer_name,
                signer_relationship,
                is_guardian,
                template_version_id,
                accepted,
                reason,
            }) => {
                if (draft)
                    return {
                        signer_name,
                        signer_relationship,
                        is_guardian,
                        ...(action === "create" ? { template_version_id } : {}),
                    };
                if (action === "review") return { accepted, confirmation: review?.confirmation };
                if (action === "void") return { reason };
                return {};
            },
        );
        const options = {
            onSuccess: close,
            onError: () => {
                if (action === "review") {
                    setReview(null);
                    setFailure("Reopen this record to review the latest details.");
                }
            },
        };
        if (action === "create") form.post(base, options);
        else if (action === "edit") form.put(url, options);
        else form.patch(url + "/" + (action === "review" ? "give" : action), options);
    }
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !processing) close();
            }}
        >
            <DialogContent dir={direction} className="max-h-[92dvh] overflow-y-auto sm:max-w-xl">
                <DialogHeader className="sm:text-start">
                    <DialogTitle>{t(titles[action])}</DialogTitle>
                    <DialogDescription>
                        {row ? (
                            <bdi>
                                {row.code} · {row.version_code} · {row.locale_code}
                            </bdi>
                        ) : (
                            t("Choose the wording and language to review before signing.")
                        )}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="grid min-w-0 gap-4 text-sm"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                    }}
                >
                    {action === "create" && (
                        <label className="grid min-w-0 gap-1">
                            {t("Consent version")}
                            <select
                                className={select}
                                value={data.template_version_id}
                                required
                                onChange={(e) => setData("template_version_id", e.target.value)}
                            >
                                <option value="">{t("Select a consent version.")}</option>
                                {versions.map((v) => (
                                    <option key={v.id} value={v.id} dir="ltr">
                                        {v.consent_code} · {v.version_code} · {v.locale_code}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    {draft && (
                        <>
                            <label className="grid gap-1">
                                {t("Signer name")}
                                <Input
                                    required
                                    maxLength={180}
                                    dir="auto"
                                    value={data.signer_name}
                                    onChange={(e) => setData("signer_name", e.target.value)}
                                />
                            </label>
                            <label className="grid gap-1">
                                {t("Relationship to patient")}
                                <select
                                    className={select}
                                    value={custom ? "" : data.signer_relationship}
                                    onChange={(e) => {
                                        const relationship = e.target.value;
                                        setCustom(!relationship);
                                        setData({
                                            ...data,
                                            signer_relationship: relationship,
                                            is_guardian:
                                                relationship === "guardian" ||
                                                relationship === "parent",
                                        });
                                    }}
                                >
                                    {Object.entries(relationships).map(([key, label]) => (
                                        <option key={key} value={key}>
                                            {t(label)}
                                        </option>
                                    ))}
                                    <option value="">{t("Other")}</option>
                                </select>
                            </label>
                            {custom && (
                                <Input
                                    aria-label={t("Relationship to patient")}
                                    required
                                    dir="auto"
                                    maxLength={40}
                                    value={data.signer_relationship}
                                    onChange={(e) => setData("signer_relationship", e.target.value)}
                                />
                            )}
                            <label className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={data.is_guardian}
                                    onChange={(e) => setData("is_guardian", e.target.checked)}
                                />
                                {t("Signing as guardian")}
                            </label>
                            <p className="text-muted-foreground">
                                {t("Saving a draft does not give consent.")}
                            </p>
                        </>
                    )}
                    {action === "review" &&
                        !failure &&
                        (!review ? (
                            <p role="status">{t("Loading...")}</p>
                        ) : (
                            <>
                                <p className="wrap-anywhere">
                                    {t("Signer name")} · <bdi>{review.signer_name}</bdi> ·{" "}
                                    <bdi>
                                        {Object.hasOwn(relationships, review.signer_relationship)
                                            ? t(relationships[review.signer_relationship])
                                            : review.signer_relationship}
                                    </bdi>
                                    {review.is_guardian && " · " + t("Guardian")}
                                </p>
                                <article
                                    tabIndex={0}
                                    lang={review.locale_code}
                                    dir={
                                        /^(fa|ps|ar|ur)(-|$)/i.test(review.locale_code)
                                            ? "rtl"
                                            : "ltr"
                                    }
                                    className="max-h-[40dvh] overflow-auto rounded-lg border p-4 leading-7 wrap-anywhere whitespace-pre-wrap"
                                >
                                    {review.text}
                                </article>
                                {canSign ? (
                                    <label className="flex items-start gap-2">
                                        <input
                                            type="checkbox"
                                            className="mt-1"
                                            required
                                            checked={data.accepted}
                                            onChange={(e) => setData("accepted", e.target.checked)}
                                        />
                                        {t("I have read this version and agree to it.")}
                                    </label>
                                ) : (
                                    row?.consent_status === "draft" && (
                                        <p>{t("This draft cannot be signed.")}</p>
                                    )
                                )}
                            </>
                        ))}
                    {action === "withdraw" && (
                        <p>
                            {t(
                                "Withdraw this consent? The original record will remain in your history.",
                            )}
                        </p>
                    )}
                    {action === "void" && (
                        <label className="grid gap-1">
                            {t("Why is this record incorrect?")}
                            <select
                                className={select}
                                required
                                value={data.reason}
                                onChange={(e) => setData("reason", e.target.value)}
                            >
                                <option value="">{t("Select a reason.")}</option>
                                <option value="duplicate">{t("Duplicate record")}</option>
                                <option value="entered_in_error">{t("Entered in error")}</option>
                            </select>
                            <span>
                                {t("Voiding is permanent. The record stays in your history.")}
                            </span>
                        </label>
                    )}
                    {(failure || Object.keys(errors).length > 0) && (
                        <div role="alert" className="text-destructive">
                            {Object.values(errors).map((error, i) => (
                                <p key={i}>{error}</p>
                            ))}
                            {failure && <p>{t(failure)}</p>}
                        </div>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                            onClick={close}
                        >
                            {t("Close")}
                        </Button>
                        {(action !== "review" || canSign) && (
                            <Button
                                disabled={processing || (canSign && !data.accepted)}
                                variant={
                                    action === "void" || action === "withdraw"
                                        ? "destructive"
                                        : "default"
                                }
                            >
                                {t(processing ? "Saving..." : submitLabel)}
                            </Button>
                        )}
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function PatientConsents({ reviewLinks = [], base, consents, filters, versions, abilities }: Props) {
    const { t, direction, locale } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [busy, setBusy] = useState(false);
    const format = new Intl.DateTimeFormat(locale, {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "UTC",
    });
    function visit(query: Record<string, string | number>) {
        router.get(base, query, {
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    }
    return (
        <main dir={direction} className="module-index" aria-busy={busy}>
            <Head title={t("My consents")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("My consents")} description={t("Patient portal")} />
                {reviewLinks.map((item) => (
                    <Button key={item.url} asChild variant="outline">
                        <a href={item.url}>{t("My reviews")} · <bdi>{item.name}</bdi></a>
                    </Button>
                ))}
                {abilities.create &&
                    (versions.length ? (
                        <Button onClick={() => setEditor({ action: "create" })}>
                            {t(titles.create)}
                        </Button>
                    ) : (
                        <p className="text-sm">{t("No active consent versions are available.")}</p>
                    ))}
            </div>
            <form
                className="flex flex-wrap items-center gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    const query: Record<string, string> = {};
                    new FormData(event.currentTarget).forEach((value, key) => {
                        if (typeof value === "string" && value) query[key] = value;
                    });
                    visit(query);
                }}
            >
                <Input
                    className="min-w-44 flex-1"
                    name="q"
                    maxLength={40}
                    defaultValue={filters.q ?? ""}
                    aria-label={t("Search by template or version code")}
                    placeholder={t("Search by template or version code")}
                />
                <select
                    className={select}
                    name="status"
                    aria-label={t("Status")}
                    defaultValue={filters.status ?? ""}
                >
                    <option value="">{t("All statuses")}</option>
                    {Object.entries(states).map(([key, label]) => (
                        <option key={key} value={key}>
                            {t(label)}
                        </option>
                    ))}
                </select>
                <select
                    className={select}
                    name="dir"
                    aria-label={t("Order")}
                    defaultValue={filters.dir ?? "desc"}
                >
                    <option value="desc">{t("Newest first")}</option>
                    <option value="asc">{t("Oldest first")}</option>
                </select>
                <select
                    name="per_page"
                    className={select}
                    aria-label={t("Rows per page")}
                    defaultValue={consents.per_page}
                >
                    {[10, 25, 50, 100].map((n) => (
                        <option key={n}>{n}</option>
                    ))}
                </select>
                <Button disabled={busy}>{t("Search")}</Button>
                <Button disabled={busy} type="button" variant="outline" onClick={() => visit({})}>
                    {t("Reset")}
                </Button>
            </form>
            <section aria-live="polite">
                {busy || !consents.data.length ? (
                    <p className="p-8 text-center text-muted-foreground">
                        {t(busy ? "Loading..." : "No consents found.")}
                    </p>
                ) : (
                    <ModuleTable headings={[t("Consent"), t("Details"), t("Actions")]}>
                        {consents.data.map((row) => (
                            <tr key={row.id}>
                                <td>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h2 className="font-semibold">
                                            <bdi>{row.code}</bdi>
                                        </h2>
                                        <span className="rounded-full bg-muted px-3 py-1 text-xs">
                                            {t(states[row.consent_status])}
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <p className="text-sm">
                                        <bdi>
                                            {row.version_code} · {row.locale_code}
                                        </bdi>{" "}
                                        · <bdi>{row.signer_name}</bdi>
                                        {row.is_guardian && " · " + t("Guardian")}
                                    </p>
                                    {(
                                        [
                                            ["Given", row.given_at],
                                            ["Withdrawn", row.withdrawn_at],
                                        ] as const
                                    ).map(
                                        ([label, date]) =>
                                            date && (
                                                <p
                                                    key={label}
                                                    className="text-xs text-muted-foreground"
                                                >
                                                    {t(label)} ·{" "}
                                                    <bdi>{format.format(new Date(date))} UTC</bdi>
                                                </p>
                                            ),
                                    )}
                                </td>
                                <td>
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => setEditor({ action: "review", row })}
                                        >
                                            <FileText />
                                            {t(titles.review)}
                                        </Button>
                                        {row.editable && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => setEditor({ action: "edit", row })}
                                            >
                                                {t(titles.edit)}
                                            </Button>
                                        )}
                                        {abilities.update && row.consent_status === "given" && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setEditor({
                                                        action: "withdraw",
                                                        row,
                                                    })
                                                }
                                            >
                                                {t(titles.withdraw)}
                                            </Button>
                                        )}
                                        {abilities.void &&
                                            ["given", "draft"].includes(row.consent_status) && (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        setEditor({
                                                            action: "void",
                                                            row,
                                                        })
                                                    }
                                                >
                                                    {t(titles.void)}
                                                </Button>
                                            )}
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </ModuleTable>
                )}
            </section>
            <footer className="flex flex-wrap items-center gap-4">
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={busy || consents.current_page <= 1}
                    onClick={() => visit({ ...filters, page: consents.current_page - 1 })}
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: consents.current_page,
                        pages: consents.last_page,
                    })}
                </span>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={busy || consents.current_page >= consents.last_page}
                    onClick={() => visit({ ...filters, page: consents.current_page + 1 })}
                >
                    {t("Next")}
                </Button>
            </footer>
            {editor && (
                <Sheet
                    editor={editor}
                    versions={versions}
                    base={base}
                    close={() => setEditor(null)}
                />
            )}
        </main>
    );
}
