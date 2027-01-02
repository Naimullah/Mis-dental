import ModuleTable from "@/components/module-table";
import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export type ToothStatusCode = {
    id: number;
    code: string;
    english_name: string;
    is_active: boolean;
    deleted_at: string | null;
    reviewed: boolean;
    protected: boolean;
};

type Action = "create" | "update" | "delete" | "restore";

type Props = {
    codes: Paginated<ToothStatusCode>;
    filters: {
        q?: string;
        status?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    base: string;
    abilities: Record<Action, boolean>;
};

type Editor = { mode: "create" } | { mode: "edit"; row: ToothStatusCode };

const blank = { code: "", english_name: "", is_active: false };

/**
 * The dental tooth status code catalog. The code is permanent: it is typed once, when the code is created, and then shown
 * read-only. A label can be active only after clinical review, so Activate appears only for reviewed labels; a code is
 * archived only when inactive and unprotected, and restoring returns it inactive. Actions the user may not do are
 * hidden rather than disabled. Codes always read left to right.
 */
export default function ToothStatusCodes({ codes, filters, base, abilities }: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const form = useForm(blank);
    const select = "rounded border bg-background p-2";
    const canWrite = abilities.create || abilities.update;
    const formErrors = form.errors as Record<string, string | undefined>;

    const handlers = (denied: string) => ({
        preserveScroll: true,
        onStart: () => setLoading(true),
        onError: (errors: Record<string, string>) => setError(Object.values(errors).join(" ")),
        onHttpException: (response: { status: number }) => {
            if (response.status === 403) {
                setError(t(denied));

                return false;
            }
        },
        onFinish: () => setLoading(false),
    });

    function visit(query: Record<string, string | number | undefined>) {
        setError("");
        router.get(base, query, {
            ...handlers("You do not have access to this page."),
            preserveState: true,
        });
    }

    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const values = Object.fromEntries(new FormData(event.currentTarget).entries()) as Record<
            string,
            string
        >;
        visit(Object.fromEntries(Object.entries(values).filter(([, value]) => value !== "")));
    }

    function open(next: Editor) {
        form.clearErrors();
        setError("");
        form.setData(
            next.mode === "edit"
                ? {
                      code: next.row.code,
                      english_name: next.row.english_name,
                      is_active: next.row.is_active,
                  }
                : blank,
        );
        setEditor(next);
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => setEditor(null),
        };
        if (editor?.mode === "edit") {
            // The code is permanent, so it is never sent on update.
            form.transform(({ english_name, is_active }) => ({
                english_name,
                is_active,
            }));
            form.put(`${base}/${editor.row.id}`, options);
        } else {
            form.transform((data) => data);
            form.post(base, options);
        }
    }

    function setActive(row: ToothStatusCode, active: boolean) {
        setError("");
        router.put(
            `${base}/${row.id}`,
            { english_name: row.english_name, is_active: active },
            handlers("You do not have access to this action."),
        );
    }

    function archive(row: ToothStatusCode) {
        if (
            window.confirm(
                t("Archive this tooth status code? It can be restored later as inactive."),
            )
        ) {
            setError("");
            router.delete(`${base}/${row.id}`, handlers("You do not have access to this action."));
        }
    }

    function restore(row: ToothStatusCode) {
        setError("");
        router.patch(
            `${base}/${row.id}/restore`,
            {},
            handlers("You do not have access to this action."),
        );
    }

    const statusText = (row: ToothStatusCode) =>
        row.deleted_at
            ? t("Archived")
            : row.is_active
              ? t("Active")
              : row.reviewed
                ? t("Inactive")
                : t("Pending clinical review");

    return (
        <main className="module-index" dir={direction} aria-busy={loading}>
            <Head title={t("Tooth status codes")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading
                    title={t("Tooth status codes")}
                    description={t("Tooth status codes used by clinical staff.")}
                />
                {abilities.create && editor === null && (
                    <Button onClick={() => open({ mode: "create" })}>
                        {t("Add tooth status code")}
                    </Button>
                )}
            </div>
            <p className="text-sm text-muted-foreground" role="note">
                {t(
                    "A tooth status code can be used in clinical work only after its label has been reviewed.",
                )}
            </p>
            {!canWrite && (
                <p className="text-sm text-muted-foreground" role="note">
                    {t("You can view tooth status codes but not change them.")}
                </p>
            )}

            {editor !== null && (
                <form
                    onSubmit={save}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                >
                    <h2 className="font-semibold">
                        {editor.mode === "edit"
                            ? t("Edit tooth status code")
                            : t("Add tooth status code")}
                    </h2>
                    <div className="flex flex-wrap gap-3">
                        <label className="grid gap-1">
                            {t("Code")}
                            {editor.mode === "edit" ? (
                                <bdi dir="ltr" className="font-mono">
                                    {editor.row.code}
                                </bdi>
                            ) : (
                                <>
                                    <Input
                                        dir="ltr"
                                        maxLength={40}
                                        value={form.data.code}
                                        onChange={(event) =>
                                            form.setData("code", event.target.value.toUpperCase())
                                        }
                                    />
                                    <span className="text-xs text-muted-foreground">
                                        {t(
                                            "Letters, digits and underscores. It cannot be changed later.",
                                        )}
                                    </span>
                                </>
                            )}
                            {formErrors.code && <InputError message={formErrors.code} />}
                        </label>
                        <label className="grid gap-1">
                            {t("English name")}
                            <Input
                                dir="ltr"
                                maxLength={160}
                                value={form.data.english_name}
                                onChange={(event) =>
                                    form.setData("english_name", event.target.value)
                                }
                            />
                            <InputError message={formErrors.english_name} />
                        </label>
                    </div>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_active}
                            onChange={(event) => form.setData("is_active", event.target.checked)}
                        />
                        {t("Active")}
                    </label>
                    <p className="text-xs text-muted-foreground">
                        {t("Only a reviewed label can be made active.")}
                    </p>
                    <InputError message={formErrors.is_active ?? formErrors.tooth_status} />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {editor.mode === "edit" ? t("Update") : t("Save")}
                        </Button>
                        <Button type="button" variant="outline" onClick={() => setEditor(null)}>
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}

            <form className="flex flex-wrap items-end gap-3" onSubmit={search}>
                <label className="grid gap-1">
                    {t("Search")}
                    <Input
                        name="q"
                        dir="auto"
                        maxLength={160}
                        defaultValue={filters.q ?? ""}
                        placeholder={t("Search by code or name")}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select className={select} name="status" defaultValue={filters.status ?? "all"}>
                        <option value="all">{t("All unarchived")}</option>
                        <option value="active">{t("Active")}</option>
                        <option value="inactive">{t("Inactive")}</option>
                        <option value="pending_review">{t("Pending clinical review")}</option>
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select className={select} name="sort" defaultValue={filters.sort ?? "code"}>
                        <option value="code">{t("Code")}</option>
                        <option value="english_name">{t("English name")}</option>
                        <option value="status">{t("Status")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Order")}
                    <select className={select} name="dir" defaultValue={filters.dir ?? "asc"}>
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Rows per page")}
                    <select className={select} name="per_page" defaultValue={codes.per_page}>
                        {[10, 25, 50, 100].map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                </label>
                <Button type="submit" disabled={loading}>
                    {t("Search")}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    disabled={loading}
                    onClick={() => visit({})}
                >
                    {t("Reset")}
                </Button>
            </form>

            {loading && <p role="status">{t("Loading...")}</p>}
            <InputError message={error} />

            {!loading && codes.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">
                    {t("No tooth status codes found.")}
                </p>
            ) : (
                <ModuleTable headings={[t("Code"), t("English name"), t("Status"), t("Actions")]}>
                    {codes.data.map((row) => (
                        <tr key={row.id}>
                            <td>
                                <b className="block">
                                    <bdi dir="ltr" className="font-mono">
                                        {row.code}
                                    </bdi>
                                </b>
                            </td>
                            <td>
                                <span className="block">
                                    <bdi dir="ltr">{row.english_name}</bdi>
                                </span>
                            </td>
                            <td>
                                <span className="block text-sm text-muted-foreground">
                                    {statusText(row)}
                                    {row.protected && <> · {t("Protected code")}</>}
                                </span>
                            </td>
                            <td>
                                <span className="flex flex-wrap gap-2">
                                    {!row.deleted_at && abilities.update && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => open({ mode: "edit", row })}
                                        >
                                            {t("Edit")}
                                        </Button>
                                    )}
                                    {!row.deleted_at && abilities.update && row.is_active && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => setActive(row, false)}
                                        >
                                            {t("Deactivate")}
                                        </Button>
                                    )}
                                    {!row.deleted_at &&
                                        abilities.update &&
                                        !row.is_active &&
                                        row.reviewed && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => setActive(row, true)}
                                            >
                                                {t("Activate")}
                                            </Button>
                                        )}
                                    {!row.deleted_at &&
                                        !row.is_active &&
                                        !row.protected &&
                                        abilities.delete && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => archive(row)}
                                            >
                                                {t("Archive")}
                                            </Button>
                                        )}
                                    {row.deleted_at && abilities.restore && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => restore(row)}
                                        >
                                            {t("Restore")}
                                        </Button>
                                    )}
                                </span>
                            </td>
                        </tr>
                    ))}
                </ModuleTable>
            )}
            {filters.status === "archived" && codes.data.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    {t("Restoring a tooth status code returns it inactive.")}
                </p>
            )}

            <div className="module-pagination flex flex-wrap items-center gap-4">
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || codes.current_page <= 1}
                    onClick={() => visit({ ...filters, page: codes.current_page - 1 })}
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: codes.current_page,
                        pages: codes.last_page,
                    })}
                </span>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || codes.current_page >= codes.last_page}
                    onClick={() => visit({ ...filters, page: codes.current_page + 1 })}
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
