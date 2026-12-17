import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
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

type Row = {
    id: number;
    consent_code: string;
    consent_type: string;
    is_active: boolean;
};
type Props = {
    templates: Paginated<Row>;
    filters: {
        q?: string;
        status?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    base: string;
    abilities: Record<"create" | "update" | "delete" | "restore", boolean> & {
        versions?: boolean;
    };
    protectedCodes: string[];
};
const actions = {
    create: "Add consent template",
    update: "Edit consent template",
    delete: "Archive",
    restore: "Restore",
};
type Editor =
    | { action: "create" }
    | { action: "update" | "delete" | "restore"; row: Row };

function TemplateDialog({
    editor,
    base,
    close,
}: {
    editor: Editor;
    base: string;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const { action } = editor;
    const row = editor.action === "create" ? null : editor.row;
    const editing = action === "create" || action === "update";
    const form = useForm({
        consent_code: row?.consent_code ?? "",
        consent_type: row?.consent_type ?? "",
        is_active: row?.is_active ?? false,
    });
    const { data, setData, errors, processing } = form;
    const url = row ? base + "/" + row.id : base;
    function save() {
        const options = { onSuccess: close, preserveScroll: true };
        form.transform(({ consent_code, consent_type, is_active }) => {
            if (!editing) return {};
            return action === "create"
                ? { consent_code, consent_type, is_active }
                : { consent_type, is_active };
        });
        if (action === "create") form.post(url, options);
        if (action === "update") form.put(url, options);
        if (action === "delete") form.delete(url, options);
        if (action === "restore") form.patch(url + "/restore", options);
    }
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !processing) close();
            }}
        >
            <DialogContent
                dir={direction}
                className="max-h-[90dvh] overflow-y-auto"
            >
                <DialogHeader className="sm:text-start">
                    <DialogTitle>{t(actions[action])}</DialogTitle>
                    <DialogDescription>
                        {t(
                            editing
                                ? "Use A-Z, 0-9 or underscores. Codes are permanent."
                                : action === "restore"
                                  ? "Restore this template as inactive?"
                                  : "Archive this inactive template?",
                        )}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        save();
                    }}
                >
                    {editing ? (
                        <>
                            <label className="grid gap-2">
                                {t("Code")}
                                <Input
                                    dir="ltr"
                                    required
                                    maxLength={40}
                                    readOnly={!!row}
                                    value={data.consent_code}
                                    onChange={(event) =>
                                        setData(
                                            "consent_code",
                                            event.target.value.toUpperCase(),
                                        )
                                    }
                                />

                                <InputError message={errors.consent_code} />
                            </label>
                            <label className="grid gap-2">
                                {t("Consent type")}
                                <Input
                                    dir="ltr"
                                    required
                                    maxLength={40}
                                    value={data.consent_type}
                                    onChange={(event) =>
                                        setData(
                                            "consent_type",
                                            event.target.value.toUpperCase(),
                                        )
                                    }
                                />
                                <InputError message={errors.consent_type} />
                            </label>
                            <label className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={data.is_active}
                                    onChange={(event) =>
                                        setData(
                                            "is_active",
                                            event.target.checked,
                                        )
                                    }
                                />
                                {t("Active")}
                            </label>
                            <InputError message={errors.is_active} />
                        </>
                    ) : (
                        <p className="wrap-anywhere">
                            <bdi>{row?.consent_code}</bdi> ·{" "}
                            <bdi>{row?.consent_type}</bdi>
                        </p>
                    )}
                    {!editing && (
                        <div role="alert">
                            <InputError message={Object.values(errors)[0]} />
                        </div>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                            onClick={close}
                        >
                            {t("Cancel")}
                        </Button>
                        <Button
                            disabled={processing}
                            variant={
                                action === "delete" ? "destructive" : "default"
                            }
                        >
                            {t(
                                processing
                                    ? "Saving..."
                                    : editing
                                      ? "Save"
                                      : actions[action],
                            )}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function ConsentTemplates({
    templates,
    filters,
    base,
    abilities,
    protectedCodes,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const archived = filters.status === "archived";
    const title = t("Consent templates");
    function visit(query: Record<string, string | number>) {
        router.get(base, query, {
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    }
    const select = "h-9 rounded-md border bg-background px-2 text-sm";
    return (
        <main
            dir={direction}
            className="min-w-0 space-y-5 p-4 sm:p-6"
            aria-busy={loading}
        >
            <Head title={title} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading
                    title={title}
                    description={t(
                        "Manage consent codes and types for this clinic.",
                    )}
                />
                {abilities.create && (
                    <Button onClick={() => setEditor({ action: "create" })}>
                        {t(actions.create)}
                    </Button>
                )}
            </div>
            <form
                className="flex flex-wrap gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    const query: Record<string, string> = {};
                    new FormData(event.currentTarget).forEach((value, key) => {
                        if (typeof value === "string" && value)
                            query[key] = value;
                    });
                    visit(query);
                }}
            >
                <Input
                    className="min-w-40 flex-1"
                    name="q"
                    maxLength={40}
                    defaultValue={filters.q ?? ""}
                    aria-label={t("Search by code or type")}
                    placeholder={t("Search by code or type")}
                />
                <select
                    className={select}
                    name="status"
                    aria-label={t("Status")}
                    defaultValue={filters.status ?? "all"}
                >
                    {Object.entries({
                        all: "All unarchived",
                        active: "Active",
                        inactive: "Inactive",
                        archived: "Archived",
                    }).map(([key, label]) => (
                        <option key={key} value={key}>
                            {t(label)}
                        </option>
                    ))}
                </select>
                <select
                    className={select}
                    name="sort"
                    aria-label={t("Sort by")}
                    defaultValue={filters.sort ?? "consent_code"}
                >
                    <option value="consent_code">{t("Code")}</option>
                    <option value="consent_type">{t("Consent type")}</option>
                </select>
                <select
                    className={select}
                    name="dir"
                    aria-label={t("Order")}
                    defaultValue={filters.dir ?? "asc"}
                >
                    <option value="asc">{t("Ascending")}</option>
                    <option value="desc">{t("Descending")}</option>
                </select>
                <select
                    className={select}
                    name="per_page"
                    aria-label={t("Rows per page")}
                    defaultValue={templates.per_page}
                >
                    {[10, 25, 50, 100].map((n) => (
                        <option key={n}>{n}</option>
                    ))}
                </select>
                <Button disabled={loading}>{t("Search")}</Button>
                <Button
                    disabled={loading}
                    variant="outline"
                    type="button"
                    onClick={() => visit({})}
                >
                    {t("Reset")}
                </Button>
            </form>
            <section className="divide-y rounded-xl border" aria-live="polite">
                {loading || !templates.data.length ? (
                    <p className="p-8 text-center text-muted-foreground">
                        {t(
                            loading
                                ? "Loading..."
                                : "No consent templates found.",
                        )}
                    </p>
                ) : (
                    templates.data.map((row) => (
                        <article
                            key={row.id}
                            className="flex flex-wrap items-center gap-3 p-4"
                        >
                            <div className="min-w-0 flex-1 basis-48 wrap-anywhere">
                                <h3 className="font-medium">
                                    <bdi>{row.consent_code}</bdi>
                                </h3>
                                <code
                                    className="text-xs text-muted-foreground"
                                    dir="ltr"
                                >
                                    {row.consent_type}
                                </code>
                            </div>
                            <span className="rounded-full bg-muted px-3 py-1 text-xs">
                                {t(
                                    archived
                                        ? "Archived"
                                        : row.is_active
                                          ? "Active"
                                          : "Inactive",
                                )}
                            </span>
                            {abilities.versions && (
                                <Link
                                    className="text-sm underline"
                                    href={`${base}/${row.id}/versions`}
                                >
                                    {t("Versions")}
                                </Link>
                            )}
                            {!archived && abilities.update && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        setEditor({ action: "update", row })
                                    }
                                >
                                    {t("Edit")}
                                </Button>
                            )}
                            {!archived &&
                                abilities.delete &&
                                !row.is_active &&
                                !protectedCodes.includes(row.consent_code) && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            setEditor({ action: "delete", row })
                                        }
                                    >
                                        {t("Archive")}
                                    </Button>
                                )}
                            {archived && abilities.restore && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        setEditor({ action: "restore", row })
                                    }
                                >
                                    {t("Restore")}
                                </Button>
                            )}
                        </article>
                    ))
                )}
            </section>
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <Button
                    variant="outline"
                    disabled={loading || templates.current_page <= 1}
                    onClick={() =>
                        visit({ ...filters, page: templates.current_page - 1 })
                    }
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: templates.current_page,
                        pages: templates.last_page,
                    })}
                </span>
                <Button
                    variant="outline"
                    disabled={
                        loading || templates.current_page >= templates.last_page
                    }
                    onClick={() =>
                        visit({ ...filters, page: templates.current_page + 1 })
                    }
                >
                    {t("Next")}
                </Button>
            </div>
            {editor && (
                <TemplateDialog
                    editor={editor}
                    base={base}
                    close={() => setEditor(null)}
                />
            )}
        </main>
    );
}
