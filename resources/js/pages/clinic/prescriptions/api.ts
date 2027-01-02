export class PrescriptionValidation extends Error {
    constructor(public readonly fields: Record<string, string[]>) {
        super(Object.values(fields).flat().join(" ") || "Check the prescription fields.");
    }
}

export async function api<T>(
    url: string,
    method = "GET",
    data?: object,
    signal?: AbortSignal,
): Promise<T> {
    const token = document.cookie
        .split("; ")
        .find((v) => v.startsWith("XSRF-TOKEN="))
        ?.slice(11);
    const response = await fetch(url, {
        method,
        signal,
        cache: "no-store",
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-XSRF-TOKEN": decodeURIComponent(token ?? ""),
        },
        ...(method !== "GET" && data ? { body: JSON.stringify(data) } : {}),
    });
    if (!response.ok) {
        if ([401, 403, 404, 419].includes(response.status)) throw new Error("Access denied");
        if (response.status === 422) {
            const body = await response.json();
            throw new PrescriptionValidation(body.errors ?? {});
        }
        throw new Error("Could not complete the prescription request.");
    }
    return response.json();
}

export function message(error: unknown) {
    return error instanceof Error && !(error instanceof TypeError) ? error.message : "Could not complete the prescription request.";
}
