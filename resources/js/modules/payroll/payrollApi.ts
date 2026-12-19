/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { apiClient } from '@/shared/api/apiClient';
import { endpoints } from '@/shared/api/endpoints';
import type { ApiResource } from '@/shared/types/api';
import type { LookupLoader, LookupLoadParams } from '@/shared/types/lookup';
import type { PaginationMeta } from '@/shared/types/pagination';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import type {
    ApitAnnualEmployer,
    ApitPaymentReview,
    ApitStatementData,
    ApitHistoricalCertificateDraft,
    ApitHistoricalReconciliation,
    ApitAnnualFilingParticulars,
    ApitExternalOpeningPayroll,
    ApitEmploymentEvidenceContext,
    ApitCertificateEvidenceRevision,
    ApitCertificateIssueDetails,
    ApitAnnualReviewData,
    ApitCertificateReviewData,
    ApitCertificateWorksheet,
    ApitCertificateDeliveryMethod,
    ApitEmployerEvidenceInput,
    ApitEmployerEvidenceRevision,
    ApitExternalPayrollEvidence,
    ApitEmploymentPeriod,
    ApitRemittanceEmployee,
    ApitRemittanceInput,
    ApitRemittanceRecord,
    EmployeeSalaryAssignment,
    EmployeeWithholdingAssignment,
    IssuedApitCertificate,
    MyTaxCertificate,
    MyTerminalBenefitLetter,
    OffCyclePayRunInput,
    OffCyclePayRunType,
    PayPeriod,
    PayPeriodEvent,
    PayrollAdjustment,
    PayrollLoan,
    PayRun,
    Payslip,
    SalaryComponent,
    SalaryStructure,
    StatutoryRule,
    TaxTable,
    TerminalBenefitAssessment,
    TerminalBenefitAssessmentInput,
    TerminalBenefitAction,
    TerminalBenefitCreateInput,
    TerminalBenefitEmployee,
    TerminalBenefitEmployerCoverage,
    TerminalBenefitEmployerScope,
    TerminalBenefitEmployerRevision,
    TerminalBenefitFundingReceipt,
    TerminalBenefitFundingAccount,
    TerminalBenefitFinanceCandidate,
    TerminalBenefitFinanceMatchInput,
    TerminalBenefitLetter,
    TerminalBenefitLetterDetails,
    TerminalBenefitLetterWorksheet,
    TerminalBenefitPayable,
    TerminalBenefitPaymentInput,
    TerminalBenefitPaymentReversalInput,
    TerminalBenefitUnmatchInput,
    TerminalBenefitRecord,
    TerminalBenefitReviewAssessment,
    TerminalBenefitReviewMonth,
    TerminalBenefitScheduleReview,
    TerminalBenefitScheduleReviewInput,
    TerminalBenefitScheduleSources,
    TerminalBenefitTransitionInput,
} from './payrollTypes';

export const calculateTerminalBenefitAssessment = (input: TerminalBenefitAssessmentInput) =>
    apiClient.post<ApiResource<TerminalBenefitAssessment>>(endpoints.payrollTerminalBenefitAssessment, input)
        .then(({ data }) => data.data);

export const getTerminalBenefitPage = (page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<TerminalBenefitRecord[]>>(endpoints.payrollTerminalBenefits, {
        params: { page }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

export const getTerminalBenefit = (id: number, signal: AbortSignal) =>
    apiClient.get<ApiResource<TerminalBenefitRecord>>(`${endpoints.payrollTerminalBenefits}/${id}`, { signal })
        .then(({ data }) => data.data);

const terminalBenefitLettersPath = (id: number) => `${endpoints.payrollTerminalBenefits}/${id}/letters`;

export const getTerminalBenefitLetters = (id: number, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<TerminalBenefitLetter[]> & { recipient: { id: number; email: string } | null }>(
        terminalBenefitLettersPath(id), { params: { page, per_page: 5 }, signal },
    ).then(({ data }) => data);

export const prepareTerminalBenefitLetter = (id: number, details: TerminalBenefitLetterDetails) =>
    apiClient.post<ApiResource<TerminalBenefitLetterWorksheet>>(`${terminalBenefitLettersPath(id)}/prepare`, details).then(({ data }) => data.data);

export function recordTerminalBenefitLetter(id: number, details: TerminalBenefitLetterDetails, worksheet: TerminalBenefitLetterWorksheet, pdf: File) {
    const body = new FormData();
    for (const [field, value] of Object.entries(details)) body.append(field, String(value));
    body.append('fingerprint', worksheet.fingerprint);
    body.append('signed_and_checked', '1');
    body.append('letter', pdf);
    if (worksheet.replaces_number) body.append('replace', '1');
    return apiClient.post<ApiResource<Pick<TerminalBenefitLetter, 'id' | 'number'>>>(terminalBenefitLettersPath(id), body).then(({ data }) => data.data);
}

export const shareTerminalBenefitLetter = (id: number, letter: number, recipient: number, version: number) =>
    apiClient.post(`${terminalBenefitLettersPath(id)}/${letter}/share`, { recipient_id: recipient, expected_version: version });

export const terminalBenefitLetterFilePath = (id: number, letter: number) => `${terminalBenefitLettersPath(id)}/${letter}/file`;

export const getTerminalBenefitReviewMonths = (year: number, signal: AbortSignal, employerAssessment?: number) =>
    apiClient.get<ApiResource<TerminalBenefitReviewMonth[]> & { coverage: TerminalBenefitEmployerScope | null }>(
        `${endpoints.payrollTerminalBenefits}/annual-review`, { params: { year, view: 'months', employer_assessment: employerAssessment }, signal },
    ).then(({ data }) => data);

export const getTerminalBenefitReviewAssessments = (year: number, page: number, signal: AbortSignal, employerAssessment?: number) =>
    apiClient.get<PaginationMeta & ApiResource<TerminalBenefitReviewAssessment[]> & { coverage: TerminalBenefitEmployerCoverage | null }>(
        `${endpoints.payrollTerminalBenefits}/annual-review`, { params: { year, view: 'assessments', page, employer_assessment: employerAssessment }, signal },
    ).then(({ data: { data, coverage, ...meta } }) => ({ data, coverage, meta }));

const terminalBenefitEmployerPath = (id: number) => `${endpoints.payrollTerminalBenefits}/${id}/employer-evidence`;

export const getTerminalBenefitEmployerEvidence = (id: number, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<TerminalBenefitEmployerRevision[]>>(terminalBenefitEmployerPath(id), {
        params: { page, per_page: 4 }, signal,
    }).then(({ data }) => data);

export const saveTerminalBenefitEmployerEvidence = (id: number, input: {
    expected_version: number; legal_name: string; tin: string; address: string; evidence_reference: string; reviewed: boolean;
}) => apiClient.post<ApiResource<TerminalBenefitEmployerRevision>>(terminalBenefitEmployerPath(id), input).then(({ data }) => data.data);

const terminalBenefitScheduleEvidencePath = (id: number) => `${endpoints.payrollTerminalBenefits}/${id}/schedule02-evidence`;

export const getTerminalBenefitScheduleEvidence = (id: number, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<TerminalBenefitScheduleReview[]> & { sources: TerminalBenefitScheduleSources }>(
        terminalBenefitScheduleEvidencePath(id), { params: { page, per_page: 4 }, signal },
    ).then(({ data }) => data);

export const saveTerminalBenefitScheduleEvidence = (id: number, input: TerminalBenefitScheduleReviewInput) =>
    apiClient.post<ApiResource<TerminalBenefitScheduleReview>>(terminalBenefitScheduleEvidencePath(id), { ...input, reviewed: true }).then(({ data }) => data.data);

export const searchTerminalBenefitEmployees: LookupLoader<TerminalBenefitEmployee> = ({ search, page, perPage, signal }) =>
    apiClient.get<PaginationMeta & ApiResource<Omit<TerminalBenefitEmployee, 'name'>[]>>(`${endpoints.payrollTerminalBenefits}/employees`, {
        params: { search, page, per_page: perPage }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data: data.map((employee) => ({ ...employee, name: employee.display_name })), meta }));

export const createTerminalBenefit = (input: TerminalBenefitCreateInput) =>
    apiClient.post<ApiResource<TerminalBenefitRecord>>(endpoints.payrollTerminalBenefits, input)
        .then(({ data }) => data.data);

export const transitionTerminalBenefit = (id: number, action: TerminalBenefitAction, input: TerminalBenefitTransitionInput) =>
    apiClient.post<ApiResource<TerminalBenefitRecord>>(`${endpoints.payrollTerminalBenefits}/${id}/${action === 'post' && (input.funding_allocations || input.funding_journal_id || input.funding_journal_ids?.length) ? 'post-funded' : action}`, input)
        .then(({ data }) => data.data);

export const completeTerminalBenefitDirectionEvidence = (id: number, eventId: number, input: {
    expected_version: number;
    direction_issued_date: string;
}) => apiClient.post<ApiResource<TerminalBenefitRecord>>(`${endpoints.payrollTerminalBenefits}/${id}/directions/${eventId}/issue-evidence`, input)
    .then(({ data }) => data.data);

export const searchTerminalBenefitFundingReceipts = (
    id: number, { search, page, perPage, signal }: LookupLoadParams,
) => apiClient.get<PaginationMeta & ApiResource<Omit<TerminalBenefitFundingReceipt, 'name'>[]>>(`${endpoints.payrollTerminalBenefits}/${id}/funding-receipts`, {
    params: { search, page, per_page: perPage }, signal,
}).then(({ data: { data, ...meta } }) => ({ data: data.map((receipt) => ({ ...receipt, name: receipt.journal_number })), meta }));

export const searchTerminalBenefitFundingAccounts: LookupLoader<TerminalBenefitFundingAccount> = ({ search, page, perPage, signal }) =>
    apiClient.get<PaginationMeta & ApiResource<TerminalBenefitFundingAccount[]>>(`${endpoints.payrollTerminalBenefits}/funding-accounts`, {
        params: { search, page, per_page: perPage }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

export const recordTerminalBenefitPayment = (id: number, input: TerminalBenefitPaymentInput) =>
    apiClient.post<ApiResource<TerminalBenefitRecord>>(`${endpoints.payrollTerminalBenefits}/${id}/payments`, input)
        .then(({ data }) => data.data);

export const reverseTerminalBenefitPayment = (id: number, paymentId: number, input: TerminalBenefitPaymentReversalInput) =>
    apiClient.post<ApiResource<TerminalBenefitRecord>>(`${endpoints.payrollTerminalBenefits}/${id}/payments/${paymentId}/reverse`, input)
        .then(({ data }) => data.data);

export const searchTerminalBenefitFinancePayments = (
    id: number, payable: TerminalBenefitPayable, { search, page, perPage, signal }: LookupLoadParams,
) => apiClient.get<PaginationMeta & ApiResource<Omit<TerminalBenefitFinanceCandidate, 'name'>[]>>(`${endpoints.payrollTerminalBenefits}/${id}/finance-payments`, {
    params: { search, payable, page, per_page: perPage }, signal,
}).then(({ data: { data, ...meta } }) => ({ data: data.map((line) => ({ ...line, name: line.journal_number })), meta }));

export const matchTerminalBenefitPayment = (id: number, input: TerminalBenefitFinanceMatchInput) =>
    apiClient.post<ApiResource<TerminalBenefitRecord>>(`${endpoints.payrollTerminalBenefits}/${id}/payment-matches`, input)
        .then(({ data }) => data.data);

export const removeTerminalBenefitPaymentMatch = (id: number, paymentId: number, input: TerminalBenefitUnmatchInput) =>
    apiClient.post<ApiResource<TerminalBenefitRecord>>(`${endpoints.payrollTerminalBenefits}/${id}/payments/${paymentId}/remove-match`, input)
        .then(({ data }) => data.data);

// --- Salary Components ---
export const listComponents = (params?: { type?: string; is_active?: boolean; search?: string }) =>
    apiClient.get<ApiResource<SalaryComponent[]>>(endpoints.payrollComponents, { params }).then((r) => r.data.data);

export const createComponent = (payload: Partial<SalaryComponent>) =>
    apiClient.post<ApiResource<SalaryComponent>>(endpoints.payrollComponents, payload).then((r) => r.data.data);

export const updateComponent = (id: number, payload: Partial<SalaryComponent> & { expected_version: number }) =>
    apiClient.put<ApiResource<SalaryComponent>>(`${endpoints.payrollComponents}/${id}`, payload).then((r) => r.data.data);

export const deleteComponent = (id: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.payrollComponents}/${id}`, { data: { expected_version: expectedVersion } }).then((r) => r.data);

export const searchPayrollComponents = ({ search, page, perPage, signal }: LookupLoadParams, activeOnly = false) =>
    apiClient.get<PaginationMeta & ApiResource<SalaryComponent[]>>(endpoints.payrollComponents, {
        params: { search, page, per_page: perPage, is_active: activeOnly || undefined, structure_eligible: activeOnly || undefined }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

// --- Salary Structures ---
export const listStructures = () =>
    apiClient.get<ApiResource<SalaryStructure[]>>(endpoints.payrollStructures).then((r) => r.data.data);

export const getStructure = (id: number) =>
    apiClient.get<ApiResource<SalaryStructure>>(`${endpoints.payrollStructures}/${id}`).then((r) => r.data.data);

export const createStructure = (payload: Partial<SalaryStructure>) =>
    apiClient.post<ApiResource<SalaryStructure>>(endpoints.payrollStructures, payload).then((r) => r.data.data);

export const updateStructure = (id: number, payload: Partial<SalaryStructure> & { expected_version: number }) =>
    apiClient.put<ApiResource<SalaryStructure>>(`${endpoints.payrollStructures}/${id}`, payload).then((r) => r.data.data);

export const deleteStructure = (id: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.payrollStructures}/${id}`, { data: { expected_version: expectedVersion } }).then((r) => r.data);

export const searchPayrollStructures = ({ search, page, perPage, signal }: LookupLoadParams, assignmentEligible = false) =>
    apiClient.get<PaginationMeta & ApiResource<SalaryStructure[]>>(endpoints.payrollStructures, {
        params: { search, page, per_page: perPage, assignment_eligible: assignmentEligible || undefined }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

// --- Employee Assignments ---
export const listAssignments = (params?: { employee_id?: number; structure_id?: number; is_active?: boolean }) =>
    apiClient.get<ApiResource<EmployeeSalaryAssignment[]>>(endpoints.payrollAssignments, { params }).then((r) => r.data.data);

export const createAssignment = (payload: Partial<EmployeeSalaryAssignment>) =>
    apiClient.post<ApiResource<EmployeeSalaryAssignment>>(endpoints.payrollAssignments, payload).then((r) => r.data.data);

export const updateAssignment = (id: number, payload: Partial<EmployeeSalaryAssignment> & { expected_version: number }) =>
    apiClient.put<ApiResource<EmployeeSalaryAssignment>>(`${endpoints.payrollAssignments}/${id}`, payload).then((r) => r.data.data);

export const paginatePayrollAssignments = (page: number, employeeId?: number, signal?: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<EmployeeSalaryAssignment[]>>(endpoints.payrollAssignments, {
        params: { page, employee_id: employeeId }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

export const getPayrollAssignment = (id: number) =>
    apiClient.get<ApiResource<EmployeeSalaryAssignment>>(`${endpoints.payrollAssignments}/${id}`).then((r) => r.data.data);

// --- Tax Tables & Statutory Rules ---
export const listTaxTables = () =>
    apiClient.get<ApiResource<TaxTable[]>>(endpoints.payrollTaxTables).then((r) => r.data.data);

export const createTaxTable = (payload: Partial<TaxTable>) =>
    apiClient.post<ApiResource<TaxTable>>(endpoints.payrollTaxTables, payload).then((r) => r.data.data);

export const updateTaxTable = (id: number, payload: Partial<TaxTable> & { expected_version: number }) =>
    apiClient.put<ApiResource<TaxTable>>(`${endpoints.payrollTaxTables}/${id}`, payload).then((r) => r.data.data);

export const getTaxTablePage = (page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<TaxTable[]>>(endpoints.payrollTaxTables, { params: { page }, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

function searchTaxTables({ search, page, perPage, signal }: LookupLoadParams, purpose: {
    for_assignment?: 1;
    withholding_basis?: 'assessment_year';
}) {
    return apiClient.get<PaginationMeta & ApiResource<TaxTable[]>>(endpoints.payrollTaxTables, {
        params: { search, page, per_page: perPage, active_only: 1, ...purpose }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));
}

export const searchAssignableTaxTables = (params: LookupLoadParams) => searchTaxTables(params, { for_assignment: 1 });
export const searchAssessmentYearTaxTables = (params: LookupLoadParams) => searchTaxTables(params, { withholding_basis: 'assessment_year' });
export const searchSalaryArrearsTaxTables = (params: LookupLoadParams) => searchTaxTables(params, { withholding_basis: 'assessment_year', for_assignment: 1 });

export const getWithholdingAssignmentPage = (page: number, employeeId: number | undefined, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<EmployeeWithholdingAssignment[]>>(endpoints.payrollWithholdingAssignments, {
        params: { page, employee_id: employeeId }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

export const createWithholdingAssignment = (payload: Partial<EmployeeWithholdingAssignment>) =>
    apiClient.post<ApiResource<EmployeeWithholdingAssignment>>(endpoints.payrollWithholdingAssignments, payload).then((r) => r.data.data);

export const updateWithholdingAssignment = (id: number, payload: Partial<EmployeeWithholdingAssignment> & { expected_version: number }) =>
    apiClient.put<ApiResource<EmployeeWithholdingAssignment>>(`${endpoints.payrollWithholdingAssignments}/${id}`, payload).then((r) => r.data.data);

export const listStatutoryRules = () =>
    apiClient.get<ApiResource<StatutoryRule[]>>(endpoints.payrollStatutoryRules).then((r) => r.data.data);

export const createStatutoryRule = (payload: Partial<StatutoryRule>) =>
    apiClient.post<ApiResource<StatutoryRule>>(endpoints.payrollStatutoryRules, payload).then((r) => r.data.data);

export const updateStatutoryRule = (id: number, payload: Partial<StatutoryRule> & { expected_version: number }) =>
    apiClient.put<ApiResource<StatutoryRule>>(`${endpoints.payrollStatutoryRules}/${id}`, payload).then((r) => r.data.data);

export const getStatutoryRulePage = (page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<StatutoryRule[]>>(endpoints.payrollStatutoryRules, { params: { page }, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

// --- Pay Periods ---
export const searchPayPeriods = ({ search, page, perPage, signal }: LookupLoadParams, openOnly = false) =>
    apiClient.get<PaginationMeta & ApiResource<PayPeriod[]>>(endpoints.payrollPeriods, {
        params: { search, page, per_page: perPage, ...(openOnly ? { open_only: 1 } : {}) }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data, meta }));

export const createPayPeriod = (payload: Partial<PayPeriod>) =>
    apiClient.post<ApiResource<PayPeriod>>(endpoints.payrollPeriods, payload).then((r) => r.data.data);

export const getPayPeriod = (id: number) =>
    apiClient.get<ApiResource<PayPeriod>>(`${endpoints.payrollPeriods}/${id}`, { params: { include_runs: 0 } }).then((r) => r.data.data);

export const getPayPeriodHistory = (id: number, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<PayPeriodEvent[]>>(`${endpoints.payrollPeriods}/${id}/events`, { params: { page }, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

export const changePayPeriodState = (id: number, close: boolean, expectedVersion: number, reason: string) =>
    apiClient.post<ApiResource<PayPeriod>>(`${endpoints.payrollPeriods}/${id}/${close ? 'close' : 'reopen'}`, { expected_version: expectedVersion, reason })
        .then((r) => r.data.data);

// --- Pay Runs ---
export const getPayRunPage = (params?: { pay_period_id?: number; status?: string; page?: number }, signal?: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<PayRun[]>>(endpoints.payrollPayRuns, { params, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

export const createPayRun = (payload: { pay_period_id: number; salary_structure_id?: number | null; pay_run_type?: string; notes?: string }) =>
    apiClient.post<ApiResource<PayRun>>(endpoints.payrollPayRuns, payload).then((r) => r.data.data);

export const getPayRun = (id: number) =>
    apiClient.get<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}`).then((r) => r.data.data);

const apitRemittancesPath = (id: number) => `${endpoints.payrollPayRuns}/${id}/apit-remittances`;

export const getApitRemittanceEmployees = (id: number, search: string, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<ApitRemittanceEmployee[]> & { row_version: number }>(`${apitRemittancesPath(id)}/employees`, {
        params: { search, page }, signal,
    }).then(({ data: { data, row_version, ...meta } }) => ({ data, row_version, meta }));

export const getApitRemittanceHistory = (id: number, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<ApitRemittanceRecord[]> & { row_version: number }>(`${apitRemittancesPath(id)}/history`, {
        params: { page }, signal,
    }).then(({ data: { data, row_version, ...meta } }) => ({ data, row_version, meta }));

export const searchApitRemittancePayments = (id: number, { search, page, perPage, signal }: LookupLoadParams) =>
    apiClient.get<PaginationMeta & ApiResource<Omit<TerminalBenefitFinanceCandidate, 'name'>[]>>(`${apitRemittancesPath(id)}/finance-payments`, {
        params: { search, page, per_page: perPage }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data: data.map((entry) => ({ ...entry, name: entry.journal_number })), meta }));

export const matchApitRemittance = (id: number, data: ApitRemittanceInput) =>
    apiClient.post<{ row_version: number }>(apitRemittancesPath(id), data).then((r) => r.data);

export const removeApitRemittance = (id: number, matchId: number, expectedVersion: number, reason: string) =>
    apiClient.post<{ row_version: number }>(`${apitRemittancesPath(id)}/${matchId}/remove`, { expected_version: expectedVersion, reason }).then((r) => r.data);

export const calculatePayRun = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/calculate`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const approvePayRun = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/approve`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const payPayRun = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/pay`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const reversePayRun = (id: number, reason: string, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/reverse`, { reason, expected_version: expectedVersion }).then((r) => r.data.data);

export const replacePayRun = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/replacement`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const createOffCyclePayRun = (payload: OffCyclePayRunInput) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/off-cycle`, payload).then((response) => response.data.data);

export const discardOffCyclePayRun = (id: number, expectedVersion: number) =>
    apiClient.delete(`${endpoints.payrollPayRuns}/${id}/off-cycle`, { data: { expected_version: expectedVersion } });

export const cancelPayRun = (id: number, expectedVersion: number, reason: string) =>
    apiClient.post<ApiResource<PayRun>>(`${endpoints.payrollPayRuns}/${id}/cancel`, { expected_version: expectedVersion, reason }).then((r) => r.data.data);

// --- Payslips ---
export const getPayslipPage = (params: { search?: string; page: number }, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<Payslip[]>>(endpoints.payrollPayslips, { params, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

export const getPayslip = (id: number, signal: AbortSignal) =>
    apiClient.get<ApiResource<Payslip>>(`${endpoints.payrollPayslips}/${id}`, { signal }).then((r) => r.data.data);

export const apitCertificateReviewPath = (id: number) => `${endpoints.payrollPayslips}/${id}/apit-certificate-review`;
export const paidAnnualReviewPath = (id: number) => `${endpoints.payrollPayslips}/${id}/apit-annual-review`;
export const employerAnnualReviewPath = (id: number) => `${endpoints.payrollApitAnnualEmployers}/${id}/review`;

export const getApitCertificateReview = (id: number, page: number, signal: AbortSignal) =>
    apiClient.get<ApiResource<ApitCertificateReviewData>>(apitCertificateReviewPath(id), {
        params: { page, per_page: 10 }, signal,
    }).then((r) => r.data.data);

export const getApitAnnualReview = (path: string, page: number, signal: AbortSignal) =>
    apiClient.get<ApiResource<ApitAnnualReviewData>>(path, {
        params: { page }, signal,
    }).then((r) => r.data.data);

export const getApitStatement = (path: string, signal: AbortSignal) =>
    apiClient.get<ApiResource<ApitStatementData>>(path + '/statement', { signal }).then((r) => r.data.data);

export const getApitPaymentHistory = (path: string, month: string, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<ApitPaymentReview[]>>(path + '/statement/payments/history', {
        params: { month, page, per_page: 5 }, signal,
    }).then((r) => r.data);

export const recordApitPaymentReview = (path: string, data: {
    month: string; expected_version: number; expected_regular_matched: string; expected_terminal_matched: string;
    regular_paid: string; terminal_paid: string; reference: string; difference_reason: string; reviewed: boolean;
}) => apiClient.put(path + '/statement/payments', data);

export const withdrawApitPaymentReview = (path: string, data: { month: string; expected_version: number; reason: string }) =>
    apiClient.post(path + '/statement/payments/withdraw', data);

export const getApitCertificateEvidenceHistory = (path: string, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<ApitCertificateEvidenceRevision[]>>(path + '/history', {
        params: { page, per_page: 5 }, signal,
    }).then((r) => r.data);

export const getAnnualExternalApitEvidence = (path: string, signal: AbortSignal) =>
    apiClient.get<ApiResource<ApitEmploymentEvidenceContext>>(path, { signal }).then((r) => r.data.data);

export const searchAnnualExternalApitEmployees = (path: string, { search, page, perPage, signal }: LookupLoadParams) =>
    apiClient.get<PaginationMeta & ApiResource<EmployeeIdentity[]>>(path + '/external-register/employees', {
        params: { search, page, per_page: perPage }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data: data.map((employee) => ({ ...employee, name: employee.display_name })), meta }));

export const getApitAnnualEmployers = (page: number, signal: AbortSignal, id?: number) =>
    apiClient.get<PaginationMeta & ApiResource<ApitAnnualEmployer[]>>(id === undefined
        ? endpoints.payrollApitAnnualEmployers : `${endpoints.payrollApitAnnualEmployers}/${id}/history`, {
        params: { page, per_page: 10 }, signal,
    }).then((r) => r.data);

export const confirmApitAnnualEmployer = (data: {
    expected_version: number; legal_name: string; evidence_reference: string; reviewed: boolean; year?: number; tin?: string;
    certificate_evidence?: (NonNullable<ApitAnnualEmployer['certificate_evidence']> & { reviewed: boolean }) | null;
}, id?: number) =>
    (id === undefined
        ? apiClient.post<ApiResource<ApitAnnualEmployer>>(endpoints.payrollApitAnnualEmployers, data)
        : apiClient.put<ApiResource<ApitAnnualEmployer>>(`${endpoints.payrollApitAnnualEmployers}/${id}`, data)).then((r) => r.data.data);

export const withdrawApitAnnualEmployer = (id: number, expected_version: number, reason: string) =>
    apiClient.post<ApiResource<ApitAnnualEmployer>>(`${endpoints.payrollApitAnnualEmployers}/${id}/withdraw`, { expected_version, reason }).then((r) => r.data.data);

export const getApitEmployerEvidenceHistory = (id: number, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<ApitEmployerEvidenceRevision[]>>(
        apitCertificateReviewPath(id) + '/employer/history', { params: { page, per_page: 5 }, signal },
    ).then((r) => r.data);

export const confirmApitEmployerEvidence = (id: number, data: ApitEmployerEvidenceInput) =>
    apiClient.put(apitCertificateReviewPath(id) + '/employer', data);

export const prepareApitCertificate = (id: number, details: ApitCertificateIssueDetails) =>
    apiClient.post<ApiResource<ApitCertificateWorksheet>>(apitCertificateReviewPath(id) + '/issuance/prepare', details).then((r) => r.data.data);

export function recordSignedApitCertificate(id: number, details: ApitCertificateIssueDetails, fingerprint: string, pdf: File, replaces: boolean) {
    return submitSignedApitCertificate(apitCertificateReviewPath(id) + '/issuance', details, fingerprint, pdf, replaces);
}

function submitSignedApitCertificate(path: string, details: ApitCertificateIssueDetails, fingerprint: string, pdf: File, replaces: boolean,
    evidence?: { employeeId: number; external: ApitExternalPayrollEvidence }, historical?: ApitHistoricalReconciliation) {
    const body = new FormData();
    for (const [field, value] of Object.entries(details)) {
        if (value !== null) body.append(field, value);
    }
    body.append('fingerprint', fingerprint);
    body.append('certificate', pdf);
    body.append('signed_and_checked', '1');
    if (replaces) body.append('replace', '1');
    if (historical) {
        for (const [key, value] of Object.entries(historical)) {
            if (value !== null) body.append(key, typeof value === 'boolean' ? (value ? '1' : '0') : value);
        }
    }
    if (evidence) {
        body.append('employee_id', String(evidence.employeeId));
        const { amounts, ...source } = evidence.external;
        for (const [field, value] of Object.entries(source)) {
            if (value !== null) body.append(`external[${field}]`, String(value));
        }
        for (const [field, value] of Object.entries(amounts)) body.append(`external[amounts][${field}]`, value);
    }
    return apiClient.post<ApiResource<IssuedApitCertificate>>(path, body).then((r) => r.data.data);
}

const apitCertificateRegistryPath = endpoints.payrollApitCertificates;
const externalApitPath = apitCertificateRegistryPath + '/external';

export const searchExternalApitEmployees: LookupLoader<EmployeeIdentity & { name: string }> = ({ search, page, perPage, signal }) =>
    apiClient.get<PaginationMeta & ApiResource<EmployeeIdentity[]>>(externalApitPath + '/employees', {
        params: { search, page, per_page: perPage }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data: data.map((employee) => ({ ...employee, name: employee.display_name })), meta }));

export const prepareExternalApitCertificate = (employeeId: number, external: ApitExternalPayrollEvidence, details: ApitCertificateIssueDetails) =>
    apiClient.post<ApiResource<ApitCertificateWorksheet>>(externalApitPath + '/prepare', { employee_id: employeeId, external, ...details }).then((r) => r.data.data);

export const recordSignedExternalApitCertificate = (employeeId: number, external: ApitExternalPayrollEvidence, details: ApitCertificateIssueDetails,
    fingerprint: string, pdf: File, replaces: boolean) => submitSignedApitCertificate(externalApitPath + '/issue', details, fingerprint, pdf, replaces, { employeeId, external });

const historicalApitPath = (employerId: number, employeeId: number) => `${externalApitPath}/employers/${employerId}/employees/${employeeId}`;

export const getHistoricalApitDraft = (employerId: number, employeeId: number, signal: AbortSignal) =>
    apiClient.get<ApiResource<ApitHistoricalCertificateDraft>>(historicalApitPath(employerId, employeeId), { signal }).then((r) => r.data.data);

export const prepareHistoricalApitCertificate = (employerId: number, employeeId: number, reconciliation: ApitHistoricalReconciliation, details: ApitCertificateIssueDetails) =>
    apiClient.post<ApiResource<ApitCertificateWorksheet>>(historicalApitPath(employerId, employeeId) + '/prepare', { ...details, ...reconciliation }).then((r) => r.data.data);

export const recordSignedHistoricalApitCertificate = (employerId: number, employeeId: number, reconciliation: ApitHistoricalReconciliation,
    details: ApitCertificateIssueDetails, fingerprint: string, pdf: File, replaces: boolean) =>
    submitSignedApitCertificate(historicalApitPath(employerId, employeeId) + '/issue', details, fingerprint, pdf, replaces, undefined, reconciliation);

export const getIssuedApitCertificates = (search: string, page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<IssuedApitCertificate[]>>(apitCertificateRegistryPath, {
        params: { search: search || undefined, page, per_page: 8 }, signal,
    }).then((r) => r.data);

export const apitCertificateFilePath = (id: number) => apitCertificateRegistryPath + '/' + id + '/file';

export const publishApitCertificate = (id: number, recipientId: number, version: number) =>
    apiClient.post(`${apitCertificateRegistryPath}/${id}/publish`, { recipient_id: recipientId, expected_version: version });

export const getMyTaxCertificates = (page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<MyTaxCertificate[]>>(endpoints.payrollMyTaxCertificates, { params: { page }, signal }).then((r) => r.data);

export const myTaxCertificateFilePath = (id: number) => `${endpoints.payrollMyTaxCertificates}/${id}/file`;

const myTerminalBenefitLettersPath = `${endpoints.payrollMyTaxCertificates}/terminal-benefit-letters`;

export const getMyTerminalBenefitLetters = (page: number, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<MyTerminalBenefitLetter[]>>(myTerminalBenefitLettersPath, { params: { page }, signal }).then(({ data }) => data);

export const myTerminalBenefitLetterFilePath = (id: number) => `${myTerminalBenefitLettersPath}/${id}/file`;

export const acknowledgeMyTaxCertificate = (id: number, version: number) =>
    apiClient.post(`${endpoints.payrollMyTaxCertificates}/${id}/acknowledge`, { expected_version: version, received: true });

export const recordApitCertificateDelivery = (id: number, data: {
    expected_version: number; delivered_on: string; delivery_method: ApitCertificateDeliveryMethod; delivery_reference: string;
}) => apiClient.post<ApiResource<IssuedApitCertificate>>(apitCertificateRegistryPath + '/' + id + '/delivery', data).then((r) => r.data.data);

export const recordApitCertificateEvidence = (path: string, data: {
    expected_version: number; employer_token: string; pay_sheet_serial: string; reviewed: boolean; periods: ApitEmploymentPeriod[];
    filing?: (ApitAnnualFilingParticulars & { expected_identity_version: number; address?: string | null }) | null;
    opening_review?: ({ expected_identity_version: number } & (
        { prior_employer_tin: string; evidence_reference: string } | ApitExternalOpeningPayroll
    )) | null;
    external_register?: (ApitExternalOpeningPayroll & { expected_identity_version: number }) | null;
    external_register_removal_reason?: string;
}) => apiClient.put(path, data);

export const withdrawApitCertificateEvidence = (path: string, expected_version: number, reason: string) =>
    apiClient.post(path + '/withdraw', { expected_version, reason });

// --- Adjustments ---
function payrollEmployeeSearch({ search, page, perPage, signal }: LookupLoadParams, forSalaryAssignment = false) {
    return apiClient.get<PaginationMeta & ApiResource<EmployeeIdentity[]>>(endpoints.payrollEmployeesLookup, {
        params: { search, page, per_page: perPage, for_salary_assignment: forSalaryAssignment ? 1 : undefined }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data: data.map((employee) => ({ ...employee, name: employee.display_name })), meta }));
}

export const searchPayrollEmployees: LookupLoader<EmployeeIdentity & { name: string }> = (params) => payrollEmployeeSearch(params);

export const searchPayrollAssignmentEmployees: LookupLoader<EmployeeIdentity & { name: string }> = (params) => payrollEmployeeSearch(params, true);

export const searchRetroactivePayEmployees: LookupLoader<EmployeeIdentity & { name: string }> = ({ search, page, perPage, signal }) =>
    apiClient.get<PaginationMeta & ApiResource<EmployeeIdentity[]>>(`${endpoints.payrollAdjustments}/retroactive-employees`, {
        params: { search, page, per_page: perPage }, signal,
    }).then(({ data: { data, ...meta } }) => ({ data: data.map((employee) => ({ ...employee, name: employee.display_name })), meta }));

export const getAdjustmentPage = (params: { status?: string; page: number; employee_id?: number; pay_period_id?: number; off_cycle_type?: OffCyclePayRunType }, signal: AbortSignal) =>
    apiClient.get<PaginationMeta & ApiResource<PayrollAdjustment[]>>(endpoints.payrollAdjustments, { params, signal })
        .then(({ data: { data, ...meta } }) => ({ data, meta }));

export const createAdjustment = (payload: Partial<PayrollAdjustment>) =>
    apiClient.post<ApiResource<PayrollAdjustment>>(endpoints.payrollAdjustments, payload).then((r) => r.data.data);

export const cancelAdjustment = (id: number, expectedVersion: number) =>
    apiClient.patch<ApiResource<PayrollAdjustment>>(`${endpoints.payrollAdjustments}/${id}/cancel`, { expected_version: expectedVersion }).then((r) => r.data.data);

// --- Loans & Advances ---
type LoanListParams = { employee_id?: number; loan_type?: string; status?: string; page?: number };

export const getLoanPage = (params?: LoanListParams, signal?: AbortSignal) =>
    apiClient.get<ApiResource<PaginationMeta & ApiResource<PayrollLoan[]>>>(endpoints.payrollLoans, { params, signal })
        .then(({ data: { data: { data, ...meta } } }) => ({ data, meta }));

export const listLoans = (params?: LoanListParams) => getLoanPage(params).then(({ data }) => data);

export const getLoan = (id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<PayrollLoan>>(`${endpoints.payrollLoans}/${id}`, { signal }).then((r) => r.data.data);

export const createLoan = (payload: Partial<PayrollLoan>) =>
    apiClient.post<ApiResource<PayrollLoan>>(endpoints.payrollLoans, payload).then((r) => r.data.data);

export const approveLoan = (id: number, expectedVersion: number) =>
    apiClient.post<ApiResource<PayrollLoan>>(`${endpoints.payrollLoans}/${id}/approve`, { expected_version: expectedVersion }).then((r) => r.data.data);

export const disburseLoan = (id: number, payload: { disbursed_date: string; deduction_start_period_id?: number; expected_version: number }) =>
    apiClient.post<ApiResource<PayrollLoan>>(`${endpoints.payrollLoans}/${id}/disburse`, payload).then((r) => r.data.data);

export const cancelLoan = (id: number, reason: string, expectedVersion: number) =>
    apiClient.post<ApiResource<PayrollLoan>>(`${endpoints.payrollLoans}/${id}/cancel`, { reason, expected_version: expectedVersion }).then((r) => r.data.data);

// --- Retroactive Pay ---
export const calculateRetroArrears = (payload: { employee_id: number; effective_from_date: string; target_pay_period_id: number }) =>
    apiClient.post<ApiResource<PayrollAdjustment | null>>(`${endpoints.payrollAdjustments}/calculate-retro-arrears`, payload).then((r) => r.data.data);
