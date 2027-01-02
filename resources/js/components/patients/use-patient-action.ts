import { router } from "@inertiajs/react";
import { useState, type FormEvent } from "react";

export function usePatientAction() {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [saved, setSaved] = useState("");
    function submit(
        event: FormEvent<HTMLFormElement>,
        url: string,
        method: "post" | "patch" = "post",
    ) {
        event.preventDefault();
        const form = event.currentTarget;
        const data = Object.fromEntries(new FormData(form)) as Record<string, string>;
        form.querySelectorAll<HTMLInputElement>("input[type=password]").forEach((input) => {
            input.value = "";
        });
        setError("");
        setSaved("");
        setBusy(true);
        router[method](url, data, {
            preserveScroll: true,
            onError: (errors) => setError(Object.values(errors).join(" ")),
            onFinish: () => setBusy(false),
            onSuccess: () => {
                form.reset();
                setSaved(url);
            },
        });
    }
    return { busy, error, saved, submit };
}
