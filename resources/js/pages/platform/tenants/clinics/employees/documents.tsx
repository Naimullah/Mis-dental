import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

const selectStyle = "h-9 rounded-md border bg-background px-3 text-sm";

type Document = {
    id: number;
    document_type: string;
    mime_type: string;
    uploaded_by: string | null;
    created_at: string;
    archived: boolean;
};
type Filters = {
    type: string;
    state: "active" | "archived";
    direction: "asc" | "desc";
};
type Props = {
    clinic: { id: number; name: string };
    employee: {
        id: number;
        employee_no: string;
        first_name: string;
        last_name: string;
    };
    employeesUrl: string;
    documentsUrl: string;
    filters: Filters;
    documents: {
        data: Document[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    types: { value: string; label: string }[];
    maxKilobytes: number;
    canManage: boolean;
};

export default function EmployeeDocuments({
    clinic,
    employee,
    employeesUrl,
    documentsUrl,
    filters,
    documents,
    types,
    maxKilobytes,
    canManage,
}: Props) {
    const { t, direction } = useTrans();
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [picker, setPicker] = useState(0);
    const form = useForm<{ document_type: string; file: File | null }>({
        document_type: "",
        file: null,
    });
    const title = t("Employee documents");
    const typeLabel = (value: string) =>
        types.find((type) => type.value === value)?.label ?? value;

    const visit = (changes: Partial<Filters>) =>
        router.get(
            documentsUrl,
            { ...filters, ...changes },
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    const options = {
        preserveScroll: true,
        onStart: () => {
            setError("");
            setBusy(true);
        },
        onError: (errors: Record<string, string>) =>
            setError(Object.values(errors)[0] ?? ""),
        onFinish: () => setBusy(false),
    };

    return (
        <section dir={direction} className="module-index" aria-busy={loading}>
            <Head title={title} />
            <Heading
                title={title}
                description={`${clinic.name} · ${employee.first_name} ${employee.last_name} (${employee.employee_no})`}
            />
            <Link href={employeesUrl} className="underline underline-offset-2">
                {t("Back to employees")}
            </Link>
            {!canManage && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t(
                        "You can view and download these documents but cannot change them.",
                    )}
                </p>
            )}
            {canManage && (
                <form
                    className="flex flex-wrap items-end gap-3 rounded-md border p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(documentsUrl, {
                            preserveScroll: true,
                            forceFormData: true,
                            onSuccess: () => {
                                form.reset();
                                // A file input cannot be cleared from state, so it is remounted.
                                setPicker((value) => value + 1);
                            },
                        });
                    }}
                >
                    <label className="grid gap-1">
                        {t("Document type")}
                        <select
                            required
                            className={selectStyle}
                            value={form.data.document_type}
                            onChange={(event) =>
                                form.setData(
                                    "document_type",
                                    event.target.value,
                                )
                            }
                        >
                            <option value="">{t("Choose a type")}</option>
                            {types.map((type) => (
                                <option key={type.value} value={type.value}>
                                    {type.label}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.document_type} />
                    </label>
                    <label className="grid gap-1">
                        {t("File")}
                        <Input
                            key={picker}
                            required
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                            onChange={(event) =>
                                form.setData(
                                    "file",
                                    event.target.files?.[0] ?? null,
                                )
                            }
                        />
                        <span className="text-xs text-muted-foreground">
                            {t("PDF, JPG or PNG, up to :size MB.", {
                                size: maxKilobytes / 1024,
                            })}
                        </span>
                        <InputError message={form.errors.file} />
                    </label>
                    <Button disabled={form.processing}>
                        {form.processing
                            ? t("Uploading…")
                            : t("Upload document")}
                    </Button>
                </form>
            )}
            <div className="module-filters flex flex-wrap items-end gap-3">
                <label className="grid gap-1">
                    {t("Search by type")}
                    <select
                        className={selectStyle}
                        value={filters.type}
                        onChange={(event) =>
                            visit({ type: event.target.value })
                        }
                    >
                        <option value="">{t("All")}</option>
                        {types.map((type) => (
                            <option key={type.value} value={type.value}>
                                {type.label}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select
                        className={selectStyle}
                        value={filters.state}
                        onChange={(event) =>
                            visit({
                                state: event.target.value as Filters["state"],
                            })
                        }
                    >
                        <option value="active">{t("Active")}</option>
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort order")}
                    <select
                        className={selectStyle}
                        value={filters.direction}
                        onChange={(event) =>
                            visit({
                                direction: event.target
                                    .value as Filters["direction"],
                            })
                        }
                    >
                        <option value="desc">{t("Descending")}</option>
                        <option value="asc">{t("Ascending")}</option>
                    </select>
                </label>
            </div>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={error} />
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="bg-muted/50">
                        <tr>
                            {[
                                "Document type",
                                "Uploaded by",
                                "Uploaded on",
                                "Actions",
                            ].map((label) => (
                                <th
                                    key={label}
                                    scope="col"
                                    className="p-3 text-start"
                                >
                                    {t(label)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {documents.data.map((document) => (
                            <tr key={document.id} className="border-t">
                                <td className="p-3">
                                    {canManage && !document.archived ? (
                                        <select
                                            aria-label={t("Document type")}
                                            className={selectStyle}
                                            disabled={busy}
                                            value={document.document_type}
                                            onChange={(event) =>
                                                router.patch(
                                                    `${documentsUrl}/${document.id}`,
                                                    {
                                                        document_type:
                                                            event.target.value,
                                                    },
                                                    options,
                                                )
                                            }
                                        >
                                            {types.map((type) => (
                                                <option
                                                    key={type.value}
                                                    value={type.value}
                                                >
                                                    {type.label}
                                                </option>
                                            ))}
                                        </select>
                                    ) : (
                                        typeLabel(document.document_type)
                                    )}
                                </td>
                                <td className="p-3">
                                    <bdi>{document.uploaded_by ?? "—"}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {document.created_at.slice(0, 10)}
                                    </bdi>
                                </td>
                                <td className="flex flex-wrap gap-2 p-3">
                                    {!document.archived && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            asChild
                                        >
                                            <a
                                                href={`${documentsUrl}/${document.id}/download`}
                                            >
                                                {t("Download")}
                                            </a>
                                        </Button>
                                    )}
                                    {canManage && !document.archived && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            disabled={busy}
                                            onClick={() => {
                                                if (
                                                    window.confirm(
                                                        t(
                                                            "Archive this document? It is kept and can be restored.",
                                                        ),
                                                    )
                                                ) {
                                                    router.delete(
                                                        `${documentsUrl}/${document.id}`,
                                                        options,
                                                    );
                                                }
                                            }}
                                        >
                                            {t("Archive")}
                                        </Button>
                                    )}
                                    {canManage && document.archived && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            disabled={busy}
                                            onClick={() =>
                                                router.post(
                                                    `${documentsUrl}/${document.id}/restore`,
                                                    {},
                                                    options,
                                                )
                                            }
                                        >
                                            {t("Restore")}
                                        </Button>
                                    )}
                                </td>
                            </tr>
                        ))}
                        {documents.data.length === 0 && (
                            <tr>
                                <td colSpan={4} className="p-6 text-center">
                                    {t("No documents found.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="module-pagination flex flex-wrap items-center gap-2">
                {documents.prev_page_url && (
                    <Link href={documents.prev_page_url} preserveScroll>
                        {t("Previous")}
                    </Link>
                )}
                <span className="text-sm">
                    {t("Page :current of :last", {
                        current: documents.current_page,
                        last: documents.last_page,
                    })}
                </span>
                {documents.next_page_url && (
                    <Link href={documents.next_page_url} preserveScroll>
                        {t("Next")}
                    </Link>
                )}
            </div>
        </section>
    );
}
