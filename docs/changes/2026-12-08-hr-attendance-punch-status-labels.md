# HR attendance punch status labels

## Context

Daily Attendance called every empty clock field missing. It displayed the same warning for a shift awaiting clock-out, an approved leave day, and an actual clock-out anomaly. This made the records list disagree with the attendance review queue.

| Files | Changes |
| --- | --- |
| `AttendanceManagementPage.tsx` | Shows **Awaiting clock-out** or **Awaiting punches** for open records awaiting attendance. Shows missing-punch text for matching anomalies. Keeps the manager's correction action tied to the backend review state. |
| `AttendanceManagementPage.test.tsx` | Checks an overnight record awaiting clock-out, a genuine clock-out anomaly, approved leave, and an open row with no punches. |
| `docs/hr-user-guide.md` | Explains the statuses and the correction action. |

## Verification

- The new component test reproduced the misleading label before the change. It passed with the other 11 attendance page tests after remediation.
- The focused HR and payroll frontend suite passed 48 tests in nine files.
- The full frontend suite passed 863 tests in 192 files after the attendance status changes.
- TypeScript, ESLint, and the production Vite build passed. Chrome verified the four attendance states from the authenticated list, opened a genuine correction with the keyboard, and checked the layouts at 320 and 1,440 CSS pixels. The focused axe-core scan reported zero violations.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
