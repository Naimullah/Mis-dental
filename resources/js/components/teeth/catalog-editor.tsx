import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

export type Choice = { id: number; tooth_code: string; tooth_name: string };
type Props = {
    url: string;
    label: string;
    name?: string;
    kind: 'surface' | 'system' | 'rename' | 'mapping' | 'tooth';
    choices?: Choice[];
    missing?: string[];
};

export function CatalogEditor({ url, label, name, kind, choices, missing }: Props) {
    const { t, direction } = useTrans();
    const [open, setOpen] = useState(false);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const select = 'min-w-0 rounded-md border bg-background p-2';
    return (
        <Dialog
            open={open}
            onOpenChange={(value) => {
                if (!busy) {
                    setError('');
                    setOpen(value);
                }
            }}
        >
            <Button type="button" size="sm" variant="outline" onClick={() => setOpen(true)}>
                {t(label)}
            </Button>
            {open && (
                <DialogContent dir={direction}>
                    <DialogTitle>{t(label)}</DialogTitle>
                    <DialogDescription>
                        {kind === 'mapping'
                            ? t('Saved mappings cannot be changed.')
                            : (name ?? t('Use a unique code.'))}
                    </DialogDescription>
                    <form
                        className="grid gap-4"
                        aria-busy={busy}
                        onSubmit={(event) => {
                            event.preventDefault();
                            setBusy(true);
                            setError('');
                            const data = Object.fromEntries(new FormData(event.currentTarget));
                            const options = {
                                preserveScroll: true,
                                onFinish: () => setBusy(false),
                                onSuccess: () => setOpen(false),
                                onError: (errors: Record<string, string>) =>
                                    setError(Object.values(errors).join(' ')),
                            };
                            if (kind === 'rename') router.put(url, data, options);
                            else router.post(url, data, options);
                        }}
                    >
                        {(kind === 'surface' || kind === 'system') && (
                            <label className="grid gap-1">
                                {t('Code')}
                                <Input
                                    name="code"
                                    dir="ltr"
                                    required
                                    maxLength={kind === 'surface' ? 40 : 32}
                                    placeholder={kind === 'surface' ? 'BUCCAL' : 'custom_1'}
                                    pattern={
                                        kind === 'surface' ? '[A-Z][A-Z0-9_]*' : '[a-z][a-z0-9_]*'
                                    }
                                />
                            </label>
                        )}
                        {kind === 'tooth' && (
                            <label className="grid gap-1">
                                {t('FDI code')}
                                <select className={select} name="tooth_code" required>
                                    {missing?.map((code) => (
                                        <option key={code}>{code}</option>
                                    ))}
                                </select>
                            </label>
                        )}
                        {kind === 'mapping' ? (
                            <>
                                <label className="grid gap-1">
                                    {t('FDI code')}
                                    <select
                                        name="tooth_id"
                                        className={select}
                                        required
                                        defaultValue=""
                                    >
                                        <option value="" disabled>
                                            —
                                        </option>
                                        {choices?.map((choice) => (
                                            <option key={choice.id} value={choice.id}>
                                                {choice.tooth_code} · {choice.tooth_name}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <label className="grid gap-1">
                                    {t('Display code')}
                                    <Input name="display_code" dir="ltr" required maxLength={16} />
                                </label>
                            </>
                        ) : (
                            <label className="grid gap-1">
                                {t('Name')}
                                <Input
                                    name="name"
                                    required
                                    dir="auto"
                                    defaultValue={name}
                                    maxLength={
                                        kind === 'surface' || url.includes('tooth-surfaces')
                                            ? 180
                                            : 120
                                    }
                                />
                            </label>
                        )}
                        {error && (
                            <p role="alert" className="text-destructive">
                                {error}
                            </p>
                        )}
                        <Button disabled={busy}>{t(busy ? 'Loading...' : 'Save')}</Button>
                    </form>
                </DialogContent>
            )}
        </Dialog>
    );
}
