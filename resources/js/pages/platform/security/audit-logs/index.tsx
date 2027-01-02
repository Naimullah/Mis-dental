import AuditLogTimeline from '@/components/audit-log-timeline';
import type { AuditLogProps } from '@/components/audit-log-timeline';

export default function AuditLogs(props: AuditLogProps) {
    return <AuditLogTimeline {...props} url="/platform/security/audit-logs" />;
}
