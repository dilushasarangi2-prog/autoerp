# Calendar-month payroll withholding

## What changed

Regular pay previously applied the tax table to each run. In a disposable rehearsal, two weekly payments of 600.00 each used the full synthetic relief of 1,000.00 and both withheld 0.00. A 10% bracket on the combined pay calculated 20.00 in withholding.

Payroll setup now offers a calendar-month basis for regular pay. The service groups standard and correction runs by payout date and calculates the difference between the total amount due and the amount already withheld. A workspace table applies within that paying workspace. A shared table applies across the tenant. Existing tables default to the pay-run basis, and bonus and supplementary runs use their reviewed assessments.

Tax tables can calculate withholding before or after employee contributions. The earlier calculation always subtracted contributions from the taxable amount. With the synthetic bracket and relief, a payment of 1,200.00 subject to a 96.00 contribution produced 10.40 in withholding. Applying the same tax table before contributions calculates 20.00. Both settings still deduct the employee contribution from net pay. Legacy tables keep their previous calculation until configured.

`PayrollMonthlyWithholdingService`, `PayrollCalculationEngine`, and `PayRunExecutionService` save the calculation evidence and verify it again before approval and posting. The new payroll migrations create tables for the tax table policy and each payslip's monthly evidence using tenant-qualified keys. The evidence links each payment to the prior payslip it used. A change of basis with incompatible paid history, a payout that precedes another posted payout, or a reversal with a paid dependent run returns guidance for reconciling the affected payments.

Payroll review reads the eligible structures and salary assignments with shared locks before locking the employees. Separate locking queries let a waiting reviewer see payments committed by the transaction that previously held the employee lock.

The tax table controller and editor expose the basis and identify a duplicate code on the Code field. The pay-run page shows calculation and recovery messages. The payslip shows the withholding month. Cumulative taxable pay and withholding stay in the calculation record so a workspace payslip cannot expose amounts previously paid through another workspace. The payroll guide describes configuration and the recovery workflow.

## Verification

- The payroll regression covers two approvals in the same month, a stale approval at posting, a same-day payout chain, rejecting either basis change during a paid month, a fresh accumulation in July, and reversal in dependency order. It also verifies that a change to the taxable pay basis makes an approved per-run calculation stale.
- The payroll API tests cover persistence of both settings, duplicate codes, and payslip output that exposes the month only.
- A disposable copy with existing payroll passed migration, rollback, and reapply. All historical run and payslip amounts, states, and journal links compared equal. The architecture, migration baseline, and historical retention tests passed.
- A two-connection MariaDB rehearsal initially let both approved payments post with 0.00 withholding. After changing the review queries, the waiting connection read the first committed payment and rejected its stale approval. Only the first connection posted a journal.
- Chrome exercised the tax table editor, duplicate-code feedback, two approved weekly runs, a stale posting attempt, reversal and replacement of the unposted run, and the blocked reversal of the first posted run. It verified the payslip view and detected zero axe WCAG A/AA violations and no horizontal overflow in the scoped checks at 320 and 1440 CSS pixels. A direct check of the disposable database confirmed 0.00 and 20.00 withheld, employee contributions of 48.00 on each payment, 532.00 net pay on the second payment, linked evidence for 1,200.00 in cumulative taxable pay, and two posted journals with 600.00 on each side.

- The complete SQLite suite passed with 1,800 tests and 19,910 assertions. The payroll suite passed with 34 tests and 749 assertions on both SQLite and MariaDB. The focused frontend suite passed with 66 tests. TypeScript, Vite, Pint, focused ESLint, and `git diff --check` passed.

## Open verification

Production table selection and the employer's contribution treatment still require verification. Calendar-month regular withholding is one published Sri Lankan APIT workflow. Employee tax classifications, selection by statutory assessment year, and separate payment categories remain open in the HR audit. [How to apply APIT Table 01](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%201/02.%20APIT_2526_Table_01_Text.pdf) · [Inland Revenue APIT tables](https://www.ird.gov.lk/en/publications/SitePages/apit_tax_tables.aspx)
