# Review payroll evidence before preparing an APIT certificate

## Outcome

Payroll now provides an APIT certificate review from a paid payslip in the original paying workspace. The IRD's amended 2025/2026 T-10 separates taxable cash and non-cash benefits, employer-paid APIT, excluded benefits, deductions, and actual remittances. It adds a separate salary arrears credit field and notes that employees use the certificate even when deductions total zero. Section 87 governs certification by the withholding agent, so a workspace view requires a separate check of the legal employer's full coverage. [IRD forms register](https://www.ird.gov.lk/en/Downloads/SitePages/Forms.aspx) · [Amended IRD tax deduction certificate](https://www.ird.gov.lk/en/Downloads/Forms_APIT_Doc/APIT_T10_2526_AMD_EST.pdf) · [Inland Revenue Act, section 87](https://www.ird.gov.lk/ta/publications/Acts_Income%20Tax_2017/IRA_Cons_Act_-_2025_Changes.pdf#page=91)

The review groups paid payroll by payout date from April through March. It reconciles saved lines with payslip totals and the original posted Finance journal. It includes active, confirmed APIT matches through the current workspace business date, including an April remittance matched to March payroll. When saved payroll evidence is incomplete or inconsistent, it flags the affected payslip and suppresses assessment totals. [IRD APIT remittance guidance](https://www.ird.gov.lk/en/Type%20of%20Taxes/SitePages/Advance%20Personal%20Income%20Tax%20%28APIT%29.aspx)

The review shows masked employer and employee TINs, the service span recorded in payroll, evidence to check, and paginated source payslips. It requires payslip or Payroll view access, the dedicated `payroll.apit-certificates.review` permission, and access to the paying workspace. Existing tenants can synchronize their permission catalog with `php artisan tenant:permissions:sync`. Custom roles need an explicit grant. The change requires no schema migration.

The scope is certificate preparation for the records in the selected paying workspace. Official issuance and delivery, effective-dated legal employer coverage, employment declarations, employees without paid payslips, and terminal-benefit coverage require further work. The review uses current legal profiles, so a future issued certificate needs to retain the legal details and evidence used at issue. The 2026 amendment also requires withholding agents to deliver the certificate free of charge. [Inland Revenue (Amendment) Act No. 11 of 2026, section 15](https://www.ird.gov.lk/en/publications/Acts_Income%20Tax_2017/IR_Act_No_11-2026_E.pdf#page=15)

## Files changed

| Files | Change |
| --- | --- |
| `PayrollApitCertificateReview.php`, `PayrollApitCertificateReviewController.php` | Scope and reconcile assessment-year payroll, protect the response, and identify missing evidence. |
| `PayrollAuthorizationService.php`, `app/Modules/Payroll/Routes/api.php` | Register the review permission and expose the authorized paid-payslip endpoint. |
| `ApitCertificateReview.tsx`, `EmployeePayslipPage.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Present the review from a paid payslip with keyboard-accessible access to source records. |
| `PayrollApitRemittanceWorkflowTest.php` | Verify March payroll and April remittance, exact decimal amounts, masked tax identifiers, pagination, and permission and workspace boundaries. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document how to review the evidence and track the remaining certificate workflows. |

## Verification

- The full UTC SQLite suite passed with 1,818 tests and 20,983 assertions.
- The focused APIT remittance and certificate workflow tests passed on SQLite with 2 tests and 122 assertions.
- The HR, Payroll, Finance, and schema suite passed on disposable MariaDB 10.4.32 with 254 tests and 7,163 assertions.
- The HR, Payroll, and route-entitlement Vitest suite passed with 91 tests in 11 files.
- Chrome verified masked identities, reconciled amounts, review notes, source records, and focus restoration after closing the dialog. Scoped axe and layout checks passed at 320 and 1,440 CSS pixels with the source records collapsed and expanded.
- TypeScript, repository-wide ESLint, scoped PHP Pint, the production build, Markdown lint, and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
