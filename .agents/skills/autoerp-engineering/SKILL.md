---
name: autoerp-engineering
description: >-
  Actionable procedures, verification runbooks, migration standards, anti-pattern checklists,
  and change-log protocols for developing, testing, and auditing modules in AutoERP.
  Use whenever running test gates, planning features, writing database migrations, or logging changes.
---

# AutoERP Engineering & Verification Skill

This skill provides comprehensive operational runbooks, architectural invariants, database migration standards, and quality gate verification procedures for AutoERP in strict compliance with the 12 Core Axioms in `AGENTS.md`.

---

## 1. Pre-Task Protocol & Context Check
Before modifying any code or database schema:
1. **Consult Shared Project Memory:** Read recent records in `/docs/changes` to understand recent active work and avoid conflicting changes or regressions.
2. **Verify Module Ownership & Boundaries:** Identify responsible modules (`app/Modules/<ModuleName>/` and `resources/js/modules/<module-name>/`). Never introduce inter-module workarounds or shadow tables.
3. **Evidence Over Guessing:** If business rules or historical records are ambiguous, request clarification. Physical facts (trips, damaged parts, labor hours) may be recorded, but **no monetary transaction may be invented** without explicit business entitlement.
4. **Implementation Plan:** If changes require schema migrations or cross-module interfaces, prepare a structured plan before making code edits.

---

## 2. Complete Quality Gate Verification Matrix
AutoERP enforces a zero-tolerance policy for broken tests, type errors, or linting violations. Always run the appropriate gates before declaring any task complete:

| Quality Gate | Tooling / Command | Target Baseline / Pass Criteria |
|---|---|---|
| **TypeScript Typecheck** | `npm run typecheck` | **0 errors** across all TS/TSX files (strict mode) |
| **ESLint Analysis** | `npm run lint` | **0 errors** across `resources/js/*` |
| **Backend Code Style (Pint)** | `php vendor/bin/pint --test` | **0 PSR-12 violations** |
| **Migration Baseline Integrity**| `php artisan test --filter ModuleMigrationBaselineTest` | **1 passed (3 assertions)**: 1:1 table migration mapping, 0 alteration patches |
| **Historical Retention Integrity** | `php artisan test --filter HistoricalRetentionMigrationTest` | **1 passed (22 assertions)**: 100% `restrictOnDelete()` compliance on audit tables |
| **Frontend Test Suite** | `npx vitest run --pool=forks --maxWorkers=1` (Windows-safe) | **All test files passed** (0 failures; use `--pool=forks --maxWorkers=1` on Windows to avoid V8 worker memory allocation limits) |
| **Backend Test Suite** | `php artisan test` (with default `.env`, do not force `APP_TIMEZONE=UTC` in `phpunit.xml`) | **All tests passed** (catches UTC-vs-`APP_TIMEZONE` cast drift) |
| **Live MySQL Integration** | `composer test:mysql` or `php vendor/bin/phpunit -c phpunit.mysql.xml` | Multi-connection transactions, schema/FK/column-sensitive changes & locking verification (required whenever modifying migrations, FKs, or raw/custom SQL column queries) |

---

## 3. Database Migration & Schema Design Standards
Migrations represent **immutable database schema specifications**, not dynamic application code:
- **One Table Per Migration File:** Every database table must be created in its own dedicated migration file. Never combine multiple table creations.
- **Zero Patch Migrations:** Historical `Schema::table()` alteration patches are forbidden. Additions and alterations are merged directly into the original creation migration.
- **KISS + Explicit over DRY:**
  - Write every column, data type, nullability, and default value explicitly line-by-line.
  - Never use dynamic loops (`foreach`), programmatic column naming, or runtime conditionals.
  - Native database `enum` types (`$table->enum(...)`) are prohibited; use bounded strings (`$table->string('status', 32)`) backed by PHP Backed Enums.
  - Monetary values and exchange rates use `$table->decimal('amount', 20, 6)`.
- **Constraint & Index Naming Standard (`<table-alias>_<business-purpose>_<suffix>`):**
  - **Foreign key:** `_fk` (e.g. `vrca_customer_id_fk`)
  - **Unique key:** `_uk` (e.g. `vrca_agreement_number_uk`)
  - **Normal index:** `_ix` (e.g. `vrca_tenant_status_ix`)
  - **Custom / composite primary key:** `_pk` (e.g. `reference_values_tenant_code_pk`)
  - **Check constraint:** `_ck`
  - Maximum identifier length: **60 characters** (leaves safety margin under MySQL's 64-char limit).
  - Every `foreignId()->constrained()` declaration must provide an explicit `indexName: '...'`.
  - Composite referenced indexes must be declared before the foreign keys that depend on them.
- **Audit Retention (`restrictOnDelete`):**
  - Cascading deletions (`cascadeOnDelete()`) on historical operational, financial, or state-history tables (`*_status_histories`) are prohibited.
  - All relationship references from history/audit tables must specify `restrictOnDelete()`.

---

## 4. Financial Core, Arithmetic & Immutability Patterns
- **Exact Arbitrary-Precision Arithmetic:** Never perform floating-point math on financial numbers. All monetary and currency calculations must use `DecimalMath` (PHP BCMath string arithmetic).
- **Public Invoices Create Drafts Only:** Public endpoints submit business inputs only (direction, dates, customer/supplier, line items). All tax calculations, grand totals, line numbers, document sequences, and lifecycle statuses are authoritative server-owned facts.
- **Historical Master Snapshots:** Master party and item identities are copied into immutable header and line snapshots at creation time. Historical document rendering reads frozen snapshots, never mutable master entities.
- **Optimistic Concurrency Control:** Every mutable operational entity carries an unsigned integer `row_version`. API mutations require `expected_version` and atomically assert `WHERE row_version = ?` while incrementing.
- **Explicit Optional Form Defaulting & Field Presence:** In form requests and DTOs, distinguish between omitted fields and explicitly cleared fields (`null`/`""`) using `$this->has('field')`. Partial updates must preserve existing database entity values for omitted fields.
- **Blade Template Sandboxing, Raw CSS/HTML Guardrail & Tenant Layout Isolation:** Custom Blade templates and layouts (e.g. invoices, vouchers, printouts) must never include unescaped raw PHP execution or direct arbitrary filesystem includes outside registered tenant views. Any raw CSS or HTML output (such as `<style>{!! ... !!}</style>`) must enforce tag-breakout and dangerous-construct validation and defensive sanitization (e.g. `InvoiceCssSanitizer` / `InvoiceBladeSecurityValidator`) to block `</style`, `<script`, HTML tag breakouts, `javascript:`, `vbscript:`, `data:text/html`, and `expression(`.
- **Controller & API Endpoint Standards:**
  - Always paginate `index()` endpoints (e.g. `->paginate($perPage)` bounded `1..100`, default `20`) rather than unbounded `->get()`.
  - Use Backed Enum `::values()` with `Rule::in(...::values())` instead of hardcoded `'in:...'` validation strings.
  - Enforce `expected_version` optimistic concurrency checks on all versioned `update()` endpoints.
- **Token Rotation Grace Window:** Refresh token rotation must provide an idempotent concurrency grace window (30 seconds) to prevent simultaneous API requests from triggering false token revocation.
- **Dual-Timestamp Architecture & Backdated CRUD Safety:**
  - Authoritative physical timestamps (`created_at`, `posted_at`, `reversed_at`, `updated_at`, `deleted_at`) represent the server-owned moment of recording and must never be altered or accepted from user input.
  - Operational business dates (`invoice_date`, `movement_date`, `received_date`, `layer_date`, `payment_date`, `journal_date`) represent civil legal facts and govern all accounting periods, tax filing intervals, chronological valuation queues, point-in-time aging, and ledger sequencing.
  - Backdated CREATE: Operational documents may be created backdated if within open accounting periods, valid non-future dates, and downstream projections prevent intermediate negative running balances.
  - In-Place Immutability (UPDATE/DELETE): Posted, approved, or finalized transaction documents are strictly immutable in place. Core models enforce lifecycle `booted()` hooks throwing `LogicException` on illegal mutations or deletions. All adjustments must be separate linked audit records.
  - Operational Date Priority: Point-in-time reporting and UOM revision lookups must always filter and sequence by civil operational dates, never falling back to physical server timestamps (`created_at`, `updated_at`).
- **UTC Operational Timestamps (`UtcImmutableDateTime`):** Columns persisted in UTC via `OperationalTime::database()` (e.g. operational rental windows, token expiries) must use `Modules\Core\Casts\UtcImmutableDateTime` so hydration under non-UTC `APP_TIMEZONE` (such as `Asia/Colombo`) does not shift timestamps. Do not apply `UtcImmutableDateTime` to audit columns written via `now()` without migrating historical wall-clock rows, and keep `phpunit.xml` free of `APP_TIMEZONE=UTC` so `.env` hydration bugs surface in tests.
- **Backend-Frontend Enum Contract Parity:** Frontend select options, status filters, and Vitest API mocks must use exact PHP Backed Enum `::values()` (never placeholder strings like `'pending'`).
- **Consolidated Agreement Billing:** Agreement-level additions, deductions, and confirmed expense recoveries/deductions should queue as `AgreementAdjustment` / `RentalExpenseAllocation` records and consolidate into a single periodic Customer Invoice (`consolidated_revision`, `with_running_chart`, `issue_initial_invoice = false`) or Owner Settlement Bill rather than generating standalone per-item Credit/Debit Note documents.
- **Conditional Cross-Field Date Validation:** When a FormRequest validates an optional `due_date` against an optional `invoice_date` that defaults server-side, guard with `Rule::when($this->filled('invoice_date'), ['after_or_equal:invoice_date'])` so payloads omitting `invoice_date` do not fail validation.
- **Multi-Step Wizard Form & Money Hygiene:** Never wrap an entire multi-step React wizard in a single `<form>` when intermediate steps contain inline subforms (e.g., queued adjustment creation/voiding); scope `<form>` elements to the individual steps. Use `decimal.ts` arbitrary-precision helpers (never JS `Number()`) for client-side line adjustments, and clamp default billing periods safely for open-ended or future-start agreements.
- **Running Chart Adjustments & Pass-Through Expense Integrity:**
  - Chart-linked `AgreementAdjustment` and `RentalExpenseAllocation` records (`running_chart_id !== null`) belong strictly to the `BillingCycle` or `OwnerSettlement` covering that `RunningChart`; apply `business_date` / `expense_date` cutoffs only when `running_chart_id === null`.
  - Pair `both`-party adjustments as two linked `AgreementAdjustment` rows sharing `correlation_group_id` so Customer and Owner billing lifecycles remain independent without double-application; restrict dual-pool pass-through `RentalExpenseAllocation` splits to non-company `paid_by` expenses (`owner` / `driver_employee`).
  - Exclude `OwnerReimbursement` pass-through lines from WHT calculation base, supplier input tax, and `VehicleProfitabilityReportService` `owner_lease_cost` so owner-paid expenses are never double-counted.
  - Register any new rental `InvoiceSource` type across `RentalInvoiceQuery`, `RentalInvoicePrintLayoutProvider`, `RentalBillingDocumentService`, `RentalReportDocuments`, and `AgreementFinancialSummaryService`.
- **Optional Running Charts, Custody Overlap & Cross-Module Employee Contracts (`VehicleRental`):**
  - Treat Running Charts as optional in Customer and Owner billing (`auto` detection; `attachRunningCharts([])` reverts `billing_mode` to `WithoutRunningChart` and resyncs `Agreed Driver Rate`), hydrate existing cycles via `getBillingCycle(id)` on wizard reopen, forward cycle/finalize `notes`, clamp initial modal periods with `computeSafeBillingPeriod()`, and default operational dates via `RentalCalendar::civilDate()` / `RentalCalendar::today($context)`.
  - Resolve `paired_agreements` from overlapping non-cancelled `VehicleUse` custody records (giving actual `returned_at` precedence over planned `ends_at`) so `Both Customer & Owner` adjustments work without Running Charts, and keep `RentalDriverPricing` aligned with `BaseRentPreview` on agreement-start anniversary-month proration while filtering statement `driver_amount` strictly to `Addition` items.
  - Resolve `HrEmployee` display labels via `display_name` (falling back to `first_name` / `middle_name` / `last_name`) rather than `$employee->name`, and keep `GenericLookupSelect` callbacks memoized and effects guarded against no-op mounts to avoid React `act(...)` warnings in Vitest.

---

## 5. The 11 Prohibited Architectural Anti-Patterns
The following practices are **strictly prohibited** across AutoERP:
1. **Direct Vehicle-to-Agreement Foreign Keys:** Vehicles must never be bound directly to customer agreements; all assignments must pass through `VehicleUse` to preserve replacement lineage.
2. **Destructive In-Place Edits on Posted Transactions:** Posted invoices, payments, vouchers, or running charts must never be edited in-place or deleted. Corrections must follow governed reversal/credit/reissue workflows.
3. **Inter-Module Workarounds:** Never compensate for missing features in `Invoice`, `Payment`, `Inventory`, or `Finance` by building shadow tables in a business module.
4. **Fictitious Owner Costs:** Never manufacture artificial Owner Agreements or payable vouchers for company-owned vehicles.
5. **Hardcoded Magic Account Numbers:** Never hardcode legacy account codes in business logic; all GL postings must resolve through `Finance` semantic posting profiles.
6. **Exposing Raw Database IDs in the UI:** The user interface must never display raw integer IDs. Relational inputs must use controlled selection components (`LookupSelect`, `GenericLookupSelect`).
7. **Client Timezone Drift & Hardcoded Timezones:** Never rely on browser UTC string slicing (`.toISOString()`) or hardcode a static timezone. All business dates and timestamps must be formatted using `businessDate.ts` against the workspace's dynamically configured civil timezone (`localization.timezone` / application configuration).
8. **Dynamic Migration Code:** Never use dynamic loops, runtime conditionals, or raw SQL statements in migration files.
9. **Omitted Field Overwrites on Partial Updates:** Never assume omitted request fields imply nullification; always verify presence (`$this->has()`) before updating existing entity attributes.
10. **Unchecked Token Revocation on Concurrency:** Never invalidate refresh tokens immediately without an idempotent grace window for concurrent requests.
11. **Conflating Physical Timestamps with Business Dates:** Never query, filter, or order operational, tax, or valuation ledgers (such as stock cards, valuation layers, aging reports, or tax documents) by physical ingestion timestamps (`created_at`, `posted_at`, `updated_at`). Always use dedicated, indexed business operational dates (`movement_date`, `invoice_date`, `received_date`, `layer_date`).

---

## 6. Audit Precedence Hierarchy & Verification Language
When conducting audits or reviewing historical reports, follow [`AUDIT_AUTHORITY.md`](file:///d:/project-new/AutoERP/docs/AUDIT_AUTHORITY.md):
- **Precedence Order:**
  1. Latest production code and migrations.
  2. Automated behavioral tests executed against the same commit and database engine.
  3. Latest append-only records in `/docs/changes`.
  4. Current architecture and product specifications.
  5. Historical project audit reports.
  6. Legacy-system video audit reports.
- **Finding Classification Labels:**
  - `Current defect`: Reproduced in current active code.
  - `Verification gap`: Current behavior not yet proven in the required environment.
  - `Resolved`: Corrected and linked to a change record and test evidence.
  - `Decision required`: Implementation requires an unapproved business or deployment rule.
  - `Historical evidence`: Describes a legacy system or older commit.
  - `Not applicable`: Valid evidence that does not apply to current scope.
- **Precise Verification Language:**
  - *“Source review passed”*: Source and module boundaries inspected.
  - *“Focused tests passed”*: Named test commands executed on the stated commit.
  - *“Full automated gates passed”*: SQLite, MySQL, Vitest, typecheck, lint, and build verified on the same commit.
  - *“Production ready”*: Full automated gates plus migration rehearsal, backup/restore verification, and UAT.

---

## 7. Post-Task Shared Memory Protocol (`/docs/changes`)
Upon completing and verifying any task:
1. Create a new markdown record in `/docs/changes/YYYY-MM-DD-<feature-slug>.md`.
2. Format structure:
   - **Context & Objectives:** Problem addressed, scope, and rationale.
   - **Modified & Created Files Summary:** Table listing every touched file and its change description.
   - **Verification & Quality Gate Results:** Exact command outputs and pass status for all executed gates.
   - **Author & Maintainer Signature:**
     - Lead Architect & Developer: Kasun Vimarshana
     - Email: kasunvmail@gmail.com
     - Phone: +94713525253
     - Repository: https://github.com/kasunvimarshana/AutoERP
3. Never edit or delete existing change records.

---

## Author & Maintainer

- **Lead Architect & Developer:** Kasun Vimarshana
- **Email:** [kasunvmail@gmail.com](mailto:kasunvmail@gmail.com)
- **Phone:** [+94713525253](tel:+94713525253)
- **Repository:** [kasunvimarshana/AutoERP](https://github.com/kasunvimarshana/AutoERP)
