# Record reviewed employee tax identity

## Outcome

The employee profile previously treated all identification as general HR documents. It had no reviewed tax identity for APIT reporting. The Inland Revenue Department requires employee TINs in Schedule 01 from 2025/2026, and the T-10 asks for the employee's full name, TIN, and NIC. The APIT filing guidance distinguishes NICs from passports. [IRD employee TIN notice](https://www.ird.gov.lk/en/Lists/Latest%20News%20%20Notices/Attachments/764/SEC_PN_APIT_2026-01_E.pdf#page=1) · [IRD tax deduction certificate](https://www.ird.gov.lk/ta/Downloads/Forms_APIT_Doc/APIT_T10_2526_EST.pdf#page=1) · [IRD filing guidance](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_e-Ser_Guide_Common_25_26.pdf#page=4)

The employee's **Documents** tab now lets an authorized reviewer enter the full name from tax records, nine-digit TIN, NIC or passport, and an evidence reference. The reviewer confirms they checked the source documents. The API masks identifier numbers and records the reviewer and recording time. Correction and withdrawal append versioned records. A withdrawn identity has no current usable numbers. The full name, numbers, evidence reference, and withdrawal reason are encrypted in the database. Authorized reviewers can read the reference and withdrawal reason in **Review history**.

Access uses the authenticated workspace plus employee viewing and `hr.employees.tax-identity.manage`. Deploy the new table and synchronize the tenant permission catalogue using the existing `tenant:permissions:sync` command. Custom roles need the new permission. Existing document records require individual review before they can serve as tax identity evidence. The workflow records the employee's evidence for subsequent reporting. T-10 generation, service, and the legal-employer scope of cross-workspace payroll remain open.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_18_110001_create_hr_employee_tax_identity_revisions_table.php`, `HrEmployeeTaxIdentityRevision.php`, `HrEmployee.php`, `EmployeeTaxIdentityType.php` | Add encrypted employee tax identity revisions with same-tenant references and immutable history. |
| `EmployeeTaxIdentityRequest.php`, `EmployeeTaxIdentityController.php`, `EmployeeTaxIdentityService.php` | Validate reviewed inputs, check the employee and workspace, require the current version, and return masked results. |
| `HrAuthorizationService.php`, `Hr/Routes/api.php`, `hrPermissions.ts` | Provide a separate permission for reviewing tax identity. |
| `EmployeeDocumentTab.tsx`, `EmployeeTaxIdentity.tsx`, `hrApi.ts`, `hrTypes.ts` | Add the review, replacement, withdrawal, and history flows to employee documents. |
| `EmployeeTaxIdentityTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Verify access and retention, and document the workflow. |

## Verification

- The full UTC SQLite suite passed with 1,816 tests and 20,901 assertions before the final history display change. The subsequent focused HR, schema, and tenant-isolation checks passed with 16 tests and 499 assertions, including the history additions.
- The HR, Payroll, and schema suite passed on disposable MariaDB 10.4.32 with 178 tests and 3,572 assertions. The final focused HR and schema checks passed with 16 tests and 499 assertions on the same engine.
- The HR, Payroll, and route-entitlement Vitest suite passed with 90 tests in 11 files. TypeScript, scoped ESLint, PHP Pint, and the production build passed.
- Chrome recorded, replaced, and withdrew a synthetic identity and displayed the evidence reference and withdrawal reason in history. Scoped axe and layout checks passed for the review form, masked summary, and history at 320 and 1,440 CSS pixels and for withdrawal at 320 CSS pixels. The keyboard workflow restored focus after withdrawal. Disposable database readback confirmed that all three revisions remained and the latest held no usable identity.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
