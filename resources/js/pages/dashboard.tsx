import { Head, Link } from "@inertiajs/react";
import { CalendarDays, Clock3, ClipboardList } from "lucide-react";
import { useTrans } from "@/lib/i18n";
import { dashboard } from "@/routes";

type Branch = {
    id: number;
    name: string;
    date: string;
    zone: string;
    today?: number;
    overdue?: number;
    appointments?: string;
    holds?: number;
    holdUrl?: string;
};

export default function Dashboard({ overview = [], clinicName }: {overview?: Branch[]; clinicName?: string}) {
    const { t, direction } = useTrans();
    return (
        <main dir={direction} className="mx-auto w-full max-w-6xl space-y-6 p-5 md:p-8">
            <Head title={t("Dashboard")} />
            <h1 className="text-2xl font-semibold">{clinicName || t("Dashboard")}</h1>
            {!overview.length && <p>{t("Choose an authorized workspace from the navigation menu.")}</p>}
            {overview.map(branch => (
                <section key={branch.id} className="space-y-3">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 className="text-lg font-semibold">{branch.name}</h2>
                        <bdi className="text-sm text-muted-foreground">{branch.date} · {branch.zone}</bdi>
                    </div>
                    <div className="grid gap-3 md:grid-cols-3">
                        {[
                            { title: t("Appointments today"), value: branch.today, url: branch.appointments, icon: CalendarDays },
                            { title: t("Past appointments still open"), value: branch.overdue, url: branch.appointments, icon: ClipboardList },
                            { title: t("Active appointment holds"), value: branch.holds, url: branch.holdUrl, icon: Clock3 },
                        ].map(({title, value, url, icon: Icon}) => url && value !== undefined && (
                            <Link key={title} href={url} className="rounded-xl border bg-card p-5 shadow-sm transition hover:border-primary">
                                <Icon aria-hidden className="mb-4 size-5 text-primary"/>
                                <div className="text-3xl font-semibold tabular-nums">{value}</div>
                                <div className="mt-1 text-sm text-muted-foreground">{title}</div>
                            </Link>
                        ))}
                    </div>
                    {!branch.appointments && !branch.holdUrl && <p>{t("Choose an authorized workspace from the navigation menu.")}</p>}
                </section>
            ))}
        </main>
    );
}

Dashboard.layout = { breadcrumbs: [{title: "Dashboard", href: dashboard()}] };
