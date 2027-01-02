import { Head, Link, router, setLayoutProps } from "@inertiajs/react";
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    FileSpreadsheet,
    FileText,
    Pencil,
    Plus,
} from "lucide-react";
import { useEffect, useState } from "react";
import { LocalizedTypeName } from "@/components/type-translations-dialog";
import type { DocumentTranslations } from "@/components/identity-document-types/translation-fields";
import Heading from "@/components/heading";
import {
    DOCUMENT_TYPES_URL,
    DocumentTypeFormDialog,
} from "@/components/identity-document-types/document-type-form-dialog";
import { Badge } from "@/components/ui/badge";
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import { useTrans } from "@/lib/i18n";
import type { CountryOption } from "@/types/administrative-area";
import type { Paginated } from "@/types/currency";
import type { DocumentTypeFilters, DocumentTypeRow } from "@/types/identity-document-type";

type Props = {
    translationData: DocumentTranslations | null;
    documentTypes: Paginated<DocumentTypeRow> | null;
    filters: DocumentTypeFilters;
    countries: CountryOption[];
    patternMaxLength: number;
    exportsAvailable: { xlsx: boolean; pdf: boolean };
    abilities?: { view: boolean; create: boolean; update: boolean };
};

function queryFor(filters: DocumentTypeFilters): Record<string, string> {
    const query: Record<string, string> = {
        country: filters.country,
        status: filters.status,
        sort: filters.sort,
        dir: filters.dir,
        per_page: String(filters.per_page),
    };

    if (filters.q !== "") {
        query.q = filters.q;
    }

    return query;
}

export default function IdentityDocumentTypesIndex({
    translationData,
    documentTypes,
    filters,
    countries,
    patternMaxLength,
    exportsAvailable,
    abilities = { view: true, create: true, update: true },
}: Props) {
    const { t, direction } = useTrans();
    const [search, setSearch] = useState(filters.q);
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<DocumentTypeRow | null>(null);
    const [statusTarget, setStatusTarget] = useState<DocumentTypeRow | null>(null);
    const [loading, setLoading] = useState(false);
    const [statusError, setStatusError] = useState<string | null>(null);
    const [statusSaving, setStatusSaving] = useState(false);

    useEffect(() => {
        setLayoutProps({
            breadcrumbs: [
                { title: t("Master Data"), href: DOCUMENT_TYPES_URL },
                {
                    title: t("Identity document types"),
                    href: DOCUMENT_TYPES_URL,
                },
            ],
        });
    }, [t]);

    const visit = (changes: Partial<DocumentTypeFilters>) => {
        router.get(DOCUMENT_TYPES_URL, queryFor({ ...filters, ...changes }), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    };

    useEffect(() => {
        if (search.trim() === filters.q) {
            return;
        }

        const timer = window.setTimeout(() => visit({ q: search.trim() }), 300);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    useEffect(() => {
        setStatusError(null);
    }, [statusTarget]);

    const confirmStatus = () => {
        if (!statusTarget) {
            return;
        }

        router.patch(
            `${DOCUMENT_TYPES_URL}/${statusTarget.id}/status`,
            { is_active: !statusTarget.is_active },
            {
                preserveScroll: true,
                onStart: () => {
                    setStatusSaving(true);
                    setStatusError(null);
                },
                onError: (errors) =>
                    setStatusError(
                        Object.values(errors)[0] ?? t("The status could not be changed."),
                    ),
                onSuccess: () => setStatusTarget(null),
                onFinish: () => setStatusSaving(false),
            },
        );
    };

    const sortHeader = (column: DocumentTypeFilters["sort"], label: string) => {
        const active = filters.sort === column;
        const Icon = !active ? ArrowUpDown : filters.dir === "asc" ? ArrowUp : ArrowDown;

        return (
            <th
                scope="col"
                className="px-3 py-2 text-start font-medium"
                aria-sort={active ? (filters.dir === "asc" ? "ascending" : "descending") : "none"}
            >
                <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground"
                    onClick={() =>
                        visit({
                            sort: column,
                            dir: active && filters.dir === "asc" ? "desc" : "asc",
                        })
                    }
                    title={t("Sort by :column", { column: label })}
                >
                    {label}
                    <Icon className="size-3.5" aria-hidden />
                </button>
            </th>
        );
    };

    const usage = (type: DocumentTypeRow) =>
        type.documents_count === null || type.documents_count === undefined
            ? t("Usage unknown")
            : t(":count patient documents use this type", {
                  count: String(type.documents_count),
              });

    const statusBadge = (type: DocumentTypeRow) => (
        <div className="flex flex-col items-start gap-1">
            <Badge variant={type.is_active ? "default" : "secondary"}>
                {type.is_active ? t("Active") : t("Inactive")}
            </Badge>
            <span className="text-xs text-muted-foreground">{usage(type)}</span>
        </div>
    );

    const pattern = (type: DocumentTypeRow) => (
        <span className="font-mono text-xs" dir="ltr">
            {type.optional_format_regex ?? "—"}
        </span>
    );

    const actions = (type: DocumentTypeRow) => (
        <div className="flex flex-wrap gap-2">
            {abilities.update && (
                <Button variant="outline" size="sm" onClick={() => setEditing(type)}>
                    <Pencil aria-hidden />
                    {t("Edit")}
                </Button>
            )}
            {!abilities.update && translationData?.abilities.view && (
                <Button variant="outline" size="sm" onClick={() => setEditing(type)}>
                    {t("Translations")}
                </Button>
            )}
            {abilities.update && (
                <Button variant="ghost" size="sm" onClick={() => setStatusTarget(type)}>
                    {type.is_active ? t("Deactivate") : t("Activate")}
                </Button>
            )}
        </div>
    );

    const exportQuery = new URLSearchParams(queryFor(filters)).toString();

    return (
        <>
            <Head title={t("Identity document types")} />

            <div className="module-index" dir={direction} aria-busy={loading}>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <Heading title={t("Identity document types")} />
                    {documentTypes && (
                        <div className="flex flex-wrap gap-2">
                            {exportsAvailable.xlsx && (
                                <Button variant="outline" asChild>
                                    <a href={`${DOCUMENT_TYPES_URL}/export/xlsx?${exportQuery}`}>
                                        <FileSpreadsheet aria-hidden />
                                        {t("Export Excel")}
                                    </a>
                                </Button>
                            )}
                            {exportsAvailable.pdf && (
                                <Button variant="outline" asChild>
                                    <a href={`${DOCUMENT_TYPES_URL}/export/pdf?${exportQuery}`}>
                                        <FileText aria-hidden />
                                        {t("Export PDF")}
                                    </a>
                                </Button>
                            )}
                            {abilities.create && (
                                <Button onClick={() => setCreating(true)}>
                                    <Plus aria-hidden />
                                    {t("Add document type")}
                                </Button>
                            )}
                        </div>
                    )}
                </div>

                <div className="module-filters flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <Select
                        value={filters.country === "" ? undefined : filters.country}
                        onValueChange={(value) => visit({ country: value, q: "" })}
                    >
                        <SelectTrigger className="sm:w-64" aria-label={t("Country")}>
                            <SelectValue placeholder={t("Choose a country")} />
                        </SelectTrigger>
                        <SelectContent>
                            {countries.map((country) => (
                                <SelectItem key={country.iso2} value={country.iso2}>
                                    <bdi dir="ltr">
                                        {country.iso2} — {country.english_name}
                                    </bdi>
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {documentTypes && (
                        <>
                            <Input
                                type="search"
                                dir="auto"
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                                placeholder={t("Search by code or name")}
                                aria-label={t("Search by code or name")}
                                className="sm:max-w-xs"
                                maxLength={100}
                            />
                            <Select
                                value={filters.status}
                                onValueChange={(value) =>
                                    visit({
                                        status: value as DocumentTypeFilters["status"],
                                    })
                                }
                            >
                                <SelectTrigger className="sm:w-36" aria-label={t("Status")}>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">{t("All")}</SelectItem>
                                    <SelectItem value="active">{t("Active")}</SelectItem>
                                    <SelectItem value="inactive">{t("Inactive")}</SelectItem>
                                </SelectContent>
                            </Select>
                        </>
                    )}
                </div>

                {!abilities.create && !abilities.update && (
                    <p
                        className="rounded-md bg-muted p-2 text-sm text-muted-foreground"
                        role="note"
                    >
                        {t("You can view these document types but cannot change them.")}
                    </p>
                )}

                {loading && (
                    <p className="text-sm text-muted-foreground" role="status">
                        {t("Loading…")}
                    </p>
                )}

                {!documentTypes ? (
                    <p className="rounded-lg border p-8 text-center text-muted-foreground">
                        {t("Choose a country to see its identity document types.")}
                    </p>
                ) : documentTypes.data.length === 0 ? (
                    <p className="rounded-lg border p-8 text-center text-muted-foreground">
                        {t("No document types found.")}
                    </p>
                ) : (
                    <>
                        <div className="hidden overflow-x-auto md:block">
                            <table className="w-full text-sm">
                                <thead className="bg-muted/50 text-muted-foreground">
                                    <tr>
                                        {sortHeader("code", t("Code"))}
                                        {sortHeader("name", t("Name"))}
                                        <th className="px-3 py-2 text-start font-medium">
                                            {t("Format pattern")}
                                        </th>
                                        {sortHeader("is_active", t("Status"))}
                                        <th className="px-3 py-2 text-start font-medium">
                                            {t("Actions")}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {documentTypes.data.map((type) => (
                                        <tr key={type.id} className="border-t">
                                            <td className="px-3 py-2 font-mono" dir="ltr">
                                                {type.code}
                                            </td>
                                            <td className="px-3 py-2">
                                                <LocalizedTypeName
                                                    canonical={type.name}
                                                    translation={
                                                        translationData?.localized?.[type.id]
                                                    }
                                                />
                                            </td>
                                            <td className="px-3 py-2">{pattern(type)}</td>
                                            <td className="px-3 py-2">{statusBadge(type)}</td>
                                            <td className="px-3 py-2">{actions(type)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <ul className="flex flex-col gap-3 md:hidden">
                            {documentTypes.data.map((type) => (
                                <li key={type.id} className="rounded-lg border p-3">
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-mono font-medium" dir="ltr">
                                            {type.code}
                                        </span>
                                        {statusBadge(type)}
                                    </div>
                                    <p className="mt-1 text-sm">
                                        <LocalizedTypeName
                                            canonical={type.name}
                                            translation={translationData?.localized?.[type.id]}
                                        />
                                    </p>
                                    <p className="mt-1">{pattern(type)}</p>
                                    <div className="mt-3">{actions(type)}</div>
                                </li>
                            ))}
                        </ul>
                    </>
                )}

                {documentTypes && (
                    <div className="module-pagination flex flex-col gap-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                        <p className="text-muted-foreground" aria-live="polite">
                            {documentTypes.total > 0 &&
                                t("Showing :from–:to of :total", {
                                    from: documentTypes.from ?? 0,
                                    to: documentTypes.to ?? 0,
                                    total: documentTypes.total,
                                })}
                        </p>
                        <div className="flex flex-wrap items-center gap-2">
                            <PageLink href={documentTypes.prev_page_url} label={t("Previous")} />
                            <span className="text-muted-foreground">
                                {t("Page :current of :last", {
                                    current: documentTypes.current_page,
                                    last: documentTypes.last_page,
                                })}
                            </span>
                            <PageLink href={documentTypes.next_page_url} label={t("Next")} />
                        </div>
                    </div>
                )}
            </div>

            {documentTypes && (
                <>
                    <DocumentTypeFormDialog
                        key={creating ? "create-open" : "create-closed"}
                        country={filters.country}
                        translationData={translationData}
                        patternMaxLength={patternMaxLength}
                        open={creating}
                        onOpenChange={setCreating}
                    />
                    <DocumentTypeFormDialog
                        key={editing ? `edit-${editing.id}` : "edit-closed"}
                        country={filters.country}
                        documentType={editing}
                        translationData={translationData}
                        readOnly={!abilities.update}
                        patternMaxLength={patternMaxLength}
                        open={editing !== null}
                        onOpenChange={(open) => !open && setEditing(null)}
                    />
                </>
            )}

            <Dialog
                open={statusTarget !== null}
                onOpenChange={(open) => !open && setStatusTarget(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {statusTarget?.is_active ? t("Deactivate") : t("Activate")}
                        </DialogTitle>
                        <DialogDescription>
                            {t("Change the status of :code?", {
                                code: statusTarget?.code ?? "",
                            })}
                        </DialogDescription>
                    </DialogHeader>
                    {statusTarget?.is_active && (
                        <p className="rounded-md bg-muted p-2 text-sm text-muted-foreground">
                            {usage(statusTarget)}.{" "}
                            {t(
                                "Existing patient documents keep this type; new documents can no longer choose it.",
                            )}
                        </p>
                    )}
                    {statusError && (
                        <p role="alert" className="text-sm text-destructive">
                            {statusError}
                        </p>
                    )}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setStatusTarget(null)}>
                            {t("Cancel")}
                        </Button>
                        <Button onClick={confirmStatus} disabled={statusSaving}>
                            {statusSaving ? t("Saving…") : t("Confirm")}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

function PageLink({ href, label }: { href: string | null; label: string }) {
    if (!href) {
        return (
            <Button variant="outline" size="sm" disabled>
                {label}
            </Button>
        );
    }

    return (
        <Button variant="outline" size="sm" asChild>
            <Link href={href} preserveScroll preserveState>
                {label}
            </Link>
        </Button>
    );
}
