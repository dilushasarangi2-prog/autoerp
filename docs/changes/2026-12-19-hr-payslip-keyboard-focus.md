# Keep payslip keyboard actions ready when the statement opens

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Finding and resolution

The combined HR and Payroll frontend verification caught an intermittent failure when opening the annual APIT review with Enter. The payslip focused its statement in a passive effect after rendering the review button. The pending focus could pull the keyboard off the button during activation.

`EmployeePayslipPage.tsx` now focuses a newly selected statement as part of its layout. Rendering updated details for the same payslip preserves the user's focus. The modal continues to return focus to the review button on close.

## Verification

- All 86 HR and Payroll frontend tests passed after the change. The existing keyboard tests cover opening the statement and annual review, reviewer permissions and payroll coverage, and restoring focus on Escape.
- Chrome opened a paid payslip and its annual APIT review by keyboard, received a successful response from Laravel, and restored focus after Escape at 320px and 1440px. The browser rehearsal used the project's PHPUnit application key for the disposable fixture.
