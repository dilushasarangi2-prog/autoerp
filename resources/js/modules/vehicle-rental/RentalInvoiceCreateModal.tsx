/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { AgreementKind } from './agreements';
import { BillingCycleWizardModal } from './BillingCycleWizardModal';

interface Props {
    open: boolean;
    onClose: () => void;
    initialMode?: 'cycle' | 'base';
    initialAgreementId?: number;
    initialPeriodFrom?: string;
    initialPeriodUntil?: string;
    onInvoiceCreated?: () => void;
}

export function RentalInvoiceCreateModal({
    open,
    onClose,
    initialMode = 'cycle',
    initialAgreementId,
    initialPeriodFrom,
    initialPeriodUntil,
    onInvoiceCreated,
}: Props) {
    return (
        <BillingCycleWizardModal
            open={open}
            onClose={onClose}
            kind={AgreementKind.Customer}
            initialAgreementId={initialAgreementId}
            initialPeriodFrom={initialPeriodFrom}
            initialPeriodUntil={initialPeriodUntil}
            initialMode={initialMode}
            allowModeToggle
            startWithCompleteInvoice
            onInvoiceCreated={onInvoiceCreated}
        />
    );
}
