import { Head, useForm } from "@inertiajs/react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Settings = {
    booking_buffer_minutes: number | null;
    online_booking_enabled: boolean | null;
    room_conflict_checks: boolean | null;
    local_calendar_code: string | null;
    invoice_due_days: number | null;
    print_template_id: number | null;
};

const controlClass = "h-9 w-full rounded-md border bg-background px-3 text-sm";

export default function BranchSettings({
    clinic,
    branch,
    branchSettingsUrl,
    overrides,
    inherited,
    calendars,
    templates,
    canManage,
}: {
    clinic: { name: string };
    branch: { name: string };
    branchSettingsUrl: string;
    overrides: Settings;
    inherited: Settings;
    calendars: string[];
    templates: { id: number; code: string; name: string; is_active: boolean }[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const form = useForm<Settings & { status?: never }>(overrides);

    const templateForm = useForm({ name: "", code: "" });

    function createTemplate(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        templateForm.post(branchSettingsUrl + "/templates", {
            errorBag: "template",
            preserveScroll: true,
            onSuccess: () => templateForm.reset(),
        });
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.put(branchSettingsUrl, {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
        });
    }

    function format(value: Settings[keyof Settings]) {
        if (value === null) return t("No default configured");
        if (typeof value === "boolean")
            return value ? t("Enabled") : t("Disabled");
        return String(value);
    }

    function field(
        name: keyof Settings,
        label: string,
        control: React.ReactNode,
    ) {
        return (
            <div className="space-y-1">
                <label htmlFor={name} className="block text-sm font-medium">
                    {t(label)}
                </label>
                {control}
                <p
                    id={name + "-default"}
                    className="text-sm text-muted-foreground"
                >
                    {t("Inherited value")} <bdi>{format(inherited[name])}</bdi>
                </p>
                <InputError message={form.errors[name]} />
            </div>
        );
    }

    function numeric(
        name: "booking_buffer_minutes" | "invoice_due_days",
        label: string,
        max: number,
    ) {
        return field(
            name,
            label,
            <Input
                id={name}
                type="number"
                min={0}
                max={max}
                placeholder={t("Inherit")}
                aria-describedby={name + "-default"}
                value={form.data[name] ?? ""}
                onChange={(event) =>
                    form.setData(
                        name,
                        event.target.value === ""
                            ? null
                            : Number(event.target.value),
                    )
                }
            />,
        );
    }

    function toggle(
        name: "online_booking_enabled" | "room_conflict_checks",
        label: string,
    ) {
        const value = form.data[name];
        return field(
            name,
            label,
            <select
                id={name}
                className={controlClass}
                aria-describedby={name + "-default"}
                value={value === null ? "" : String(value)}
                onChange={(event) =>
                    form.setData(
                        name,
                        event.target.value === ""
                            ? null
                            : event.target.value === "true",
                    )
                }
            >
                <option value="">{t("Inherit")}</option>
                <option value="true">{t("Enabled")}</option>
                <option value="false">{t("Disabled")}</option>
            </select>,
        );
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t("Branch settings")} />
            <Heading
                title={t("Branch settings")}
                description={clinic.name + " / " + branch.name}
            />
            {!canManage && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t("You can view these settings but cannot change them.")}
                </p>
            )}
            <form onSubmit={submit} className="max-w-xl space-y-4">
                <fieldset
                    disabled={!canManage || form.processing}
                    className="space-y-4"
                >
                    {numeric(
                        "booking_buffer_minutes",
                        "Booking buffer (minutes)",
                        120,
                    )}
                    {toggle("online_booking_enabled", "Online booking")}
                    {toggle("room_conflict_checks", "Room conflict checks")}
                    {field(
                        "local_calendar_code",
                        "Local calendar",
                        <select
                            id="local_calendar_code"
                            className={controlClass}
                            aria-describedby="local_calendar_code-default"
                            value={form.data.local_calendar_code ?? ""}
                            onChange={(event) =>
                                form.setData(
                                    "local_calendar_code",
                                    event.target.value || null,
                                )
                            }
                        >
                            <option value="">{t("Inherit")}</option>
                            {calendars.map((code) => (
                                <option key={code} value={code}>
                                    {code}
                                </option>
                            ))}
                        </select>,
                    )}
                    {numeric("invoice_due_days", "Invoice due days", 365)}
                    {field(
                        "print_template_id",
                        "Print template",
                        <select
                            id="print_template_id"
                            className={controlClass}
                            aria-describedby="print_template_id-default"
                            value={form.data.print_template_id ?? ""}
                            onChange={(event) =>
                                form.setData(
                                    "print_template_id",
                                    event.target.value
                                        ? Number(event.target.value)
                                        : null,
                                )
                            }
                        >
                            <option value="">{t("Inherit")}</option>
                            {templates.map((template) => (
                                <option key={template.id} value={template.id}>
                                    {template.name} ({template.code})
                                    {!template.is_active &&
                                        " · " + t("Disabled")}
                                </option>
                            ))}
                        </select>,
                    )}
                </fieldset>
                <InputError message={form.errors.status} />
                {canManage && (
                    <Button disabled={form.processing || !form.isDirty}>
                        {t("Save")}
                    </Button>
                )}
                {form.recentlySuccessful && <p role="status">{t("Saved.")}</p>}
            </form>
            {canManage && (
                <details className="max-w-xl rounded-md border p-4">
                    <summary className="cursor-pointer font-medium">
                        {t("Add print template")}
                    </summary>
                    <form onSubmit={createTemplate} className="mt-4 space-y-3">
                        <div>
                            <label htmlFor="template-name">
                                {t("Template name")}
                            </label>
                            <Input
                                id="template-name"
                                required
                                maxLength={180}
                                value={templateForm.data.name}
                                onChange={(event) =>
                                    templateForm.setData(
                                        "name",
                                        event.target.value,
                                    )
                                }
                            />
                            <InputError message={templateForm.errors.name} />
                        </div>
                        <div>
                            <label htmlFor="template-code">
                                {t("Template code")}
                            </label>
                            <Input
                                id="template-code"
                                dir="ltr"
                                required
                                maxLength={64}
                                pattern="[a-z0-9]+(-[a-z0-9]+)*"
                                aria-describedby="template-code-hint"
                                value={templateForm.data.code}
                                onChange={(event) =>
                                    templateForm.setData(
                                        "code",
                                        event.target.value,
                                    )
                                }
                            />
                            <p
                                id="template-code-hint"
                                className="text-sm text-muted-foreground"
                            >
                                {t(
                                    "Use lowercase letters, digits, and hyphens.",
                                )}
                            </p>
                            <InputError message={templateForm.errors.code} />
                        </div>
                        <Button disabled={templateForm.processing}>
                            {t("Add print template")}
                        </Button>
                        {templateForm.recentlySuccessful && (
                            <p role="status">{t("Saved.")}</p>
                        )}
                    </form>
                </details>
            )}
        </section>
    );
}
