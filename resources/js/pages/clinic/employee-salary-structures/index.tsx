import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type Employee = { employee_no: string; first_name: string; last_name: string };
type Salary = Employee & {
    id: number;
    employee_id: number;
    currency_code: string;
    base_salary?: string;
    fixed_allowance?: string;
    effective_from: string;
    effective_to: string | null;
    approved: boolean;
    revision?: string;
};
type Filters = {
    q: string | null;
    on: string | null;
    archived: number | string;
    currency: string | null;
    sort: string;
    direction: string;
};
type Props = {
    url: string;
    clinic: { name: string };
    filters: Filters;
    rows: { data: Salary[]; total: number; prev_page_url: string | null; next_page_url: string | null };
    employees: (Employee & { id: number })[];
    currencies: { code: string; is_active: boolean; minor_units: number }[];
    can: Record<'view' | 'view_sensitive' | 'create' | 'update' | 'approve' | 'delete' | 'restore', boolean>;
};

const selectStyle = 'h-9 min-w-0 rounded-md border bg-background px-2 text-sm';
const labels = { approve: 'Approve', delete: 'Archive', restore: 'Restore' };
const money = { base_salary: 'Base salary', fixed_allowance: 'Fixed allowance' };
const dates = { effective_from: 'Effective from', effective_to: 'Effective to' };

function name(employee: Employee) {
    return employee.employee_no + ' · ' + employee.first_name + ' ' + employee.last_name;
}

export default function EmployeeSalaryStructures({ clinic, url, rows, employees, currencies, can, filters }: Props) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const [editor, setEditor] = useState<Salary | 'create' | null>(null);
    const archived = Number(filters.archived) === 1;
    const editing = editor && editor !== 'create' ? editor : null;
    const showActions = can.view_sensitive && (archived ? can.restore : can.update || can.delete || can.approve);
    const form = useForm({
        employee_id: '', currency_code: '', base_salary: '', fixed_allowance: '',
        effective_from: '', effective_to: '',
    });
    const working = busy || form.processing;
    const visits = {
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
        onError: (errors: Record<string, string>) => setProblem(Object.values(errors).join(' ')),
    };

    function open(row: Salary | 'create' | null) {
        setProblem('');
        setEditor(row);
        form.clearErrors();
        if (!row || row === 'create') {
            form.reset();
            return;
        }
        form.setData({
            employee_id: String(row.employee_id), currency_code: row.currency_code,
            base_salary: row.base_salary ?? '', fixed_allowance: row.fixed_allowance ?? '',
            effective_from: row.effective_from, effective_to: row.effective_to ?? '',
        });
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => open(null) };
        form.transform(({ employee_id, ...values }) =>
            editing ? { ...values, revision: editing.revision } : { ...values, employee_id }
        );
        if (editing) form.put(url + '/' + editing.id, options);
        else form.post(url, options);
    }

    function change(row: Salary, action: keyof typeof labels) {
        if (action === 'delete' && !window.confirm(t('Archive this salary period?'))) return;
        setProblem('');
        const path = url + '/' + row.id;
        const data = { revision: row.revision };
        const options = { ...visits, preserveScroll: true };
        if (action === 'delete') router.delete(path, { ...options, data });
        else router.patch(path + '/' + action, data, options);
    }

    if (!can.view) {
        return <p role="alert" dir={direction}>{t('Access denied')}</p>;
    }

    return (
        <section className="module-index" dir={direction} aria-busy={working}>
            <Head title={t('Salary structures')} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t('Salary structures')} description={clinic.name} />
                {!archived && can.create && can.view_sensitive && !editor && (
                    <Button disabled={working} onClick={() => open('create')}>{t('New salary period')}</Button>
                )}
            </div>
            {editor && !archived && can.view_sensitive && (editing ? can.update : can.create) && (
                <form id="salary-editor" autoComplete="off" className="space-y-4 rounded-lg border p-4" onSubmit={submit}>
                    <h2 className="font-semibold">{editing ? t('Edit salary period') : t('New salary period')}</h2>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <label className="grid min-w-0 gap-1">
                            {t('Employee')}
                            {editing ? <bdi>{name(editing)}</bdi> : (
                                <select required className={selectStyle} value={form.data.employee_id}
                                    onChange={e => form.setData('employee_id', e.target.value)}>
                                    <option value="">{t('Choose an employee')}</option>
                                    {employees.map(person => <option key={person.id} value={person.id}>{name(person)}</option>)}
                                </select>
                            )}
                        </label>
                        <label className="grid gap-1">
                            {t('Currency')}
                            <select required className={selectStyle} value={form.data.currency_code}
                                onChange={e => form.setData('currency_code', e.target.value)}>
                                <option value="">{t('Choose a currency')}</option>
                                {currencies.filter(c => c.is_active && c.minor_units >= 0 && c.minor_units <= 4)
                                    .map(c => <option key={c.code}>{c.code}</option>)}
                            </select>
                        </label>
                        {(Object.keys(money) as (keyof typeof money)[]).map(field => (
                            <label key={field} className="grid gap-1">
                                {t(money[field])}
                                <Input required dir="ltr" inputMode="decimal" maxLength={28} autoComplete="off"
                                    value={form.data[field]} onChange={e => form.setData(field, e.target.value)} />
                            </label>
                        ))}
                        {(Object.keys(dates) as (keyof typeof dates)[]).map(field => (
                            <label key={field} className="grid gap-1">
                                {t(dates[field])}
                                <Input type="date" dir="ltr" required={field === 'effective_from'}
                                    min={field === 'effective_to' ? form.data.effective_from : undefined}
                                    value={form.data[field]} onChange={e => form.setData(field, e.target.value)} />
                            </label>
                        ))}
                    </div>
                    <InputError message={Object.values(form.errors).join(' ')} />
                    <div className="flex gap-2">
                        <Button disabled={working}>{t('Save')}</Button>
                        <Button disabled={working} type="button" variant="outline" onClick={() => open(null)}>{t('Cancel')}</Button>
                    </div>
                </form>
            )}
            <form className="flex flex-wrap items-end gap-3" onSubmit={event => {
                event.preventDefault();
                setProblem('');
                router.get(url, query, visits);
            }}>
                <label>{t('Employee name or number')}
                    <Input maxLength={100} value={query.q ?? ''} onChange={e => setQuery({ ...query, q: e.target.value })} />
                </label>
                <label>{t('Effective on')}
                    <Input type="date" dir="ltr" value={query.on ?? ''} onChange={e => setQuery({ ...query, on: e.target.value })} />
                </label>
                <label>{t('Currency')}
                    <select className={selectStyle} value={query.currency ?? ''} onChange={e => setQuery({ ...query, currency: e.target.value })}>
                        <option value="">{t('All currencies')}</option>
                        {currencies.map(c => <option key={c.code}>{c.code}</option>)}
                    </select>
                </label>
                <label>{t('Status')}
                    <select className={selectStyle} value={query.archived} onChange={e => setQuery({ ...query, archived: e.target.value })}>
                        <option value="0">{t('Active')}</option>
                        <option value="1">{t('Archived')}</option>
                    </select>
                </label>
                <label>{t('Sort by')}
                    <select className={selectStyle} value={query.sort} onChange={e => setQuery({ ...query, sort: e.target.value })}>
                        <option value="employee_no">{t('Employee number')}</option>
                        <option value="effective_from">{t('Effective from')}</option>
                        <option value="effective_to">{t('Effective to')}</option>
                    </select>
                </label>
                <label>{t('Sort order')}
                    <select className={selectStyle} value={query.direction} onChange={e => setQuery({ ...query, direction: e.target.value })}>
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <Button variant="outline" disabled={working || !!editor}>{t('Apply filters')}</Button>
            </form>
            {working && <p role="status">{t('Loading…')}</p>}
            {problem && <p role="alert" className="text-sm text-destructive">{problem}</p>}
            <div className="overflow-x-auto">
                <table className="w-full text-start text-sm">
                    <caption className="text-start">{archived ? t('Archived') : t('Salary periods')} · {rows.total}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{t('Employee')}</th>
                            <th scope="col">{t('Effective from')}</th>
                            <th scope="col">{t('Effective to')}</th>
                            <th scope="col">{t('Currency')}</th>
                            {can.view_sensitive && <><th scope="col">{t('Base salary')}</th><th scope="col">{t('Fixed allowance')}</th></>}
                            <th scope="col">{t('Approval')}</th>
                            {showActions && <th scope="col">{t('Actions')}</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map(row => (
                            <tr key={row.id}>
                                <th scope="row" className="text-start"><bdi>{name(row)}</bdi></th>
                                <td><bdi>{row.effective_from}</bdi></td>
                                <td><bdi>{row.effective_to ?? t('Open-ended')}</bdi></td>
                                <td><bdi>{row.currency_code}</bdi></td>
                                {can.view_sensitive && <>
                                    <td><bdi dir="ltr">{row.base_salary}</bdi></td>
                                    <td><bdi dir="ltr">{row.fixed_allowance}</bdi></td>
                                </>}
                                <td>{row.approved ? t('Approved') : t('Pending')}</td>
                                {showActions && <td>
                                    <div className="flex flex-wrap gap-2">
                                        {!archived && can.update && (
                                            <Button size="sm" variant="outline" disabled={working || !!editor}
                                                onClick={() => {
                                                    open(row);
                                                    requestAnimationFrame(() => document.getElementById('salary-editor')?.scrollIntoView?.());
                                                }}>{t('Edit')}</Button>
                                        )}
                                        {(Object.keys(labels) as (keyof typeof labels)[]).map(action =>
                                            can[action] && archived === (action === 'restore') && !(action === 'approve' && row.approved) && (
                                                <Button key={action} size="sm" variant="outline" disabled={working || !!editor}
                                                    onClick={() => change(row, action)}>{t(labels[action])}</Button>
                                            )
                                        )}
                                    </div>
                                </td>}
                            </tr>
                        ))}
                    </tbody>
                </table>
                {!rows.data.length && <p className="p-4">{t('No salary periods found.')}</p>}
            </div>
            {!editor && (rows.prev_page_url || rows.next_page_url) && (
                <nav aria-label={t('Pagination')} className="flex gap-3">
                    {rows.prev_page_url && <Link {...visits} href={rows.prev_page_url}>{t('Previous')}</Link>}
                    {rows.next_page_url && <Link {...visits} href={rows.next_page_url}>{t('Next')}</Link>}
                </nav>
            )}
        </section>
    );
}
