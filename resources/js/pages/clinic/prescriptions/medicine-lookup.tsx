import { useEffect, useState } from "react";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { useTrans } from "@/lib/i18n";
import { api, message } from "./api";

type Result = { data: { id: number; code: string; generic_name: string }[]; last_page: number };

export default function MedicineLookup({ path, choose }: { path: string; choose?: (name: string, id: number) => void }) {
    const { t } = useTrans();
    const [query, setQuery] = useState("");
    const [page, setPage] = useState(1);
    const [result, setResult] = useState<Result>();
    const [error, setError] = useState("");

    useEffect(() => {
        setResult(undefined);
        setError("");
        if (!query.trim()) return;
        const controller = new AbortController();
        const { signal } = controller;
        const timer = setTimeout(async () => {
            try {
                const response = await api<Result>(path, "POST", { q: query.trim(), page }, signal);
                if (!signal.aborted) setResult(response);
            } catch (e) {
                if (!signal.aborted) setError(message(e));
            }
        }, 250);
        return () => { clearTimeout(timer); controller.abort(); };
    }, [path, query, page]);

    return <section className="grid min-w-0 gap-2 rounded-lg border p-3 text-sm sm:col-span-2">
        <label>{t("Search active medicines")}
            <Input type="search" dir="auto" autoComplete="off" maxLength={180} value={query} className="mt-1"
                onKeyDown={(e) => { if (e.key === "Enter") e.preventDefault(); }}
                onChange={(e) => { setPage(1); setQuery(e.target.value); }} />
        </label>
        <p className="text-xs text-muted-foreground">{t(choose ? "Optional. You can also enter the medicine name below." :
            "Reference only. Check allergies manually.")}</p>
        {error && <p role="alert">{t(error)}</p>}
        {query.trim() && !result && !error && <p role="status">{t("Loading…")}</p>}
        {result?.data.length === 0 && <p role="status">{t("No medicines found.")}</p>}
        {result?.data.map((row) => <div key={row.id} className="flex flex-wrap items-center justify-between gap-2 border-t pt-2 wrap-anywhere">
            <div><bdi>{row.generic_name}</bdi> · <bdi>{row.code}</bdi></div>
            {choose && <Button type="button" variant="outline" onClick={() => { choose(row.generic_name, row.id); setQuery(""); }}>{t("Use name")}</Button>}
        </div>)}
        {result && result.last_page > 1 && <div className="flex flex-wrap justify-between gap-2">
            <Button type="button" variant="outline" disabled={page === 1} onClick={() => setPage(page - 1)}>{t("Previous")}</Button>
            <Button type="button" variant="outline" disabled={page >= result.last_page} onClick={() => setPage(page + 1)}>{t("Next")}</Button>
        </div>}
    </section>;
}
