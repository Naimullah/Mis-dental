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

const url = "/platform/master-data/specialties";
const selectStyle = "h-9 rounded-md border bg-background px-3 text-sm";

type Specialty = { id: number; code: string; name: string; is_active: boolean };
type Filters = {
    q: string;
    status: "all" | "active" | "inactive";
    sort: "code" | "name" | "is_active";
    dir: "asc" | "desc";
    per_page: number;
};
type Props = {
    filters: Filters;
    specialties: Paginated<Specialty>;
    abilities: { view: boolean; create: boolean; update: boolean };
};

export default function Specialties({
    filters,
    specialties,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Specialty | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const title = t("Specialties");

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

    const toggle = (specialty: Specialty) => {
        const question = specialty.is_active
            ? t("Deactivate this specialty? It can be activated again.")
            : t("Activate this specialty?");
        if (!window.confirm(question)) return;
        router.patch(
            `${url}/${specialty.id}/status`,
            { is_active: !specialty.is_active },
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
                <Heading title={title} />
                {abilities.create && (
                    <Button onClick={() => setEditor("new")}>
                        {t("Add specialty")}
                    </Button>
                )}
            </div>
            {!abilities.create && !abilities.update && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t("You can view specialties but cannot change them.")}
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
                        {specialties.data.map((specialty) => (
                            <tr key={specialty.id} className="border-t">
                                <td className="p-3">
                                    <bdi dir="ltr">{specialty.code}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{specialty.name}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(
                                        specialty.is_active
                                            ? "Active"
                                            : "Inactive",
                                    )}
                                </td>
                                {abilities.update && (
                                    <td className="flex gap-2 p-3">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => setEditor(specialty)}
                                        >
                                            {t("Edit")}
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            disabled={saving}
                                            onClick={() => toggle(specialty)}
                                        >
                                            {t(
                                                specialty.is_active
                                                    ? "Deactivate"
                                                    : "Activate",
                                            )}
                                        </Button>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {specialties.data.length === 0 && (
                            <tr>
                                <td colSpan={4} className="p-6 text-center">
                                    {t("No specialties found.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="module-pagination flex flex-wrap items-center gap-3">
                {specialties.prev_page_url && (
                    <Link href={specialties.prev_page_url} preserveScroll>
                        {t("Previous")}
                    </Link>
                )}
                <span className="text-sm">
                    {t("Page :current of :last", {
                        current: specialties.current_page,
                        last: specialties.last_page,
                    })}
                </span>
                {specialties.next_page_url && (
                    <Link href={specialties.next_page_url} preserveScroll>
                        {t("Next")}
                    </Link>
                )}
            </div>
            {editor && (
                <SpecialtyForm
                    key={editor === "new" ? "new" : editor.id}
                    specialty={editor === "new" ? null : editor}
                    close={() => setEditor(null)}
                />
            )}
        </div>
    );
}

function SpecialtyForm({
    specialty,
    close,
}: {
    specialty: Specialty | null;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        code: specialty?.code ?? "",
        name: specialty?.name ?? "",
    });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (specialty) form.put(`${url}/${specialty.id}`, options);
        else form.post(url, options);
    };

    return (
        <Dialog open onOpenChange={(open) => !open && close()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t(specialty ? "Edit specialty" : "Add specialty")}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            "The code cannot be changed after the specialty is added.",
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
                            readOnly={specialty !== null}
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
