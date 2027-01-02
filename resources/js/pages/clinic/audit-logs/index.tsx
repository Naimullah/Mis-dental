import AuditLogTimeline from '@/components/audit-log-timeline';
import type { AuditLogProps } from '@/components/audit-log-timeline';

export default function ClinicAuditLogs({
    clinic,
    branches,
    ...props
}: AuditLogProps & {
    clinic: { id: number; code: string; name: string };
    branches: { id: number; code: string; name: string }[];
}) {
    return (
        <AuditLogTimeline
            {...props}
            branches={branches}
            url={`/clinic/${clinic.id}/audit-logs`}
        />
    );
}
