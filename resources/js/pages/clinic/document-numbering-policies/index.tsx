import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export type Policy = {
    id: number;
    branch_id: number | null;
    scope: "clinic" | "branch";
    document_type: string;
    prefix: string;
    include_year: boolean;
    number_width: number;
    reset_period: "never" | "yearly";
    is_active: boolean;
    example: string;
    deleted_at: string | null;
};

type Action = "create" | "update" | "archive" | "restore";

type Props = {
    branch: { id: number; name: string };
    policies: Paginated<Policy>;
    filters: {
        q?: string;
        document_type?: string;
        scope?: string;
        status?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    types: string[];
    resetPeriods: string[];
    base: string;
    abilities: Record<Action, boolean>;
    clinicWide: Record<Action, boolean>;
};

type Editor = { mode: "create" } | { mode: "edit"; policy: Policy };

const TYPE_LABEL: Record<string, string> = {
    invoice: "Invoice",
    receipt: "Receipt",
    credit_note: "Credit note",
    refund: "Refund",
    payment: "Payment",
    quotation: "Quotation",
};
const RESET_LABEL: Record<string, string> = {
    never: "Never",
    yearly: "Every year",
};
const blank = {
    scope: "branch",
    document_type: "invoice",
    prefix: "",
    include_year: true,
    number_width: "6",
    reset_period: "yearly",
};

/** The number a policy would print for its first document, in the same form the server shows. */
function preview(
    prefix: string,
    includeYear: boolean,
    width: string,
    year: number,
) {
    const digits = Math.min(12, Math.max(3, Number(width) || 6));

    return [
        prefix || "…",
        ...(includeYear ? [String(year)] : []),
        "1".padStart(digits, "0"),
    ].join("-");
}

/**
 * Numbering policies of one branch plus the clinic-wide ones. Document type and scope are set at creation and then
 * read-only. Clinic-wide rows can only be changed by users the server says may (clinicWide); everything else is
 * hidden rather than disabled. Each state change is its own button: activate, deactivate, archive (inactive only)
 * and restore (returns the policy inactive). Numbers and prefixes always read left to right.
 */
export default function DocumentNumberingPolicies({
    branch,
    policies,
    filters,
    types,
    resetPeriods,
    base,
    abilities,
    clinicWide,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const form = useForm(blank);
    const select = "rounded border bg-background p-2";
    const canWrite = Object.values(abilities).some(Boolean);
    const formErrors = form.errors as Record<string, string | undefined>;
    const year = new Date().getFullYear();
    const archived = filters.status === "archived";
    const allowed = (policy: Policy, action: Action) =>
        abilities[action] && (policy.scope === "branch" || clinicWide[action]);

    function visit(query: Record<string, string | number | undefined>) {
        router.get(base, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setLoading(true),
            onError: (errors) => setError(Object.values(errors).join(" ")),
            onHttpException: (response) => {
                if (response.status === 403) {
                    setError(t("You do not have access to this page."));

                    return false;
                }
            },
            onFinish: () => setLoading(false),
        });
    }

    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const values = Object.fromEntries(
            new FormData(event.currentTarget).entries(),
        ) as Record<string, string>;
        visit(
            Object.fromEntries(
                Object.entries(values).filter(([, value]) => value !== ""),
            ),
        );
    }

    function open(next: Editor) {
        form.clearErrors();
        setError("");
        if (next.mode === "edit") {
            const p = next.policy;
            form.setData({
                scope: p.scope,
                document_type: p.document_type,
                prefix: p.prefix,
                include_year: p.include_year,
                number_width: String(p.number_width),
                reset_period: p.reset_period,
            });
        } else {
            form.setData({
                ...blank,
                scope: abilities.create ? "branch" : "clinic",
            });
        }
        setEditor(next);
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => setEditor(null),
        };
        if (editor?.mode === "edit") {
            // Document type and scope are fixed after creation, so they are never sent on update.
            form.transform(({ scope, document_type, ...rest }) => {
                void scope;
                void document_type;

                return rest;
            });
            form.put(`${base}/${editor.policy.id}`, options);
        } else {
            form.transform((data) => data);
            form.post(base, options);
        }
    }

    function act(
        policy: Policy,
        action: "activate" | "deactivate" | "archive" | "restore",
    ) {
        setError("");
        router.patch(
            `${base}/${policy.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onError: (errors) => setError(Object.values(errors).join(" ")),
                onHttpException: (response) => {
                    if (response.status === 403) {
                        setError(t("You do not have access to this action."));

                        return false;
                    }
                },
                onFinish: () => setLoading(false),
            },
        );
    }

    const field = (name: keyof typeof blank) => (
        <InputError message={formErrors[name]} />
    );
    const typeName = (code: string) => t(TYPE_LABEL[code] ?? code);

    return (
        <main
            className="space-y-5 p-4 md:p-6"
            dir={direction}
            aria-busy={loading}
        >
            <Head title={t("Document numbering")} />
            <div className="flex flex-wrap items-start justify-between gap-2">
                <Heading
                    title={t("Document numbering")}
                    description={branch.name}
                />
                {abilities.create && editor === null && (
                    <Button onClick={() => open({ mode: "create" })}>
                        {t("Add policy")}
                    </Button>
                )}
            </div>
            <p className="text-sm text-muted-foreground" role="note">
                {t(
                    "Changing a policy never renumbers documents that already have a number.",
                )}
            </p>
            {!canWrite && (
                <p className="text-sm text-muted-foreground" role="note">
                    {t("You can view numbering policies but not change them.")}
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
                            ? t("Edit policy")
                            : t("Add policy")}
                    </h2>
                    {editor.mode === "edit" ? (
                        <p>
                            <b>{typeName(editor.policy.document_type)}</b> ·{" "}
                            {editor.policy.scope === "clinic"
                                ? t("Whole clinic")
                                : t("This branch")}
                        </p>
                    ) : (
                        <>
                            <label className="grid gap-1">
                                {t("Document type")}
                                <select
                                    className={select}
                                    value={form.data.document_type}
                                    onChange={(event) =>
                                        form.setData(
                                            "document_type",
                                            event.target.value,
                                        )
                                    }
                                >
                                    {types.map((type) => (
                                        <option key={type} value={type}>
                                            {typeName(type)}
                                        </option>
                                    ))}
                                </select>
                                {field("document_type")}
                            </label>
                            <label className="grid gap-1">
                                {t("Applies to")}
                                <select
                                    className={select}
                                    value={form.data.scope}
                                    onChange={(event) =>
                                        form.setData(
                                            "scope",
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="branch">
                                        {t("This branch")}
                                    </option>
                                    {clinicWide.create && (
                                        <option value="clinic">
                                            {t("Whole clinic")}
                                        </option>
                                    )}
                                </select>
                                {field("scope")}
                            </label>
                        </>
                    )}
                    <div className="flex flex-wrap gap-3">
                        <label className="grid gap-1">
                            {t("Prefix")}
                            <Input
                                dir="ltr"
                                maxLength={20}
                                value={form.data.prefix}
                                onChange={(event) =>
                                    form.setData(
                                        "prefix",
                                        event.target.value.toUpperCase(),
                                    )
                                }
                            />
                            {field("prefix")}
                        </label>
                        <label className="grid gap-1">
                            {t("Number width (digits)")}
                            <Input
                                type="number"
                                dir="ltr"
                                min={3}
                                max={12}
                                value={form.data.number_width}
                                onChange={(event) =>
                                    form.setData(
                                        "number_width",
                                        event.target.value,
                                    )
                                }
                            />
                            {field("number_width")}
                        </label>
                        <label className="grid gap-1">
                            {t("Counter restarts")}
                            <select
                                className={select}
                                value={form.data.reset_period}
                                onChange={(event) =>
                                    form.setData(
                                        "reset_period",
                                        event.target.value,
                                    )
                                }
                            >
                                {resetPeriods.map((period) => (
                                    <option key={period} value={period}>
                                        {t(RESET_LABEL[period] ?? period)}
                                    </option>
                                ))}
                            </select>
                            {field("reset_period")}
                        </label>
                    </div>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.include_year}
                            onChange={(event) =>
                                form.setData(
                                    "include_year",
                                    event.target.checked,
                                )
                            }
                        />
                        {t("Include the year in the number")}
                    </label>
                    {field("include_year")}
                    <p className="text-sm">
                        {t("Example")}:{" "}
                        <bdi dir="ltr" data-testid="preview">
                            {preview(
                                form.data.prefix,
                                form.data.include_year,
                                form.data.number_width,
                                year,
                            )}
                        </bdi>
                    </p>
                    <InputError
                        message={formErrors.policy ?? formErrors.request}
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {editor.mode === "edit" ? t("Update") : t("Save")}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setEditor(null)}
                        >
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
                        maxLength={80}
                        defaultValue={filters.q ?? ""}
                        placeholder={t("Search by prefix or document type")}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Document type")}
                    <select
                        className={select}
                        name="document_type"
                        defaultValue={filters.document_type ?? ""}
                    >
                        <option value="">{t("All types")}</option>
                        {types.map((type) => (
                            <option key={type} value={type}>
                                {typeName(type)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Applies to")}
                    <select
                        className={select}
                        name="scope"
                        defaultValue={filters.scope ?? "all"}
                    >
                        <option value="all">{t("Everything")}</option>
                        <option value="clinic">{t("Whole clinic")}</option>
                        <option value="branch">{t("This branch")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select
                        className={select}
                        name="status"
                        defaultValue={filters.status ?? "all"}
                    >
                        <option value="all">{t("All unarchived")}</option>
                        <option value="active">{t("Active")}</option>
                        <option value="inactive">{t("Inactive")}</option>
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select
                        className={select}
                        name="sort"
                        defaultValue={filters.sort ?? "document_type"}
                    >
                        <option value="document_type">
                            {t("Document type")}
                        </option>
                        <option value="prefix">{t("Prefix")}</option>
                        <option value="scope">{t("Applies to")}</option>
                        <option value="status">{t("Status")}</option>
                        <option value="updated_at">{t("Last changed")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Order")}
                    <select
                        className={select}
                        name="dir"
                        defaultValue={filters.dir ?? "asc"}
                    >
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Rows per page")}
                    <select
                        className={select}
                        name="per_page"
                        defaultValue={policies.per_page}
                    >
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

            {!loading && policies.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">
                    {t("No numbering policies found.")}
                </p>
            ) : (
                <ul className="divide-y rounded-xl border" aria-live="polite">
                    {policies.data.map((policy) => (
                        <li
                            key={policy.id}
                            className="flex flex-wrap items-center justify-between gap-3 p-4"
                        >
                            <span className="space-y-1">
                                <b className="block">
                                    {typeName(policy.document_type)}
                                </b>
                                <span className="block text-sm">
                                    {t("Example")}:{" "}
                                    <bdi dir="ltr">{policy.example}</bdi>
                                </span>
                                <span className="block text-sm text-muted-foreground">
                                    {policy.scope === "clinic"
                                        ? t("Whole clinic")
                                        : t("This branch")}{" "}
                                    ·{" "}
                                    {policy.reset_period === "yearly"
                                        ? t("Restarts every year")
                                        : t("Never restarts")}{" "}
                                    ·{" "}
                                    {policy.deleted_at
                                        ? t("Archived")
                                        : policy.is_active
                                          ? t("Active")
                                          : t("Inactive")}
                                </span>
                            </span>
                            <span className="flex flex-wrap gap-2">
                                {!policy.deleted_at &&
                                    allowed(policy, "update") && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                open({ mode: "edit", policy })
                                            }
                                        >
                                            {t("Edit")}
                                        </Button>
                                    )}
                                {!policy.deleted_at &&
                                    allowed(policy, "update") &&
                                    (policy.is_active ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                act(policy, "deactivate")
                                            }
                                        >
                                            {t("Deactivate")}
                                        </Button>
                                    ) : (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                act(policy, "activate")
                                            }
                                        >
                                            {t("Activate")}
                                        </Button>
                                    ))}
                                {!policy.deleted_at &&
                                    !policy.is_active &&
                                    allowed(policy, "archive") && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => {
                                                if (
                                                    window.confirm(
                                                        t(
                                                            "Archive this policy? It can be restored later as inactive.",
                                                        ),
                                                    )
                                                ) {
                                                    act(policy, "archive");
                                                }
                                            }}
                                        >
                                            {t("Archive")}
                                        </Button>
                                    )}
                                {policy.deleted_at &&
                                    allowed(policy, "restore") && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                act(policy, "restore")
                                            }
                                        >
                                            {t("Restore")}
                                        </Button>
                                    )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {archived && policies.data.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    {t("Restoring a policy returns it inactive.")}
                </p>
            )}

            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <Button
                    variant="outline"
                    disabled={loading || policies.current_page <= 1}
                    onClick={() =>
                        visit({ ...filters, page: policies.current_page - 1 })
                    }
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: policies.current_page,
                        pages: policies.last_page,
                    })}
                </span>
                <Button
                    variant="outline"
                    disabled={
                        loading || policies.current_page >= policies.last_page
                    }
                    onClick={() =>
                        visit({ ...filters, page: policies.current_page + 1 })
                    }
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
