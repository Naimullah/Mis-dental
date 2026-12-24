import { useState } from "react";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { useTrans } from "@/lib/i18n";
import type { TypeTranslationData } from "@/components/type-translations-dialog";

type Entry = { display_name: string; help_text: string | null };
type Draft = Entry & { toggle?: boolean };
type Change = {
    locale_code: string;
    action: "create" | "update" | "remove" | "restore";
    display_name?: string;
    help_text?: string | null;
    expected_name?: string;
    expected_help?: string | null;
};

export type DocumentTranslations = Partial<TypeTranslationData> & {
    abilities: { view: boolean; create: boolean; update: boolean };
    removed?: Record<number, Record<string, Entry>>;
};

export function useDocumentTranslations(data: DocumentTranslations | null, id?: number) {
    const [drafts, setDrafts] = useState<Record<string, Draft>>({});
    // A validation redirect can refresh page props. Keep the values the editor actually saw.
    const [initial] = useState(data);
    const [submitted, setSubmitted] = useState<string[]>([]);
    const active = id ? (initial ?? data)?.translations?.[id] : undefined;
    const archived = id ? (initial ?? data)?.removed?.[id] : undefined;
    const changes: Change[] = [];
    const fields = (data?.locales ?? []).map((locale) => {
        const code = locale.code;
        const removed = archived?.[code];
        const original = active?.[code] ?? removed;
        const value: Draft = drafts[code] ?? original ?? { display_name: "", help_text: null };
        const editable = original ? data?.abilities.update : data?.abilities.create;
        const expected = original && {
            expected_name: original.display_name,
            expected_help: original.help_text,
        };
        if (editable && original && value.toggle) {
            changes.push({
                locale_code: code,
                action: removed ? "restore" : "remove",
                ...expected,
            });
        } else if (
            editable &&
            !removed &&
            drafts[code] &&
            (original
                ? value.display_name !== original.display_name ||
                  value.help_text !== original.help_text
                : value.display_name.trim() || value.help_text?.trim())
        ) {
            changes.push({
                locale_code: code,
                action: original ? "update" : "create",
                display_name: value.display_name,
                help_text: value.help_text,
                ...expected,
            });
        }
        const set = (patch: Partial<Draft>) =>
            setDrafts((prev) => ({ ...prev, [code]: { ...value, ...patch } }));
        return { locale, value, set, editable, original, removed };
    });
    const codes = changes.map((change) => change.locale_code);
    return {
        data,
        fields,
        errorCodes: submitted.length ? submitted : codes,
        rememberErrors: () => setSubmitted(codes),
        payload: changes.length ? { translations: changes } : {},
    };
}

export function TranslationFields({
    editor,
    errors,
    saving,
}: {
    editor: ReturnType<typeof useDocumentTranslations>;
    errors: Record<string, string>;
    saving: boolean;
}) {
    const { t } = useTrans();
    const { data, fields, errorCodes } = editor;
    if (!data) return <p role="status">{t("Loading…")}</p>;
    if (!data.abilities.view) {
        return (
            <p role="alert" className="text-sm text-muted-foreground">
                {t("You do not have permission to view document translations.")}
            </p>
        );
    }

    return (
        <fieldset disabled={saving} aria-busy={saving} className="grid min-w-0 gap-3 border-t pt-3">
            <legend className="font-medium">{t("Translations")}</legend>
            <p className="text-sm text-muted-foreground">
                {t("Missing names use the default language or the canonical name.")}
            </p>
            {!fields.some((field) => field.original) && (
                <p role="status">{t("No translations found.")}</p>
            )}
            {saving && <p role="status">{t("Saving…")}</p>}
            <InputError message={errors.translations} />
            {fields.map(({ locale, value, set, editable, original, removed }) => {
                const code = locale.code;
                const id = "document-translation-" + code;
                const dir = locale.text_direction.toLowerCase() === "rtl" ? "rtl" : "ltr";
                const index = errorCodes.indexOf(code);
                const locked = !editable || !!removed || !!value.toggle;
                const shown = value.toggle && original ? original : value;
                return (
                    <section
                        key={code}
                        className="grid min-w-0 gap-2 rounded-md border p-3"
                        aria-labelledby={id}
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h4 id={id} className="text-sm font-medium">
                                <bdi lang={code} dir={dir}>
                                    {locale.native_name || locale.english_name}
                                </bdi>{" "}
                                <bdi dir="ltr">({code})</bdi>
                            </h4>
                            {!editable && <span className="text-xs">{t("Read-only")}</span>}
                            {original && editable && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => set({ toggle: !value.toggle })}
                                >
                                    {value.toggle
                                        ? t("Undo")
                                        : removed
                                          ? t("Restore")
                                          : t("Remove")}
                                </Button>
                            )}
                        </div>
                        {(removed || value.toggle) && (
                            <span role="status" className="text-sm">
                                {value.toggle
                                    ? removed
                                        ? t("Will be restored on save.")
                                        : t("Will be removed on save.")
                                    : t("Removed")}
                            </span>
                        )}
                        <Label htmlFor={id + "-name"}>{t("Display name")}</Label>
                        <Input
                            id={id + "-name"}
                            lang={code}
                            dir={dir}
                            maxLength={160}
                            readOnly={locked}
                            value={shown.display_name}
                            onChange={(e) => set({ display_name: e.target.value })}
                        />
                        <Label htmlFor={id + "-help"}>{t("Help text")}</Label>
                        <textarea
                            id={id + "-help"}
                            lang={code}
                            dir={dir}
                            maxLength={4000}
                            readOnly={locked}
                            className="w-full min-w-0 rounded-md border bg-transparent p-2 text-sm"
                            value={shown.help_text ?? ""}
                            onChange={(e) => set({ help_text: e.target.value || null })}
                        />
                        {Object.entries(errors)
                            .filter(
                                ([key]) =>
                                    key.startsWith(`translations.${index}.`) ||
                                    key === `translations.${index}`,
                            )
                            .map(([key, message]) => (
                                <InputError role="alert" key={key} message={message} />
                            ))}
                    </section>
                );
            })}
        </fieldset>
    );
}
