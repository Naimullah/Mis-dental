import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";

const labels = {
    en: [
        "Room",
        "Base name",
        "Save",
        "Translations",
        "Language",
        "Display name",
        "Add",
        "Archive",
        "Restore",
        "No translations yet",
        "Saving…",
        "You have read-only access.",
        "Archived",
        "Check the language and name, then try again.",
        "Active",
    ],
    fa: [
        "اتاق",
        "نام اصلی",
        "ذخیره",
        "ترجمه‌ها",
        "زبان",
        "نام نمایشی",
        "افزودن",
        "بایگانی",
        "بازیابی",
        "هنوز ترجمه‌ای نیست",
        "در حال ذخیره…",
        "شما فقط اجازهٔ مشاهده دارید.",
        "بایگانی شده",
        "زبان و نام را بررسی کرده دوباره تلاش کنید.",
        "فعال",
    ],
    ps: [
        "خونه",
        "اصلي نوم",
        "خوندي کول",
        "ژباړې",
        "ژبه",
        "ښکاره نوم",
        "زیاتول",
        "ساتنځي ته لېږل",
        "بېرته راګرځول",
        "تر اوسه ژباړه نشته",
        "خوندي کېږي…",
        "تاسو یوازې د لیدلو اجازه لرئ.",
        "خوندي شوې",
        "ژبه او نوم وګورئ او بیا هڅه وکړئ.",
        "فعاله",
    ],
};
type Row = { locale_code: string; display_name: string; deleted_at: string | null };
type Props = {
    room: { name: string; code: string; room_type: string; is_active: boolean };
    abilities: string[];
    roomTranslations: Row[];
    roomLocales: string[];
    language: string;
    base: string;
    canEdit: boolean;
    displayName: string;
};
const field = "rounded-md border bg-background px-3 py-2 min-w-0 w-full";
const button = "rounded-md bg-primary text-primary-foreground px-4 py-2 disabled:opacity-50";
export default function Edit({
    room,
    abilities,
    roomTranslations: translations,
    roomLocales: locales,
    language,
    base,
    canEdit,
    displayName,
}: Props) {
    const t = language.startsWith("ps")
        ? labels.ps
        : /^(fa|prs)/.test(language)
          ? labels.fa
          : labels.en;
    const parent = useForm({
        name: room.name,
        room_type: room.room_type,
        is_active: room.is_active,
    });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const available = locales.filter(
        (code) => !translations.some((row) => row.locale_code === code),
    );
    const can = (action: string) => abilities.includes(action);
    function submit(action: string, locale_code: string, display_name?: string) {
        const lifecycle = action === "archive" || action === "restore";
        setBusy(true);
        setError("");
        router.visit(base + "/translations" + (lifecycle ? "/" + action : ""), {
            method: lifecycle ? "patch" : action === "create" ? "post" : "put",
            data: lifecycle ? { locale_code } : { locale_code, display_name },
            preserveScroll: true,
            preserveState: true,
            onError: (errors) => setError(t[13] + " " + Object.values(errors).join(" ")),
            onFinish: () => setBusy(false),
        });
    }
    return (
        <main
            className="mx-auto w-full max-w-3xl space-y-7 p-5"
            lang={language}
            dir={t === labels.en ? "ltr" : "rtl"}
        >
            <Head title={t[0] + " " + room.code} />
            <header>
                <a className="block underline" href={base.slice(0, base.lastIndexOf("/"))}>
                    {t === labels.en ? "Rooms" : t === labels.fa ? "اتاق‌ها" : "خونې"}
                </a>
                <span className="text-sm text-muted-foreground">
                    {t[0]} · <bdi>{room.code}</bdi>
                </span>
                <h1 className="text-2xl font-semibold">
                    <bdi>{displayName}</bdi>
                </h1>
            </header>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    if (canEdit) parent.put(base, { preserveScroll: true });
                }}
                className="flex flex-wrap items-end gap-3"
            >
                <label className="min-w-0 flex-1">
                    {t[1]}
                    <input
                        className={field}
                        dir="auto"
                        required
                        maxLength={180}
                        disabled={!canEdit}
                        value={parent.data.name}
                        onChange={(e) => parent.setData("name", e.target.value)}
                    />
                </label>
                <label className="py-2">
                    <input
                        type="checkbox"
                        disabled={!canEdit}
                        checked={parent.data.is_active}
                        onChange={(e) => parent.setData("is_active", e.target.checked)}
                    />{" "}
                    {t[14]}
                </label>
                {canEdit && (
                    <button className={button} disabled={parent.processing || busy}>
                        {parent.processing ? t[10] : t[2]}
                    </button>
                )}
                {parent.hasErrors && <p role="alert">{Object.values(parent.errors).join(" ")}</p>}
            </form>
            <section className="space-y-4 rounded-xl border p-4" aria-busy={busy}>
                <h2 className="text-lg font-semibold">{t[3]}</h2>
                {abilities.length === 1 && <p>{t[11]}</p>}
                {!translations.length && <p className="text-muted-foreground">{t[9]}</p>}
                {busy && <p role="status">{t[10]}</p>}
                {error && (
                    <p role="alert" className="text-destructive">
                        {error}
                    </p>
                )}
                <fieldset disabled={busy || parent.processing} className="min-w-0 space-y-4">
                    {translations.map(({ locale_code: code, display_name: name, deleted_at }) => {
                        const active = locales.includes(code);
                        const editable = !deleted_at && active && can("update");
                        return (
                            <form
                                key={code + name + deleted_at}
                                className="flex flex-wrap items-end gap-3 border-t pt-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    if (editable)
                                        submit(
                                            "update",
                                            code,
                                            String(new FormData(e.currentTarget).get("name")),
                                        );
                                }}
                            >
                                <label className="min-w-40 flex-1">
                                    <bdi>{code}</bdi> · {deleted_at ? t[12] : t[5]}
                                    <input
                                        dir="auto"
                                        className={field}
                                        name="name"
                                        defaultValue={name}
                                        required
                                        maxLength={160}
                                        readOnly={!editable}
                                    />
                                </label>
                                {editable && <button className={button}>{t[2]}</button>}
                                {!deleted_at && can("archive") && (
                                    <button
                                        type="button"
                                        className="p-2 text-destructive"
                                        onClick={() => submit("archive", code)}
                                    >
                                        {t[7]}
                                    </button>
                                )}
                                {deleted_at && active && can("restore") && (
                                    <button
                                        type="button"
                                        className={button}
                                        onClick={() => submit("restore", code)}
                                    >
                                        {t[8]}
                                    </button>
                                )}
                            </form>
                        );
                    })}
                    {can("create") && available.length > 0 && (
                        <form
                            key={available.join(",")}
                            className="flex flex-wrap items-end gap-3 border-t pt-4"
                            onSubmit={(e) => {
                                e.preventDefault();
                                const data = new FormData(e.currentTarget);
                                submit(
                                    "create",
                                    String(data.get("code")),
                                    String(data.get("name")),
                                );
                            }}
                        >
                            <label>
                                {t[4]}
                                <select name="code" className={field}>
                                    {available.map((code) => (
                                        <option key={code}>{code}</option>
                                    ))}
                                </select>
                            </label>
                            <label className="min-w-40 flex-1">
                                {t[5]}
                                <input
                                    name="name"
                                    className={field}
                                    dir="auto"
                                    required
                                    maxLength={160}
                                />
                            </label>
                            <button className={button}>{t[6]}</button>
                        </form>
                    )}
                </fieldset>
            </section>
        </main>
    );
}
