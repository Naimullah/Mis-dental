import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import ModuleTable from "@/components/module-table";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export type Account = {
    id: number;
    branch_id: number | null;
    code: string;
    account_name: string;
    account_type: string;
    currency_code: string;
    is_default: boolean;
    allow_negative: boolean;
    is_active: boolean;
    deleted_at: string | null;
};

type Props = {
    branch: { id: number; name: string };
    accounts: Paginated<Account>;
    filters: {
        q?: string;
        status?: string;
        scope?: string;
        account_type?: string;
        currency_code?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    accountTypes: string[];
    currencies: string[];
    canOpen: boolean;
    base: string;
    abilities: Record<"create" | "update" | "archive" | "restore" | "reveal", boolean>;
};

type Editor = { mode: "create" } | { mode: "edit"; account: Account };

const TYPE_LABELS: Record<string, string> = {
    cash: "Cash",
    bank: "Bank",
    mobile_wallet: "Mobile wallet",
    card_settlement: "Card settlement",
    other: "Other",
};

/** Asks the server for the masked end of an identifier. The request is audited, so it is only made on a click. */
async function requestMasked(url: string): Promise<string> {
    const token = document.cookie
        .split("; ")
        .find((v) => v.startsWith("XSRF-TOKEN="))
        ?.split("=")[1];
    const response = await fetch(url, {
        method: "POST",
        credentials: "same-origin",
        headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-XSRF-TOKEN": decodeURIComponent(token ?? ""),
        },
    });

    if (!response.ok) {
        throw new Error(String(response.status));
    }

    return ((await response.json()) as { masked: string }).masked;
}

/**
 * Financial accounts of one branch and its legal entity. The identifier is write-only here: editing replaces it, and
 * only holders of the reveal permission can ask for its last characters. Accounts are archived and restored, never
 * deleted. Names are shown exactly as entered (dir="auto").
 */
export default function FinancialAccounts({
    branch,
    accounts,
    filters,
    accountTypes,
    currencies,
    canOpen,
    base,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const [masked, setMasked] = useState<Record<number, string>>({});
    const [revealing, setRevealing] = useState<number | null>(null);
    const form = useForm({
        scope: "branch",
        code: "",
        account_name: "",
        account_type: accountTypes[0] ?? "",
        currency_code: currencies[0] ?? "",
        account_identifier: "",
        is_default: false,
        allow_negative: false,
        is_active: true,
    });
    const select = "rounded border bg-background p-2";
    const typeLabel = (type: string) => t(TYPE_LABELS[type] ?? type);

    function visit(query: Record<string, string | number | undefined>) {
        router.get(base, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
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
        const account = next.mode === "edit" ? next.account : null;
        form.setData({
            scope: account && account.branch_id === null ? "entity" : "branch",
            code: account?.code ?? "",
            account_name: account?.account_name ?? "",
            account_type: account?.account_type ?? accountTypes[0] ?? "",
            currency_code: account?.currency_code ?? currencies[0] ?? "",
            account_identifier: "",
            is_default: account?.is_default ?? false,
            allow_negative: account?.allow_negative ?? false,
            is_active: account?.is_active ?? true,
        });
        setEditor(next);
    }

    function close() {
        // A typed identifier must not stay in memory after the form is closed.
        form.setData("account_identifier", "");
        setEditor(null);
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };

        if (editor?.mode === "edit") {
            // Scope, code, type and currency are fixed after creation, so they are never sent on update.
            form.transform(
                (data) =>
                    ({
                        account_name: data.account_name,
                        account_identifier: data.account_identifier,
                        is_default: data.is_default,
                        allow_negative: data.allow_negative,
                        is_active: data.is_active,
                    }) as typeof data,
            );
            setMasked(({ [editor.account.id]: _replaced, ...rest }) => rest);
            form.put(`${base}/${editor.account.id}`, options);
        } else {
            form.transform((data) => data);
            form.post(base, options);
        }
    }

    function act(account: Account, action: "archive" | "restore") {
        setError("");
        router.patch(
            `${base}/${account.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onError: (errors) => setError(Object.values(errors).join(" ")),
                onFinish: () => setLoading(false),
            },
        );
    }

    async function reveal(account: Account) {
        setError("");
        setRevealing(account.id);

        try {
            const value = await requestMasked(`${base}/${account.id}/reveal`);
            setMasked((current) => ({ ...current, [account.id]: value }));
        } catch (failure) {
            setError(
                (failure as Error).message === "403"
                    ? t("You do not have access to this information.")
                    : t("The identifier could not be shown. Try again."),
            );
        } finally {
            setRevealing(null);
        }
    }

    const formErrors = form.errors as Record<string, string | undefined>;
    const archived = filters.status === "archived";

    return (
        <main className="module-index" dir={direction} aria-busy={loading}>
            <Head title={t("Financial accounts")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Financial accounts")} description={branch.name} />
                {abilities.create && canOpen && editor === null && (
                    <Button onClick={() => open({ mode: "create" })}>{t("Add account")}</Button>
                )}
            </div>
            {abilities.create && !canOpen && (
                <p className="text-sm text-muted-foreground">
                    {t("This branch has no registered legal entity for new accounts.")}
                </p>
            )}

            {editor !== null && (
                <form
                    onSubmit={save}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                    autoComplete="off"
                >
                    {editor.mode === "create" && (
                        <label className="grid gap-1">
                            {t("Belongs to")}
                            <select
                                name="scope"
                                className={select}
                                value={form.data.scope}
                                onChange={(event) => form.setData("scope", event.target.value)}
                            >
                                <option value="branch">{t("This branch")}</option>
                                <option value="entity">{t("Whole legal entity")}</option>
                            </select>
                            <InputError message={formErrors.scope} />
                        </label>
                    )}
                    <label className="grid gap-1">
                        {t("Code")}
                        <Input
                            name="code"
                            dir="ltr"
                            maxLength={40}
                            readOnly={editor.mode === "edit"}
                            value={form.data.code}
                            onChange={(event) => form.setData("code", event.target.value)}
                        />
                        <InputError message={formErrors.code} />
                    </label>
                    <label className="grid gap-1">
                        {t("Account name")}
                        <Input
                            name="account_name"
                            dir="auto"
                            maxLength={180}
                            value={form.data.account_name}
                            onChange={(event) => form.setData("account_name", event.target.value)}
                        />
                        <InputError message={formErrors.account_name} />
                    </label>
                    <label className="grid gap-1">
                        {t("Account type")}
                        <select
                            name="account_type"
                            className={select}
                            disabled={editor.mode === "edit"}
                            value={form.data.account_type}
                            onChange={(event) => form.setData("account_type", event.target.value)}
                        >
                            {accountTypes.map((type) => (
                                <option key={type} value={type}>
                                    {typeLabel(type)}
                                </option>
                            ))}
                        </select>
                        <InputError message={formErrors.account_type} />
                    </label>
                    <label className="grid gap-1">
                        {t("Currency")}
                        <select
                            name="currency_code"
                            className={select}
                            dir="ltr"
                            disabled={editor.mode === "edit"}
                            value={form.data.currency_code}
                            onChange={(event) => form.setData("currency_code", event.target.value)}
                        >
                            {/* An account keeps its currency even after that currency is deactivated. */}
                            {(currencies.includes(form.data.currency_code)
                                ? currencies
                                : [form.data.currency_code, ...currencies]
                            ).map((code) => (
                                <option key={code} value={code}>
                                    {code}
                                </option>
                            ))}
                        </select>
                        <InputError message={formErrors.currency_code} />
                    </label>
                    {editor.mode === "edit" && (
                        <p className="text-sm text-muted-foreground">
                            {t("Code, type, currency and owner cannot be changed.")}
                        </p>
                    )}
                    <label className="grid gap-1">
                        {t("Account identifier")}
                        <Input
                            name="account_identifier"
                            dir="ltr"
                            maxLength={190}
                            autoComplete="off"
                            value={form.data.account_identifier}
                            onChange={(event) =>
                                form.setData("account_identifier", event.target.value)
                            }
                        />
                        <span className="text-sm text-muted-foreground">
                            {editor.mode === "edit"
                                ? t("Leave empty to keep the current identifier.")
                                : t("Stored encrypted. It cannot be read back in full.")}
                        </span>
                        <InputError message={formErrors.account_identifier} />
                    </label>
                    {(
                        [
                            ["is_default", "Default account"],
                            ["allow_negative", "Allow negative balance"],
                            ["is_active", "Active"],
                        ] as const
                    ).map(([field, label]) => (
                        <label key={field} className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                name={field}
                                checked={form.data[field]}
                                onChange={(event) => form.setData(field, event.target.checked)}
                            />
                            {t(label)}
                        </label>
                    ))}
                    <InputError
                        message={
                            formErrors.is_default ??
                            formErrors.is_active ??
                            formErrors.allow_negative ??
                            formErrors.request
                        }
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {editor.mode === "edit" ? t("Update") : t("Save")}
                        </Button>
                        <Button type="button" variant="outline" onClick={close}>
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
                        maxLength={180}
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
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Belongs to")}
                    <select className={select} name="scope" defaultValue={filters.scope ?? "all"}>
                        <option value="all">{t("All")}</option>
                        <option value="branch">{t("This branch")}</option>
                        <option value="entity">{t("Whole legal entity")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Account type")}
                    <select
                        className={select}
                        name="account_type"
                        defaultValue={filters.account_type ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {accountTypes.map((type) => (
                            <option key={type} value={type}>
                                {typeLabel(type)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Currency")}
                    <select
                        className={select}
                        name="currency_code"
                        defaultValue={filters.currency_code ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {currencies.map((code) => (
                            <option key={code} value={code}>
                                {code}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select className={select} name="sort" defaultValue={filters.sort ?? "code"}>
                        <option value="code">{t("Code")}</option>
                        <option value="account_name">{t("Account name")}</option>
                        <option value="account_type">{t("Account type")}</option>
                        <option value="currency_code">{t("Currency")}</option>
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
                    <select className={select} name="per_page" defaultValue={accounts.per_page}>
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

            {!loading && accounts.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">
                    {t("No financial accounts found.")}
                </p>
            ) : (
                <ModuleTable
                    headings={[
                        t("Account name"),
                        t("Code"),
                        t("Account type"),
                        t("Currency"),
                        t("Belongs to"),
                        t("Status"),
                        ...(abilities.reveal ? [t("Account identifier")] : []),
                        t("Actions"),
                    ]}
                >
                    {accounts.data.map((account) => (
                        <tr key={account.id}>
                            <td>
                                <b className="block" dir="auto">
                                    <bdi>{account.account_name}</bdi>
                                </b>
                                {account.is_default && (
                                    <span className="text-sm">{t("Default account")}</span>
                                )}
                                {account.allow_negative && (
                                    <span className="block text-sm text-muted-foreground">
                                        {t("Allow negative balance")}
                                    </span>
                                )}
                            </td>
                            <td>
                                <bdi dir="ltr">{account.code}</bdi>
                            </td>
                            <td>{typeLabel(account.account_type)}</td>
                            <td>
                                <bdi dir="ltr">{account.currency_code}</bdi>
                            </td>
                            <td>
                                {account.branch_id === null
                                    ? t("Whole legal entity")
                                    : t("This branch")}
                            </td>
                            <td>
                                {account.deleted_at
                                    ? t("Archived")
                                    : account.is_active
                                      ? t("Active")
                                      : t("Inactive")}
                            </td>
                            {abilities.reveal && (
                                <td>
                                    {account.deleted_at ? null : masked[account.id] ? (
                                        <bdi dir="ltr">{masked[account.id]}</bdi>
                                    ) : (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={revealing === account.id}
                                            onClick={() => void reveal(account)}
                                        >
                                            {revealing === account.id
                                                ? t("Loading...")
                                                : t("Reveal")}
                                        </Button>
                                    )}
                                </td>
                            )}
                            <td>
                                <span className="flex flex-wrap gap-2">
                                    {!account.deleted_at && abilities.update && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => open({ mode: "edit", account })}
                                        >
                                            {t("Edit")}
                                        </Button>
                                    )}
                                    {!account.deleted_at &&
                                        abilities.archive &&
                                        !account.is_active && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => {
                                                    if (
                                                        window.confirm(
                                                            t(
                                                                "Archive this account? It can be restored later as inactive.",
                                                            ),
                                                        )
                                                    ) {
                                                        act(account, "archive");
                                                    }
                                                }}
                                            >
                                                {t("Archive")}
                                            </Button>
                                        )}
                                    {account.deleted_at && abilities.restore && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => act(account, "restore")}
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
            {archived && accounts.data.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    {t("Restoring an account returns it inactive.")}
                </p>
            )}

            <div className="module-pagination flex flex-wrap items-center gap-4">
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || accounts.current_page <= 1}
                    onClick={() => visit({ ...filters, page: accounts.current_page - 1 })}
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: accounts.current_page,
                        pages: accounts.last_page,
                    })}
                </span>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || accounts.current_page >= accounts.last_page}
                    onClick={() => visit({ ...filters, page: accounts.current_page + 1 })}
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
