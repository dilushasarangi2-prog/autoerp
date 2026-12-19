# AutoERP HR, Attendance, Leave, Shift & Payroll — User Guide

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

This guide provides step-by-step instructions for every HR, Attendance, Roster, Leave, Biometric Device, and Payroll feature implemented in AutoERP. All navigation paths, permissions, screens, and workflows below match the active application.

---

## 1. Prerequisites & Access Control

Before using HR or Payroll features:

1. Ensure your tenant has the **HR** module enabled (`hr`).
2. Select an active **Tenant** and **Organization Unit** in the workspace header.
3. Your user role must hold the appropriate granular permissions:
   - **Employees & Master Data:** `hr.employees.view`, `hr.employees.create`, `hr.employees.update`, `hr.employees.delete`, `hr.master-data.view`, `hr.master-data.manage`
   - **Shifts & Rosters:** `hr.shifts.view`, `hr.shifts.manage`
   - **Attendance:** `hr.attendance.view`, `hr.attendance.punch`, `hr.attendance.regularize`, `hr.attendance.manage`
   - **Leaves:** `hr.leaves.view`, `hr.leaves.apply`, `hr.leaves.manage`
   - **Biometric Devices:** `hr.biometric.view`, `hr.biometric.manage`, `hr.biometric.sync`
   - **Payroll:** `payroll.view`, `payroll.components.manage`, `payroll.structures.manage`, `payroll.assignments.manage`, `payroll.tax-tables.manage`, `payroll.statutory-rules.manage`, `payroll.periods.manage`, `payroll.pay-runs.calculate`, `payroll.pay-runs.approve`, `payroll.pay-runs.pay`, `payroll.pay-runs.reverse`, `payroll.payslips.view`, `payroll.adjustments.manage`, `payroll.loans.manage`

---

## 2. Master Data & Employee Management

### 2.1 Managing HR Master Data

Navigate in the sidebar under **Human Resources** to any master data view:

- **Departments** (`/hr/employees?view=departments`)
- **Designations** (`/hr/employees?view=designations`)
- **Employment Types** (`/hr/employees?view=employment-types`)
- **Skills** (`/hr/employees?view=skills`)
- **Certifications** (`/hr/employees?view=certifications`)
- **Licenses** (`/hr/employees?view=licenses`)

On each master data panel, users with `hr.master-data.manage` can create, edit, and delete master records used across employee profiles.

### 2.2 Creating & Managing Employees

1. Go to **Human Resources → Create Employee** (`/hr/employees/create`) and fill out the **Profile** section. Use the other sections to add optional related records. Review, edit, or remove each record before choosing **Create employee**. AutoERP saves the profile and related records together.
2. Go to **Human Resources → Employees** (`/hr/employees?view=employees`) to search, filter, and open an employee's detail page (`/hr/employees/:id`) or edit page (`/hr/employees/:id/edit`).
3. Inside an **Employee Detail** page (`/hr/employees/:id`), use **Employee profile sections** on a phone or the tabs on a wider screen. The address bar follows the selected section, so you can bookmark it or return with the browser’s Back button. Use the profile sections to manage:
   - **Contacts**, **Addresses**, **Documents**
   - In **Documents**, upload or replace a PDF, JPEG, or PNG up to 10 MB. Use **Download** to retrieve the file. Files uploaded with a leave application are available through that application.
   - In **Documents**, choose **Record tax identity** under **Sri Lanka tax identity**. Enter the verified full name, TIN, and NIC or passport number with a reference to the source documents. If review confirms registration is unnecessary for the relevant assessment year, select **TIN is not required for this assessment year** and record the start year, basis, and evidence reference. Use **Review replacement** to update the details when the evidence or assessment year changes. **Withdraw review** removes the identity from current use and keeps the earlier reviews available in **Review history**. The employee screen masks identifiers. Access requires employee viewing and `hr.employees.tax-identity.manage`. [Amended T-10 form](https://www.ird.gov.lk/en/Downloads/Forms_APIT_Doc/APIT_T10_2526_AMD_EST.pdf) · [December 2026 registration Gazette](https://www.treasury.gov.lk/api/file/52d6f0c5-a195-4b64-9ebf-893908a83ebd)
   - **Skills**, **Certifications**, **Licenses**
   - **Rates** (append-only compensation rate history; rates are create-only to preserve audit history)
   - **Availability** and **Status History**. Use **Change employment status** in the employee profile to record a status change and its reason. The system shows the allowed transitions and records each change in history.
   - To terminate employment, choose **Terminated** and enter the **Last employment day**. That day counts as part of employment. If a terminated profile has a missing date, choose **Record last employment day** and enter the date from the employee's records. Both actions appear in **Status History**.
   - **Badges & Credentials** lists RFID cards, NFC tags, barcodes, and registered mobile device UUIDs. Use the pagination controls to browse older credentials. A revoked credential cannot be reactivated. A selected expiry date ends at 23:59:59 in the workspace timezone.

Roster, attendance, leave, and payroll setup use the same section navigation. Shared links open the requested section when your permissions allow access.

Use **Manage availability** from the profile editor to open **Availability**. Choose **Ongoing** to change the default status, **Specific date** to record an exception for one day, or **Time window** to block staffing between two times in the workspace timezone. The latest specific-date record governs that date. A timed block still applies during its window. Use **Availability history** to review older records. If another user changes the employee first, choose **Reload availability** to review the latest status while keeping your availability draft.

When editing the employee profile, use **Reload employee** to discard stale profile edits and review the latest employee record. **Cancel** returns to the profile section you opened and asks before discarding unsaved edits.

Use **Change employment status** for an employee with leave balances or payroll salary assignments. Their profile stays available for the related records and payroll history.

Moving the **Joined date** earlier or extending or clearing the **Last employment day** can bring previously excluded shifts into effect. If the new dates would create an overnight overlap, the form shows the affected handoff and keeps your draft. Resolve the conflict in **Roster & Shifts** before retrying the employment change.

---

## 3. Shift Roster & Scheduling (`/hr/roster`)

Navigate to **Human Resources → Roster & Shifts** (`/hr/roster`).

### 3.1 Viewing the Roster Grid

- Set **From** and **To**, enter an employee name or number if needed, then click **Apply filters**. The grid opens to the current Monday-to-Sunday week.
- Cells display:
  - The shift code, start time, and clock-out time. **Ends next day** marks a clock-out on the following date.
  - **Off** for rest days
  - **Holiday Name** (purple badge) when a Holiday Calendar entry applies
  - **Outside employment** for dates before the employee joined or after the last employment day
  - **Finalized** when the grid displays a retained shift from before an employee profile change
  - **Cover needed**, **Review cover**, or **Review swap** when a participant is unavailable or a shift extends outside their employment dates. Open the matching reallocation or swap list to see which part of the arrangement needs review.

### 3.2 Assigning a Shift

1. Click **+ Assign Shift** (requires `hr.shifts.manage`).
2. Select the **Employee** and **Shift**. Search shifts by code or name, or use **Load more** to browse additional results.
3. Choose **Assignment Type**:
   - **Specific Single Date:** Assigns a one-off shift on a single date.
   - **Date Range:** Assigns a shift across `Start Date` to `End Date`.
   - **Weekly Recurring Day** assigns a shift for a chosen day of the week. Use **Effective from** and **Effective through** to limit the schedule to an optional date range.
4. Submit to update the roster. Specific dates and ranges must fall within the employee's employment and pass approved-leave checks. Assignment changes cannot create or extend an overnight overlap with another scheduled shift, existing cover, or an approved swap. A shift can end at the next shift's start. Check the dates in the conflict message, including when cancelling an override would reveal an earlier schedule.
5. An assignment change must preserve the schedule on finalized attendance dates. To stop a recurring assignment while keeping its closed dates, edit its end date. Existing open attendance refreshes when a schedule changes. If an approved manual attendance correction protects that schedule, review the correction before changing it.

### 3.3 Requesting a Shift Swap

1. Open **Shift Swaps** and click **Request Swap**. Employees with roster access can request a swap for their linked employee record. Shift managers can also start a request from the roster toolbar.
2. Select the **Requester Employee**, **Target Employee**, **Swap Date**, **Target Swap Date**, and enter a **Reason**.
3. Submit the swap request. The list and confirmation dialogs show the hours each employee offers. The target peer can respond first, followed by the manager. Both staff members must be available for their incoming hours, including overnight hours, and their shifts on adjacent dates must fit. If either offered shift changes before approval, withdraw or reject the old request before submitting a new one. Use **Shift Reallocations** to change a shift assigned as cover.
   - A swap requires open attendance on both dates. When a date closes after the peer accepts, the manager can still reject the request.
4. A shift manager can choose **Reverse approved swap**, enter the reason, and select **Restore shifts**. This restores eligible shifts dated after today in the swap workspace. The original approval stays in the history. A side with elapsed dates or recorded attendance keeps its approved schedule. If a restored shift would overlap a handoff, correct the roster and retry.

### 3.4 Reallocating Absent Cover

1. Open **Shift Reallocations** and click **Assign shift cover**.
2. Select the **Reallocation date**, **Cover shift**, **Absent employee**, **Cover employee**, and **Reason**. Choose **Assign cover** to save.
3. The cover employee must be available throughout the shift. Overnight shifts check both dates, including recorded availability, approved leave, and overlapping shifts. Approved swaps keep both agreed assignments. Choose a different cover arrangement if either participant has an approved swap that day.
4. Choose **Edit** to change the date, shift, or participants, or **Remove** to end the arrangement. These actions can restore the original shifts for either employee. If a restored shift overlaps an overnight handoff, review the two dates shown, correct the roster, and retry. A rejected edit keeps your draft.
5. The list flags changes in employment, approved leave, or availability that affect an existing arrangement. Overnight cover checks the hours worked on both dates. Review and replace the cover employee when staffing is still needed.
6. A cover arrangement marked **Attendance finalized** is read-only. New cover and changes to an existing arrangement require open attendance for the affected dates.

### 3.5 Defining Shifts and Breaks

1. Open **Shifts & Breaks**. Use **New shift** or **Edit** to configure start and end times, grace periods, and attendance thresholds. A timing edit that would introduce or extend an overnight overlap shows the affected dates so you can correct the draft.
2. Open the shift's **Breaks** action and use **Add Break**. Enter the duration and choose whether the break is paid or mandatory. Use distinct scheduled windows when breaks of the same punch type have different paid settings. Attendance uses the matching window when the break-out time falls within exactly one of them.
3. On a shared shift, workspace-specific breaks apply to attendance in that workspace. Tenant-wide break definitions are available in each workspace.
4. Shift hours, attendance rules, and breaks must preserve finalized attendance. If a template is already used on a finalized date, create a replacement shift and assign it to the dates that need the new rules.

Use **Holiday Calendars** to maintain holidays and **Rotations & Assignments** to manage repeating patterns and their assignments. Search rotations by code or name when selecting one. Changing cycle length, steps, anchor dates, dates of coverage, or active status checks ordinary shifts, overnight cover, and approved swaps. An overnight overlap can first appear after several cycles. If the form reports a conflict, use the dates it shows to review the handoff. Shortening a cycle removes steps beyond the last day. These settings feed into the roster, attendance calculations, and leave management.

Select **View holidays** to jump to a calendar's dates. New holidays start within that calendar's year. Moving or removing a holiday, replacing the default calendar, or adding a workspace calendar can bring scheduled shifts back into effect. If the change would create or extend an overnight overlap, adjust the affected shifts before saving the calendar change. The form keeps your edits when the server rejects a change.

Calendar and rotation changes preserve finalized dates and refresh affected open attendance. For ongoing rotation assignments, use an end date to change future coverage while preserving the finalized portion.

When an employee's employment dates, status, department, or workspace changes, the roster retains affected finalized days in their original workspace and department. A **Finalized** label identifies those retained days. Dates outside the selected workspace or department have blank cells. Open days use current employee details.

---

## 4. Attendance & Multi-Method Time Tracking (`/hr/attendance`)

Navigate to **Human Resources → Attendance** (`/hr/attendance`).

### 4.1 Quick Web Clock-In / Clock-Out

- Users with `hr.attendance.punch` can choose an employee and use **Clock In**, **Start Break**, **End Break**, and **Clock Out**. Staff without attendance management permission can record punches for their own profile.

### 4.2 Daily Attendance Records and Adjustments (`Daily Records` tab)

1. Set **From** and **To**, then click **Apply dates**. Use the employee filter to narrow the results.
2. Review daily **Clock In**, **Clock Out**, **Worked Minutes**, **Overtime Minutes**, and **Status** (`present`, `absent`, `half_day`, `late`, `on_leave`, `holiday`, `rest_day`).
   - **Awaiting clock-out** appears after an employee clocks in while the record is still open for the next punch. **Awaiting punches** appears when an open record has no clock-in yet. A missing punch that needs review is shown with **Correct punches** for managers.
3. Click **Request Regularization** and enter the corrected time for each missing punch. If both punches are missing, enter both times. For overnight shifts, select the next day for the clock-out where applicable. The proposed times must have already occurred.
4. **Direct Adjust (Managers):** Users with `hr.attendance.manage` can click **Adjust** on a record to set `new_status`, `new_worked_minutes`, `new_overtime_minutes`, and an `adjustment_reason` (creates an immutable `HrAttendanceAdjustment` audit record).

### 4.3 Regularization Approvals (`Regularization Requests` tab)

- Managers with `hr.attendance.manage` review pending employee regularization requests and click **Approve** or **Reject**.
- A direct adjustment keeps the reviewed status and worked time in effect while new punches are recorded. Open **Review punches** on a manually adjusted record to compare the recorded evidence. Managers can enter a reason and choose **Use recorded punches** to recalculate an open record. The original adjustment and recalculation both appear in the attendance audit history.

### 4.4 Attendance Anomalies

1. On **Attendance Anomalies**, select a date and click **Scan attendance**. The scan reports how many records it checked and how many anomalies it found.
2. Click **Correct punches** on an open record. Enter the required clock time and a reason. For an overnight shift, select the next date for the clock-out.
3. An incorrect-time correction replaces only the first clock-in or last clock-out you amend. The original punches remain in the audit history. Review the punch sequence if a corrected time overlaps another recorded punch.
4. Use **Lock Period** when attendance is ready to finalize. Finalized dates reject new evidence and corrections. The period may end today or on an earlier date.

### 4.5 QR Kiosk

1. Select an active **Attendance Kiosk** from the dropdown.
2. The terminal displays a QR code that refreshes at the configured interval.
3. Employees scan the current QR code and sign in to record an attendance punch. Use a kiosk assigned to the current workspace or shared across the tenant.

Managers set up terminals in **Geofences & Kiosks**. Create a geofence with its coordinates and radius, then use **Linked geofence** on the kiosk form to search by name or code. Both lists have page controls for larger workspaces.

### 4.6 Two-Phase Batch Import — CSV / Excel `.xlsx` (`Import` Tab)

1. Upload a `.csv`, `.txt`, or `.xlsx` file (or paste CSV content directly).
   - Use `employee_number,date,time,punch_type,notes`. The older `employee_code` header also reads the employee number shown on the profile. Excel serial dates and times are normalized automatically.
2. Click **Preview import** and review the employee matches and times. The preview opens on rows with errors when any are present. Clear **Show errors only** to review all rows. Correct ambiguous employee numbers, nonexistent times, and future punches before previewing the updated file. Times without an offset use the employee's workspace timezone. For a repeated clock time, include the offset from the source, such as `01:30:00-04:00`.
3. Once all rows pass validation, click **Import punches**. The result shows how many punches were recorded and how many duplicates were skipped.

### 4.7 Additional Capture Channels (API / Hardware)

- **Mobile GPS:** `POST /api/v1/hr/attendance/capture/mobile` (validates coordinates against configured `HrAttendanceGeofence` radius).
- **RFID Smart Card:** `POST /api/v1/hr/attendance/capture/rfid` (`card_uid`).
- **NFC Tag:** `POST /api/v1/hr/attendance/capture/nfc` (`tag_uid`).
- **Barcode Badge:** `POST /api/v1/hr/attendance/capture/barcode` (`barcode`).
- **Unified Capture Endpoint:** `POST /api/v1/hr/attendance/capture` with `capture_method` parameter.

---

## 5. Biometric Devices & Hardware Sync (`/hr/biometric-devices`)

Navigate to **Human Resources → Biometric Devices** (`/hr/biometric-devices`).

1. **Register a Device:** Add a biometric terminal specifying `device_code`, `name`, `protocol` (`zkteco_push`, `zkteco_socket`, `hikvision_isapi`, `dahua_cgi`, `usb_import`, `generic_webhook`), IP/port or webhook config.
2. **Health Check & Sync:**
   - Open **Diagnostics** to test connectivity for polling terminals or review the most recent contact from push terminals. Webhook diagnostics show when the last event arrived.
   - Click **Sync** to pull attendance logs from the device. Compare the number retrieved with the numbers applied, skipped as duplicates, unmatched, and failed.
   - Use **Upload** on an enabled USB import device to import a ZKTeco `.dat` or CSV attendance export up to 5 MB. Review the result for unmatched punches and invalid rows.
3. In **Users**, link a device PIN and optional card number to an employee in the current workspace. Search by PIN, card number, employee name, or employee number. Use **Edit** to update a mapping.
4. In **Logs**, filter by the workspace punch date or sync status and read the reason next to any failed entry. After you resolve a mapping or attendance issue, select **Retry unmatched or failed punches** in **Users**. Failed punches that already have an employee keep their original attribution. A terminal with an existing mapping can accept earlier punches for a former employee if their recorded employment dates cover the work day and the attendance period is open.

---

## 6. Leave Management (`/hr/leaves`)

Navigate to **Human Resources → Leave Management** (`/hr/leaves`).

1. **View balances and requests.** Employees see their own balances, requests, and comp-off claims. Leave managers can review records within their workspace and filter by employee.
2. **Apply for Leave:**
   - Click **+ Apply for Leave** (requires `hr.leaves.apply`).
   - Choose **Employee**, search **Leave Type** by code or name, and enter the dates, duration, and reason. Use a fraction of the scheduled workday for hourly leave. Two hours of an eight-hour shift is 0.25 day.
   - Upload a PDF, JPEG, or PNG up to 10 MB, or choose an employee document with an uploaded file. An application requiring evidence needs an actual file. The applicant and authorized leave managers can download it from the request.
   - The system rejects overlapping leave requests and applications that exceed the available paid leave or compensatory balance.
3. **Approve / Reject / Cancel Leave:**
   - Managers (`hr.leaves.manage`) click **Approve** or **Reject** on pending requests. Approval checks the employee's current employment dates and workspace. If the employee transferred, a manager in the original workspace can reject or cancel the pending request to release its reservation.
   - Applicants can cancel their own pending or approved requests. Leave managers can cancel requests in their workspace. Cancelling approved leave restores the balance and recalculates attendance for the affected open dates. **Cancellation details** shows who cancelled the request, when, and why. The original approval note remains available.
4. **Claim Compensatory Off (Comp-Off):**
   - Click **Claim Comp-Off**, select the **Employee** and **Date worked**, enter **Claimed days** from 0.50 to 1.00 and describe the **Duties performed**, then submit for manager approval.
   - Approval checks that the attendance record still shows work on an eligible holiday or rest day. If attendance was corrected, review the records before retrying or rejecting the claim. The claim displays the reason when approval fails.
   - The employee must be able to use the `COMP_OFF` leave type in their workspace. An existing workspace-specific type supports claims only for that workspace. A tenant-shared type supports every workspace.

Use **Leave Types** and **Leave Policies** to configure available leave, accrual, eligibility, and effective dates. A workspace policy can reference records available in its own workspace or shared across the tenant.

After an employee moves, the new workspace can see balances for leave types shared across the tenant. Balances for workspace-specific leave types stay visible in the workspace that owns them.

Use the exact `COMP_OFF` code for compensatory off. The leave type form sets it up as paid and compensatory, and those settings support earning, using, and expiring credit. The display name is editable after balances are recorded.

---

## 7. Payroll Management

Navigate under **Payroll** in the sidebar:

### 7.1 Payroll setup (`/payroll/structures`)

- Use **Components** to configure earnings, non-cash benefits, and deductions. Choose whether each earning or benefit is taxable and whether it contributes to the statutory base.
- For a regular benefit provided in kind, choose **Non-cash benefit** and enter the reviewed value in **Structures** using the regular pay-period calculation rules. Use the applicable tax and contribution settings. Payroll shows the value separately on the payslip and uses taxable benefit values for withholding. Net pay and the salary journal use cash earnings for the payout. [IRD Table 01](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%201/02.%20APIT_2526_Table_01_Text.pdf) · [IRD non-cash benefit valuation](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Non%20Cash%20Benefits/SEC_2023_E_02.pdf)
- Use **Structures** to arrange components in calculation order, choose a pay cycle, and enter fixed amounts or percentages. A percentage can use basic salary or a component listed earlier in the same structure.
- Enter salary and payroll amounts in the tenant’s base accounting currency. If an existing structure shows a different currency, verify the salary amounts before assigning a base-currency structure. Payroll checks the recorded currency before calculating, approving, or posting a regular run.
- Use **Assignments** to select an employee and an active structure, set their compensation, and record effective dates. A regular pay run needs one assignment covering all dates the employee was employed within the pay period. For a rate change, align the new start with a pay period boundary and end the previous assignment the day before.
- Use **Tax tables** to record approved rates in ascending, non-overlapping brackets. Leave the upper threshold empty on an open-ended final bracket. Set **Effective from** to the date the schedule begins applying to payouts. Keep earlier schedules active for historical payouts. Each workspace may have one active table starting on a given date. Payroll selects the latest applicable start date across workspace and shared tables and prefers the workspace table when the dates match. Existing year-only tables start on January 1 of their recorded year.
- For a schedule that multiplies the full taxable pay by the rate in its matching band and subtracts a fixed amount, choose **Rate on full taxable pay** under **Calculation method**. Enter the published upper thresholds, starting with a first band at zero. Each following lower threshold must equal the previous upper threshold. Payroll includes that boundary in the lower band. Leave the final upper threshold empty and enter a **Fixed deduction** for every band, including zero where applicable. Use the fixed amounts from the approved schedule, including any relief already built into those amounts. The posted payslip shows the recorded rate and fixed deduction.
- For a table that applies to regular pay over a calendar month, choose **Calendar month** under **Withholding basis** and set its effective date to the first day of a month. Payroll groups payments by their payout dates. A workspace table covers that paying workspace. A shared table covers the tenant. Payroll calculates the tax due on the employee’s total regular taxable pay for the month and subtracts the amount already withheld. The payslip shows the withholding month. Supplementary and bonus runs continue to use their reviewed assessment.
- Use **Taxable pay basis** to record whether the tax table assesses pay before or after employee contributions. Both options still deduct the employee contributions from net pay. Set the basis before posting the first payment under that calendar-month table.
- Choose **Employee assignments only** when creating a tax table reserved for reviewed employee cases. In **Employee withholding**, select the employee and table, enter the effective dates, and record the assessment reference. The assignment applies on payout dates in that range. Set an end date when it should finish. If an employee transfers while an assignment is in force, review the applicable treatment in the new paying workspace before calculating payroll there.
- For a reviewed Sri Lankan APIT cumulative assessment, choose **Assessment year (April to March)** and enter the approved table starting April 1. In **Employee withholding**, assign it from the date the cumulative treatment applies. The assignment ends on March 31. Choose a shared tax table when the tenant is the paying employer across workspaces. A workspace schedule uses that workspace’s payroll history.
- Use **Add opening balance** for verified income and tax previously deducted outside AutoERP, such as amounts from a prior employer’s T-10. Enter the period end and the source reference. Use only amounts before the assignment starts and exclude payments already in AutoERP. Payroll adds eligible paid salary and off-cycle earnings, including bonuses, and credits the recorded withholding once. Where withholding already covers the assessment, the run deducts zero. Any year-end adjustment requires separate review.
- For approved employer-paid APIT on regular earnings, create an **Employer-paid APIT (calendar month)** schedule with the applicable rates and fixed deductions. Assign it under **Employee withholding** and record the employer’s undertaking as the assessment reference. Payroll shows the employer’s APIT separately from employee deductions and keeps the calendar-month calculation history.
- Use **Contributions** to configure approved employee and employer rates. A rule can use basic salary only or basic salary plus the earnings marked as eligible.

### 7.2 Pay Runs & Execution (`/payroll/pay-runs`)

1. Use **New pay period** to enter the name, pay cycle, start and end dates, payout date, and number of working days. Confirm the working days when changing the cycle.
2. **Start pay run**, choose a target period, and click **Calculate** on the draft. A pay run started from a workspace pays that workspace, including when it uses a shared calendar. Standard payroll includes employees assigned to a salary structure with the same pay cycle as the period. Basic pay, attendance, and leave use the portion of the pay period covered by each employee's employment dates. Overtime is priced from recorded minutes. Calculation also applies eligible pay adjustments, deductions, and contributions. Search by pay period name to find earlier runs. The period picker shows the cycle and dates.
3. **Approve Pay Run:** Review calculated totals and click **Approve** (`payroll.pay-runs.approve`).
   - If no employee payslips were calculated, review the employment dates and salary assignments for the period. If the calculation has payslips with no amounts to post, review the salary amounts and adjustments. Recalculate after correcting the inputs, or cancel the run if no payroll is due. Reverse an older empty or zero-amount approval before continuing. Zero net pay can still post when deductions or contributions must be recorded.
   - If payroll reports a missing last employment day, record the date in the employee's HR profile and calculate the run again. If employment dates change after calculation, recalculate before approval. If payroll reports a date change after approval, reverse the approval and start a replacement before posting payment.
   - If payroll reports an incomplete or conflicting salary assignment, review the employee and dates shown in the message. Correct the assignment, then recalculate the run. If payroll reports that a salary input changed after approval, reverse the approval and start a replacement before posting payment.
   - If attendance or approved leave changed the calculation, review the named employee's HR records and recalculate. If the run is already approved, reverse the approval and calculate a replacement before posting.
   - If a salary structure, contribution, or withholding change affects the calculation, payroll identifies the affected employee and setting. Recalculate an unapproved run. Reverse and replace an approved run before posting.
   - If a paid assessment-year calculation used an earlier payslip, reverse the dependent payment before reversing its source. The same ordering applies before posting a backdated payment that would change a later paid assessment. Resolve missing or overlapping historical evidence before recalculating.
   - If someone now needs to be included in the run or has moved out of its scope, review the employee and salary assignment. Recalculate an unapproved run. If a standard run was already approved, reverse the approval and start a new standard run to include everyone now due to be paid.
4. **Finalize and post to the ledger.** Choose **Post payroll** (`payroll.pay-runs.pay`) and confirm the journal date. The run shows the resulting journal number. Only the adjustments included in the approved calculation are applied. New adjustments remain pending. If an included adjustment changes, refresh the list, reverse the approved run, and approve a replacement before posting.
5. To correct an approved or paid run, choose **Reverse** (`payroll.pay-runs.reverse`) and record the reason. A posted run keeps its original journal and shows the linked reversal journal in the same row. Finance checks the payout date when posting and the current business date for the paying scope when reversing.
   - For calendar-month withholding, reverse any posted payment that used the earlier run before reversing the earlier run. If a prior payment made a calculation stale, recalculate it before approval or reverse and replace its approval.
6. Use **Retroactive arrears** to apply a backdated salary increase to earlier paid payroll. Choose the employee, effective date, and an open target pay period. The result uses the employment dates and paid days on the historical payslip and applies prior arrears to the dates they covered. The target period, salary assignment, and historical pay must use the same pay cycle. For a transferred employee, use the original paying workspace and its applicable salary assignment. The supplementary form lists eligible employees' adjustments for the selected period. If the form names a payslip for review, check its original employment, pay cycle, and adjustment records before recording a further payment.
7. Use **Start off-cycle run** for a supplementary or bonus payment. Select one employee and the pending adjustments to pay. Enter the reviewed contribution amounts and the assessment reference.
   - For a qualifying Sri Lankan APIT lump sum, choose **Calculate APIT lump-sum withholding** and select the approved assessment-year table. Enter remaining regular taxable pay, its projected withholding, and any other expected lump sums for that year. Payroll includes the selected payment and credits earlier withholding from paid AutoERP payroll. The approval dialog shows the estimate and the credits.
   - For qualifying prior-year arrears from the same employment, select only those arrears in a supplementary run and choose **Calculate APIT with salary arrears credit**. Select the approved employee-paid assessment-year table. Enter the entitlement and worksheet reference and copy the prior-period figures from the reviewed IRD worksheet, including the recomputed tax. Keep same-year arrears in the ordinary lump-sum assessment. Approval shows the calculated credit and final withholding. [IRD salary arrears circular](https://www.ird.gov.lk/en/publications/Circulars_Circulars/SEC_2026_E_05_E.pdf)
   - When the employer pays the APIT on an eligible lump sum, choose the approved **Employer-paid APIT (lump sum)** table. Enter projected regular APIT under the same employer-paid treatment. Approval shows the employer’s liability separately from employee withholding and cash pay.
   - Use **Enter reviewed amount** when the assessment relies on outside payroll, earlier payslips with mixed tax categories, or another statutory treatment. Record the assessment reference for review.
   - Review the draft before approving. To abandon an unapproved standard or off-cycle run, choose **Cancel run** and record a reason. Its pending adjustments become available to another eligible run.
8. To correct a standard payroll that has been reversed, choose **Start replacement** on the reversed run. The new draft uses the original paying workspace and includes its eligible historical employees, including employees who later transferred. Tenant-wide history is read-only in the workspace.
9. Choose **Manage pay period** to close a period after settling its runs and targeted adjustments. Select the period, record a reason, and choose **Close period**. Closing blocks new runs, calculation, approval, payment, reversal, replacement, and new adjustments targeted to that period. A workspace can close its part of a shared calendar independently. Tenant-wide runs must also be settled before any affected workspace can close.
10. To make a correction in a closed period, use **Manage pay period** to reopen it with a reason. **Show history** displays each change with its reason, date, and actor. A tenant-wide closure requires tenant-level reopening. Finance still checks the accounting period for journal posting and reversal dates.
11. Once Finance posts an LKR payment to the Inland Revenue Department (IRD), open **APIT remittances** on the paid run in the original paying workspace. Select the posted debit and, when the voucher uses multiple bank or cash credits, choose the funding credit shown on the receipt. Enter the IRD payment reference and allocate the amounts supported by the receipt to the relevant payslips. Payroll shows how much is still outstanding and limits the amounts to the available journal balance. Use a separate batch for each pay run or funding credit on a combined voucher.
    - Payroll pay-run access and Finance journal viewing permission allow access to match history. Matching requires payroll payment permission. To correct an allocation, open **Match history**, choose **Remove match**, and record the reason with payroll reversal permission. The original match remains in history. Remove active matches before reversing the original payroll or payment journal.

### 7.3 Loans & Advances (`/payroll/loans`)

1. Filter loans by **Status** or **Type** and browse the results pages. Open **Details** to review the balance and repayment history.
2. Choose **New loan or advance** and select an employee and amount. For a term loan, enter the annual interest rate and term. The form shows the estimated installment. Choose a deduction start period if needed.
3. **Approve** and **Disburse** the loan. Enter the disbursement date and choose a deduction start period if needed. Payroll takes the installment once per pay period. A competing or stale pay run cannot collect the same deduction again. To cancel an application before disbursement, provide a reason.

### 7.4 Employee Payslips (`/payroll/payslips`)

1. Search by payslip number, pay-run number, employee name, or employee number. Browse the results pages and select the payslip to open it.
2. Check the statement status, itemized earnings and deductions, statutory contributions, withholding tax, and net pay.
3. Choose **Print payslip** to print or save the selected statement as a PDF.
4. In the paying workspace, open a paid payslip and choose **APIT certificate review**. Check the assessment year, legal employer, and employee tax identity. Review taxable cash, non-cash benefits, excluded benefits, tax withheld or paid by the employer, and matched IRD remittances. Expand **Source payslips** to reconcile the figures. A remittance in April can settle a March payroll liability in the preceding assessment year.
5. Check **Paying employer**. Payroll captures the workspace's legal profile at posting when complete. Use **Verify paying employer** for older or backdated payments and enter the legal employer and reference from the original records. **Paying employer history** retains earlier entries and masks TINs. Open **Review payout** in the source list to verify another payment in this workspace.
6. Review the totals. A verified employer review includes matching payments in the workspaces you can access. A payment linked to a different verified employer or awaiting verification is excluded from those totals. When the selected payment needs employer verification, the panel shows provisional workspace totals.
7. In **Employment evidence**, choose **Record evidence** and enter the employee's pay-sheet serial. Add the dates and classification supported by the primary or secondary declaration or by a verified record of sole employment. Enter its reference and confirm that you checked it for the paying employer. Use a separate period when the classification changes. The periods must stay within the assessment year and cannot overlap. [IRD forms register](https://www.ird.gov.lk/en/Downloads/SitePages/Forms.aspx) · [IRD Table 07](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%207/08.%20APIT_2526_Table_07_Text.pdf)
8. Resolve evidence flagged in the review. **Source payslips** shows the classification supported for each payout date. **Review evidence** records a correction. **Withdraw evidence** ends the verification for the selected paying employer and requires a reason. If a workspace changes legal employer during the year, record separate evidence for the new employer. Earlier entries remain in **Evidence history**, which shows the ending digits of each employer's TIN.

   If a payslip used an earlier withholding balance, open it from **Source payslips** and choose **Review evidence**. Under **Earlier withholding source**, select **Different employer’s T-10** or **This employer’s earlier payroll**. For a different employer's T-10, compare the amount, withholding, and covered date before recording the TIN and certificate reference. For the current employer's earlier payroll, enter the register reference and one row per payout date. The rows must match the opening balance and have reviewed employment classification dates. For a combined T-10, use **T-10 from external payroll** with the remittance evidence. [IRD Table 05](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%205/06.%20APIT_2526_Table_05_Text.pdf#page=1)
9. Authorized Payroll staff choose **Prepare T-10**, check the period of service, enter the intended signing date and the prescribed form version, and enter the cessation date and its source reference for a departure during the year. AutoERP checks the payroll coverage, the employee's identity, employment classification, and pay-sheet serial before showing the signing worksheet. Use the worksheet to complete the published form. The employer's signatory signs it outside AutoERP. Upload the signed PDF after checking it against the worksheet. Prepare the worksheet again if the evidence changes before upload. [IRD forms register](https://www.ird.gov.lk/en/Downloads/SitePages/Forms.aspx)
10. Open **Issued T-10 certificates** from Employee payslips to download the signed PDF or record the date, method, and reference of actual delivery. The registry retains earlier versions and marks a certificate when a new signed version supersedes it. Provide the certificate free of charge. [Inland Revenue Act, section 87](https://www.ird.gov.lk/en/publications/Acts_Income%20Tax_2017/IRA_Cons_Act_-_2025_Changes.pdf#page=91) · [Inland Revenue (Amendment) Act No. 11 of 2026, section 15](https://www.ird.gov.lk/en/publications/Acts_Income%20Tax_2017/IR_Act_No_11-2026_E.pdf#page=15)
11. To share the signed certificate in AutoERP, choose **Share with employee** in the register. Check the account shown and confirm. The employee opens **My tax certificates** from their account menu, downloads the PDF, and chooses **Confirm receipt**. The register shows when the employee confirms receipt and retains any delivery previously recorded by Payroll. Employees without an active linked account can receive the certificate through an external method recorded in the same register.
12. Opening the review requires `payroll.apit-certificates.review` and permission to view payslips. Recording or withdrawing employment evidence also requires `payroll.apit-certificates.evidence.manage`. Confirming the paying employer requires `payroll.apit-certificates.employer.confirm`. Using the Payroll register to prepare, record, download, share, or document delivery of an issued certificate also requires `payroll.apit-certificates.issue`.

Both preparation paths accept an HR-reviewed TIN exception for the certificate's assessment year when tax withheld, paid by the employer, and remitted are all zero. When HR verified a passport, enter the reference to the IRD's instructions for the employee and follow those instructions when completing the signed form. The worksheet labels the number as a passport. For the separate annual Schedule 01 submission, the IRD requires a valid TIN for each employee record from 2025/2026. [Amended T-10 form](https://www.ird.gov.lk/en/Downloads/Forms_APIT_Doc/APIT_T10_2526_AMD_EST.pdf#page=1) · [IRD Schedule 01 notice](https://www.ird.gov.lk/en/Lists/Latest%20News%20%20Notices/Attachments/764/SEC_PN_APIT_2026-01_E.pdf)

#### Annual APIT review for regular payroll

1. Open a paid payslip from the assessment year in **Employee payslips** and choose **Annual APIT review**. The selected payslip establishes the legal employer and April-to-March assessment year. If the employer is unconfirmed, verify it in **APIT certificate review** first.
2. Compare the totals for primary and secondary employment. Use the employee rows to verify the recorded tax, including APIT paid by the employer. Resolve amounts awaiting employment classification and check for incomplete payments, missing identity reviews, or duplicate pay-sheet details. The review masks employee identification values.
3. In **APIT certificate review**, open **Employment evidence** and record the annual filing particulars. Use a pay-sheet serial of up to 10 characters, the employee name with initials, designation, employer service dates within the assessment year, and a source reference. Enter the same employer details in each paying workspace. Review the current HR tax identity first. Schedule 01 requires the employee TIN from 2025/2026.
4. For Schedule 03, verify that the threshold explains the zero withholding. Record the verified employee address using spaces in place of commas, hyphens, or quotation marks. Use **Annual gross remuneration** for a reviewed primary employment case that depends on earlier employment or uneven pay. Use **Combined monthly remuneration for secondary employment** when supported by a resident employee's declaration and primary pay evidence. Copy this employer's gross figures and latest payout date from **Annual APIT review** and record the applicable verified gross amount and evidence reference. When both employment categories apply, review the case with the filing authority before proceeding. [IRD Schedule 03 guidance](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=4) · [IRD Table 07](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%207/08.%20APIT_2526_Table_07_Text.pdf#page=1)
5. Resolve the annual coverage and employee checks. If you have permission to pay payroll, confirm reconciliation across the legal employer's branches and records outside AutoERP, then download the applicable worksheet. Import its data into the current IRD workbook, keeping pay-sheet serials and tax identifiers as text to preserve leading zeros. Follow the IRD instructions to validate and submit the annual statement. [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [Current IRD schedules](https://www.ird.gov.lk/en/downloads/sitepages/schedules.aspx)

   The annual review shows how many earlier payouts it included. If it flags an overlapping payout, compare the register dates against posted payslips and other branches' registers. Use the same register reference when two workspaces reviewed the same source.

   For regular payroll paid outside AutoERP without a carried opening balance, choose **Review external payroll** in the annual review. Select the employee from the paying workspace, including former employees, and record the reviewed employment dates, filing details, and dated LKR payroll entries. For an assessment year with no verified AutoERP payslip for the employer, open **Annual APIT employers** from **Employee payslips**. Staff with employer confirmation access can record the registered employer, TIN, year, and source reference. Open the saved employer review to reconcile payroll and prepare the same worksheets.

   Use **Review register** on an annual result to open the register kept by the original workspace, including after an employee transfers. To remove a saved register, record the reason. Earlier versions remain available in **Evidence history**.

6. Choose **Statement totals** to reconcile Parts I and II against Schedules 01 and 03. With Payroll view permission, the report also includes Schedule 02 amounts for the same employer. Use **Month to review** to select a specific month or the assessment-year total. The 2025/2026 review shows the published primary employment bands. Resolve any coverage or employee checks before exporting the reconciliation CSV. [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=2)

   Terminal cash benefits use the documented award payment month. Non-cash benefits use the award's recorded posting date. Final Schedule 02 tax uses the documented remittance date. Resolve missing or split award payment dates in the terminal-benefit annual review before using the totals. Reconcile the matched remittances for columns D and G against dated IRD records, including external payments and payments of a previous year's liability made during the selected year. [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD Schedule 02 field guide](https://www.ird.gov.lk/en/eServices/Lists/FilingReturns/Attachments/14/Quick_Guide_APIT_2021_V8.pdf#page=17)

7. From **Annual APIT employers**, open **Statement totals**, choose a completed month, then choose **Record IRD amounts**. Enter the full regular and terminal payments confirmed for the employer, including external payments, and exclude penalties and interest. Enter zero when the IRD records confirm no payment. Record the ledger or receipt references and explain any difference from the matched amounts. This review requires Payroll view and pay-run payment permission. [IRD payment verification guide](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_e-Ser_Guide_Common_25_26.pdf#page=5)

   A change to the matched amounts or a gap in remittance coverage calls for a fresh review. Use **Payment review history** to see earlier amounts and withdrawal reasons. The CSV shows verified figures for reviewed months. The verified year total becomes available once all twelve months have current reviews.

#### T-10 from external payroll

1. On **Employee payslips**, choose **T-10 from external payroll**. Select the employee in the issuing workspace, including a former employee whose HR record is retained. The employee needs a reviewed tax identity.
2. Verify the paying employer TIN against the workspace legal profile. Enter the employment classification, pay-sheet serial, and references to the original payroll and declaration. Enter the first and last external payout dates for one April-to-March assessment year. Enter the verified service dates separately.
3. Enter the documented external amounts in LKR. Use 0 for amounts that the source records show as zero. For any recorded remittances, include the IRD evidence reference and cover only amounts remitted by the signing date. Check the source evidence and prepare the worksheet.
4. AutoERP adds eligible paid payroll for the same employer. It asks for reconciliation when an AutoERP payout overlaps the external payout dates, a payer is unverified, or a recorded earlier balance lacks enough external evidence. The employment classification and pay-sheet serial must agree across both sets of records.
5. Complete the prescribed form, obtain the employer’s signature, and upload the PDF. The same issued certificate register keeps the original signed file and the references to external records. [IRD T-10 instructions](https://www.ird.gov.lk/ta/Downloads/Forms_APIT_Doc/APIT_T10_2526_EST.pdf#page=2)

#### T-10 for a reviewed historical employer

1. In **Annual APIT employers**, open **Review employer evidence** and select **Use this employer review for T-10 certificates**. Verify the employer address against the original records and record the authority to issue a certificate for that employer and assessment year.
2. Open the annual review and choose **Prepare T-10** on the employee's external register row. This action is available in the original paying workspace after the employee transfers. The worksheet takes the employment classification, pay-sheet serial and payroll figures from the reconciled registers. Payroll matching this legal employer is included where eligible.
3. Check the service period and form version, and record the external remittance and arrears-credit evidence when amounts apply. Prepare the worksheet, have the authorized employer sign the prescribed form, and upload the signed PDF. If the employer or payroll evidence changes before upload, reopen the annual review and prepare the worksheet again. [IRD T-10 forms](https://www.ird.gov.lk/en/downloads/sitepages/forms.aspx)

### 7.5 Payroll Adjustments (`/payroll/adjustments`)

1. Open **Payroll → Adjustments** and use **Status** to find pending, applied, or cancelled adjustments.
2. With payroll adjustment management permission, choose **New adjustment** and enter the employee, an addition, deduction or reimbursement, the amount, and the reason. Choose an open pay period, or leave the period blank for the next eligible run.
   - Choose **Reviewed salary arrears** when the entitlement was calculated outside AutoERP. Enter the approved amount and reason. Select the adjustment in a supplementary run to apply the appropriate withholding treatment.
   - Choose **Taxable reimbursement** when the reimbursement forms part of taxable employment income. Use **Employer expense reimbursement** for a documented expense the employee incurred on behalf of the employer that Finance has yet to book or pay. Enter the receipt or approval reference. The paying workspace's **Payroll Pay Run** posting profile needs an `operating_expense` mapping for this payment.
   - Choose **Eligible medical reimbursement** for reviewed dental, medical, or health insurance expenses where the benefit is available on equal terms to all full-time employees in the same grade. Enter the claim and policy references. Both reviewed exclusion types are paid in cash and shown separately on the payslip. A supplementary run containing only these reimbursements uses zero withholding and contributions. [Inland Revenue Act, section 5](https://www.ird.gov.lk/ta/publications/Acts_Income%20Tax_2017/IRA_Cons_Act_-_2025_Changes.pdf#page=13)
3. Use **Cancel** on a pending adjustment to withdraw it. When a correction affects an approved run, reverse and replace that run before payment. Use **Retroactive arrears** in **Pay runs** for a calculated adjustment.

### 7.6 Terminal benefits (`/payroll/terminal-benefits`)

1. Open **Payroll → Terminal Benefits** and choose **New assessment** with pay-run calculation permission. Select the terminated employee to use the last employment day on their HR record. The calculation covers dates from 1 April 2025 through 31 March 2027. Enter the date the employee receives the benefit or the employer retains tax, as applicable, and the reviewed LKR taxable remuneration paid or payable from 1 April through the last employment day. Exclude terminal benefits entered on the form.
2. Enter the amounts for one employer's terminal benefits. Include the IRD scheme approval reference for approved loss-of-employment compensation. Use market value for retirement non-cash benefits and review payments by ETF or other payers separately.
3. Choose **Calculate retention** to compare the concessions, standard retention, exempt cash, and available cash. Open **Calculation details** to review both threshold bases. If taxable cash cannot fund the retention, review the shortfall before paying.
4. Enter the reviewed award reference and choose **Save draft**. Include the relevant accounting or valuation reference when there is a non-cash benefit. **View assessment** shows the frozen inputs, calculation, and event history. Corrections to saved evidence require cancellation or reversal and a replacement assessment.
5. Use **Approve assessment** to authorize the calculation. With payroll posting permission, choose **Post benefit** on or after the recorded date and enter the payout or retention evidence reference. Finance records the cash benefit expense, employee payable, and any amount held pending an IRD direction. A cash posting requires an open Finance period, LKR base currency with two decimal places, a configured **Payroll Terminal Benefits** Finance profile, and sufficient taxable cash to cover retention. For a wholly non-cash award with zero retention, choose **Finalize non-cash benefit** and enter the reference for the completed delivery. Payroll keeps the approved assessment and delivery evidence. Record the associated asset or expense entries in Finance. **Reverse finalization** corrects the Payroll record and preserves its history.
6. When a written direction arrives, choose **Record IRD direction**. Enter the direction reference, the issue date printed on the direction, the date the employer received it, the resolution date, and the split between employee and IRD payables. If the 90-day window expires without direction or advice, use **Record expired direction window** to record the full amount payable to the IRD. [IRD Table 03](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%203/04.%20APIT_2526_Table_03_Text.pdf) · [IRD release instructions](https://www.ird.gov.lk/en/Shared%20Documents/Terminal_Benefits_2025_E.pdf)
7. Under **Payment reconciliation**, choose **Record payment** for the original employee benefit, employee release, or IRD remittance. Select the bank or cash account used, enter the date the transfer took place, the amount, and the reference, and choose **Post payment**. Payroll checks the payable balance on that date and through later payments. This creates the Finance journal for a completed payment that still needs one. It requires both payroll payment and Finance journal posting access.
8. To correct a recorded payment, use **Payment history → Reverse payment** and enter the actual reversal date, reference, and reason. The reversal date must be on or after the original payment date and in an open Finance period. This reopens the amount with a linked Finance reversal. Reverse payments against a payable before reversing its resolution or benefit. Payroll retains the original evidence and journal references.
9. If Finance already booked the disbursement, choose **Match Finance payment** for the appropriate payable. Find the journal by number or source reference and use the debit line number to identify the correct entry. Confirm the recipient against the supporting payment evidence. Select the corresponding **Funding credit** if the journal contains several bank or cash credits. The posted debit must use the original liability account and dimension. Each match reduces the available amount on both the debit and the selected funding credit, including when a batch covers several obligations. Use **Remove match** to correct an association before reversing the original journal in Finance.

When the taxable cash is insufficient, use the Finance receipts for the amounts already collected. In the paying workspace, post a two-line **General** journal for each receipt that debits the bank or cash account and credits the **Terminal Benefit Funding Receipts** liability. Use the base LKR currency at an exchange rate of 1, and identify the assessments and payer in the description. Use receipts dated on or before the recorded retention date. In Payroll, choose **Post benefit** and add the eligible receipts. Enter the amount from each receipt that covers this employee, up to its available balance. The applied amounts must add up to the shortfall. The award clears those amounts into the held tax liability. Assessment history retains each receipt number and applied amount. Follow the usual direction, expiry, and reconciliation steps. Reverse all awards using a receipt before reversing it, and use a receipt reversal date on or after the latest award reversal.

For an existing Finance setup, assign the `terminal_benefit_funding` account role to the dedicated liability and map the `terminal_benefit_funding` line in the **Payroll Terminal Benefits** posting profile to that role. Selecting a receipt requires Finance journal view permission in addition to Payroll posting permission.

Use **Annual review** to prepare supporting evidence for Schedule 02. It requires Payroll view permission. **Monthly totals** shows recorded cash paid to employees, posted non-cash value, original tax retained, tax made payable by a resolution, and actual IRD remittances. Cash paid includes any shown retention returned to employees. Reversals appear in their own month. These amounts support reconciliation with the annual statement. **Assessment evidence** includes cases with an employment end date, benefit posting, resolution, correction, or current payment in the selected April-to-March year. Confirm the filing treatment for flagged cases, including multiple remittance dates in the workbook's single payment-date field. [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD Schedule 02 template](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm)

In a posted assessment, staff with Payroll posting permission can open **Paying employer** and record the legal name, TIN, address, and reference to the original evidence showing which employer issued the award. A replacement adds another review to the history. In **Assessment evidence**, choose **Review this employer** on a verified award to view awards with the same reviewed TIN. The filter also applies when you switch to **Monthly totals**. On a narrow screen, use **Month to review** to switch between the year total and an individual month. Follow up on notices about inaccessible workspaces or missing employer reviews, and reconcile all branches before completing the official template. [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=1)

The employer-specific view checks all pages of the accessible awards for duplicate pay-sheet serials, NICs, passports, and employee TINs on current reviews. Each affected award shows the field that needs checking. Review unverified or inaccessible awards separately using the employer's branch records.

Open **Schedule 02 employee evidence** in the posted assessment to record the name with initials, original pay-sheet serial, documented employment start, and a source reference. The assessment supplies the last day of employment. Payroll reviews the current HR tax identity and paying employer evidence before saving. If either source review changes, the annual list flags the employee evidence for a fresh review and Payroll can still see the previous version. Check the filing-year requirements for any employee without a recorded TIN. [IRD Schedule 02 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm)

With Payroll view and posting permissions, choose **Review this employer** in **Assessment evidence**. After checking all of the employer's branch records, confirm reconciliation and select **Download Schedule 02 worksheet**. The download checks all pages for that employer. It stops if an award has incomplete or stale evidence, duplicate identifiers, unsettled balances, or payments that require a filing decision. Resolve the flagged awards before trying again.

Import the UTF-8 worksheet CSV into the current IRD workbook. Keep the serials and employee identifiers as text so leading zeros are preserved. Use the workbook to create the submission file and run the latest IRD verifier before uploading. Keep the worksheet in the same controlled location as the employer pay sheets because it contains full employee tax identifiers. [IRD Schedule 02 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm) · [IRD schedule verification instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_e-Ser_Guide_Common_25_26.pdf#page=3)

#### Employer letters for terminal benefits

1. With Payroll posting permission, open the posted assessment and record **Paying employer** evidence. Then choose **Employer letters → Prepare employer letter**. Enter the verified start of service, the intended signing date, and the requested scheme or calculation details for the employee's awards.
2. Review the worksheet against the employer's records. It shows the original retained amount separately from the award cash paid, any retained tax already paid back to the employee, and tax actually remitted to IRD. Use the worksheet to prepare the employer's letter. Obtain the employer's signature and upload the signed PDF. If an employer review changes the payer's identity, record a corrected signed letter before sharing. A correction preserves the earlier signed PDF in Payroll history.
3. Choose **Share with employee** and check the displayed sign-in account before confirming. The employee can download the PDF under **My tax certificates → Terminal benefit letters**. For employees without an active linked account, download the signed PDF for delivery. The employee needs the applicable T-10s and any other documents required by IRD for their application. [IRD release of terminal benefits](https://www.ird.gov.lk/en/Shared%20Documents/Terminal_Benefits_2025_E.pdf#page=2) · [IRD application form](https://www.ird.gov.lk/en/Downloads/Forms_Directions/PAYE_Term_Ben_E.pdf)

If the annual review shows **Direction issue date missing**, open the assessment in its paying workspace. With Payroll posting permission, select **Add direction issue date** under the relevant entry in **Assessment history**. Verify the date on the original direction before saving. The new evidence records who entered the date and appears alongside the original receipt date. [IRD Schedule 02 template](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm)
