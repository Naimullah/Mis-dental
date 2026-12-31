import { useTrans } from "@/lib/i18n";

export type ToothChoice = {
    id: number;
    tooth_code: string;
    tooth_name: string;
    dentition_type: string;
    display_code: string;
};

/** One checkbox per tooth of the catalog, permanent and primary teeth in their own groups. */
export function TeethChooser({
    teeth,
    selected,
    onToggle,
}: {
    teeth: ToothChoice[];
    selected: number[];
    onToggle: (id: number) => void;
}) {
    const { t } = useTrans();
    return (
        <fieldset className="grid gap-2">
            <legend>{t("Teeth")}</legend>
            {["permanent", "primary"].map((kind) => (
                <div key={kind} className="flex flex-wrap gap-1">
                    <span className="w-full text-xs text-muted-foreground">
                        {t(
                            kind === "permanent"
                                ? "Permanent teeth"
                                : "Primary teeth",
                        )}
                    </span>
                    {teeth
                        .filter((x) => x.dentition_type === kind)
                        .map((x) => (
                            <label
                                key={x.id}
                                title={x.tooth_name}
                                className="flex items-center gap-1 rounded-md border px-2 py-1"
                            >
                                <input
                                    type="checkbox"
                                    name="tooth"
                                    value={x.id}
                                    checked={selected.includes(x.id)}
                                    onChange={() => onToggle(x.id)}
                                />
                                <bdi>{x.display_code}</bdi>
                            </label>
                        ))}
                </div>
            ))}
        </fieldset>
    );
}
