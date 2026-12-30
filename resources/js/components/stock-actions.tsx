import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

export type MovementAccess = { view: boolean; post: boolean; reverse: boolean };

type Props = {
    action: "post" | "reverse";
    busy: boolean;
    enabled: boolean;
    submit: (reason: string) => void;
};

export default function StockActions({ action, busy, enabled, submit }: Props) {
    const { t } = useTrans();
    const [confirming, setConfirming] = useState(false);
    const reverse = action === "reverse";
    if (!confirming || !enabled) {
        return <Button size="sm" disabled={busy || !enabled} aria-describedby="stock-help"
            onClick={() => setConfirming(true)}>{reverse ? t("Reverse") : t("Post")}</Button>;
    }
    return (
        <form className="min-w-0 max-w-xs space-y-3 rounded-lg border p-3 text-sm" onSubmit={(event) => {
            event.preventDefault();
            submit(String(new FormData(event.currentTarget).get("reason") ?? ""));
            setConfirming(false);
        }}>
            <p>{reverse ? t("Reverse this stock movement?") : t("Post this movement? Posted lines cannot be edited.")}</p>
            {reverse && <label className="block">{t("Reversal reason")}
                <Input name="reason" maxLength={250} required dir="auto" />
            </label>}
            <div className="flex flex-wrap gap-2">
                <Button type="submit" size="sm" disabled={busy}>{reverse ? t("Confirm reversal") : t("Confirm posting")}</Button>
                <Button type="button" variant="outline" size="sm" onClick={() => setConfirming(false)}>{t("Cancel")}</Button>
            </div>
        </form>
    );
}
