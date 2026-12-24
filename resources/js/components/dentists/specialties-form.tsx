import { useForm } from "@inertiajs/react";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { useTrans } from "@/lib/i18n";

export type SpecialtyOption = {
    id: number;
    name: string;
    is_active: boolean | number;
};

export function DentistSpecialtiesForm({
    url,
    options,
    selected,
    canManage,
}: {
    url: string;
    options: SpecialtyOption[];
    selected: number[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const form = useForm<{ specialty_ids: number[] }>({
        specialty_ids: selected,
    });
    // A deactivated specialty is offered only while the dentist still has it.
    const visible = options.filter(
        (option) => option.is_active || selected.includes(option.id),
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
            <fieldset
                disabled={!canManage || form.processing}
                className="space-y-2"
            >
                <legend className="font-medium">{t("Specialties")}</legend>
                {visible.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t("No specialties found.")}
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
                                checked={form.data.specialty_ids.includes(
                                    option.id,
                                )}
                                onChange={(event) =>
                                    form.setData(
                                        "specialty_ids",
                                        event.target.checked
                                            ? [
                                                  ...form.data.specialty_ids,
                                                  option.id,
                                              ]
                                            : form.data.specialty_ids.filter(
                                                  (id) => id !== option.id,
                                              ),
                                    )
                                }
                            />
                            <bdi>{option.name}</bdi>
                            {!option.is_active && ` (${t("Inactive")})`}
                        </label>
                    ))}
                </div>
            </fieldset>
            <InputError message={errors.specialty_ids} />
            {canManage ? (
                <Button disabled={form.processing}>
                    {form.processing ? t("Saving…") : t("Save specialties")}
                </Button>
            ) : (
                <p role="note" className="text-sm text-muted-foreground">
                    {t("You can view specialties but cannot change them.")}
                </p>
            )}
        </form>
    );
}
