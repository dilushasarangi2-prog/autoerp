/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { AgreementKind } from './agreements';

export interface RentalBillingPresentation {
    documentName: string;
    documentNameLower: string;
    documentDateLabel: string;
    createDraftLabel: string;
    createDraftDescription: string;
    noDocumentDueLabel: string;
    reviewDraftText: string;
}

const CUSTOMER_BILLING_PRESENTATION: RentalBillingPresentation = {
    documentName: 'Customer Invoice',
    documentNameLower: 'customer invoice',
    documentDateLabel: 'Invoice date',
    createDraftLabel: 'Create customer invoice draft',
    createDraftDescription: 'Create a customer invoice draft',
    noDocumentDueLabel: 'No customer invoice is due.',
    reviewDraftText: 'Review, approve and post the draft in Invoice.',
};

const OWNER_BILLING_PRESENTATION: RentalBillingPresentation = {
    documentName: 'Owner Payable Voucher',
    documentNameLower: 'owner payable voucher',
    documentDateLabel: 'Owner Payable Voucher date',
    createDraftLabel: 'Create Owner Payable Voucher draft',
    createDraftDescription: 'Create an Owner Payable Voucher draft',
    noDocumentDueLabel: 'No Owner Payable Voucher is due.',
    reviewDraftText: 'Review, approve and post the draft in Invoice as an Owner Payable Voucher.',
};

export function rentalBillingPresentation(kind: AgreementKind): RentalBillingPresentation {
    return kind === AgreementKind.Customer
        ? CUSTOMER_BILLING_PRESENTATION
        : OWNER_BILLING_PRESENTATION;
}

export function formatBillingModeLabel(mode?: string | null): string {
    switch (mode) {
        case 'with_running_chart':
            return 'With Running Charts';
        case 'without_running_chart':
            return 'Agreement Charges Only';
        case 'monthly':
            return 'Monthly';
        default:
            return mode ? mode.replaceAll('_', ' ') : '—';
    }
}

export function trimDecimalTrailingZeros(value: string | number | null | undefined): string {
    const raw = String(value ?? '').trim();
    if (!raw) return '0';
    if (!/^-?\d+(\.\d+)?$/.test(raw)) return raw;
    return raw.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
}

export function formatQuantityWithUnit(quantity: string | number | null | undefined, unit?: string | null): string {
    const formatted = trimDecimalTrailingZeros(quantity);
    return unit ? `${formatted} ${unit}` : formatted;
}

export function computeSafeBillingPeriod(options: {
    startsOn?: string | null;
    endsOn?: string | null;
    initialFrom?: string | null;
    initialUntil?: string | null;
    today: string;
}): { from: string; until: string } {
    const { startsOn, endsOn, initialFrom, initialUntil, today } = options;
    const monthStart = today.slice(0, 7) + '-01';
    let from = initialFrom || startsOn || monthStart;
    // For open-ended agreements that started in an earlier month, default to current month start unless caller specified initialFrom
    if (!initialFrom && !endsOn && startsOn && startsOn < monthStart) {
        from = monthStart;
    }
    let until = initialUntil || endsOn || today;
    if (until < from) {
        until = endsOn && endsOn >= from ? endsOn : from;
    }
    return { from, until };
}
