/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import type { PaginationMeta } from '@/shared/types/pagination';

export type ApitAnnualSchedule = 'schedule_01' | 'schedule_03_candidate' | 'review';

export type ApitAnnualCheck = 'employment_classification' | 'pay_sheet_serial' | 'tax_identity' | 'employee_tin'
    | 'payment_evidence' | 'external_payroll' | 'zero_tax_review' | 'duplicate_serial' | 'duplicate_identity' | 'duplicate_tin'
    | 'filing_particulars' | 'filing_branch_conflict' | 'filing_service_dates' | 'filing_serial_format'
    | 'filing_amounts' | 'filing_address' | 'filing_threshold' | 'filing_threshold_basis' | 'external_payroll_overlap';

type ApitAnnualTax = Record<'primary' | 'secondary' | 'unclassified', string>;

export interface ApitAnnualEmployer {
    id: number;
    row_version: number;
    assessment_start: string;
    legal_name: string;
    tin_ending: string;
    evidence_reference: string;
    certificate_evidence: { address: string; authority_reference: string } | null;
    withdrawal_reason: string | null;
    reviewed_at: string;
    reviewer: { first_name: string; last_name: string } | null;
}

export interface ApitAnnualEmployee {
    workspace_register_employee_id?: number;
    employee_number: string;
    employee_name: string;
    payment_count: number;
    external_payment_count?: number;
    workspaces: string[];
    schedule: ApitAnnualSchedule;
    checks: ApitAnnualCheck[];
    amounts: Record<'taxable_cash' | 'taxable_non_cash' | 'excluded_benefits' | 'gross_taxable_remuneration' | 'tax_on_tax', string> | null;
    tax: ApitAnnualTax | null;
    schedule_03_context?: {
        classification: ApitEmploymentClassification;
        basis: ApitSchedule03Review['basis'];
        employer_gross: string;
        employer_peak: string;
        payout_through: string;
    };
}

export interface ApitAnnualReviewData {
    employer_name: string;
    employer_tin_ending: string;
    assessment_start: string;
    assessment_end: string;
    worksheets_supported: boolean;
    coverage: {
        confirmed_payroll_outside_access: boolean;
        unverified_payroll_outside_access: boolean;
        unverified_visible_payments: number;
        external_register_outside_access?: boolean;
    };
    totals: ApitAnnualTax & { gross_taxable_remuneration: string };
    schedule_counts: Record<ApitAnnualSchedule, number>;
    unreconciled_employees: number;
    employees: PaginationMeta & { data: ApitAnnualEmployee[] };
}

export interface ApitStatementAnnualRow {
    employee_count: number | null;
    gross: string;
    tax_deducted: string;
}

export interface ApitRegularStatementMonthlyRow {
    excluded: string;
    gross: string;
    tax_deducted: string;
    recorded_remittance: string;
}

type ApitTerminalStatementMonth = Omit<ApitRegularStatementMonthlyRow, 'excluded'>;

export interface ApitPaymentReview {
    row_version: number;
    regular_paid: string | null;
    terminal_paid: string | null;
    regular_matched: string | null;
    terminal_matched: string | null;
    reference: string | null;
    difference_reason: string | null;
    withdrawal_reason: string | null;
    reviewed_at: string;
    reviewer: { first_name: string | null; last_name: string | null } | null;
}

export interface ApitPaymentComparison {
    status: 'missing' | 'outside_access' | 'verified' | 'stale' | 'withdrawn';
    row_version: number | null;
    regular_matched: string | null;
    terminal_matched: string | null;
    regular_verified: string | null;
    terminal_verified: string | null;
    review: ApitPaymentReview | null;
    can_record: boolean;
}

export interface ApitStatementData {
    annual: Record<'A' | 'B' | 'C' | 'D', ApitStatementAnnualRow> & Partial<Record<'E' | 'F', ApitStatementAnnualRow>>;
    primary_bands: (ApitStatementAnnualRow & { upper_limit: string | null })[] | null;
    months: (ApitRegularStatementMonthlyRow & { month: string })[];
    monthly_total: ApitRegularStatementMonthlyRow;
    unresolved_employees: number;
    mixed_employment_employees: number;
    payroll_coverage_issue: boolean;
    remittance_coverage_issue: boolean;
    worksheets_supported: boolean;
    payment_reviews: Record<string, ApitPaymentComparison> | null;
    verified_payments_total: { regular: string; terminal: string } | null;
    terminal: {
        annual: ApitStatementAnnualRow;
        months: (ApitTerminalStatementMonth & { month: string })[];
        monthly_total: ApitTerminalStatementMonth;
        award_coverage_issue: boolean;
        remittance_coverage_issue: boolean;
        unresolved_awards: number;
        awards_without_one_cash_month: number;
    } | null;
}

export interface ApitCertificateAmounts {
    taxable_cash: string;
    taxable_non_cash: string;
    tax_on_tax: string;
    excluded_benefits: string;
    gross_taxable_remuneration: string;
    employee_withholding: string;
    arrears_credit: string;
    remitted: string;
    unmatched: string;
}

export const APIT_CERTIFICATE_AMOUNT_LABELS: Record<keyof ApitCertificateAmounts, string> = {
    taxable_cash: 'Taxable cash benefits',
    taxable_non_cash: 'Taxable non-cash benefits',
    tax_on_tax: 'APIT paid by employer',
    gross_taxable_remuneration: 'Gross taxable remuneration',
    excluded_benefits: 'Excluded benefits',
    employee_withholding: 'APIT deducted from employee',
    arrears_credit: 'Salary arrears credit',
    remitted: 'Matched IRD remittances',
    unmatched: 'APIT still to match',
};

export enum ApitEmploymentClassification {
    Primary = 'primary',
    Secondary = 'secondary',
}

export const APIT_EMPLOYMENT_LABELS: Record<ApitEmploymentClassification, string> = {
    [ApitEmploymentClassification.Primary]: 'Primary',
    [ApitEmploymentClassification.Secondary]: 'Secondary',
};

export interface ApitEmploymentPeriod {
    from: string;
    through: string;
    classification: ApitEmploymentClassification;
    evidence_reference: string;
}

export interface ApitSchedule03Review {
    basis: 'annual' | 'combined_monthly';
    employer_gross: string;
    employer_peak?: string;
    payout_through: string;
    reviewed_gross: string;
    evidence_reference: string;
}

export interface ApitAnnualFilingParticulars {
    name_with_initials: string;
    designation: string;
    employment_from: string;
    employment_through: string;
    below_threshold_confirmed: boolean;
    threshold_review?: ApitSchedule03Review | null;
    evidence_reference: string;
}

export interface ApitExternalOpeningPayment {
    payout_date: string;
    taxable_cash: string;
    taxable_non_cash: string;
    tax_on_tax: string;
    excluded_benefits: string;
    employee_withholding: string;
}

export interface ApitExternalOpeningPayroll {
    evidence_reference: string;
    payments: ApitExternalOpeningPayment[];
}

export interface ApitCertificateEvidenceRevision {
    row_version: number;
    reviewed_at: string;
    reviewer: { first_name: string; last_name: string } | null;
    employer_tin_ending?: string | null;
    pay_sheet_serial: string | null;
    periods: ApitEmploymentPeriod[];
    filing?: (ApitAnnualFilingParticulars & { has_address: boolean }) | null;
    opening_review?: { prior_employer_tin_ending: string | null; external_payment_count?: number; evidence_reference: string } | null;
    external_register?: { evidence_reference: string; payment_count: number } | null;
    external_register_removal_reason?: string | null;
    withdrawal_reason: string | null;
}

export enum ApitEmployerEvidenceSource {
    Posting = 'posting',
    Reviewed = 'reviewed',
}

export interface ApitEmployerEvidenceRevision {
    row_version: number;
    source: ApitEmployerEvidenceSource;
    payout_date: string;
    observed_on: string;
    legal_name: string;
    tin_ending: string;
    address: string;
    evidence_reference: string | null;
    recorded_at: string;
    recorder: { first_name: string; last_name: string } | null;
}

export interface ApitEmployerEvidenceInput {
    expected_version: number;
    legal_name: string;
    tin: string;
    address: string;
    evidence_reference: string;
    reviewed: boolean;
}

export enum ApitEmployerScope {
    Confirmed = 'confirmed',
    Different = 'different',
    Unverified = 'unverified',
}

export interface ApitCertificateReviewData {
    payslip_id: number;
    payslip_number: string;
    payout_date: string;
    assessment_start: string;
    assessment_end: string;
    reviewed_through: string;
    employee: Pick<EmployeeIdentity, 'display_name' | 'employee_number'>;
    employer_name: string | null;
    employer_tin_ending: string | null;
    employer_token: string | null;
    employer_evidence: ApitEmployerEvidenceRevision | null;
    employer_confirmed: boolean;
    includes_other_workspaces: boolean;
    employee_tin_ending: string | null;
    employee_tin_not_required_year: number | null;
    employee_identity_type: 'nic' | 'passport' | null;
    employee_identity_version: number | null;
    employment_classification: ApitEmploymentClassification | null;
    employment_evidence: ApitCertificateEvidenceRevision | null;
    employment_evidence_employer_changed: boolean;
    recorded_service_from: string | null;
    recorded_service_through: string | null;
    requires_external_payroll?: boolean;
    opening_balance?: {
        through: string; taxable_pay: string; withheld: string; prior_employer_reviewed: boolean;
        external_payroll_reviewed?: boolean; external_payroll?: ApitExternalOpeningPayroll | null;
    } | null;
    external_register?: ApitExternalOpeningPayroll | null;
    external_register_current?: boolean;
    totals: ApitCertificateAmounts | null;
    review: string[];
    payslips: PaginationMeta & { data: {
        payslip_id: number | null;
        payslip_number: string;
        payout_date: string;
        other_workspace: boolean;
        employer_scope: ApitEmployerScope;
        included_in_totals: boolean;
        employment_classification: ApitEmploymentClassification | null;
        opening_needs_review?: boolean;
        amounts: ApitCertificateAmounts | null;
    }[] };
}

export type ApitEmploymentEvidenceContext = Pick<ApitCertificateReviewData,
    'assessment_start' | 'assessment_end' | 'reviewed_through' | 'employer_token' | 'employer_confirmed' | 'employee_identity_version'
    | 'employment_classification' | 'employment_evidence' | 'employment_evidence_employer_changed' | 'opening_balance'
    | 'external_register' | 'external_register_current'>;

export interface ApitCertificateIssueDetails {
    service_from: string;
    service_through: string;
    cessation_date: string | null;
    cessation_reference: string | null;
    signed_on: string;
    form_reference: string;
    passport_instruction_reference: string | null;
}

export type ApitExternalPayrollAmounts = Omit<ApitCertificateAmounts, 'gross_taxable_remuneration' | 'unmatched'>;

export interface ApitExternalPayrollEvidence {
    employer_tin: string;
    employment_classification: ApitEmploymentClassification | '';
    pay_sheet_serial: string;
    reference: string;
    payout_from: string;
    payout_through: string;
    remittance_reference: string | null;
    reviewed: boolean;
    amounts: ApitExternalPayrollAmounts;
}

export interface ApitHistoricalCertificateDraft {
    employer: { legal_name: string; tin_ending: string; address: string };
    employment_classification: ApitEmploymentClassification;
    pay_sheet_serial: string;
    payout_from: string;
    payout_through: string;
    service_from: string | null;
    service_through: string | null;
    amounts: Omit<ApitExternalPayrollAmounts, 'remitted' | 'arrears_credit'>;
}

export interface ApitHistoricalReconciliation {
    remitted: string;
    remittance_reference: string | null;
    arrears_credit: string;
    arrears_credit_reference: string | null;
    register_checked: boolean;
}

export interface ApitCertificateWorksheet {
    worksheet: ApitCertificateIssueDetails & {
        assessment_start: string;
        assessment_end: string;
        employee: { legal_name: string; tin: string | null; tin_not_required_year?: number; identity_type: 'nic' | 'passport'; identity_number: string };
        employer: { legal_name: string; tin: string; address: string };
        employment_classification: ApitEmploymentClassification;
        pay_sheet_serial: string;
        amounts: ApitCertificateAmounts;
        due_on: string;
        external_reference?: string;
    };
    fingerprint: string;
    replaces_number: string | null;
}

export enum ApitCertificateDeliveryMethod {
    HandDelivery = 'hand_delivery',
    Post = 'post',
    SecureDigital = 'secure_digital',
}

export const APIT_DELIVERY_LABELS: Record<ApitCertificateDeliveryMethod, string> = {
    [ApitCertificateDeliveryMethod.HandDelivery]: 'Hand delivery',
    [ApitCertificateDeliveryMethod.Post]: 'Post',
    [ApitCertificateDeliveryMethod.SecureDigital]: 'Secure digital delivery',
};

export interface IssuedApitCertificate {
    id: number;
    row_version: number;
    certificate_number: string;
    employee_name: string;
    employer_name: string;
    assessment_start: string;
    assessment_end: string;
    signed_on: string;
    due_on: string;
    delivered_on: string | null;
    delivery_method: ApitCertificateDeliveryMethod | null;
    delivery_reference: string | null;
    superseded: boolean;
    external_source?: Pick<ApitExternalPayrollEvidence, 'reference' | 'payout_from' | 'payout_through' | 'remittance_reference'> | null;
    portal_recipient?: { id: number; email: string; published: boolean; acknowledged_on: string | null } | null;
}

export interface MyTaxCertificate {
    id: number;
    row_version: number;
    certificate_number: string;
    employer_name: string;
    assessment_start: string;
    assessment_end: string;
    signed_on: string;
    acknowledged_on: string | null;
    superseded: boolean;
}

export type SalaryComponentType = 'earning' | 'non_cash_benefit' | 'deduction' | 'statutory' | 'employer_contribution';
export type CalculationType = 'fixed' | 'percentage' | 'hourly_rate' | 'formula';
export type PayrollCycleType = 'monthly' | 'bi_weekly' | 'weekly';
export const PAYROLL_CYCLE_LABELS: Record<PayrollCycleType, string> = {
    monthly: 'Monthly',
    bi_weekly: 'Biweekly',
    weekly: 'Weekly',
};
export const PAYROLL_CYCLE_OPTIONS = Object.entries(PAYROLL_CYCLE_LABELS).map(([value, label]) => ({ value, label }));
export type PayRunType = 'standard' | 'supplementary' | 'correction' | 'bonus';
export type PayRunStatus = 'draft' | 'calculated' | 'verified' | 'approved' | 'paid' | 'reversed' | 'cancelled';
export type PayslipStatus = 'draft' | 'approved' | 'paid' | 'reversed';
export type PayslipItemType = 'earning' | 'allowance' | 'non_cash_benefit' | 'overtime' | 'deduction' | 'employee_statutory' | 'employer_statutory' | 'tax' | 'adjustment' | 'excluded_reimbursement';
export type AdjustmentType = 'addition' | 'deduction' | 'retro_pay' | 'reimbursement' | 'employer_expense_reimbursement' | 'eligible_medical_reimbursement' | 'correction' | 'bonus';

export const ADJUSTMENT_TYPE_LABELS: Record<AdjustmentType, string> = {
    addition: 'Addition',
    deduction: 'Deduction',
    reimbursement: 'Taxable reimbursement',
    employer_expense_reimbursement: 'Employer expense reimbursement',
    eligible_medical_reimbursement: 'Eligible medical reimbursement',
    correction: 'Deduction correction',
    retro_pay: 'Retroactive pay',
    bonus: 'Bonus',
};

export const isExcludedReimbursement = (type: AdjustmentType) =>
    type === 'employer_expense_reimbursement' || type === 'eligible_medical_reimbursement';
export type OffCyclePayRunType = Extract<PayRunType, 'supplementary' | 'bonus'>;

export interface LumpSumProjection {
    tax_table_id: number;
    projected_regular_pay: string;
    projected_regular_tax: string;
    projected_lump_sum_pay: string;
    arrears_credit?: SalaryArrearsCreditInput;
}

export interface SalaryArrearsPeriodInput {
    start_date: string;
    end_date: string;
    arrears: string;
    taxable_pay: string;
    tax_withheld: string;
    recomputed_tax: string;
}

export interface SalaryArrearsCreditInput {
    worksheet_reference: string;
    prior_periods: SalaryArrearsPeriodInput[];
}

export type OffCyclePayRunInput = {
    pay_period_id: number;
    pay_run_type: OffCyclePayRunType;
    adjustments: { id: number; expected_version: number }[];
    employee_contribution: string;
    employer_contribution: string;
    assessment_reference: string;
} & ({ withholding_tax: string; lump_sum?: never } | { withholding_tax?: never; lump_sum: LumpSumProjection });
export type AdjustmentStatus = 'pending' | 'applied' | 'cancelled';

export interface SalaryComponent {
    id: number;
    row_version: number;
    tenant_id: number;
    organization_unit_id: number | null;
    code: string;
    name: string;
    type: SalaryComponentType;
    calculation_type: CalculationType;
    is_taxable: boolean;
    is_statutory_base: boolean;
    is_active: boolean;
    gl_account_name: string | null;
    description: string | null;
    structure_items_exists?: boolean;
    percentage_basis_items_exists?: boolean;
    created_at?: string;
    updated_at?: string;
}

export interface SalaryStructureItem {
    id?: number;
    salary_structure_id?: number;
    salary_component_id: number;
    component?: SalaryComponent;
    calculation_type: CalculationType;
    amount_or_rate: string | number;
    percentage_basis_component_id?: number | null;
    formula_expression?: string | null;
    sort_order: number;
}

export interface SalaryStructure {
    id: number;
    row_version: number;
    tenant_id: number;
    organization_unit_id: number | null;
    code: string;
    name: string;
    cycle_type: PayrollCycleType;
    currency_id: number | null;
    currency?: { id: number; code: string } | null;
    currency_compatible?: boolean;
    is_active: boolean;
    description: string | null;
    items?: SalaryStructureItem[];
    assignments_exists?: boolean;
    pay_runs_exists?: boolean;
    payslips_exists?: boolean;
    created_at?: string;
    updated_at?: string;
}

export interface EmployeeSalaryAssignment {
    id: number;
    row_version: number;
    tenant_id: number;
    organization_unit_id: number | null;
    employee_id: number;
    employee?: {
        id: number;
        employee_number: string;
        display_name: string;
        department?: { name: string };
        designation?: { name: string };
    };
    salary_structure_id: number;
    structure?: SalaryStructure;
    base_salary: string | number;
    hourly_rate: string | number;
    payment_method: string;
    bank_name: string | null;
    bank_account_number: string | null;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
    created_at?: string;
}

export interface TaxBracket {
    id?: number;
    bracket_order: number;
    threshold_from: string | number;
    threshold_to: string | number | null;
    rate_percentage: string | number;
    fixed_deduction?: string | number | null;
}

export type PayrollTaxCalculationMethod = 'marginal' | 'whole_income';
export type PayrollWithholdingBasis = 'pay_run' | 'calendar_month' | 'assessment_year' | 'employer_calendar_month' | 'employer_lump_sum';
export type PayrollTaxablePayBasis = 'after_employee_contributions' | 'before_employee_contributions';

export interface TaxTable {
    id: number;
    row_version: number;
    tenant_id: number;
    code: string;
    name: string;
    effective_year: number;
    effective_from?: string;
    employee_only?: boolean;
    calculation_method?: PayrollTaxCalculationMethod;
    withholding_basis?: PayrollWithholdingBasis;
    taxable_pay_basis?: PayrollTaxablePayBasis;
    standard_personal_relief: string | number;
    is_active: boolean;
    brackets?: TaxBracket[];
}

export interface EmployeeWithholdingAssignment {
    id: number;
    row_version: number;
    employee_id: number;
    employee?: EmployeeIdentity | null;
    tax_table_id: number;
    tax_table?: Pick<TaxTable, 'id' | 'name' | 'code' | 'is_active' | 'withholding_basis' | 'effective_from'> | null;
    effective_from: string;
    effective_through: string | null;
    assessment_reference: string;
    opening?: PayrollWithholdingOpening | null;
}

export interface PayrollWithholdingOpening {
    covered_through: string;
    taxable_pay: string;
    withheld: string;
    reference: string;
}

export interface StatutoryRule {
    id: number;
    row_version: number;
    tenant_id: number;
    code: string;
    name: string;
    employee_rate_percentage: string | number;
    employer_rate_percentage: string | number;
    applies_to_component_types: string;
    is_active: boolean;
}

export interface PayPeriod {
    id: number;
    row_version: number;
    tenant_id: number;
    organization_unit_id: number | null;
    name: string;
    cycle_type: PayrollCycleType;
    period_start: string;
    period_end: string;
    payout_date: string;
    total_working_days: number;
    is_closed: boolean;
    workspace_is_closed?: boolean;
}

export function isPayPeriodClosed(period: PayPeriod | null | undefined): boolean {
    return Boolean(period?.is_closed || period?.workspace_is_closed);
}

export interface PayPeriodEvent {
    id: number;
    is_closed: boolean;
    reason: string;
    occurred_at: string;
    actor?: { first_name: string; last_name: string } | null;
}

export interface PayRun {
    id: number;
    row_version: number;
    tenant_id: number;
    organization_unit_id: number | null;
    pay_run_number: string;
    pay_period_id: number;
    period?: PayPeriod;
    salary_structure_id: number | null;
    structure?: SalaryStructure;
    pay_run_type: PayRunType;
    replacement_source?: { original?: { id: number; pay_run_number: string } } | null;
    cancellation?: { reason: string; cancelled_at: string } | null;
    status: PayRunStatus;
    total_gross_pay: string | number;
    total_deductions: string | number;
    total_employee_statutory: string | number;
    total_employer_statutory: string | number;
    total_tax: string | number;
    total_employer_paid_apit?: string | null;
    total_non_cash_benefits?: string | number | null;
    total_excluded_reimbursements?: string | number | null;
    lump_sum_withholding?: {
        tax_table_code: string;
        estimated_annual_pay: string;
        estimated_annual_tax: string;
        paid_regular_tax: string;
        projected_regular_tax: string;
        paid_lump_sum_tax: string;
        prior_arrears_credits?: string | number | null;
    } | null;
    arrears_credit?: {
        worksheet_reference: string;
        arrears_amount: string;
        current_year_tax: string;
        prior_year_tax: string;
        withholding_before_credit: string;
        credit: string;
    } | null;
    total_net_pay: string | number;
    total_employees: number;
    payslips_exists?: boolean;
    posting_blocker?: string | null;
    calculated_by: number | null;
    calculated_at: string | null;
    approved_by: number | null;
    approved_at: string | null;
    paid_by: number | null;
    paid_at: string | null;
    reversed_by: number | null;
    reversed_at: string | null;
    reversal_reason: string | null;
    finance_journal_id: number | null;
    finance_journal?: { journal_number: string; reversals?: { id: number; journal_number: string }[] } | null;
    notes: string | null;
    payslips?: Payslip[];
    created_at?: string;
}

export interface PayslipItem {
    id: number;
    payslip_id: number;
    salary_component_id: number | null;
    component?: SalaryComponent;
    item_type: PayslipItemType;
    item_code: string;
    item_name: string;
    rate: string | number;
    hours_or_quantity: string | number;
    amount: string | number;
    is_taxable: boolean;
    is_statutory: boolean;
    calculation_basis: string | null;
}

export interface Payslip {
    id: number;
    tenant_id: number;
    organization_unit_id: number | null;
    payslip_number: string;
    pay_run_id: number;
    pay_run?: PayRun;
    employee_id: number;
    employee?: {
        id: number;
        employee_number: string;
        display_name: string;
        department?: { name: string };
        designation?: { name: string };
        joined_date?: string;
    };
    salary_structure_id: number;
    structure?: SalaryStructure;
    period_start: string;
    period_end: string;
    status: PayslipStatus;
    eligible_days: string | number;
    standard_days: string | number;
    worked_days: string | number;
    unpaid_leave_days: string | number;
    absent_days: string | number;
    overtime_hours: string | number;
    double_time_hours: string | number;
    base_salary: string | number;
    prorated_basic_salary: string | number;
    gross_pay: string | number;
    total_allowances: string | number;
    total_deductions: string | number;
    employee_statutory_deductions: string | number;
    employer_statutory_contributions: string | number;
    tax_deduction: string | number;
    monthly_withholding?: {
        month_start: string;
    } | null;
    assessment_year_withholding?: { year_start: string } | null;
    lump_sum_withholding?: { year_start: string; tax_table_code: string } | null;
    arrears_credit?: { withholding_before_credit: string; credit: string } | null;
    withholding_source?: { tax_table_code: string | null } | null;
    withholding_formula?: { rate_percentage: string; fixed_deduction: string } | null;
    net_pay: string | number;
    payment_method: string;
    items?: PayslipItem[];
    notes: string | null;
    created_at?: string;
}

export interface PayrollAdjustment {
    id: number;
    row_version: number;
    tenant_id: number;
    organization_unit_id: number | null;
    employee_id: number;
    employee?: {
        id: number;
        employee_number: string;
        display_name: string;
    };
    adjustment_type: AdjustmentType;
    salary_component_id: number | null;
    component?: SalaryComponent;
    amount: string | number;
    effective_pay_period_id: number | null;
    pay_period?: PayPeriod;
    status: AdjustmentStatus;
    applied_payslip_id: number | null;
    reason: string;
    approved_by: number | null;
    approved_at: string | null;
    created_at?: string;
}

export type LoanType = 'loan' | 'advance';
export type LoanStatus = 'draft' | 'approved' | 'active' | 'completed' | 'cancelled';
export type LoanRepaymentStatus = 'scheduled' | 'deducted' | 'manual_payment' | 'reversed';

export interface PayrollLoanRepayment {
    id: number;
    tenant_id: number;
    payroll_employee_loan_id: number;
    pay_run_id: number | null;
    payslip_id: number | null;
    payslip?: { id: number; payslip_number: string };
    repayment_date: string;
    principal_amount: string | number;
    interest_amount: string | number;
    total_repaid: string | number;
    balance_after: string | number;
    status: LoanRepaymentStatus;
    notes: string | null;
    created_at?: string;
}

export interface PayrollLoan {
    id: number;
    row_version: number;
    tenant_id: number;
    organization_unit_id: number | null;
    employee_id: number;
    employee?: {
        id: number;
        employee_number: string;
        display_name: string;
        department?: { name: string };
        designation?: { name: string };
    };
    loan_reference: string;
    loan_type: LoanType;
    principal_amount: string | number;
    annual_interest_rate: string | number;
    term_months: number;
    monthly_installment: string | number;
    total_payable: string | number;
    total_paid: string | number;
    balance_remaining: string | number;
    disbursed_date: string | null;
    deduction_start_period_id: number | null;
    deduction_start_period?: PayPeriod;
    status: LoanStatus;
    approved_by: number | null;
    approved_at: string | null;
    notes: string | null;
    repayments?: PayrollLoanRepayment[];
    created_at?: string;
}

export interface PayrollLoanFormState {
    employee_id: number | '';
    loan_type: LoanType;
    principal_amount: string;
    annual_interest_rate: string;
    term_months: number;
    deduction_start_period_id: number | '';
    notes: string;
}

export interface TerminalBenefitAssessmentInput {
    termination_date: string;
    retention_date: string;
    taxable_remuneration: string;
    commuted_pension?: string;
    retiring_gratuity?: string;
    approved_compensation?: string;
    scheme_approval_reference?: string;
    unapproved_compensation?: string;
    other_retirement_cash?: string;
    retirement_non_cash?: string;
    exempt_cash?: string;
}

export interface TerminalBenefitAssessment {
    source_url: string;
    currency: string;
    assessment_year_start: string;
    termination_date: string;
    retention_date: string;
    direction_deadline: string | null;
    concessionary_benefits: string;
    concessionary_excess: string;
    concessionary_retention: string;
    standard_benefits: string;
    standard_threshold_base: string;
    standard_retention: string;
    exempt_cash: string;
    gross_cash: string;
    non_cash_value: string;
    retention_total: string;
    cash_after_retention: string;
    retention_shortfall: string;
}

export type TerminalBenefitStatus = 'draft' | 'approved' | 'posted' | 'resolved' | 'cancelled' | 'reversed';
export type TerminalBenefitAction = 'approve' | 'cancel' | 'post' | 'direction' | 'expiry' | 'reverse' | 'reverse_resolution';
export type TerminalBenefitPayable = 'award' | 'employee_release' | 'ird_remittance';

export interface TerminalBenefitLetterDetails {
    expected_version: number;
    service_from: string;
    signed_on: string;
    gratuity_basis: string;
    gratuity_uniform: string;
    pension_uniform: string;
    other_cash_description: string;
}

export interface TerminalBenefitLetterWorksheet {
    fingerprint: string;
    replaces_number: string | null;
    worksheet: {
        employer: { name: string; tin: string | null; address: string };
        employee_name: string;
        employee_number: string;
        assessment_reference: string;
        service_from: string;
        service_through: string;
        retention_date: string;
        direction_deadline: string | null;
        signed_on: string;
        awards: Record<string, string>;
        award_descriptions: Partial<Omit<TerminalBenefitLetterDetails, 'expected_version' | 'service_from' | 'signed_on'>>;
        scheme_approval_reference: string | null;
        gross_cash: string;
        non_cash: string;
        retained: string;
        award_paid: string;
        released: string;
        remitted: string;
        resolution: { kind: 'direction' | 'expiry'; date: string; reference: string; direction_issued_on: string | null; release_due: string; remit_due: string } | null;
    };
}

export interface TerminalBenefitLetter {
    id: number;
    number: string;
    signed_on: string;
    superseded: boolean;
    shared_with_recipient: boolean;
    assessment_updated: boolean;
    employer_changed: boolean;
}

export type MyTerminalBenefitLetter = Pick<TerminalBenefitLetter, 'id' | 'number' | 'signed_on' | 'assessment_updated'> & { employer_name: string };

export const terminalBenefitStatusLabels: Record<TerminalBenefitStatus, string> = {
    draft: 'Draft', approved: 'Approved', posted: 'Posted', resolved: 'Resolved', cancelled: 'Cancelled', reversed: 'Reversed',
};

export type TerminalBenefitEmployee = EmployeeIdentity & { name: string; resigned_date: string };

export interface TerminalBenefitCreateInput extends TerminalBenefitAssessmentInput {
    employee_id: number;
    assessment_reference: string;
    non_cash_reference?: string;
}

export interface TerminalBenefitTransitionInput {
    expected_version: number;
    business_date?: string;
    direction_issued_date?: string;
    direction_received_date?: string;
    reference?: string;
    reason?: string;
    release_amount?: string;
    remit_amount?: string;
    funding_journal_id?: number;
    funding_journal_ids?: number[];
    funding_allocations?: { journal_id: number; amount: string }[];
}

export interface TerminalBenefitEvent {
    id: number;
    action: TerminalBenefitAction;
    business_date: string;
    direction_received_date: string | null;
    direction_evidence?: {
        issued_date: string;
        actor: { first_name: string; last_name: string } | null;
    } | null;
    reference: string | null;
    reason: string | null;
    release_amount: string | null;
    remit_amount: string | null;
    actor: { first_name: string; last_name: string } | null;
    journal: { id: number; journal_number: string } | null;
    funding_receipt?: { id: number; journal_number: string } | null;
    funding_receipts?: (Pick<TerminalBenefitFundingReceipt, 'id' | 'journal_number' | 'total_credit'> & { allocated_amount?: string })[];
}

export interface TerminalBenefitFundingReceipt {
    id: number;
    name: string;
    journal_number: string;
    source_number: string | null;
    journal_date: string;
    total_credit: string;
    available: string;
    description: string | null;
}

export interface TerminalBenefitPaymentBalance {
    payable: TerminalBenefitPayable;
    due_from: string;
    amount: string;
    paid: string;
    outstanding: string;
}

export interface TerminalBenefitReviewMonth {
    month: string;
    employee_cash: string;
    employee_release: string;
    non_cash: string;
    retained: string;
    ird_payable: string;
    ird_remitted: string;
}

export interface TerminalBenefitReviewAssessment {
    id: number;
    employee_name: string;
    employee_number: string;
    reference: string;
    workspace: string;
    termination_date: string;
    retention_date: string;
    employer: { legal_name: string; tin_ending: string } | null;
    schedule_employee_evidence: TerminalBenefitScheduleEvidenceStatus | null;
    award_payment_dates: string[];
    employee_release_dates: string[];
    remittance_dates: string[];
    resolution_movements: { action: 'direction' | 'expiry' | 'reverse_resolution' | 'reverse'; date: string }[];
    schedule_checks: TerminalBenefitScheduleCheck[];
    award_spans_assessment_years: boolean;
    remittance_outside_assessment_year: boolean;
    direction_deadline: string | null;
    direction_issued_date: string | null;
    direction_received_date: string | null;
    status: TerminalBenefitStatus;
    resolution_action: 'direction' | 'expiry' | null;
    resolution_reference: string | null;
    direction_late: boolean;
    gross_cash: string;
    non_cash: string;
    assessed_retention: string;
    employee_cash_paid: string;
    employee_cash_due: string;
    ird_payable: string | null;
    ird_remitted: string;
}

export type TerminalBenefitScheduleEvidenceStatus = 'missing' | 'current' | 'stale';

export type TerminalBenefitScheduleCheck = 'award_outside_year' | 'remittance_outside_year' | 'split_remittance' | 'direction_window'
    | 'pending_direction' | 'award_cash_outstanding' | 'tax_outstanding' | 'duplicate_pay_sheet' | 'duplicate_nic' | 'duplicate_passport' | 'duplicate_tin';

export interface TerminalBenefitScheduleIdentity {
    legal_name: string;
    identity_type: 'nic' | 'passport';
    identity_ending: string | null;
    tin_ending: string | null;
    tin_exception_year: number | null;
}

export interface TerminalBenefitScheduleReviewInput {
    name_with_initials: string;
    pay_sheet_serial: string;
    service_from: string;
    evidence_reference: string;
    expected_version: number;
    source_token: string;
}

export interface TerminalBenefitScheduleReview extends Omit<TerminalBenefitScheduleReviewInput, 'expected_version' | 'source_token'> {
    row_version: number;
    employee_identity: TerminalBenefitScheduleIdentity;
    reviewed_at: string;
    reviewer: { first_name: string; last_name: string } | null;
}

export interface TerminalBenefitScheduleSources {
    employer: { legal_name: string; tin_ending: string } | null;
    employee_identity: TerminalBenefitScheduleIdentity | null;
    token: string | null;
    status: TerminalBenefitScheduleEvidenceStatus | null;
}

export interface TerminalBenefitEmployerScope {
    legal_name: string;
    tin_ending: string;
    confirmed_awards_outside_access: boolean;
    awards_without_employer_review: boolean;
}

export interface TerminalBenefitEmployerCoverage extends TerminalBenefitEmployerScope {
    awards_with_duplicate_fields: number;
}

export interface TerminalBenefitEmployerRevision {
    row_version: number;
    legal_name: string;
    tin_ending: string;
    address: string;
    evidence_reference: string;
    recorded_at: string;
    recorder: { first_name: string; last_name: string } | null;
}

export interface TerminalBenefitFundingAccount {
    id: number;
    code: string;
    name: string;
}

export interface TerminalBenefitPayment {
    id: number;
    source_event_id: number;
    payable: TerminalBenefitPayable;
    amount: string;
    payment_date: string;
    reference: string;
    reversal_of_id: number | null;
    reversal_reason: string | null;
    funding_account: TerminalBenefitFundingAccount;
    journal: { id: number; journal_number: string } | null;
    finance_match?: { journal: { id: number; journal_number: string }; funding_line: { id: number; line_number: number } } | null;
}

export interface TerminalBenefitFinanceCredit {
    id: number;
    line_number: number;
    available: string;
    account: TerminalBenefitFundingAccount;
}

export interface TerminalBenefitFinanceCandidate {
    id: number;
    name: string;
    line_number: number;
    journal_number: string;
    source_number: string | null;
    journal_date: string;
    available: string;
    funding_account: TerminalBenefitFundingAccount | null;
    funding_lines: TerminalBenefitFinanceCredit[];
}

export interface ApitRemittanceEmployee {
    id: number;
    payslip_number: string;
    employee: { display_name: string; employee_number: string } | null;
    due: string;
    remitted: string;
    outstanding: string;
}

export interface ApitRemittanceRecord {
    id: number;
    amount: string;
    reference: string;
    remittance_date: string;
    removal_of_id: number | null;
    removal_exists: boolean;
    removal_reason: string | null;
    actor: { first_name: string; last_name: string } | null;
    created_at: string;
    journal: { journal_number: string };
    payslip: Pick<ApitRemittanceEmployee, 'payslip_number' | 'employee'>;
}

export interface ApitRemittanceInput {
    expected_version: number;
    liability_line_id: number;
    funding_line_id: number;
    reference: string;
    allocations: { payslip_id: number; amount: string }[];
}

export interface TerminalBenefitFinanceMatchInput {
    expected_version: number;
    payable: TerminalBenefitPayable;
    liability_line_id: number;
    funding_line_id?: number;
    amount: string;
    reference: string;
}

export interface TerminalBenefitUnmatchInput {
    expected_version: number;
    reference: string;
    reason: string;
}

interface TerminalBenefitPaymentEvidence {
    expected_version: number;
    payment_date: string;
    reference: string;
}

export interface TerminalBenefitPaymentInput extends TerminalBenefitPaymentEvidence {
    payable: TerminalBenefitPayable;
    amount: string;
    funding_account_id: number;
}

export interface TerminalBenefitPaymentReversalInput extends TerminalBenefitPaymentEvidence {
    reason: string;
}

export interface TerminalBenefitRecord {
    id: number;
    row_version: number;
    status: TerminalBenefitStatus;
    employee_number: string;
    employee_name: string;
    assessment_reference: string;
    non_cash_reference: string | null;
    termination_date: string;
    retention_date: string;
    direction_deadline: string | null;
    inputs: TerminalBenefitAssessmentInput;
    assessment: TerminalBenefitAssessment;
    events?: TerminalBenefitEvent[];
    payment_balances?: TerminalBenefitPaymentBalance[];
    payments?: TerminalBenefitPayment[];
}
