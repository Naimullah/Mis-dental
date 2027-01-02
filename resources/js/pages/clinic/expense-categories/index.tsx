import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

const selectStyle = "h-9 rounded-md border bg-background px-3 text-sm";

type Category = {
    id: number;
    code: string;
    name: string;
    display_name: string;
    translations: Record<string, string>;
    is_active: boolean;
};
type Locale = { code: string; native_name: string };
type Filters = {
    q: string;
    status: "all" | "active" | "inactive";
    sort: "code" | "name" | "is_active";
    dir: "asc" | "desc";
};
type Props = {
    clinic: { id: number; name: string };
    filters: Filters;
    categories: Paginated<Category>;
    locales: Locale[];
    abilities: { view: boolean; create: boolean; update: boolean };
};

export default function ExpenseCategories({
    clinic,
    filters,
    categories,
    locales,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Category | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const url = `/clinic/${clinic.id}/expense-categories`;
    const title = t("Expense categories");

    const visit = (changes: Partial<Filters>) =>
        router.get(
            url,
            { ...filters, ...changes },
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );

    const toggle = (category: Category) => {
        const question = category.is_active
            ? t("Deactivate this category? It can be activated again.")
            : t("Activate this category?");
        if (!window.confirm(question)) return;
        router.patch(
            `${url}/${category.id}/status`,
            { is_active: !category.is_active },
            {
                preserveScroll: true,
                onStart: () => {
                    setError("");
                    setSaving(true);
                },
                onError: (errors: Record<string, string>) =>
                    setError(Object.values(errors)[0] ?? ""),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <div className="module-index" dir={direction} aria-busy={loading}>
            <Head title={title} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={title} description={clinic.name} />
                {abilities.create && (
                    <Button onClick={() => setEditor("new")}>
                        {t("Add category")}
                    </Button>
                )}
            </div>
            {!abilities.create && !abilities.update && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t(
                        "You can view expense categories but cannot change them.",
                    )}
                </p>
            )}
            <div className="module-filters flex flex-wrap items-center gap-3">
                <form
                    className="flex gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const q = new FormData(event.currentTarget).get("q");
                        visit({ q: typeof q === "string" ? q : "" });
                    }}
                >
                    <Input
                        key={filters.q}
                        name="q"
                        type="search"
                        dir="auto"
                        maxLength={100}
                        defaultValue={filters.q}
                        aria-label={t("Search by code or name")}
                        placeholder={t("Search by code or name")}
                    />
                    <Button type="submit" variant="outline">
                        {t("Search")}
                    </Button>
                </form>
                <select
                    className={selectStyle}
                    aria-label={t("Status")}
                    value={filters.status}
                    onChange={(event) =>
                        visit({
                            status: event.target.value as Filters["status"],
                        })
                    }
                >
                    <option value="all">{t("All")}</option>
                    <option value="active">{t("Active")}</option>
                    <option value="inactive">{t("Inactive")}</option>
                </select>
            </div>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={error} />
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="bg-muted/50">
                        <tr>
                            {(
                                [
                                    ["code", "Code"],
                                    ["name", "Name"],
                                    ["is_active", "Status"],
                                ] as const
                            ).map(([column, label]) => (
                                <th
                                    key={column}
                                    scope="col"
                                    className="p-3 text-start"
                                    aria-sort={
                                        filters.sort === column
                                            ? filters.dir === "asc"
                                                ? "ascending"
                                                : "descending"
                                            : "none"
                                    }
                                >
                                    <button
                                        type="button"
                                        className="hover:underline"
                                        onClick={() =>
                                            visit({
                                                sort: column,
                                                dir:
                                                    filters.sort === column &&
                                                    filters.dir === "asc"
                                                        ? "desc"
                                                        : "asc",
                                            })
                                        }
                                    >
                                        {t(label)}{" "}
                                        {filters.sort === column &&
                                            (filters.dir === "asc" ? "↑" : "↓")}
                                    </button>
                                </th>
                            ))}
                            {abilities.update && (
                                <th scope="col" className="p-3 text-start">
                                    {t("Actions")}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {categories.data.map((category) => (
                            <tr key={category.id} className="border-t">
                                <td className="p-3">
                                    <bdi dir="ltr">{category.code}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{category.display_name}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(
                                        category.is_active
                                            ? "Active"
                                            : "Inactive",
                                    )}
                                </td>
                                {abilities.update && (
                                    <td className="flex gap-2 p-3">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => setEditor(category)}
                                        >
                                            {t("Edit")}
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            disabled={saving}
                                            onClick={() => toggle(category)}
                                        >
                                            {t(
                                                category.is_active
                                                    ? "Deactivate"
                                                    : "Activate",
                                            )}
                                        </Button>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {categories.data.length === 0 && (
                            <tr>
                                <td colSpan={4} className="p-6 text-center">
                                    {t("No expense categories found.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="module-pagination flex flex-wrap items-center gap-3">
                {categories.prev_page_url && (
                    <Link href={categories.prev_page_url} preserveScroll>
                        {t("Previous")}
                    </Link>
                )}
                <span className="text-sm">
                    {t("Page :current of :last", {
                        current: categories.current_page,
                        last: categories.last_page,
                    })}
                </span>
                {categories.next_page_url && (
                    <Link href={categories.next_page_url} preserveScroll>
                        {t("Next")}
                    </Link>
                )}
            </div>
            {editor && (
                <CategoryForm
                    key={editor === "new" ? "new" : editor.id}
                    url={url}
                    category={editor === "new" ? null : editor}
                    locales={locales}
                    close={() => setEditor(null)}
                />
            )}
        </div>
    );
}

function CategoryForm({
    url,
    category,
    locales,
    close,
}: {
    url: string;
    category: Category | null;
    locales: Locale[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        code: category?.code ?? "",
        name: category?.name ?? "",
        translations: Object.fromEntries(
            locales.map(({ code }) => [
                code,
                category?.translations[code] ?? "",
            ]),
        ) as Record<string, string>,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (category) form.put(`${url}/${category.id}`, options);
        else form.post(url, options);
    };

    return (
        <Dialog open onOpenChange={(open) => !open && close()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {t(category ? "Edit category" : "Add category")}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            "The code cannot be changed after the category is added.",
                        )}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4" dir={direction}>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Code")}</span>
                        <Input
                            required
                            dir="ltr"
                            maxLength={40}
                            readOnly={category !== null}
                            value={form.data.code}
                            onChange={(event) =>
                                form.setData(
                                    "code",
                                    event.target.value.toUpperCase(),
                                )
                            }
                        />
                        <InputError message={form.errors.code} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Name")}</span>
                        <Input
                            required
                            dir="auto"
                            maxLength={180}
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData("name", event.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </label>
                    <fieldset className="space-y-3">
                        <legend className="text-sm font-medium">
                            {t("Names in other languages")}
                        </legend>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                "Leave a name empty to use the default language.",
                            )}
                        </p>
                        {locales.map((locale) => (
                            <label
                                key={locale.code}
                                className="block space-y-1 text-sm"
                            >
                                <bdi>{locale.native_name}</bdi>
                                <Input
                                    lang={locale.code}
                                    dir={
                                        /^(fa|ps|ar|ur)\b/.test(locale.code)
                                            ? "rtl"
                                            : "ltr"
                                    }
                                    maxLength={160}
                                    value={form.data.translations[locale.code]}
                                    onChange={(event) =>
                                        form.setData("translations", {
                                            ...form.data.translations,
                                            [locale.code]: event.target.value,
                                        })
                                    }
                                />
                                <InputError
                                    message={
                                        errors[`translations.${locale.code}`]
                                    }
                                />
                            </label>
                        ))}
                        <InputError message={errors.translations} />
                    </fieldset>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={close}>
                            {t("Cancel")}
                        </Button>
                        <Button disabled={form.processing}>
                            {form.processing ? t("Saving…") : t("Save")}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
