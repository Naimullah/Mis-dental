import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export type Room = {
    id: number;
    code: string;
    name: string;
    room_type: string;
    is_active: boolean;
    deleted_at: string | null;
};

type Props = {
    branch: { id: number; name: string };
    rooms: Paginated<Room>;
    filters: {
        q?: string;
        status?: string;
        room_type?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    roomTypes: string[];
    base: string;
    canTranslate?: boolean;
    abilities: Record<"create" | "update" | "archive" | "restore", boolean>;
};

type Editor = { mode: "create" } | { mode: "edit"; room: Room };

/**
 * Rooms of one branch. The code is set at creation and then read-only. A room must be inactive before it can be
 * archived; restoring returns it inactive. Names are shown exactly as entered (dir="auto").
 */
export default function ClinicRooms({
    branch,
    rooms,
    filters,
    roomTypes,
    base,
    abilities,
    canTranslate,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const form = useForm({
        code: "",
        name: "",
        room_type: roomTypes[0] ?? "",
        is_active: true,
    });
    const select = "rounded border bg-background p-2";

    const typeLabel = (type: string) => t(type);
    const archived = filters.status === "archived";

    function visit(query: Record<string, string | number | undefined>) {
        router.get(base, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    }

    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const values = Object.fromEntries(
            new FormData(event.currentTarget).entries(),
        ) as Record<string, string>;
        visit(
            Object.fromEntries(
                Object.entries(values).filter(([, value]) => value !== ""),
            ),
        );
    }

    function open(next: Editor) {
        form.clearErrors();
        setError("");
        if (next.mode === "edit") {
            form.setData({
                code: next.room.code,
                name: next.room.name,
                room_type: next.room.room_type,
                is_active: next.room.is_active,
            });
        } else {
            form.setData({
                code: "",
                name: "",
                room_type: roomTypes[0] ?? "",
                is_active: true,
            });
        }
        setEditor(next);
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => setEditor(null),
        };
        if (editor?.mode === "edit") {
            // The code is fixed after creation, so it is never sent on update.
            form.transform(({ name, room_type, is_active }) => ({
                name,
                room_type,
                is_active,
            }));
            form.put(`${base}/${editor.room.id}`, options);
        } else {
            form.post(base, options);
        }
    }

    function act(room: Room, action: "archive" | "restore") {
        setError("");
        router.patch(
            `${base}/${room.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onError: (errors) => setError(Object.values(errors).join(" ")),
                onFinish: () => setLoading(false),
            },
        );
    }

    const formErrors = form.errors as Record<string, string | undefined>;

    return (
        <main
            className="space-y-5 p-4 md:p-6"
            dir={direction}
            aria-busy={loading}
        >
            <Head title={t("Rooms")} />
            <div className="flex flex-wrap items-start justify-between gap-2">
                <Heading title={t("Rooms")} description={branch.name} />
                {abilities.create && editor === null && (
                    <Button onClick={() => open({ mode: "create" })}>
                        {t("Add room")}
                    </Button>
                )}
            </div>

            {editor !== null && (
                <form
                    onSubmit={save}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                >
                    <label className="grid gap-1">
                        {t("Code")}
                        <Input
                            dir="ltr"
                            maxLength={40}
                            readOnly={editor.mode === "edit"}
                            value={form.data.code}
                            onChange={(event) =>
                                form.setData("code", event.target.value)
                            }
                        />
                        {editor.mode === "edit" && (
                            <span className="text-sm text-muted-foreground">
                                {t("The room code cannot be changed.")}
                            </span>
                        )}
                        <InputError message={form.errors.code} />
                    </label>
                    <label className="grid gap-1">
                        {t("Room name")}
                        <Input
                            dir="auto"
                            maxLength={180}
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData("name", event.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </label>
                    <label className="grid gap-1">
                        {t("Room type")}
                        <select
                            className={select}
                            value={form.data.room_type}
                            onChange={(event) =>
                                form.setData("room_type", event.target.value)
                            }
                        >
                            {roomTypes.map((type) => (
                                <option key={type} value={type}>
                                    {typeLabel(type)}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.room_type} />
                    </label>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_active}
                            onChange={(event) =>
                                form.setData("is_active", event.target.checked)
                            }
                        />
                        {t("Active")}
                    </label>
                    <InputError
                        message={
                            formErrors.request ??
                            formErrors.room ??
                            formErrors.branch ??
                            formErrors.is_active
                        }
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {editor.mode === "edit" ? t("Update") : t("Save")}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setEditor(null)}
                        >
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}

            <form className="flex flex-wrap items-end gap-3" onSubmit={search}>
                <label className="grid gap-1">
                    {t("Search")}
                    <Input
                        name="q"
                        dir="auto"
                        maxLength={180}
                        defaultValue={filters.q ?? ""}
                        placeholder={t("Search by code or name")}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select
                        className={select}
                        name="status"
                        defaultValue={filters.status ?? "all"}
                    >
                        <option value="all">{t("All unarchived")}</option>
                        <option value="active">{t("Active")}</option>
                        <option value="inactive">{t("Inactive")}</option>
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Room type")}
                    <select
                        className={select}
                        name="room_type"
                        defaultValue={filters.room_type ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {roomTypes.map((type) => (
                            <option key={type} value={type}>
                                {typeLabel(type)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select
                        className={select}
                        name="sort"
                        defaultValue={filters.sort ?? "code"}
                    >
                        <option value="code">{t("Code")}</option>
                        <option value="name">{t("Room name")}</option>
                        <option value="room_type">{t("Room type")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Order")}
                    <select
                        className={select}
                        name="dir"
                        defaultValue={filters.dir ?? "asc"}
                    >
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Rows per page")}
                    <select
                        className={select}
                        name="per_page"
                        defaultValue={rooms.per_page}
                    >
                        {[10, 25, 50, 100].map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                </label>
                <Button type="submit" disabled={loading}>
                    {t("Search")}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    disabled={loading}
                    onClick={() => visit({})}
                >
                    {t("Reset")}
                </Button>
            </form>

            {loading && <p role="status">{t("Loading...")}</p>}
            <InputError message={error} />

            {!loading && rooms.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">
                    {t("No rooms found.")}
                </p>
            ) : (
                <ul className="divide-y rounded-xl border" aria-live="polite">
                    {rooms.data.map((room) => (
                        <li
                            key={room.id}
                            className="flex flex-wrap items-center justify-between gap-3 p-4"
                        >
                            <span className="space-y-1">
                                <b className="block" dir="auto">
                                    <bdi>{room.name}</bdi>
                                </b>
                                <span className="block text-sm text-muted-foreground">
                                    <bdi dir="ltr">{room.code}</bdi> ·{" "}
                                    {typeLabel(room.room_type)} ·{" "}
                                    {room.deleted_at
                                        ? t("Archived")
                                        : room.is_active
                                          ? t("Active")
                                          : t("Inactive")}
                                </span>
                            </span>
                            <span className="flex flex-wrap gap-2">
                                {!room.deleted_at && abilities.update && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            open({ mode: "edit", room })
                                        }
                                    >
                                        {t("Edit")}
                                    </Button>
                                )}
                                {!room.deleted_at && canTranslate && (
                                    <Button size="sm" variant="outline" onClick={() => router.get(base + "/" + room.id + "/edit")}>
                                        {t("Translations")}
                                    </Button>
                                )}
                                {!room.deleted_at &&
                                    abilities.archive &&
                                    !room.is_active && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => {
                                                if (
                                                    window.confirm(
                                                        t(
                                                            "Archive this room? It can be restored later as inactive.",
                                                        ),
                                                    )
                                                ) {
                                                    act(room, "archive");
                                                }
                                            }}
                                        >
                                            {t("Archive")}
                                        </Button>
                                    )}
                                {room.deleted_at && abilities.restore && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => act(room, "restore")}
                                    >
                                        {t("Restore")}
                                    </Button>
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {archived && rooms.data.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    {t("Restoring a room returns it inactive.")}
                </p>
            )}

            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <Button
                    variant="outline"
                    disabled={loading || rooms.current_page <= 1}
                    onClick={() =>
                        visit({ ...filters, page: rooms.current_page - 1 })
                    }
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: rooms.current_page,
                        pages: rooms.last_page,
                    })}
                </span>
                <Button
                    variant="outline"
                    disabled={loading || rooms.current_page >= rooms.last_page}
                    onClick={() =>
                        visit({ ...filters, page: rooms.current_page + 1 })
                    }
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
