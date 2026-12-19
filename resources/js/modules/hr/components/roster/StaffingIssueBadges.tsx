/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { StatusBadge } from '@/shared/components/StatusBadge';
import type { RosterStaffingIssue } from '../../hrTypes';

const issueLabels: Record<RosterStaffingIssue, string> = {
    cover_outside_employment: 'Cover shift outside employment',
    cover_unavailable: 'Cover employee unavailable for the shift',
    absent_outside_employment: 'Absent employee outside employment',
    requester_outside_employment: 'Requester’s incoming shift outside employment',
    requester_unavailable: 'Swap requester unavailable for the incoming shift',
    target_outside_employment: 'Peer’s incoming shift outside employment',
    target_unavailable: 'Swap peer unavailable for the incoming shift',
};

export function StaffingIssueBadges({ issues, compact = false }: { issues?: RosterStaffingIssue[]; compact?: boolean }) {
    if (!issues?.length) return null;

    if (compact) {
        const label = issues.includes('cover_outside_employment') || issues.includes('cover_unavailable') ? 'Cover needed'
            : issues.includes('absent_outside_employment') ? 'Review cover' : 'Review swap';
        const details = issues.map((issue) => issueLabels[issue]).join('. ');

        return <div className="mt-1" title={details}>
            <StatusBadge status="warning" label={<>{label}<span className="sr-only">. {details}</span></>} />
        </div>;
    }

    return <div className="mt-1 flex flex-wrap gap-1">
        {issues.map((issue) => <StatusBadge key={issue} status="warning" label={issueLabels[issue]} />)}
    </div>;
}
