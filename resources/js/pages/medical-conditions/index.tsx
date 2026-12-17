import { Head, router, useForm } from "@inertiajs/react";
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
import {
    TranslationFields,
    type TranslationAbilities,
    type TranslationLocale,
} from "@/components/medical-conditions/translation-fields";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Row = { id: number; code: string; name: string; is_active: boolean };
type Props = {
    conditions: Paginated<Row>;
    filters: {
        q?: string;
        status?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    base: string;
    branch: boolean;
    abilities: Record<"create" | "update" | "delete" | "restore", boolean>;
    protectedCodes: string[];
    translationAbilities: TranslationAbilities;
    locales: TranslationLocale[];
};
const actions = {
    create: "Add medical condition",
    update: "Edit medical condition",
    delete: "Archive",
    restore: "Restore",
};
type Editor =
    | { action: "create" }
    | { action: "update" | "delete" | "restore"; row: Row };

function ConditionDialog({
    editor,
    base,
    close,
    translationAbilities,
    locales,
}: {
    editor: Editor;
    base: string;
    close: () => void;
    translationAbilities: TranslationAbilities;
    locales: TranslationLocale[];
}) {
    const { t, direction } = useTrans();
    const { action } = editor;
    const row = editor.action === "create" ? null : editor.row;
    const editing = action === "create" || action === "update";
    const form = useForm({
        code: row?.code ?? "",
        name: row?.name ?? "",
        is_active: row?.is_active ?? false,
    });
    const { data, setData, errors, processing } = form;
    const url = row ? base + "/" + row.id : base;
    function save() {
        const options = { onSuccess: close, preserveScroll: true };
        form.transform(({ code, name, is_active }) => {
            if (!editing) return {};
            return action === "create"
                ? { code, name, is_active }
                : { name, is_active };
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
                                ? "Activation and name changes require clinical review."
                                : action === "restore"
                                  ? "Restore this condition as inactive?"
                                  : "Archive this inactive condition?",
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
                                    value={data.code}
                                    onChange={(event) =>
                                        setData(
                                            "code",
                                            event.target.value.toUpperCase(),
                                        )
                                    }
                                />
                                {!row && (
                                    <span className="text-sm text-muted-foreground">
                                        {t(
                                            "Use A-Z, 0-9 or underscores. Codes are permanent.",
                                        )}
                                    </span>
                                )}
                                <InputError message={errors.code} />
                            </label>
                            <label className="grid gap-2">
                                {t("English name")}
                                <Input
                                    dir="ltr"
                                    required
                                    maxLength={180}
                                    value={data.name}
                                    onChange={(event) =>
                                        setData("name", event.target.value)
                                    }
                                />
                                <InputError message={errors.name} />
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
                            {action === "update" && row && (
                                <TranslationFields
                                    url={`${base}/${row.id}/translations`}
                                    locales={locales}
                                    abilities={translationAbilities}
                                    locked={row.is_active}
                                />
                            )}
                        </>
                    ) : (
                        <p className="wrap-anywhere">
                            <bdi>{row?.code}</bdi> · <bdi>{row?.name}</bdi>
                        </p>
                    )}
                    {!editing && (
                        <InputError message={Object.values(errors)[0]} />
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

export default function MedicalConditions({
    conditions,
    filters,
    base,
    branch,
    abilities,
    protectedCodes,
    translationAbilities,
    locales,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const archived = filters.status === "archived";
    const title = t("Medical conditions");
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
                        branch
                            ? "Active, clinically reviewed conditions"
                            : "Manage permanent codes and reviewed English names.",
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
                    maxLength={180}
                    defaultValue={filters.q ?? ""}
                    aria-label={t("Search by code or name")}
                    placeholder={t("Search by code or name")}
                />
                {!branch && (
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
                )}
                <select
                    className={select}
                    name="sort"
                    aria-label={t("Sort by")}
                    defaultValue={filters.sort ?? "name"}
                >
                    <option value="name">{t("Name")}</option>
                    <option value="code">{t("Code")}</option>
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
                    defaultValue={conditions.per_page}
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
                {loading || !conditions.data.length ? (
                    <p className="p-8 text-center text-muted-foreground">
                        {t(
                            loading
                                ? "Loading..."
                                : "No medical conditions found.",
                        )}
                    </p>
                ) : (
                    conditions.data.map((row) => (
                        <article
                            key={row.id}
                            className="flex flex-wrap items-center gap-3 p-4"
                        >
                            <div className="min-w-0 flex-1 basis-48 wrap-anywhere">
                                <h3 className="font-medium">
                                    <bdi>{row.name}</bdi>
                                </h3>
                                <code
                                    className="text-xs text-muted-foreground"
                                    dir="ltr"
                                >
                                    {row.code}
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
                                !protectedCodes.includes(row.code) && (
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
                    disabled={loading || conditions.current_page <= 1}
                    onClick={() =>
                        visit({ ...filters, page: conditions.current_page - 1 })
                    }
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: conditions.current_page,
                        pages: conditions.last_page,
                    })}
                </span>
                <Button
                    variant="outline"
                    disabled={
                        loading ||
                        conditions.current_page >= conditions.last_page
                    }
                    onClick={() =>
                        visit({ ...filters, page: conditions.current_page + 1 })
                    }
                >
                    {t("Next")}
                </Button>
            </div>
            {editor && (
                <ConditionDialog
                    editor={editor}
                    base={base}
                    close={() => setEditor(null)}
                    translationAbilities={translationAbilities}
                    locales={locales}
                />
            )}
        </main>
    );
}
