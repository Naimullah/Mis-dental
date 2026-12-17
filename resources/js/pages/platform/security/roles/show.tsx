import { Head } from "@inertiajs/react";
import Heading from "@/components/heading";
import { PermissionChecklist } from "@/components/roles/permission-checklist";
import type { CatalogPermission } from "@/components/roles/permission-checklist";
import { useTrans } from "@/lib/i18n";

type RoleDetails = {
    id: number;
    code: string;
    name: string;
    scope: "platform" | "clinic";
    is_system: boolean;
    clinic_id: number | null;
};

export default function RoleShow({
    role,
    permissionEditor,
    permissions,
    platformUsers,
    branchAssignments,
    translations,
    auditHistory,
}: {
    role: RoleDetails;
    permissionEditor: {
        can_edit: boolean;
        blocked_reason: string | null;
        catalog: CatalogPermission[];
    };
    permissions: {
        id: number;
        code: string;
        description: string;
        sensitivity: string;
    }[];
    platformUsers: {
        id: number;
        username: string;
        name: string;
        is_active: boolean;
    }[];
    branchAssignments: {
        user_id: number;
        username: string;
        name: string;
        is_active: boolean;
        clinic_id: number;
        clinic_code: string;
        branch_id: number;
        branch_code: string;
        membership_status: string;
        is_primary: boolean;
    }[];
    translations: {
        locale_code: string;
        display_name: string;
        description: string | null;
    }[];
    auditHistory: {
        action: string;
        occurred_at: string;
        actor_id: number | null;
        result: string;
        scope: string;
        source: string;
        clinic_id: number | null;
    }[];
}) {
    const { t } = useTrans();

    return (
        <section dir="ltr" className="space-y-6 p-4 md:p-6">
            <Head title={role.name} />
            <Heading title={role.name} description={role.code} />
            <dl className="grid gap-3 rounded-md border p-4 md:grid-cols-2">
                <div>
                    <dt className="font-medium">{t("Role ID")}</dt>
                    <dd>{role.id}</dd>
                </div>
                <div>
                    <dt className="font-medium">{t("Role code")}</dt>
                    <dd>
                        <code>{role.code}</code>
                    </dd>
                </div>
                <div>
                    <dt className="font-medium">{t("Scope")}</dt>
                    <dd>
                        {t(role.scope === "platform" ? "Platform" : "Clinic")}
                    </dd>
                </div>
                <div>
                    <dt className="font-medium">{t("Type")}</dt>
                    <dd>{t(role.is_system ? "System" : "Custom")}</dd>
                </div>
            </dl>
            {permissionEditor.can_edit && role.is_system && (
                <p className="rounded-md border border-amber-500/50 p-3 text-sm">
                    {t(
                        "This is a system role shared by every clinic. Changes apply everywhere it is used.",
                    )}
                </p>
            )}
            {permissionEditor.can_edit && (
                <PermissionChecklist
                    key={permissions
                        .map((permission) => permission.code)
                        .join("|")}
                    roleId={role.id}
                    catalog={permissionEditor.catalog}
                    assigned={permissions.map((permission) => permission.code)}
                />
            )}
            {!permissionEditor.can_edit &&
                permissionEditor.blocked_reason !== null && (
                    <p className="rounded-md border p-3 text-sm text-muted-foreground">
                        {permissionEditor.blocked_reason}
                    </p>
                )}
            {!permissionEditor.can_edit && (
                <section className="rounded-md border p-4">
                    <h2 className="font-medium">
                        {t("Permissions")} ({permissions.length})
                    </h2>
                    {permissions.length === 0 ? (
                        <p className="mt-2 text-sm text-muted-foreground">
                            {t("No permissions assigned.")}
                        </p>
                    ) : (
                        <ul className="mt-2 space-y-2">
                            {permissions.map((permission) => (
                                <li key={permission.id}>
                                    <code>{permission.code}</code> —{" "}
                                    {permission.description}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}
            {role.scope === "platform" && (
                <section className="rounded-md border p-4">
                    <h2 className="font-medium">
                        {t("Assigned users")} ({platformUsers.length})
                    </h2>
                    {platformUsers.length === 0 ? (
                        <p className="mt-2 text-sm text-muted-foreground">
                            {t("No assigned users.")}
                        </p>
                    ) : (
                        <ul className="mt-2 space-y-1">
                            {platformUsers.map((user) => (
                                <li key={user.id}>
                                    {user.name} (@{user.username}) —{" "}
                                    {t(user.is_active ? "Active" : "Inactive")}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}
            {role.scope === "clinic" && (
                <section className="rounded-md border p-4">
                    <h2 className="font-medium">
                        {t("Branch assignments")} ({branchAssignments.length})
                    </h2>
                    {branchAssignments.length === 0 ? (
                        <p className="mt-2 text-sm text-muted-foreground">
                            {t("No branch assignments.")}
                        </p>
                    ) : (
                        <ul className="mt-2 space-y-1">
                            {branchAssignments.map((assignment) => (
                                <li
                                    key={`${assignment.user_id}-${assignment.clinic_id}-${assignment.branch_id}`}
                                >
                                    {assignment.name} — {assignment.clinic_code}
                                    /{assignment.branch_code} —{" "}
                                    {assignment.membership_status}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}
            <section className="rounded-md border p-4">
                <h2 className="font-medium">{t("Translations")}</h2>
                {translations.length === 0 ? (
                    <p className="mt-2 text-sm text-muted-foreground">
                        {t("No translations.")}
                    </p>
                ) : (
                    <ul className="mt-2 space-y-1">
                        {translations.map((translation) => (
                            <li key={translation.locale_code}>
                                <bdi dir="ltr">{translation.locale_code}</bdi>:{" "}
                                {translation.display_name}
                            </li>
                        ))}
                    </ul>
                )}
            </section>
            <section className="rounded-md border p-4">
                <h2 className="font-medium">{t("Audit history")}</h2>
                {auditHistory.length === 0 ? (
                    <p className="mt-2 text-sm text-muted-foreground">
                        {t("No audit history.")}
                    </p>
                ) : (
                    <ul className="mt-2 space-y-1">
                        {auditHistory.map((item) => (
                            <li key={`${item.action}-${item.occurred_at}`}>
                                <code>{item.action}</code> — {item.result} —{" "}
                                {item.occurred_at}
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </section>
    );
}
