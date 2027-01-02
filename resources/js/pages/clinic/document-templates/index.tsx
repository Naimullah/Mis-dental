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
const areaStyle =
    "min-h-20 w-full rounded-md border bg-background px-3 py-2 text-sm";
const digitLabels: Record<string, string> = {
    latn: "123",
    arab: "١٢٣",
    arabext: "۱۲۳",
};

type Template = {
    id: number;
    code: string;
    branch_id: number | null;
    document_type: string;
    locale_code: string;
    title: string;
    paper_size: string;
    header_text: string | null;
    footer_text: string | null;
    show_logo: boolean;
    version_no: number;
    numbering_system_code: string | null;
    is_active: boolean;
    can_update: boolean;
};
type Branch = { id: number; name: string; can_create: boolean };
type Language = {
    code: string;
    english_name: string;
    native_name: string | null;
};
type Filters = {
    q: string;
    type: string;
    locale: string;
    branch: string;
    status: "all" | "active" | "inactive";
    sort: string;
    dir: "asc" | "desc";
};
type Options = {
    branches: Branch[];
    locales: Language[];
    types: { value: string; label: string }[];
    paperSizes: string[];
};
type Props = Options & {
    clinic: { id: number; name: string; default_locale_code: string };
    filters: Filters;
    abilities: { view: boolean; create: boolean; update: boolean };
    templates: Paginated<Template>;
};

export default function DocumentTemplates({
    clinic,
    filters,
    abilities,
    templates,
    ...options
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Template | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const url = `/clinic/${clinic.id}/document-templates`;
    const title = t("Document templates");
    const typeLabel = (value: string) =>
        options.types.find((type) => type.value === value)?.label ?? value;
    const branchName = (id: number | null) =>
        id === null
            ? t("Whole clinic")
            : (options.branches.find((branch) => branch.id === id)?.name ??
              "—");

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

    const toggle = (template: Template) => {
        const question = template.is_active
            ? t("Deactivate this template? It can be activated again.")
            : t("Activate this template?");
        if (!window.confirm(question)) return;
        router.patch(
            `${url}/${template.id}/status`,
            { is_active: !template.is_active },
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
    const filter = (
        label: string,
        key: "type" | "locale" | "branch",
        values: [string, string][],
    ) => (
        <select
            className={selectStyle}
            aria-label={label}
            value={filters[key]}
            onChange={(event) => visit({ [key]: event.target.value })}
        >
            <option value="">{`${label}: ${t("All")}`}</option>
            {values.map(([value, text]) => (
                <option key={value} value={value}>
                    {text}
                </option>
            ))}
        </select>
    );

    return (
        <div className="module-index" dir={direction} aria-busy={loading}>
            <Head title={title} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={title} description={clinic.name} />
                {abilities.create && (
                    <Button onClick={() => setEditor("new")}>
                        {t("Add template")}
                    </Button>
                )}
            </div>
            {!abilities.create && !abilities.update && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t("You can view these templates but cannot change them.")}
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
                        aria-label={t("Search by title or code")}
                        placeholder={t("Search by title or code")}
                    />
                    <Button type="submit" variant="outline">
                        {t("Search")}
                    </Button>
                </form>
                {filter(
                    t("Document type"),
                    "type",
                    options.types.map((type) => [type.value, type.label]),
                )}
                {filter(
                    t("Language"),
                    "locale",
                    options.locales.map((language) => [
                        language.code,
                        language.native_name ?? language.english_name,
                    ]),
                )}
                {filter(t("Branch"), "branch", [
                    ["clinic", t("Whole clinic")],
                    ...options.branches.map((branch): [string, string] => [
                        String(branch.id),
                        branch.name,
                    ]),
                ])}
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
                    <option value="all">{`${t("Status")}: ${t("All")}`}</option>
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
                                    ["title", "Title"],
                                    ["document_type", "Document type"],
                                    ["locale_code", "Language"],
                                    [null, "Branch"],
                                    ["version_no", "Version"],
                                    ["is_active", "Status"],
                                ] as const
                            ).map(([column, label]) => (
                                <th
                                    key={label}
                                    scope="col"
                                    className="p-3 text-start"
                                    aria-sort={
                                        column && filters.sort === column
                                            ? filters.dir === "asc"
                                                ? "ascending"
                                                : "descending"
                                            : undefined
                                    }
                                >
                                    {column ? (
                                        <button
                                            type="button"
                                            className="hover:underline"
                                            onClick={() =>
                                                visit({
                                                    sort: column,
                                                    dir:
                                                        filters.sort ===
                                                            column &&
                                                        filters.dir === "asc"
                                                            ? "desc"
                                                            : "asc",
                                                })
                                            }
                                        >
                                            {t(label)}{" "}
                                            {filters.sort === column &&
                                                (filters.dir === "asc"
                                                    ? "↑"
                                                    : "↓")}
                                        </button>
                                    ) : (
                                        t(label)
                                    )}
                                </th>
                            ))}
                            <th scope="col" className="p-3 text-start">
                                {t("Actions")}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {templates.data.map((template) => (
                            <tr key={template.id} className="border-t">
                                <td className="p-3">
                                    <bdi>{template.title}</bdi>{" "}
                                    <bdi
                                        dir="ltr"
                                        className="text-muted-foreground"
                                    >
                                        {template.code}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {typeLabel(template.document_type)}
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{template.locale_code}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{branchName(template.branch_id)}</bdi>
                                </td>
                                <td className="p-3">{template.version_no}</td>
                                <td className="p-3">
                                    {t(
                                        template.is_active
                                            ? "Active"
                                            : "Inactive",
                                    )}
                                </td>
                                <td className="flex gap-2 p-3">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setEditor(template)}
                                    >
                                        {t(
                                            template.can_update
                                                ? "Edit"
                                                : "View",
                                        )}
                                    </Button>
                                    {template.can_update && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            disabled={saving}
                                            onClick={() => toggle(template)}
                                        >
                                            {t(
                                                template.is_active
                                                    ? "Deactivate"
                                                    : "Activate",
                                            )}
                                        </Button>
                                    )}
                                </td>
                            </tr>
                        ))}
                        {templates.data.length === 0 && (
                            <tr>
                                <td colSpan={7} className="p-6 text-center">
                                    {t("No templates found.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="module-pagination flex flex-wrap items-center gap-3">
                {templates.prev_page_url && (
                    <Link href={templates.prev_page_url} preserveScroll>
                        {t("Previous")}
                    </Link>
                )}
                <span className="text-sm">
                    {t("Page :current of :last", {
                        current: templates.current_page,
                        last: templates.last_page,
                    })}
                </span>
                {templates.next_page_url && (
                    <Link href={templates.next_page_url} preserveScroll>
                        {t("Next")}
                    </Link>
                )}
            </div>
            {editor && (
                <TemplateForm
                    key={editor === "new" ? "new" : editor.id}
                    url={url}
                    template={editor === "new" ? null : editor}
                    defaultLocale={clinic.default_locale_code}
                    options={options}
                    close={() => setEditor(null)}
                />
            )}
        </div>
    );
}

function TemplateForm({
    url,
    template,
    defaultLocale,
    options,
    close,
}: {
    url: string;
    template: Template | null;
    defaultLocale: string;
    options: Options;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const readOnly = template !== null && !template.can_update;
    const form = useForm({
        code: template?.code ?? "",
        branch_id: template?.branch_id ? String(template.branch_id) : "",
        document_type: template?.document_type ?? "receipt",
        locale_code: template?.locale_code ?? defaultLocale,
        title: template?.title ?? "",
        paper_size: template?.paper_size ?? "A4",
        numbering_system_code: template?.numbering_system_code ?? "",
        header_text: template?.header_text ?? "",
        footer_text: template?.footer_text ?? "",
        show_logo: template?.show_logo ?? false,
    });
    const errors: Record<string, string | undefined> = form.errors;
    const textDirection = ["fa", "ps", "ar", "ur"].includes(
        form.data.locale_code.split("-")[0],
    )
        ? "rtl"
        : "ltr";

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (readOnly) return;
        const options = { preserveScroll: true, onSuccess: close };
        if (template) {
            // The code and branch are fixed once the template exists.
            form.transform(({ code, branch_id, ...data }) => {
                void code;
                void branch_id;
                return data;
            });
            form.put(`${url}/${template.id}`, options);
        } else {
            form.post(url, options);
        }
    };
    const select = (
        label: string,
        key:
            | "document_type"
            | "locale_code"
            | "paper_size"
            | "numbering_system_code",
        values: [string, string][],
    ) => (
        <label className="block space-y-1 text-sm">
            <span>{label}</span>
            <select
                className={`${selectStyle} w-full`}
                disabled={readOnly}
                value={form.data[key]}
                onChange={(event) => form.setData(key, event.target.value)}
            >
                {values.map(([value, text]) => (
                    <option key={value} value={value}>
                        {text}
                    </option>
                ))}
            </select>
            <InputError message={errors[key]} />
        </label>
    );

    return (
        <Dialog open onOpenChange={(open) => !open && close()}>
            <DialogContent className="max-h-[85vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            template === null
                                ? "Add template"
                                : readOnly
                                  ? "View template"
                                  : "Edit template",
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            "Changing the printed content creates a new version.",
                        )}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-3" dir={direction}>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Code")}</span>
                        <Input
                            required
                            dir="ltr"
                            maxLength={64}
                            readOnly={template !== null}
                            value={form.data.code}
                            onChange={(event) =>
                                form.setData(
                                    "code",
                                    event.target.value.toLowerCase(),
                                )
                            }
                        />
                        <InputError message={errors.code} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Branch")}</span>
                        <select
                            className={`${selectStyle} w-full`}
                            disabled={template !== null}
                            value={form.data.branch_id}
                            onChange={(event) =>
                                form.setData("branch_id", event.target.value)
                            }
                        >
                            <option value="">{t("Whole clinic")}</option>
                            {options.branches
                                .filter(
                                    (branch) =>
                                        branch.can_create ||
                                        String(branch.id) ===
                                            form.data.branch_id,
                                )
                                .map((branch) => (
                                    <option key={branch.id} value={branch.id}>
                                        {branch.name}
                                    </option>
                                ))}
                        </select>
                        <InputError message={errors.branch_id} />
                    </label>
                    {select(
                        t("Document type"),
                        "document_type",
                        options.types.map((type) => [type.value, type.label]),
                    )}
                    {select(
                        t("Language"),
                        "locale_code",
                        options.locales.map((language) => [
                            language.code,
                            language.native_name ?? language.english_name,
                        ]),
                    )}
                    <label className="block space-y-1 text-sm">
                        <span>{t("Title")}</span>
                        <Input
                            required
                            dir={textDirection}
                            maxLength={180}
                            readOnly={readOnly}
                            value={form.data.title}
                            onChange={(event) =>
                                form.setData("title", event.target.value)
                            }
                        />
                        <InputError message={errors.title} />
                    </label>
                    {select(
                        t("Paper size"),
                        "paper_size",
                        options.paperSizes.map((size) => [
                            size,
                            size.replace("_", " "),
                        ]),
                    )}
                    {select(t("Printed digits"), "numbering_system_code", [
                        ["", t("Language default")],
                        ...Object.entries(digitLabels),
                    ])}
                    {(
                        [
                            ["header_text", "Header text"],
                            ["footer_text", "Footer text"],
                        ] as const
                    ).map(([key, label]) => (
                        <label key={key} className="block space-y-1 text-sm">
                            <span>{t(label)}</span>
                            <textarea
                                className={areaStyle}
                                dir={textDirection}
                                maxLength={4000}
                                readOnly={readOnly}
                                value={form.data[key]}
                                onChange={(event) =>
                                    form.setData(key, event.target.value)
                                }
                            />
                            <InputError message={errors[key]} />
                        </label>
                    ))}
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            disabled={readOnly}
                            checked={form.data.show_logo}
                            onChange={(event) =>
                                form.setData("show_logo", event.target.checked)
                            }
                        />
                        {t("Show the clinic logo")}
                    </label>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={close}>
                            {t(readOnly ? "Close" : "Cancel")}
                        </Button>
                        {!readOnly && (
                            <Button disabled={form.processing}>
                                {form.processing ? t("Saving…") : t("Save")}
                            </Button>
                        )}
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
