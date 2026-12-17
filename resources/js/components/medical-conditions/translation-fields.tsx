import { router } from "@inertiajs/react";
import { useCallback, useEffect, useState } from "react";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

export type TranslationLocale = {
    code: string;
    english_name: string;
    native_name: string;
    text_direction: string;
};
export type TranslationAbilities = {
    view: boolean;
    create: boolean;
    update: boolean;
};
type Saved = {
    locale_code: string;
    display_name: string;
    description: string | null;
};
type Draft = { display_name: string; description: string };

/** One label per language, saved on its own so a failure never loses the others. */
export function TranslationFields({
    url,
    locales,
    abilities,
    locked,
}: {
    url: string;
    locales: TranslationLocale[];
    abilities: TranslationAbilities;
    locked: boolean;
}) {
    const { t } = useTrans();
    const [state, setState] = useState<"loading" | "ready" | "failed">(
        "loading",
    );
    const [saved, setSaved] = useState<Record<string, Saved>>({});
    const [drafts, setDrafts] = useState<Record<string, Draft>>({});
    const [errors, setErrors] = useState<
        Record<string, Record<string, string>>
    >({});
    const [busy, setBusy] = useState<string | null>(null);

    const load = useCallback(
        (signal?: AbortSignal) => {
            setState("loading");
            fetch(url, {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
                signal,
            })
                .then((response) => {
                    if (!response.ok) throw new Error("failed");

                    return response.json();
                })
                .then(({ data }: { data: Saved[] }) => {
                    const rows = Object.fromEntries(
                        data.map((row) => [row.locale_code, row]),
                    );
                    setSaved(rows);
                    setDrafts(
                        Object.fromEntries(
                            locales.map((locale) => [
                                locale.code,
                                {
                                    display_name:
                                        rows[locale.code]?.display_name ?? "",
                                    description:
                                        rows[locale.code]?.description ?? "",
                                },
                            ]),
                        ),
                    );
                    setState("ready");
                })
                .catch((error: Error) => {
                    if (error.name !== "AbortError") setState("failed");
                });
        },
        [url, locales],
    );

    useEffect(() => {
        if (!abilities.view) return;
        const controller = new AbortController();
        load(controller.signal);

        return () => controller.abort();
    }, [abilities.view, load]);

    if (!abilities.view) {
        return (
            <p className="text-sm text-muted-foreground" role="note">
                {t("You do not have access to translations.")}
            </p>
        );
    }

    function save(code: string) {
        setBusy(code);
        setErrors((current) => ({ ...current, [code]: {} }));
        router.put(`${url}/${code}`, drafts[code], {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => load(),
            onError: (problems) =>
                setErrors((current) => ({ ...current, [code]: problems })),
            onFinish: () => setBusy(null),
        });
    }

    return (
        <fieldset className="space-y-3" aria-busy={state === "loading"}>
            <legend className="font-medium">{t("Translations")}</legend>
            <p className="text-sm text-muted-foreground">
                {t(
                    locked
                        ? "Deactivate this condition before changing its translations."
                        : "English is used when a translation is missing.",
                )}
            </p>
            {state === "loading" && (
                <p className="text-sm text-muted-foreground">
                    {t("Loading...")}
                </p>
            )}
            {state === "failed" && (
                <p className="text-sm text-destructive" role="alert">
                    {t("Translations could not be loaded.")}{" "}
                    <button
                        type="button"
                        className="underline"
                        onClick={() => load()}
                    >
                        {t("Try again")}
                    </button>
                </p>
            )}
            {state === "ready" &&
                locales.map((locale) => {
                    const draft = drafts[locale.code];
                    const exists = !!saved[locale.code];
                    const allowed =
                        !locked &&
                        (exists ? abilities.update : abilities.create);
                    const problems = errors[locale.code] ?? {};
                    const dirty =
                        draft.display_name !==
                            (saved[locale.code]?.display_name ?? "") ||
                        draft.description !==
                            (saved[locale.code]?.description ?? "");
                    const change = (field: keyof Draft, value: string) =>
                        setDrafts((current) => ({
                            ...current,
                            [locale.code]: {
                                ...current[locale.code],
                                [field]: value,
                            },
                        }));

                    return (
                        <div
                            key={locale.code}
                            className="space-y-2 rounded-lg border p-3"
                        >
                            <p className="text-sm font-medium">
                                <bdi>{locale.native_name}</bdi>{" "}
                                <span className="text-muted-foreground">
                                    ({locale.english_name})
                                </span>
                            </p>
                            <label className="grid gap-1 text-sm">
                                {t("Display name")}
                                <Input
                                    dir={
                                        locale.text_direction === "RTL"
                                            ? "rtl"
                                            : "ltr"
                                    }
                                    lang={locale.code}
                                    maxLength={160}
                                    disabled={!allowed}
                                    value={draft.display_name}
                                    onChange={(event) =>
                                        change(
                                            "display_name",
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={problems.display_name} />
                            </label>
                            <label className="grid gap-1 text-sm">
                                {t("Description")}
                                <textarea
                                    className="min-h-16 rounded-md border bg-background px-3 py-2 text-sm"
                                    dir={
                                        locale.text_direction === "RTL"
                                            ? "rtl"
                                            : "ltr"
                                    }
                                    lang={locale.code}
                                    maxLength={5000}
                                    disabled={!allowed}
                                    value={draft.description}
                                    onChange={(event) =>
                                        change(
                                            "description",
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={problems.description} />
                            </label>
                            <InputError
                                message={
                                    problems.condition ??
                                    problems.locale ??
                                    problems.message
                                }
                            />
                            {allowed && (
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={
                                        busy !== null ||
                                        !dirty ||
                                        draft.display_name.trim() === ""
                                    }
                                    onClick={() => save(locale.code)}
                                >
                                    {t(
                                        busy === locale.code
                                            ? "Saving..."
                                            : "Save translation",
                                    )}
                                </Button>
                            )}
                        </div>
                    );
                })}
        </fieldset>
    );
}
