# Payroll posting scope and accounting dates

Tenant-wide payroll sent Finance a workspace ID of zero. This prevented a correctly configured tenant-wide run from posting. Payroll reversals also used PHP's calendar date. When the paying workspace had entered the next business day, a reversal could reach the earlier accounting period and bypass the closure for the applicable day.

| Files | Change |
| --- | --- |
| `PayrollJournalPostingService.php` and `PayRunExecutionService.php` | Preserve the paying scope when sending the payroll journal to Finance. Use the stored payout date for the journal and payroll loan deductions. Resolve the current business date for a reversal through the shared timezone service. |
| `PayrollPayRunController.php`, `payrollTypes.ts`, and `PayRunManagementPage.tsx` | Show the scheduled journal date on confirmation and the posted journal numbers in Pay runs. A reversed run shows its original journal and reversal. Posting and reversal give a confirmation after success and display Finance's restriction when blocked. |
| `PayrollEngineTest.php`, `PayrollApiTest.php`, and `PayRunManagementPage.test.tsx` | Verify real Finance posting and reversal for tenant-wide payroll, a configured workspace date across midnight, transactional rollback, and journal references in the list and page. |
| `docs/hr-user-guide.md` and `docs/notes/2026-12-07-hr-end-to-end-audit.md` | Describe the integrated workflow and its verification. |

The change uses the existing Finance posting profiles, accounting-period authority, and journal linkage. It requires no schema migration.

## Verification

- The SQLite HR, payroll, Finance, and architecture profile passed 224 tests with 5,906 assertions. The HR, payroll, and Finance profile on MariaDB 10.4.32 passed 214 tests with 5,859 assertions. These cover rollback of journal, payslip, adjustment, and loan changes when Finance refuses a date, and successful retry after reopening the correct period.
- The HR and payroll frontend tests and the Finance accounting-period page tests passed 59 tests in ten files. Focused ESLint, focused TypeScript, focused Pint, the production build, and `git diff --check` passed. The project-wide TypeScript run exhausted available memory. The focused compiler run checked the changed modules and their dependencies.
- Chrome used the real Finance services to reject posting and reversal in closed accounting periods, reopen each period in Finance, and then post and reverse payroll. The original and reversal journal numbers appeared on the same Pay runs row. Four states at 320 or 1440 CSS pixels had zero axe violations and no horizontal overflow. The persisted fixture contained exactly two linked balanced journals and four ledger entries with matching accounts and swapped debits and credits.
- Production posting profiles, accounting calendars, and existing journals remain deployment verification items. The disposable MariaDB process was shut down. Its data directory remains in ignored test storage after automated policy blocked recursive deletion.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
