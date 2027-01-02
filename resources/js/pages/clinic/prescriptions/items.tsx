import { useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import { api, message, PrescriptionValidation } from "./api";
import MedicineLookup from "./medicine-lookup";

export const labels = {
    medicine_name_snapshot: "Medicine name", strength: "Strength", dose: "Dose", route: "Route",
    frequency: "Frequency", duration: "Duration", quantity: "Quantity", quantity_unit: "Dispensing unit",
    instructions: "Instructions",
};
type Field = keyof typeof labels;
const fields = Object.keys(labels) as Field[];
const limits: Partial<Record<Field, number>> = {
    medicine_name_snapshot: 220, strength: 160, dose: 160, route: 160, duration: 160, frequency: 40, quantity_unit: 40,
};
const states = { draft: "Draft", signed: "Signed", cancelled: "Cancelled" };
type Item = Record<Field, string> & { id: number; medicine_id?: number | null };
type Listing = {
    items: Item[];
    status: keyof typeof states;
    version: string;
    canCreate: boolean;
    canUpdate: boolean;
};
const pageSize = 5;
const control = "mt-1 w-full min-w-0 rounded-md border bg-background p-2 text-sm";

function ItemForm({ item, saving, errors, save, medicineLookup }: {
    medicineLookup?: string | null;
    item: Item | null;
    saving: boolean;
    errors: Record<string, string[]>;
    save: (form: HTMLFormElement) => void;
}) {
    const { t } = useTrans();
    const [medicineId, setMedicineId] = useState(item?.medicine_id ?? null);
    const [nameText, setNameText] = useState(item?.medicine_name_snapshot ?? "");
    return (
        <form autoComplete="off" onSubmit={(e) => { e.preventDefault(); save(e.currentTarget); }}>
            <fieldset disabled={saving} className="grid min-w-0 gap-3 text-sm sm:grid-cols-2">
                <legend className="mb-3 font-medium">{t(item ? "Edit item" : "Add item")}</legend>
                {medicineLookup && <MedicineLookup path={medicineLookup} choose={(name, id) => { setNameText(name); setMedicineId(id); }} />}
                {medicineLookup && <input type="hidden" name="medicine_id" value={medicineId ?? ""} />}
                {errors.medicine_id && <p role="alert">{t(errors.medicine_id[0])}</p>}
                {fields.map((name) => {
                    const props = {
                        name, required: true, dir: "auto",
                        ...(name === "medicine_name_snapshot" && medicineLookup
                            ? { value: nameText, onChange: (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => {setNameText(e.target.value); setMedicineId(null);} }
                            : { defaultValue: item?.[name] ?? "" }),
                        "aria-invalid": !!errors[name],
                    };
                    return (
                        <label key={name} className={name === "medicine_name_snapshot" || name === "instructions" ? "min-w-0 sm:col-span-2" : "min-w-0"}>
                            {t(labels[name])}
                            {name === "instructions" ? <textarea {...props} className={control} rows={3} /> :
                                <Input {...props} maxLength={limits[name]} className="mt-1"
                                    inputMode={name === "quantity" ? "decimal" : "text"} />}
                            {errors[name] && <span className="text-destructive">{t(errors[name][0])}</span>}
                        </label>
                    );
                })}
                <p className="text-xs text-muted-foreground sm:col-span-2">
                    {t("Include units in strength, dose and duration. Enter the dispensing unit separately.")}
                </p>
                <Button type="submit" className="sm:col-span-2">{t(item ? "Save changes" : "Save item")}</Button>
            </fieldset>
        </form>
    );
}

export default function PrescriptionItems({ path, close, medicineLookup }: { path: string; close: () => void; medicineLookup?: string | null }) {
    const { t } = useTrans();
    const [listing, setListing] = useState<Listing>();
    const [editing, setEditing] = useState<Item | null>();
    const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
    const [error, setError] = useState("");
    const [saving, setSaving] = useState(false);
    const [revision, setRevision] = useState(0);
    const [term, setTerm] = useState("");
    const [route, setRoute] = useState("");
    const [sort, setSort] = useState("original");
    const [page, setPage] = useState(1);
    const lock = useRef(false);

    useEffect(() => {
        const controller = new AbortController();
        api<Listing>(path, "GET", undefined, controller.signal)
            .then((result) => { if (!controller.signal.aborted) setListing(result); })
            .catch((e) => { if (!controller.signal.aborted) setError(message(e)); });
        return () => controller.abort();
    }, [path, revision]);

    function edit(value?: Item | null) {
        setFieldErrors({});
        setError("");
        setEditing(value);
    }

    async function save(form: HTMLFormElement) {
        if (!listing || lock.current) return;
        lock.current = true;
        setSaving(true);
        setError("");
        setFieldErrors({});
        try {
            const data = Object.fromEntries(new FormData(form));
            await api(editing ? path + "/" + editing.id : path, editing ? "PUT" : "POST", {
                ...data, version: listing.version,
            });
            const index = editing ? listing.items.findIndex((i) => i.id === editing.id) : listing.items.length;
            setPage(1 + Math.floor(index / pageSize));
            setTerm("");
            setRoute("");
            setSort("original");
            setEditing(undefined);
            setListing(undefined);
            setRevision((value) => value + 1);
        } catch (e) {
            if (e instanceof PrescriptionValidation) {
                setFieldErrors(e.fields);
                setError(e.fields.version?.[0] ?? e.fields.item?.[0] ?? "Check the prescription item fields.");
            } else {
                const reason = message(e);
                if (reason === "Access denied") {
                    setListing(undefined);
                    setEditing(undefined);
                }
                setError(reason);
            }
        } finally {
            lock.current = false;
            setSaving(false);
        }
    }

    // Keep sensitive search terms in component state, including route filters.
    const all = listing?.items ?? [];
    const routes = [...new Set(all.map((item) => item.route))];
    const query = term.trim().toLocaleLowerCase();
    const results = all.filter((item) => (!route || item.route === route) &&
        (!query || item.medicine_name_snapshot.toLocaleLowerCase().includes(query)));
    if (sort === "name") results.sort((a, b) => a.medicine_name_snapshot.localeCompare(b.medicine_name_snapshot) || a.id - b.id);
    if (sort === "newest") results.reverse();
    const pages = Math.ceil(results.length / pageSize);
    const visible = results.slice((page - 1) * pageSize, page * pageSize);

    return (
        <section className="min-w-0 space-y-4" aria-busy={saving || (!listing && !error)}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-semibold">{t("Prescription items")} {listing && <span className="text-muted-foreground">({all.length})</span>}</h2>
                <Button type="button" disabled={saving} variant="outline" size="sm"
                    onClick={() => editing === undefined ? close() : edit()}>
                    {t(editing === undefined ? "Back to prescription" : "Back to items")}
                </Button>
            </div>
            {error && <p role="alert" className="text-sm text-destructive">{t(error)}</p>}
            {((!listing && !error) || saving) && <p role="status">{t("Loading…")}</p>}
            {listing && editing !== undefined && <ItemForm medicineLookup={medicineLookup} item={editing} saving={saving} errors={fieldErrors} save={save} />}
            {listing && editing === undefined && <>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="text-sm text-muted-foreground">{t(states[listing.status])}</span>
                    {listing.canCreate && <Button type="button" onClick={() => edit(null)}>{t("Add item")}</Button>}
                </div>
                {all.length > 0 && (
                    <div className="grid min-w-0 gap-2 text-sm sm:grid-cols-3">
                        <label className="min-w-0">{t("Medicine name")}
                            <Input type="search" autoComplete="off" className="mt-1" value={term}
                                onChange={(e) => { setTerm(e.target.value); setPage(1); }} />
                        </label>
                        <label className="min-w-0">{t("Route")}
                            <select className={control} value={route} onChange={(e) => { setRoute(e.target.value); setPage(1); }}>
                                <option value="">{t("All routes")}</option>
                                {routes.map((r) => <option key={r} value={r}>{r}</option>)}
                            </select>
                        </label>
                        <label className="min-w-0">{t("Sort")}
                            <select className={control} value={sort} onChange={(e) => { setSort(e.target.value); setPage(1); }}>
                                <option value="original">{t("Prescription order")}</option>
                                <option value="name">{t("Medicine name")}</option>
                                <option value="newest">{t("Newest first")}</option>
                            </select>
                        </label>
                    </div>
                )}
                {!visible.length && <p role="status" className="py-6 text-center text-muted-foreground">{t("No prescription items found.")}</p>}
                {visible.map((item) => (
                    <article key={item.id} className="space-y-3 rounded-lg border p-3 text-sm wrap-anywhere">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="min-w-0 font-semibold"><bdi>{item.medicine_name_snapshot}</bdi></h3>
                            {medicineLookup && !item.medicine_id && <p>{t("Unmapped medicine. Manual review required.")}</p>}
                            {listing.canUpdate && <Button type="button" variant="outline" size="sm" onClick={() => edit(item)}>{t("Edit item")}</Button>}
                        </div>
                        <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                            {(["strength", "dose", "route", "frequency", "duration", "quantity", "instructions"] as const).map((field) => (
                                <div key={field} className={field === "instructions" ? "col-span-full" : ""}>
                                    <dt className="text-xs text-muted-foreground">{t(labels[field])}</dt>
                                    <dd className="whitespace-pre-wrap"><bdi>{item[field]}</bdi>
                                        {field === "quantity" && <> <bdi>{item.quantity_unit}</bdi></>}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </article>
                ))}
                {pages > 1 && <nav className="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button disabled={page === 1} variant="outline" onClick={() => setPage(page - 1)}>{t("Previous")}</Button>
                    {t("Page :page of :total", { page, total: pages })}
                    <Button disabled={page === pages} variant="outline" onClick={() => setPage(page + 1)}>{t("Next")}</Button>
                </nav>}
            </>}
        </section>
    );
}
