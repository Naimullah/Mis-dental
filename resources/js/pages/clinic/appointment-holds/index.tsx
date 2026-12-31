import { Head, router } from '@inertiajs/react';
import { CalendarClock, CalendarPlus, Clock3, Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const states = {
    held: 'Held',
    converted: 'Converted',
    released: 'Released',
    expired: 'Expired',
};
const actions = {
    convert: 'Convert to appointment',
    release: 'Release hold',
    expire: 'Expire',
    archive: 'Archive',
    restore: 'Restore',
};
const colors = {
    held: 'bg-sky-50 text-sky-800 dark:bg-sky-950 dark:text-sky-200',
    converted:
        'bg-emerald-50 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200',
    released: 'bg-muted text-muted-foreground',
    expired: 'bg-muted text-muted-foreground',
};
type Action = keyof typeof actions;
type Hold = {
    id: number;
    patient: string;
    patient_no: string;
    dentist: string;
    room_code: string | null;
    starts_at: string;
    ends_at: string;
    expires_at: string;
    status: keyof typeof states;
    due: boolean;
    archived: boolean;
    can_convert: boolean;
};
type Option = { id: number; name: string };
type Options = {
    patients: (Option & { patient_no: string })[];
    dentists: Option[];
    services: Option[];
    rooms: (Option & { code: string })[];
};
type Props = {
    holds: Paginated<Hold>;
    branch: { id: number; name: string };
    base: string;
    time_zone: string;
    server_now: string;
    filters: Partial<
        Record<'q' | 'date' | 'status' | 'sort' | 'dir' | 'per_page', string>
    >;
    abilities: Record<'view' | 'create' | 'update' | 'convert', boolean>;
    options: Options;
};
type Editor = { action: 'create' } | { action: Action; row: Hold };
const select =
    'h-9 w-full min-w-0 rounded-md border border-input bg-background px-2 text-sm';
const field = 'grid min-w-0 gap-1.5 text-sm font-medium';

// The server supplies ISO timestamps with the branch offset. Keep the displayed wall time in that zone.
function slot(row: Hold) {
    return (
        row.starts_at.slice(0, 16).replace('T', ' ') +
        ' – ' +
        row.ends_at.slice(11, 16)
    );
}

function PatientPicker({
    base,
    initial,
}: {
    base: string;
    initial: Options['patients'];
}) {
    const { t } = useTrans();
    const [term, setTerm] = useState('');
    const [patients, setPatients] = useState(initial);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        if (!term) return;
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(
                    base + '/options?q=' + encodeURIComponent(term),
                    {
                        headers: { Accept: 'application/json' },
                        signal: controller.signal,
                    },
                );
                if (response.status === 403) {
                    setError('Access denied');
                    return;
                }
                if (!response.ok) throw new Error();
                const data: Options = await response.json();
                if (!controller.signal.aborted) setPatients(data.patients);
            } catch {
                if (!controller.signal.aborted)
                    setError('The patient search failed. Try again.');
            } finally {
                if (!controller.signal.aborted) setLoading(false);
            }
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [term, base]);

    return (
        <>
            <label className={field}>
                {t('Find patient')}
                <Input
                    type="search"
                    maxLength={100}
                    placeholder={t('Name or patient number')}
                    onChange={(event) => {
                        const value = event.target.value.trim();
                        if (value === term) return;
                        setTerm(value);
                        setError('');
                        setPatients(value ? [] : initial);
                        setLoading(Boolean(value));
                    }}
                />
            </label>
            <label className={field}>
                {t('Patient')}
                <select
                    className={select}
                    name="patient_id"
                    defaultValue=""
                    required
                    aria-busy={loading}
                >
                    <option value="">
                        {t(
                            loading
                                ? 'Loading…'
                                : patients.length
                                  ? 'Select a patient'
                                  : 'No patients found.',
                        )}
                    </option>
                    {patients.map((p) => (
                        <option key={p.id} value={p.id}>
                            {p.name} · {p.patient_no}
                        </option>
                    ))}
                </select>
            </label>
            {error && <InputError role="alert" message={t(error)} />}
        </>
    );
}

function CreateFields({ base, options }: Pick<Props, 'base' | 'options'>) {
    const { t } = useTrans();
    return (
        <div className="grid min-w-0 gap-4 sm:grid-cols-2">
            <PatientPicker base={base} initial={options.patients} />
            <label className={field}>
                {t('Dentist')}
                <select
                    className={select}
                    name="dentist_id"
                    required
                    defaultValue=""
                >
                    <option value="">{t('Select a dentist')}</option>
                    {options.dentists.map((d) => (
                        <option key={d.id} value={d.id}>
                            {d.name}
                        </option>
                    ))}
                </select>
            </label>
            <label className={field}>
                {t('Room (optional)')}
                <select className={select} name="room_id" defaultValue="">
                    <option value="">{t('No room')}</option>
                    {options.rooms.map((r) => (
                        <option key={r.id} value={r.id}>
                            {r.code} · {r.name}
                        </option>
                    ))}
                </select>
            </label>
            <label className={field + ' sm:col-span-2'}>
                {t('Start (branch time)')}
                <Input
                    name="starts_at_local"
                    type="datetime-local"
                    dir="ltr"
                    required
                />
            </label>
            <label className={field}>
                {t('Duration (minutes)')}
                <Input
                    name="duration_minutes"
                    type="number"
                    dir="ltr"
                    min={5}
                    max={480}
                    step={5}
                    defaultValue={30}
                    required
                />
            </label>
            <label className={field}>
                {t('Hold (minutes)')}
                <Input
                    name="hold_minutes"
                    type="number"
                    dir="ltr"
                    min={5}
                    max={1440}
                    defaultValue={30}
                    required
                />
            </label>
        </div>
    );
}

function available(row: Hold, can: Props['abilities'], due: boolean): Action[] {
    if (!can.update || row.status === 'converted') return [];
    if (row.archived) return ['restore'];
    if (row.status !== 'held') return ['archive'];
    if (due) return ['expire'];
    return can.convert && row.can_convert
        ? ['convert', 'release']
        : ['release'];
}

export default function AppointmentHolds({
    branch,
    holds,
    base,
    options,
    filters,
    abilities,
    time_zone,
    server_now,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [loading, setLoading] = useState(false);
    const [notice, setNotice] = useState('');
    const [now, setNow] = useState(() => Date.parse(server_now));

    useEffect(() => {
        const offset = Date.parse(server_now) - Date.now();
        const deadlines = holds.data
            .filter((row) => row.status === 'held' && !row.due)
            .map((row) => Date.parse(row.expires_at))
            .sort((a, b) => a - b);
        let timer: number | undefined;
        const tick = () => {
            const current = Date.now() + offset;
            setNow(current);
            const next = deadlines.find((deadline) => deadline > current);
            if (next !== undefined)
                timer = window.setTimeout(tick, next - current);
        };
        tick();
        return () => window.clearTimeout(timer);
    }, [server_now, holds.data]);

    const due = (row: Hold) =>
        row.status === 'held' && (row.due || Date.parse(row.expires_at) <= now);
    const stale =
        editor &&
        (editor.action === 'convert' || editor.action === 'release') &&
        due(editor.row);
    const title =
        editor &&
        t(editor.action === 'create' ? 'Hold slot' : actions[editor.action]);

    function open(value: Editor | null) {
        setEditor(value);
        setErrors({});
        setNotice('');
    }

    function visit(data: Record<string, string | number>) {
        open(null);
        router.get(base, data, {
            preserveScroll: true,
            onStart: () => setLoading(true),
            onError: setErrors,
            onFinish: () => setLoading(false),
        });
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!editor || stale || loading) return;
        const payload = Object.fromEntries(
            new FormData(event.currentTarget).entries(),
        );
        setErrors({});
        const config = {
            preserveScroll: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
            onSuccess: () => {
                open(null);
                setNotice(t('Saved.'));
            },
            onError: setErrors,
        };
        if (editor.action === 'create') router.post(base, payload, config);
        else
            router.patch(
                base + '/' + editor.row.id + '/' + editor.action,
                payload,
                config,
            );
    }

    const validation = Object.keys(errors).length > 0 && (
        <div
            role="alert"
            className="rounded-md border border-destructive/40 p-3"
        >
            {Object.entries(errors).map(([name, message]) => (
                <InputError key={name} message={message} />
            ))}
        </div>
    );

    if (!abilities.view)
        return (
            <main className="module-index" dir={direction}>
                <Heading title={t('Access denied')} />
                <p role="alert">{t('You do not have access to this page.')}</p>
            </main>
        );

    return (
        <main className="module-index" dir={direction} aria-busy={loading}>
            <Head title={t('Appointment holds')} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="space-y-1">
                    <Heading title={t('Appointment holds')} variant="small" />
                    <p className="text-sm text-muted-foreground">
                        <bdi>{branch.name}</bdi> ·{' '}
                        <bdi dir="ltr">{time_zone}</bdi>
                    </p>
                </div>
                {abilities.create && (
                    <Button
                        onClick={() => open({ action: 'create' })}
                        disabled={loading}
                    >
                        <CalendarPlus aria-hidden />
                        {t('New hold')}
                    </Button>
                )}
            </div>

            <form
                key={JSON.stringify(filters)}
                className="grid grid-cols-2 items-end gap-3 rounded-xl border bg-muted/25 p-3 sm:p-4 xl:grid-cols-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    const data = Object.fromEntries(
                        new FormData(event.currentTarget).entries(),
                    ) as Record<string, string>;
                    visit(
                        Object.fromEntries(
                            Object.entries(data).filter(
                                ([, value]) => value !== '',
                            ),
                        ),
                    );
                }}
            >
                <label className={field + ' col-span-2'}>
                    {t('Search')}
                    <Input
                        name="q"
                        type="search"
                        maxLength={100}
                        defaultValue={filters.q}
                        placeholder={t('Patient, dentist or room')}
                    />
                </label>
                <label className={field}>
                    {t('Date')}
                    <Input
                        name="date"
                        type="date"
                        dir="ltr"
                        defaultValue={filters.date}
                    />
                </label>
                <label className={field}>
                    {t('Status')}
                    <select
                        name="status"
                        className={select}
                        defaultValue={filters.status ?? 'all'}
                    >
                        <option value="all">{t('All')}</option>
                        {Object.entries(states).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                        <option value="archived">{t('Archived')}</option>
                    </select>
                </label>
                <label className={field}>
                    {t('Sort by')}
                    <select
                        name="sort"
                        className={select}
                        defaultValue={filters.sort ?? 'starts_at'}
                    >
                        {Object.entries({
                            starts_at: 'Starts at',
                            expires_at: 'Expires at',
                            patient: 'Patient',
                            dentist: 'Dentist',
                            status: 'Status',
                        }).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className={field}>
                    {t('Order')}
                    <select
                        name="dir"
                        className={select}
                        defaultValue={filters.dir ?? 'asc'}
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <label className={field}>
                    {t('Per page')}
                    <select
                        name="per_page"
                        className={select}
                        defaultValue={holds.per_page}
                    >
                        {[10, 25, 50, 100].map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                </label>
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="submit"
                        disabled={loading}
                        className="max-sm:px-2"
                    >
                        <Search aria-hidden className="max-sm:hidden" />
                        {t('Apply')}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        className="max-sm:px-2"
                        disabled={loading}
                        onClick={() => visit({})}
                    >
                        {t('Reset')}
                    </Button>
                </div>
            </form>

            {!editor && validation}
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span className="font-medium">
                    {t('Holds found: :count', { count: holds.total })}
                </span>
                <span role="status">{loading ? t('Loading…') : notice}</span>
            </div>
            {!holds.data.length && !loading && (
                <div className="rounded-xl border border-dashed py-12 text-center">
                    <CalendarClock
                        className="mx-auto mb-3 size-8 text-muted-foreground"
                        aria-hidden
                    />
                    <p>{t('No appointment holds found.')}</p>
                </div>
            )}
            <ul className="divide-y rounded-xl border empty:hidden">
                {holds.data.map((row) => {
                    const lapsed = due(row);
                    const choices = available(row, abilities, lapsed);
                    return (
                        <li
                            key={row.id}
                            className="grid min-w-0 gap-3 p-4 sm:grid-cols-2 xl:grid-cols-[1.2fr_1.2fr_1fr_14rem] xl:items-center xl:gap-4"
                        >
                            <div className="min-w-0 space-y-1">
                                <p className="font-semibold wrap-anywhere">
                                    <bdi>{row.patient}</bdi>
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    <bdi dir="ltr">{row.patient_no}</bdi>
                                </p>
                            </div>
                            <div className="min-w-0 space-y-1 text-sm">
                                <p className="font-medium tabular-nums">
                                    <bdi dir="ltr">{slot(row)}</bdi>
                                </p>
                                <p className="wrap-anywhere text-muted-foreground">
                                    <bdi>{row.dentist}</bdi> ·{' '}
                                    <bdi>{row.room_code ?? t('No room')}</bdi>
                                </p>
                            </div>
                            <div className="space-y-2">
                                <span
                                    className={
                                        'inline-block rounded-full px-2.5 py-1 text-xs font-medium ' +
                                        (lapsed
                                            ? 'bg-amber-100 text-amber-900'
                                            : colors[row.status])
                                    }
                                >
                                    {t(
                                        lapsed
                                            ? 'The hold has lapsed'
                                            : states[row.status],
                                    )}
                                </span>
                                {row.archived && (
                                    <span className="ms-2 text-xs">
                                        {t('Archived')}
                                    </span>
                                )}
                                {row.status === 'held' && (
                                    <p className="flex flex-wrap items-center gap-1 text-xs text-muted-foreground">
                                        <Clock3 size={14} aria-hidden />
                                        {t('Expires at')}{' '}
                                        <bdi dir="ltr">
                                            {row.expires_at
                                                .slice(0, 16)
                                                .replace('T', ' ')}
                                        </bdi>
                                    </p>
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2 empty:hidden xl:justify-end">
                                {choices.map((action) => (
                                    <Button
                                        key={action}
                                        size="sm"
                                        variant={
                                            action === 'convert'
                                                ? 'default'
                                                : 'outline'
                                        }
                                        disabled={loading}
                                        onClick={() => open({ action, row })}
                                    >
                                        {t(actions[action])}
                                    </Button>
                                ))}
                            </div>
                        </li>
                    );
                })}
            </ul>
            {holds.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex flex-wrap items-center justify-between gap-2"
                >
                    <Button
                        disabled={loading || holds.current_page <= 1}
                        variant="outline"
                        onClick={() =>
                            visit({ ...filters, page: holds.current_page - 1 })
                        }
                    >
                        {t('Previous')}
                    </Button>
                    <span className="text-sm">
                        {t('Page :page of :last', {
                            page: holds.current_page,
                            last: holds.last_page,
                        })}
                    </span>
                    <Button
                        disabled={
                            loading || holds.current_page >= holds.last_page
                        }
                        variant="outline"
                        onClick={() =>
                            visit({ ...filters, page: holds.current_page + 1 })
                        }
                    >
                        {t('Next')}
                    </Button>
                </nav>
            )}

            <Dialog
                open={editor !== null}
                onOpenChange={(value) => {
                    if (!value && !loading) open(null);
                }}
            >
                {editor && (
                    <DialogContent
                        dir={direction}
                        className="max-h-[90dvh] overflow-y-auto sm:max-w-xl"
                    >
                        <DialogHeader>
                            <DialogTitle>{title}</DialogTitle>
                            <DialogDescription>
                                {editor.action === 'create' ? (
                                    t(
                                        'Times are local to the branch time zone: :zone.',
                                        { zone: time_zone },
                                    )
                                ) : (
                                    <>
                                        <bdi>{editor.row.patient}</bdi> ·{' '}
                                        <bdi dir="ltr">
                                            {editor.row.patient_no}
                                        </bdi>
                                        <br />
                                        <bdi dir="ltr">
                                            {slot(editor.row)}
                                        </bdi>{' '}
                                        · <bdi dir="ltr">{time_zone}</bdi>
                                    </>
                                )}
                            </DialogDescription>
                        </DialogHeader>
                        <form
                            className="grid min-w-0 gap-4"
                            onSubmit={submit}
                            aria-busy={loading}
                        >
                            {editor.action === 'create' && (
                                <CreateFields base={base} options={options} />
                            )}
                            {editor.action === 'convert' && !stale && (
                                <label className={field}>
                                    {t('Service')}
                                    <select
                                        name="clinic_service_id"
                                        required
                                        className={select}
                                        defaultValue=""
                                    >
                                        <option value="">
                                            {t('Select a service')}
                                        </option>
                                        {options.services.map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.name}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            )}
                            {editor.action === 'restore' && (
                                <p className="text-sm">
                                    {t(
                                        'Restoring this hold will not reserve the slot again.',
                                    )}
                                </p>
                            )}
                            {stale && (
                                <p role="alert">
                                    {t('This hold has expired.')}
                                </p>
                            )}
                            {validation}
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={loading}
                                    onClick={() => open(null)}
                                >
                                    {t('Cancel')}
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={loading || Boolean(stale)}
                                >
                                    {loading ? t('Loading…') : title}
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                )}
            </Dialog>
        </main>
    );
}
