import { router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

export type CatalogPermission = {
    id: number;
    code: string;
    description: string;
    sensitivity: string;
};

/** Module name of a permission code: "clinic.patients.view" -> "clinic.patients". */
const moduleOf = (code: string): string => code.split('.').slice(0, -1).join('.');

/**
 * Multiple-choice editor for the permissions of a custom role.
 * Saves the whole selection at once; the server grants and revokes the difference.
 */
export function PermissionChecklist({
    roleId,
    catalog,
    assigned,
}: {
    roleId: number;
    catalog: CatalogPermission[];
    assigned: string[];
}) {
    const { t } = useTrans();
    const [selected, setSelected] = useState<Set<string>>(new Set(assigned));
    const [filter, setFilter] = useState('');
    const [saving, setSaving] = useState(false);

    const groups = useMemo(() => {
        const needle = filter.trim().toLowerCase();
        const map = new Map<string, CatalogPermission[]>();
        for (const permission of catalog) {
            if (needle !== '' && !`${permission.code} ${permission.description}`.toLowerCase().includes(needle)) {
                continue;
            }
            const key = moduleOf(permission.code);
            map.set(key, [...(map.get(key) ?? []), permission]);
        }

        return [...map.entries()];
    }, [catalog, filter]);

    const dirty = selected.size !== assigned.length || assigned.some((code) => !selected.has(code));

    const toggle = (codes: string[], on: boolean) =>
        setSelected((current) => {
            const next = new Set(current);
            codes.forEach((code) => (on ? next.add(code) : next.delete(code)));

            return next;
        });

    const save = () =>
        router.put(
            `/platform/security/roles/${roleId}/permissions`,
            { permissions: [...selected] },
            { preserveScroll: true, onStart: () => setSaving(true), onFinish: () => setSaving(false) },
        );

    return (
        <section className="space-y-3 rounded-md border p-4" aria-label={t('Edit permissions')}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-medium">
                    {t('Edit permissions')} ({selected.size}/{catalog.length})
                </h2>
                <div className="flex gap-2">
                    <Button type="button" variant="outline" size="sm" onClick={() => toggle(catalog.map((p) => p.code), true)}>
                        {t('Select all')}
                    </Button>
                    <Button type="button" variant="outline" size="sm" onClick={() => toggle(catalog.map((p) => p.code), false)}>
                        {t('Clear all')}
                    </Button>
                    <Button type="button" size="sm" disabled={!dirty || saving} onClick={save}>
                        {t('Save permissions')}
                    </Button>
                </div>
            </div>
            <Input
                value={filter}
                onChange={(event) => setFilter(event.target.value)}
                placeholder={t('Search permissions')}
                aria-label={t('Search permissions')}
            />
            <div className="space-y-4">
                {groups.map(([module, permissions]) => {
                    const codes = permissions.map((permission) => permission.code);
                    const allOn = codes.every((code) => selected.has(code));

                    return (
                        <fieldset key={module} className="space-y-2">
                            <legend className="flex items-center gap-2 font-medium">
                                <Checkbox
                                    checked={allOn}
                                    onCheckedChange={(checked) => toggle(codes, checked === true)}
                                    aria-label={`${t('Select all')} ${module}`}
                                />
                                <code>{module}</code>
                            </legend>
                            <ul className="grid gap-1 pl-6 md:grid-cols-2">
                                {permissions.map((permission) => (
                                    <li key={permission.id}>
                                        <label className="flex items-start gap-2 text-sm">
                                            <Checkbox
                                                checked={selected.has(permission.code)}
                                                onCheckedChange={(checked) => toggle([permission.code], checked === true)}
                                            />
                                            <span>
                                                <code>{permission.code}</code>
                                                {permission.sensitivity === 'high' || permission.sensitivity === 'critical' ? ` (${permission.sensitivity})` : ''}
                                                <span className="block text-muted-foreground">{permission.description}</span>
                                            </span>
                                        </label>
                                    </li>
                                ))}
                            </ul>
                        </fieldset>
                    );
                })}
                {groups.length === 0 && <p className="text-sm text-muted-foreground">{t('No permissions match.')}</p>}
            </div>
        </section>
    );
}
