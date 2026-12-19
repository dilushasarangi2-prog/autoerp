# Sri Lanka APIT Table 03 terminal benefits preview

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

The audit found that the existing standard, supplementary and bonus payroll paths had no authority for calculating APIT on terminal benefits. Payroll now has a workspace-authorized terminal benefits preview for employer-paid cash and non-cash benefits in LKR. It calculates separately on the concessionary excess above LKR 5,000,000 and on the full standard benefits when taxable remuneration through termination plus those benefits exceeds LKR 1,800,000. It keeps exempt amounts separate, requires an IRD approval reference for approved loss-of-employment compensation, and shows any retention that taxable cash cannot fund. The preview uses the retention date to show the end of the 90-day direction window. Supported assessment dates run from 1 April 2025 to 31 March 2027. [IRD Table 03](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%203/04.%20APIT_2526_Table_03_Text.pdf) · [IRD release guide](https://www.ird.gov.lk/en/Shared%20Documents/Terminal_Benefits_2025_E.pdf) · [IRD relief circular](https://www.ird.gov.lk/en/publications/Circulars_Circulars/SEC_2026_E_01_E.pdf#page=2)

The preview takes reviewed benefit amounts and remuneration as inputs. The wider audit still needs an employee-linked assessment record, ledger posting, and evidence for later release or remittance. ETF and other payer amounts require separate review. Statutory entitlement calculations also require facts about the employer, service history and the approved wage basis. [Payment of Gratuity Act](https://labourdept.gov.lk/downloads/labour_code/55.pdf#page=2)

## Files changed

| Files | Change |
| --- | --- |
| `PayrollTerminalBenefitAssessmentService.php` | Applies the dated Table 03 rules using precise decimal arithmetic, distinguishes non-cash benefits and exempt cash, and calculates the direction deadline. |
| `PayrollTerminalBenefitAssessmentController.php`, `PayrollTerminalBenefitAssessmentRequest.php`, Payroll `Routes/api.php` | Expose a validated assessment endpoint requiring pay-run calculation permission in the active HR workspace. |
| `PayrollTerminalBenefitsPage.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Provide the form, calculation breakdown, date and Finance guidance, and keyboard focus for results and errors. |
| `router.tsx`, `hrRouteEntitlements.ts`, `payrollNavigation.ts`, `endpoints.ts` | Integrate the screen with Payroll navigation and access checks. |
| `PayrollApiTest.php`, `PayrollTerminalBenefitAssessmentTest.php`, `PayrollTerminalBenefitsPage.test.tsx` | Exercise the calculation thresholds, evidence requirements, cash shortfall, deadlines, API authorization, and clearing stale previews. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document the preview and outstanding assessment and settlement workflows. |

## Verification

- The full UTC SQLite suite passed with 1,811 tests and 20,218 assertions.
- The focused Payroll suite passed with 45 tests and 1,007 assertions on SQLite and on a disposable MariaDB 10.4.32 instance.
- The HR, Payroll, and route-entitlement frontend tests passed with 88 tests in 11 files. TypeScript, scoped ESLint and Pint, the production build, scoped Markdown lint, and `git diff --check` passed.
- An authenticated Chrome session submitted a mixed calculation and confirmed LKR 48,000.00 concessionary retention, LKR 54,000.00 standard retention, LKR 102,000.00 total retention, LKR 5,408,000.00 remaining cash, and the 15 March 2027 direction date. Browser checks passed at 320 and 1440 CSS pixels. Scoped axe WCAG A/AA checks found zero violations, and the page had no horizontal overflow. Keyboard submission and validation focused the result and the error summary respectively. Editing an amount cleared the previous result.
