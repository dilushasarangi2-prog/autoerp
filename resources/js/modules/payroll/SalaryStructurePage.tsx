/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useId } from 'react';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { TabPanel, Tabs, type TabItem } from '@/shared/components/Tabs';
import { usePageTab } from '@/shared/hooks/usePageTab';
import { SalaryAssignmentsTab } from './components/SalaryAssignmentsTab';
import { SalaryComponentsTab } from './components/SalaryComponentsTab';
import { SalaryStructuresTab } from './components/SalaryStructuresTab';
import { StatutoryRulesTab } from './components/StatutoryRulesTab';
import { TaxTablesTab } from './components/TaxTablesTab';
import { WithholdingAssignmentsTab } from './components/WithholdingAssignmentsTab';

const setupSections = [
    { id: 'structures', label: 'Structures', permission: 'payroll.structures.manage', Panel: SalaryStructuresTab },
    { id: 'components', label: 'Components', permission: 'payroll.components.manage', Panel: SalaryComponentsTab },
    { id: 'assignments', label: 'Assignments', permission: 'payroll.assignments.manage', Panel: SalaryAssignmentsTab },
    { id: 'tax', label: 'Tax tables', permission: 'payroll.tax-tables.manage', Panel: TaxTablesTab },
    { id: 'withholding', label: 'Employee withholding', permission: 'payroll.tax-tables.manage', manageOnly: true, Panel: WithholdingAssignmentsTab },
    { id: 'contributions', label: 'Contributions', permission: 'payroll.statutory-rules.manage', Panel: StatutoryRulesTab },
] as const;

type SetupTab = typeof setupSections[number]['id'];

export default function SalaryStructurePage() {
    const auth = useAuth();
    const canView = hasPermission(auth, 'payroll.view');
    const tabsId = useId();
    const sections = setupSections.map((section) => ({ ...section, canManage: hasPermission(auth, section.permission) }))
        .filter((section) => section.canManage || (canView && !('manageOnly' in section)));
    const tabs: TabItem<SetupTab>[] = sections;
    const { active, open } = usePageTab(tabs, tabs[0]?.id ?? 'structures');

    return (
        <div className="space-y-5">
            <ContentHeader title="Payroll setup" description="Manage compensation, withholding, and contributions used in pay runs." />
            {tabs.length > 0 && <>
                <Tabs id={tabsId} ariaLabel="Payroll setup sections" tabs={tabs} active={active} onChange={open} mobileSelector />
                {sections.map(({ id, Panel, canManage }) => <TabPanel key={id} tabsId={tabsId} tabId={id} active={active}>
                    <Panel canManage={canManage} />
                </TabPanel>)}
            </>}
        </div>
    );
}
