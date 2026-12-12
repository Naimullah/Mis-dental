import { TranslationEditor } from '@/components/translation-editor';
import type {
    Translation,
    TranslationLocale,
} from '@/components/translation-editor';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTrans } from '@/lib/i18n';

/** Tables 44 and 46: one service's translations, for the catalog or a clinic. */
export function ServiceTranslationsDialog({
    code,
    name,
    locales,
    translations,
    endpoint,
    close,
}: {
    code: string;
    name: string;
    locales: TranslationLocale[];
    translations: Translation[];
    endpoint: string;
    close: () => void;
}) {
    const { t, direction } = useTrans();

    return (
        <Dialog open onOpenChange={(open) => !open && close()}>
            <DialogContent
                dir={direction}
                className="max-h-[90vh] overflow-y-auto"
            >
                <DialogHeader>
                    <DialogTitle>{t('Translations')}</DialogTitle>
                    <DialogDescription>
                        <bdi dir="ltr">{code}</bdi> · <bdi>{name}</bdi>
                    </DialogDescription>
                </DialogHeader>
                <TranslationEditor
                    locales={locales}
                    translations={translations}
                    endpoint={endpoint}
                    displayNameMaxLength={180}
                    onSuccess={close}
                />
            </DialogContent>
        </Dialog>
    );
}
