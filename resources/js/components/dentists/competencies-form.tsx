import { useForm } from "@inertiajs/react";
import { useState } from "react";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

export type ServiceOption = {
    id: number;
    code: string;
    display_name: string;
    is_active: boolean | number;
};

export function DentistCompetenciesForm({
    url,
    options,
    selected,
    canManage,
}: {
    url: string;
    options: ServiceOption[];
    selected: number[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [search, setSearch] = useState("");
    const form = useForm<{ service_ids: number[] }>({ service_ids: selected });
    // A deactivated service is offered only while the dentist still has it.
    const offered = options.filter(
        (option) => option.is_active || selected.includes(option.id),
    );
    // Search only hides rows; hidden ticks are still saved.
    const term = search.trim().toLowerCase();
    const visible = offered.filter((option) =>
        `${option.code} ${option.display_name}`.toLowerCase().includes(term),
    );
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <form
            dir={direction}
            className="max-w-3xl space-y-3 rounded-md border p-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.put(url, { preserveScroll: true });
            }}
        >
            <h2 className="font-medium">{t("Service competencies")}</h2>
            <Input
                type="search"
                dir="auto"
                aria-label={t("Search services")}
                placeholder={t("Search services")}
                value={search}
                onChange={(event) => setSearch(event.target.value)}
                // Enter must not save the list while someone is only searching.
                onKeyDown={(event) =>
                    event.key === "Enter" && event.preventDefault()
                }
            />
            <fieldset
                disabled={!canManage || form.processing}
                className="max-h-72 space-y-2 overflow-y-auto"
            >
                <legend className="sr-only">{t("Service competencies")}</legend>
                {visible.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t("No services found.")}
                    </p>
                )}
                <div className="grid gap-2 md:grid-cols-2">
                    {visible.map((option) => (
                        <label
                            key={option.id}
                            className="flex items-center gap-2 text-sm"
                        >
                            <input
                                type="checkbox"
                                checked={form.data.service_ids.includes(
                                    option.id,
                                )}
                                onChange={(event) =>
                                    form.setData(
                                        "service_ids",
                                        event.target.checked
                                            ? [
                                                  ...form.data.service_ids,
                                                  option.id,
                                              ]
                                            : form.data.service_ids.filter(
                                                  (id) => id !== option.id,
                                              ),
                                    )
                                }
                            />
                            <bdi>{option.display_name}</bdi>
                            <bdi dir="ltr" className="text-muted-foreground">
                                {option.code}
                            </bdi>
                            {!option.is_active && ` (${t("Inactive")})`}
                        </label>
                    ))}
                </div>
            </fieldset>
            <InputError message={errors.service_ids} />
            {canManage ? (
                <Button disabled={form.processing}>
                    {form.processing ? t("Saving…") : t("Save competencies")}
                </Button>
            ) : (
                <p role="note" className="text-sm text-muted-foreground">
                    {t("You can view competencies but cannot change them.")}
                </p>
            )}
        </form>
    );
}
