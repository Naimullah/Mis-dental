import { Head, Link, router, setLayoutProps } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Languages,
    Plus,
    Settings2,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import {
    AddStepDialog,
    StepLanguagesDialog,
    StepSettingsDialog,
    TUTORIAL_STEPS_URL,
} from '@/components/tutorials/tutorial-step-dialogs';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';
import type {
    RoleOption,
    TutorialFilters,
    TutorialLanguageOption,
    TutorialStepRow,
} from '@/types/tutorial';

type Props = {
    abilities: Record<'view' | 'create' | 'update' | 'archive' | 'restore' | 'viewTranslations' | 'createTranslation' | 'updateTranslation', boolean>;
    steps: Paginated<TutorialStepRow>;
    filters: TutorialFilters;
    /** Not named `locales`: that shared prop feeds the interface language switcher. */
    languageOptions: TutorialLanguageOption[];
    roleOptions: RoleOption[];
};

const PER_PAGE = [10, 25, 50, 100];

export default function TutorialStepsIndex({
    abilities,
    steps,
    filters,
    languageOptions,
    roleOptions,
}: Props) {
    const { t, direction } = useTrans();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const lifecycle = {
        onStart: () => {
            setBusy(true);
            setError('');
        },
        onFinish: () => setBusy(false),
        preserveScroll: true,
    };
    const changeArchive = (step: TutorialStepRow, action: 'archive' | 'restore') =>
        router.patch(
            TUTORIAL_STEPS_URL + '/' + step.step_code + '/' + action,
            {},
            {
                ...lifecycle,
                onError: (errors) => setError(String(errors.step ?? Object.values(errors)[0])),
            },
        );
    const [search, setSearch] = useState(filters.q);
    const [adding, setAdding] = useState(false);
    const [settings, setSettings] = useState<TutorialStepRow | null>(null);
    const [languages, setLanguages] = useState<TutorialStepRow | null>(null);

    const availableLanguages = (step: TutorialStepRow) =>
        languageOptions.filter((option) =>
            step.languages.some((item) => item.locale_code === option.code)
            || (abilities.createTranslation && !step.archived),
        );

    useEffect(() => {
        setLayoutProps({
            breadcrumbs: [
                { title: t('Tenants'), href: TUTORIAL_STEPS_URL },
                { title: t('Tutorial steps'), href: TUTORIAL_STEPS_URL },
            ],
        });
    }, [t]);

    const visit = (changes: Partial<TutorialFilters>) =>
        router.get(
            TUTORIAL_STEPS_URL,
            { ...filters, ...changes },
            { ...lifecycle, preserveState: true, replace: true },
        );

    useEffect(() => {
        if (search.trim() === filters.q) {
            return;
        }

        const timer = window.setTimeout(() => visit({ q: search.trim() }), 300);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const audience = (code: string | null) =>
        code === null
            ? t('Everyone')
            : (roleOptions.find((role) => role.code === code)?.name ?? code);

    const sortHeader = (column: TutorialFilters['sort'], text: string) => {
        const active = filters.sort === column;
        const Icon = !active
            ? ArrowUpDown
            : filters.dir === 'asc'
              ? ArrowUp
              : ArrowDown;

        return (
            <th
                scope="col"
                className="px-3 py-2 text-start font-medium"
                aria-sort={
                    active
                        ? filters.dir === 'asc'
                            ? 'ascending'
                            : 'descending'
                        : 'none'
                }
            >
                <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground"
                    title={t('Sort by :column', { column: text })}
                    onClick={() =>
                        visit({
                            sort: column,
                            dir:
                                active && filters.dir === 'asc'
                                    ? 'desc'
                                    : 'asc',
                        })
                    }
                >
                    {text}
                    <Icon className="size-3.5" aria-hidden />
                </button>
            </th>
        );
    };

    return (
        <>
            <Head title={t('Tutorial steps')} />

            <div className="module-index" dir={direction} aria-busy={busy}>
                {busy && <p role="status">{t('Loading...')}</p>}
                {error && <p role="alert" className="text-destructive">{error}</p>}
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <Heading
                        title={t('Tutorial steps')}
                        description={t(
                            'Onboarding steps shown on each user’s Getting started page, in their language. Deactivate a step instead of deleting it.',
                        )}
                    />
                    {abilities.create && (
                        <Button onClick={() => setAdding(true)}>
                            <Plus aria-hidden />
                            {t('Add tutorial step')}
                        </Button>
                    )}
                </div>

                <div className="module-filters flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <Input
                        type="search"
                        dir="auto"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder={abilities.viewTranslations ? t('Search by code or title') : t('Step code')}
                        aria-label={abilities.viewTranslations ? t('Search by code or title') : t('Step code')}
                        className="sm:max-w-xs"
                        maxLength={100}
                    />
                    <Select
                        disabled={!abilities.viewTranslations}
                        value={filters.locale === '' ? 'all' : filters.locale}
                        onValueChange={(value) =>
                            visit({ locale: value === 'all' ? '' : value })
                        }
                    >
                        <SelectTrigger
                            className="sm:w-44"
                            aria-label={t('Language')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('All languages')}
                            </SelectItem>
                            {languageOptions.map((language) => (
                                <SelectItem
                                    key={language.code}
                                    value={language.code}
                                >
                                    {language.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Select
                        value={filters.audience}
                        onValueChange={(value) => visit({ audience: value })}
                    >
                        <SelectTrigger
                            className="sm:w-48"
                            aria-label={t('Shown to')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('All audiences')}
                            </SelectItem>
                            <SelectItem value="everyone">
                                {t('Everyone')}
                            </SelectItem>
                            {roleOptions.map((role) => (
                                <SelectItem key={role.code} value={role.code}>
                                    {role.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Select
                        value={filters.status}
                        onValueChange={(value) =>
                            visit({
                                status: value as TutorialFilters['status'],
                            })
                        }
                    >
                        <SelectTrigger
                            className="sm:w-36"
                            aria-label={t('Status')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">{t('All')}</SelectItem>
                            <SelectItem value="active">
                                {t('Active')}
                            </SelectItem>
                            <SelectItem value="inactive">
                                {t('Inactive')}
                            </SelectItem>
                            <SelectItem value="archived">{t('Archived')}</SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                {steps.data.length === 0 ? (
                    <p className="rounded-lg border p-8 text-center text-muted-foreground">
                        {t('No tutorial steps found.')}
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground">
                                <tr>
                                    {sortHeader('sort_order', t('Order'))}
                                    {sortHeader('step_code', t('Step code'))}
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Title')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Shown to')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Languages')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Status')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Actions')}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {steps.data.map((step) => (
                                    <tr
                                        key={step.step_code}
                                        className="border-t align-top"
                                    >
                                        <td className="px-3 py-2" dir="ltr">
                                            {step.sort_order}
                                        </td>
                                        <td
                                            className="px-3 py-2 font-mono"
                                            dir="ltr"
                                        >
                                            {step.step_code}
                                        </td>
                                        <td className="px-3 py-2">
                                            <bdi>{step.title}</bdi>
                                        </td>
                                        <td className="px-3 py-2">
                                            {audience(step.applies_to_role)}
                                        </td>
                                        <td className="px-3 py-2">
                                            <span className="flex flex-wrap gap-1">
                                                {step.languages.map(
                                                    (language) => (
                                                        <Badge
                                                            key={
                                                                language.locale_code
                                                            }
                                                            variant="outline"
                                                        >
                                                            <bdi dir="ltr">
                                                                {
                                                                    language.locale_code
                                                                }
                                                            </bdi>
                                                        </Badge>
                                                    ),
                                                )}
                                            </span>
                                        </td>
                                        <td className="px-3 py-2">
                                            <Badge
                                                variant={
                                                    step.is_active
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {step.archived ? t('Archived') : step.is_active
                                                    ? t('Active')
                                                    : t('Inactive')}
                                            </Badge>
                                        </td>
                                        <td className="px-3 py-2">
                                            <div className="flex flex-wrap gap-2">
                                                {abilities.update && !step.archived && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => setSettings(step)}
                                                    >
                                                        <Settings2 aria-hidden />
                                                        {t('Settings')}
                                                    </Button>
                                                )}
                                                {abilities.viewTranslations && availableLanguages(step).length > 0 && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => setLanguages(step)}
                                                    >
                                                        <Languages aria-hidden />
                                                        {t('Languages')}
                                                    </Button>
                                                )}
                                                {!step.protected &&
                                                    !step.is_active &&
                                                    (step.archived
                                                        ? abilities.restore && (
                                                              <Button
                                                                  disabled={busy}
                                                                  size="sm"
                                                                  onClick={() =>
                                                                      changeArchive(step, 'restore')
                                                                  }
                                                              >
                                                                  {t('Restore')}
                                                              </Button>
                                                          )
                                                        : abilities.archive && (
                                                              <Button
                                                                  disabled={busy}
                                                                  size="sm"
                                                                  variant="outline"
                                                                  onClick={() =>
                                                                      changeArchive(step, 'archive')
                                                                  }
                                                              >
                                                                  {t('Archive')}
                                                              </Button>
                                                          ))}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <div className="module-pagination flex flex-col gap-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                    <p className="text-muted-foreground" aria-live="polite">
                        {steps.total > 0 &&
                            t('Showing :from–:to of :total', {
                                from: steps.from ?? 0,
                                to: steps.to ?? 0,
                                total: steps.total,
                            })}
                    </p>
                    <nav
                        aria-label={t('Pagination')}
                        className="flex flex-wrap items-center gap-2"
                    >
                        <Select
                            value={String(filters.per_page)}
                            onValueChange={(value) =>
                                visit({ per_page: Number(value) })
                            }
                        >
                            <SelectTrigger
                                size="sm"
                                className="w-20"
                                aria-label={t('Rows per page')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {PER_PAGE.map((size) => (
                                    <SelectItem key={size} value={String(size)}>
                                        {size}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <PageLink
                            href={steps.prev_page_url}
                            label={t('Previous')}
                        />
                        <span className="text-muted-foreground">
                            {t('Page :current of :last', {
                                current: steps.current_page,
                                last: steps.last_page,
                            })}
                        </span>
                        <PageLink
                            href={steps.next_page_url}
                            label={t('Next')}
                        />
                    </nav>
                </div>
            </div>

            {abilities.create && (
                <AddStepDialog
                    key={adding ? 'add-open' : 'add-closed'}
                    languages={languageOptions}
                    roles={roleOptions}
                    open={adding}
                    onOpenChange={setAdding}
                />
            )}
            {abilities.update && settings && (
                <StepSettingsDialog
                    key={settings.step_code}
                    step={settings}
                    roles={roleOptions}
                    onClose={() => setSettings(null)}
                />
            )}
            {abilities.viewTranslations && languages && (
                <StepLanguagesDialog
                    key={languages.step_code}
                    step={languages}
                    canUpdate={abilities.updateTranslation && !languages.archived}
                    languages={availableLanguages(languages)}
                    onClose={() => setLanguages(null)}
                />
            )}
        </>
    );
}

function PageLink({ href, label }: { href: string | null; label: string }) {
    if (!href) {
        return (
            <Button variant="outline" size="sm" disabled>
                {label}
            </Button>
        );
    }

    return (
        <Button variant="outline" size="sm" asChild>
            <Link href={href} preserveScroll preserveState>
                {label}
            </Link>
        </Button>
    );
}
