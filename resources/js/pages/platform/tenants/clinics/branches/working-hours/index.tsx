import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type Shift = {
    weekday: number;
    shift_no?: number;
    opens_at: string;
    closes_at: string;
};
type Weekday = { value: number; label: string };

export default function BranchWorkingHoursIndex({
    clinic,
    branch,
    branchWorkingHoursUrl: url,
    weekdays,
    shifts,
    maxShifts,
    canManage,
}: {
    clinic: { id: number; name: string };
    branch: { id: number; name: string; time_zone: string | null };
    branchWorkingHoursUrl: string;
    weekdays: Weekday[];
    shifts: Shift[];
    maxShifts: number;
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [rows, setRows] = useState<Shift[]>(
        shifts.map(({ weekday, opens_at, closes_at }) => ({
            weekday,
            opens_at,
            closes_at,
        })),
    );
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    const forDay = (day: number) =>
        rows
            .map((row, index) => ({ row, index }))
            .filter(({ row }) => row.weekday === day);

    function change(
        index: number,
        field: 'opens_at' | 'closes_at',
        value: string,
    ) {
        setRows((current) =>
            current.map((row, position) =>
                position === index ? { ...row, [field]: value } : row,
            ),
        );
    }

    function save() {
        setSaving(true);
        setError('');
        router.put(
            url,
            { shifts: rows },
            {
                preserveScroll: true,
                onError: (errors) => setError(Object.values(errors).join(' ')),
                onFinish: () => setSaving(false),
            },
        );
    }

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t('Branch working hours')} />
            <Link
                className="underline underline-offset-2"
                href={`/platform/tenants/clinics/${clinic.id}/branches`}
            >
                {t('Back to branches')}
            </Link>
            <Heading
                title={t('Branch working hours')}
                description={`${clinic.name} / ${branch.name}`}
            />
            <p className="text-sm text-muted-foreground">
                {branch.time_zone
                    ? t('Times are local to the branch time zone: :zone.', {
                          zone: branch.time_zone,
                      })
                    : t(
                          'This branch has no time zone yet. Set one so these times have a meaning.',
                      )}
            </p>
            <p className="text-sm text-muted-foreground">
                {t(
                    'A shift must close later the same day. Record time after midnight as a shift on the next day.',
                )}
            </p>
            <div className="divide-y rounded-md border">
                {weekdays.map((day) => {
                    const dayRows = forDay(day.value);

                    return (
                        <div
                            key={day.value}
                            className="flex flex-wrap items-start gap-3 p-3"
                        >
                            <div className="w-32 font-medium">{day.label}</div>
                            <div className="grid flex-1 gap-2">
                                {dayRows.length === 0 && (
                                    <span className="text-sm text-muted-foreground">
                                        {t('Closed all day')}
                                    </span>
                                )}
                                {dayRows.map(({ row, index }) =>
                                    canManage ? (
                                        <div
                                            key={index}
                                            className="flex flex-wrap items-center gap-2"
                                        >
                                            <Input
                                                type="time"
                                                dir="ltr"
                                                aria-label={t('Opens at')}
                                                className="w-32"
                                                value={row.opens_at}
                                                onChange={(event) =>
                                                    change(
                                                        index,
                                                        'opens_at',
                                                        event.currentTarget
                                                            .value,
                                                    )
                                                }
                                            />
                                            <span>–</span>
                                            <Input
                                                type="time"
                                                dir="ltr"
                                                aria-label={t('Closes at')}
                                                className="w-32"
                                                value={row.closes_at}
                                                onChange={(event) =>
                                                    change(
                                                        index,
                                                        'closes_at',
                                                        event.currentTarget
                                                            .value,
                                                    )
                                                }
                                            />
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setRows((current) =>
                                                        current.filter(
                                                            (_, position) =>
                                                                position !==
                                                                index,
                                                        ),
                                                    )
                                                }
                                            >
                                                {t('Remove shift')}
                                            </Button>
                                        </div>
                                    ) : (
                                        <bdi key={index} dir="ltr">
                                            {row.opens_at} – {row.closes_at}
                                        </bdi>
                                    ),
                                )}
                                {canManage && dayRows.length < maxShifts && (
                                    <div>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setRows((current) => [
                                                    ...current,
                                                    {
                                                        weekday: day.value,
                                                        opens_at: '08:00',
                                                        closes_at: '16:00',
                                                    },
                                                ])
                                            }
                                        >
                                            {t('Add shift')}
                                        </Button>
                                    </div>
                                )}
                            </div>
                        </div>
                    );
                })}
            </div>
            <InputError message={error} />
            {canManage && (
                <Button type="button" disabled={saving} onClick={save}>
                    {t('Save')}
                </Button>
            )}
        </div>
    );
}
