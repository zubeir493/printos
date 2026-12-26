# PrintOS Architecture & Workflow Overhaul Specification (`spec.md`)

**Repository:** `zubeir493/printos`

**Stack:** Laravel 12, Filament 5, MySQL 8, Redis, Pest

**Goal:** Replace fragmented, Excel-slower CRUD flows with a clean, industry-standard Print MIS lifecycle tailored for Ethiopian commercial printing and packaging presses:

`CostEstimate` *(Estimator)* → `Proforma` *(optional, pre-sale)* → `SalesOrder` *(Orders — commercial & payments)* → `JobOrder` *(Job Tickets — pure shop-floor spec with multi-component parts, zero pricing)* → `ProductionPlan` & `ProductionReport` *(weekly automated planning & productivity reflection)* → `Dispatch`

## 1. Core Architectural Principles

1. **Enter Specs Once, Never Twice:** `CostEstimate` is the single calculation and spec-entry engine. When a deal is confirmed, it fans out **commercial pricing** to `SalesOrder` and **immutable production specs + component BOMs** to `JobOrder`.

2. **Flexible Entry (Estimator OR Direct Order):** Standard inquiries start in `CostEstimate`, but repeat/agreed-price clients can also start directly in `SalesOrder` (`proforma_id` and `cost_estimate_id` are nullable) and spawn `JobOrder` tickets straight from `SalesOrderItem` without losing payment or actual-cost profitability tracking.

3. **Strict Separation of Commercial vs. Production:**

   * **Proforma** is strictly pre-sale (price offer with expiry). It never accepts payments and never enters production.

   * **SalesOrder** (UI label: **Orders**) owns all customer-facing money (agreed line prices, discounts, 15% VAT, advance deposits, balance payments, and optional Ministry of Revenues fiscal receipt / e-invoice reference).

   * **JobOrder** (UI label: **Job Tickets**) owns strictly technical and operational instructions (quantities, overs/spoilage, component parts, sizes, imposition/ups, substrates to pull, colors, finishing, artwork, dieline/plate refs, due date). **Zero prices, costs, margins, or payment fields on `JobOrder`.**

4. **Multi-Component Jobs (Parts / Signatures):** A single finished product (e.g., a book with a 300gsm Art Card cover + 80gsm inner text pages + 130gsm color insert, or a rigid box with lid + base + inner tray) is **1 `JobOrder`** with **1+ `JobOrderComponent`s**. Each component has its own substrate, sheet/signature math, colors, plates, and machine routing, and all components converge at assembly/binding before dispatch.

5. **Ethiopia-Realistic Billing (No ERP Payment-Link Invoicing):** Retire `Invoice` and `SalesInvoice`/`SalesInvoiceItem` (online payment links are out of scope; legal tax receipts are issued via approved MoR fiscal registers / e-invoicing systems). Track **Payments Received** (cash, cheque, bank transfer ref) and store `fiscal_receipt_number` / `mor_irn` directly on `SalesOrder`.

6. **Role-Based Financial Isolation:** Enforced via Laravel/Filament Policies. Operators, Designers, Prepress, and Storekeepers never see costs, markups, selling prices, or payment balances.

7. **Beat Excel on Speed:** Quoting a walk-in or repeat job must take under 60 seconds on a single reactive screen—no multi-step wizards.

## 2. Target Module Scope & Filament Navigation Map

| Sidebar Label | Canonical Model(s) | In Scope | Explicitly Out of Scope | 
| ----- | ----- | ----- | ----- | 
| **1. Estimator** | `CostEstimate`, `CostEstimateLine`, `CostingServiceType` | Single-screen spec entry (supporting `books`, `labels`, `packages` & multi-component parts), substrate/imposition/waste/press/finishing math, live margin & price, 1-click Proforma or Order conversion | Payments, production scheduling, stock deduction | 
| **2. Proformas** | `Proforma`, `ProformaItem` | Pre-sale customer offer bundling 1+ `CostEstimate`s, frozen quoted prices, VAT, validity date, PDF/Telegram export, status (`draft`, `sent`, `accepted`, `rejected`, `expired`) | Payments, internal cost breakdown, operator specs | 
| **3. Orders** | `SalesOrder`, `SalesOrderItem`, `Payment` | Confirmed commercial commitment (from Proforma, Estimator, or Direct Entry), agreed totals, 15% VAT, advance & balance payments, bank/cheque refs, `fiscal_receipt_number`, owner-only Profitability view | Machine routing, press setup, artwork/dielines, stock picking | 
| **4. Job Tickets** | `JobOrder`, `JobOrderComponent`, `Artwork`, `Dieline`, `DielineImposition`, `MaterialRequest` | Pure shop-floor spec for 1 physical print product (with 1+ paper/material components), proof status, tooling refs, minimal A5/half-A4 printable ticket with QR code | **All prices, costs, margins, discounts, and payments** | 
| **5. Production Plan** | `ProductionPlan`, `ProductionPlanItem`, `Machine` | Weekly machine scheduling, component-level automated time/pass/plate/waste calculation, live weekly machine capacity & late-risk guardrails | Quoting, customer billing | 
| **6. Weekly Reports** | `ProductionReport`, `ProductionReportItem` | 1:1 weekly report paired with `ProductionPlan`, pre-filled actuals & downtime logging, weekly productivity/waste/downtime retrospective, auto-carry-over & `JobOrder` status sync | Quoting, customer billing | 
| **7. Dispatch** | `Dispatch`, `DispatchItem` | Partial/full Delivery Notes against `JobOrder`, receiver sign-off, unpaid-balance warning gate against parent `SalesOrder` | Spec editing, cost calculation | 

## Phase 1: Domain Cleanup & Commercial/Production Separation

### Objectives

* Retire legacy `Invoice` / `SalesInvoice` modules cleanly.

* Upgrade existing `SalesOrder` and `SalesOrderItem` (UI label: **Orders**) to be the single commercial & payment anchor—supporting both Estimator/Proforma conversion and Direct Order entry.

* Strip all commercial/financial responsibilities from `JobOrder` (UI label: **Job Tickets**) and add `JobOrderComponent` so multi-stock jobs (e.g., Books with Cover + Inner Text + Inserts) work cleanly on the shop floor.

* Deliver the minimal, zero-price A5/half-A4 printable Job Ticket PDF.

### Database & Model Changes

1. **Retire Unused Invoicing Modules:**

   * Remove Filament Resources, Pages, Widgets, and routes for `Invoice` and `SalesInvoice`.

   * Write safe migrations to migrate/preserve any existing active receivables/payment links (from `job_orders` / `sales_invoices`) onto `sales_orders` before dropping or deprecating legacy tables (`invoices`, `sales_invoices`, `sales_invoice_items`, and `legacy_job_order_*` if no longer referenced by accounting history).

   * Update `Payment` and double-entry `JournalEntry` accounting mappings so customer payments and receivables post cleanly against `SalesOrder`.

2. **Upgrade `sales_orders` & `sales_order_items`:**

   * Ensure `sales_orders` has: `order_number` (unique, e.g. `SO-2026-0001`), `partner_id` (FK → `partners`), `proforma_id` (nullable FK → `proformas`), `order_date`, `promised_delivery_date` (nullable date), `subtotal`, `discount_amount` (default 0), `vat_rate` (decimal, default `15.00`), `tax_amount`, `total`, `advance_required` (decimal, default 0), `payment_status` (enum: `unpaid`, `partial`, `paid`), `fiscal_receipt_number` (nullable string), `status` (enum: `confirmed`, `in_production`, `ready`, `partially_delivered`, `completed`, `cancelled`), `remarks`, `created_by`, `timestamps`, `softDeletes`.

   * Ensure `sales_order_items` has: `sales_order_id` (FK cascade), `cost_estimate_id` (nullable FK → `cost_estimates`), `inventory_item_id` (nullable FK — optional for off-the-shelf stock items), `description`, `quantity`, `unit_price`, `total`, `timestamps`.

   * `payments`: ensure `sales_order_id` (FK → `sales_orders`) is the canonical commercial target, storing `amount`, `payment_date`, `payment_method` (`cash`, `bank_transfer`, `cheque`, `telebirr`, etc.), `reference_number`, `bank_id`, `notes`. Recalculate `SalesOrder.payment_status` transactionally whenever a payment is recorded/voided.

3. **Strip Financials from `job_orders` & Add `job_order_components` (Pure Production Ticket):**

   * On `job_orders`: add `sales_order_id` (FK → `sales_orders`), `sales_order_item_id` (nullable FK → `sales_order_items`), `cost_estimate_id` (nullable FK → `cost_estimates`), `parent_job_order_id` (nullable self-FK for reorders), `is_repeat` (boolean, default false), `reuse_tooling` (boolean, default false), `priority` (enum: `low`, `normal`, `high`, `urgent`), `quantity` (finished product qty), `finishing_summary` (json — job-level assembly/binding/packaging steps), `spec_snapshot` (json), `artwork_id` (nullable FK), `dieline_id` (nullable FK), `proof_status` (enum: `not_required`, `pending`, `sent`, `approved`).

   * Remove/deprecate financial columns from `job_orders` (`subtotal`, `total`, `advance_amount`, `advance_paid`, `cost_calc_file`) and `task_cost` from `job_order_tasks`.

   * Create `job_order_components`: `id`, `job_order_id` (FK cascade), `name` (e.g. `Main`, `Cover`, `Inner Text`, `Color Insert`, `Box Base`, `Box Lid`), `sort` (tinyInt, default 1), `inventory_item_id` (nullable FK → `inventory_items` — the specific paper/board stock for this part), `flat_width` (decimal), `flat_height` (decimal), `pages` (nullable unsignedSmallInteger — for book signatures), `ups` (unsignedSmallInteger, default 1), `net_sheets` (unsignedInteger), `waste_sheets` (unsignedInteger, default 0), `colors_front` (unsignedTinyInteger, default 0), `colors_back` (unsignedTinyInteger, default 0), `finishing_steps` (nullable json — part-specific finishing e.g. lamination on Cover only), `plate_reference` (nullable string), `dieline_id` (nullable FK), `remarks` (nullable text), `timestamps`.

     * Single-stock jobs (e.g., flyers, labels, single-board boxes) automatically have 1 default `Main` component; multi-stock jobs (e.g., books) have 2+ components (`Cover`, `Inner Text`, etc.).

4. **Filament Resources, Navigation Labels & Policies:**

   * Set clean Filament navigation labels (`Estimator`, `Proformas`, `Orders`, `Job Tickets`, `Production Plan`, `Weekly Reports`, `Dispatch`) to eliminate `SalesOrder` vs. `JobOrder` confusion.

   * Upgrade `SalesOrderResource` (visible to Sales, Finance, Owner) with `SalesOrderItemsRelationManager` (including a **"Create Job Ticket"** action on each item for Direct Orders bypassing the Estimator), `PaymentsRelationManager`, `JobOrdersRelationManager`, and a clean financial summary header (Total, Paid, Balance Due, Fiscal Receipt #).

   * Refactor `JobOrderResource` so **no price, cost, margin, or payment field ever appears** on the table, form, infolist, or PDF, and display its `JobOrderComponent`s cleanly as a compact spec table.

   * Add a **"Print Job Ticket"** action generating a clean, high-contrast **A5 / half-A4 PDF** containing: Job #, Due Date, Priority, Customer Name/Code, Finished Qty, a per-component Material & Press table (Part Name, Stock to Pull, Cut/Press Size, Ups, Net+Waste Sheets, Colors, Part Finishing, Plate/Die #), Job-level Binding/Assembly steps, QR code, and operator sign-off boxes.

### Acceptance Criteria (Phase 1)

* [x] `Invoice` and `SalesInvoice` are removed from navigation and cleanly retired.

* [x] Recording an advance or balance payment on a `SalesOrder` updates `payment_status` and posts balanced double-entry accounting transactions atomically.

* [x] Direct `SalesOrder` creation (without a `CostEstimate` or `Proforma`) works end-to-end and can spawn linked `JobOrder` tickets via a **"Create Job Ticket"** action.

* [x] A book `JobOrder` supports 2+ `JobOrderComponent`s (e.g. Cover + Inner Text with different `InventoryItem` stocks and colors) and prints them cleanly on one zero-price A5 Job Ticket PDF.

* [x] `JobOrderResource` and its printed Job Ticket PDF expose zero financial data; verified by Pest feature tests for Operator role.

* [x] All existing Pest tests updated and passing.

## Phase 2: Single-Screen Fast `CostEstimate` & Instant `Proforma` / `SalesOrder` Handoff

### Objectives

* Make quoting faster than the print press owner's Excel sheet while supporting `books`, `labels`, and `packages` (including multi-component parts).

* Eliminate duplicated costing JSON on `proforma_tasks`.

* Support both formal Proforma workflows and 1-click walk-in/direct `SalesOrder` confirmation.

### Implementation Details

1. **Single-Screen Reactive `CostEstimate` UI:**

   * Replace the multi-step wizard UX (`cost_estimate_inputs` step-by-step navigation) with a **single-screen two-column Filament Page/Form**:

     * **Left column (Inputs):** Service Type (`labels`, `packages`, `books`) + quick Presets, optional `Partner` (with quick-create modal), Quantity, Finished Size, **Components Repeater** (collapsed to 1 compact section for single-stock jobs; expands cleanly to `Cover` + `Inner Text` + optional `Insert` for `books` or multi-part `packages`, each with its own `InventoryItem` substrate, pages, colors, and part finishing), Job-level Finishing/Binding, Machine override, Margin %.

     * **Right column (Sticky Live Output):** Per-component Sheet/Imposition summary (ups, net sheets, waste sheets, total sheets), itemized cost breakdown (Materials by component, Plates/Tooling, Press/Machine, Finishing/Binding, Overhead), Margin, Subtotal, 15% VAT, Unit Price, and Grand Total.

   * Debounce Livewire reactivity cleanly (`live(debounce: 250)`) or compute lightweight subtotals client-side via Alpine.js so typing feels instantaneous.

   * Preserve `costing_service_types` (`calculator_class` / `schema_class`) as the calculation engine.

2. **Clean `Proforma` & `ProformaItem` (Pre-Sale Only):**

   * Replace `proforma_tasks` costing duplication (`inputs`, `cost_breakdown`, `rate_snapshot`) with clean `proforma_items` (`proforma_id`, `cost_estimate_id`, `description`, `quantity`, `unit_price`, `total`).

   * A `Proforma` can bundle **1 or multiple `CostEstimate`s** (e.g., boxes + labels on one quote).

   * Clean status lifecycle: `draft` → `sent` → `accepted` | `rejected` | `expired`.

   * Clean, branded Proforma PDF (shows customer TIN, line items, 15% VAT, validity date, payment terms; never shows internal costs or margins).

3. **One-Click Handoff Actions:**

   * On `CostEstimate`:

     * **"Save & Download Proforma"**: Creates/links a `Proforma` in 1 click and immediately downloads the PDF.

     * **"Confirm & Create Order"**: For walk-in/direct customers; in a single DB transaction creates `SalesOrder` + `SalesOrderItem` + `JobOrder` + all `JobOrderComponent`s (and optional auto-drafted `MaterialRequest` lines per component substrate) and redirects to the `SalesOrder` or printable `JobTicket`.

   * On `Proforma`:

     * **"Approve & Convert to Order"**: Marks Proforma `accepted`, creates 1 `SalesOrder` with all `ProformaItem`s, and spawns **1 `JobOrder` per item** (each with its `JobOrderComponent`s) inside a single DB transaction.

### Acceptance Criteria (Phase 2)

* \[ \] User can price a single-stock (`labels`/`packages`) or multi-component (`books`/`packages`) job and download a Proforma PDF from a single screen without stepping through a wizard.

* \[ \] Converting a `Proforma` or clicking **"Confirm & Create Order"** atomically creates `SalesOrder` + `JobOrder` + per-component `JobOrderComponent` rows in `DB::transaction()` with zero re-entry.

* \[ \] Pest tests cover single-item, multi-item, multi-component book, and walk-in conversion flows.

## Phase 3: 1-Click Reorders (Re-Quote & Touchless Repeat)

### Objectives

* Turn every completed `JobOrder` (including all its `JobOrderComponent`s) into a reusable customer print spec.

* Automatically guard against outdated paper/material prices on repeat quotes.

### Implementation Details

1. **Reorder Service (`ReorderService`):**

   * Given a past `JobOrder` (and its linked `CostEstimate` + `JobOrderComponent`s), supports two modes:

     * **Mode A — Re-Quote Reorder (`createRequoteEstimate`):**

       * Clones the previous `CostEstimate` inputs (including all components) into a new `CostEstimate` linked via `parent_job_order_id`.

       * Re-runs `CostingServiceType.calculator_class` against **current** `inventory_items` unit prices and `machines` hourly rates.

       * Auto-attaches the previous `Artwork` and per-component `Dieline` / `plate_reference` with a `reuse_tooling` toggle (when enabled, sets plate/die setup cost to `0`).

       * Displays a non-blocking **Price Comparison Banner** in the Estimator UI: *"Previous unit price: X ETB → Current cost-adjusted unit price: Y ETB (Material delta: +Z%)"*.

     * **Mode B — Direct Repeat Order (`createDirectRepeatOrder`):**

       * Skips `Proforma`; clones into a new `SalesOrder` + `JobOrder` + `JobOrderComponent`s (`is_repeat = true`, `parent_job_order_id = old.id`, pre-linked `artwork_id` & `dieline_id`, `proof_status = approved` by default if artwork unchanged) using either the last agreed price or recalculated price (user choice in modal).

2. **UI Entry Points:**

   * **"Reorder"** action button on `JobOrderResource` (table row & view page) with modal to choose *Re-Quote (Edit Qty / Update Prices)* vs. *Direct Repeat Order*.

   * **"Job History / Reorder"** tab on `PartnerResource` showing all past `JobOrder`s for that customer with 1-click Reorder.

### Acceptance Criteria (Phase 3)

* \[ \] Re-Quote Reorder recalculates costs across all components using live `InventoryItem` prices and zeroes tooling setup cost when `reuse_tooling` is toggled on.

* \[ \] Direct Repeat Order creates a linked `SalesOrder` + `JobOrder` + `JobOrderComponent`s with `parent_job_order_id`, `artwork_id`, and `dieline_id` preserved.

* \[ \] Pest tests verify live price recalculation when any component's paper price changes between original order and reorder.

## Phase 4: Automated Weekly `ProductionPlan` (Time, Passes, Waste & Capacity Engine)

### Objectives

* Eliminate manual calculation of sheets, plates, rounds, and hours when scheduling jobs/components onto machines for the week.

* Allow multi-component jobs (e.g., Book Cover on 4C press, Book Inner Text on 2C press, both converging on Binding) to be scheduled independently.

* Give planners real-time weekly machine capacity and late-delivery visibility.

### Database & Model Changes

1. **Extend `machines`:**

   * Add `color_units` (unsignedTinyInteger, nullable — e.g., 1, 2, 4, 5 for presses; null for cutters/laminators/die-cutters/binders).

   * Add `max_sheet_width` (decimal 8,2, nullable), `max_sheet_height` (decimal 8,2, nullable).

   * Add `weekly_capacity_minutes` (unsignedInteger, default `2640` = 44 hrs/week) and `daily_capacity_minutes` (unsignedInteger, default `480` = 8 hrs/day).

2. **Upgrade `production_plan_items`:**

   * Add `job_order_id` (FK → `job_orders`), `job_order_component_id` (nullable FK → `job_order_components` — populated for part-specific steps like printing/lamination/die-cutting; nullable for whole-job assembly/binding), and `operation_type` (string/enum: `prepress`, `cutting`, `printing`, `lamination`, `die_cutting`, `folding`, `binding`, `gluing`, `finishing`).

   * Add `scheduled_date` (date, nullable), `planned_waste_sheets` (decimal 15,2, default 0), `planned_setup_minutes` (unsignedInteger, default 0), `planned_run_minutes` (unsignedInteger, default 0), `planned_minutes` (unsignedInteger, default 0), `planned_machine_cost` (decimal 15,2, default 0).

### Automation Engine (`ProductionTimeCalculator` Service)

When a planner selects `job_order_id` (+ `job_order_component_id` when multi-part + `operation_type`) and `machine_id`:

1. **Machine Filtering:** Filter selectable machines by the component's substrate (`supported_materials`) and sheet dimensions (`max_sheet_width`/`max_sheet_height` if set).

2. **Auto-Calculations (reading from the selected `JobOrderComponent`, or `JobOrder.quantity` for binding/assembly):**

   * **Passes (`planned_rounds`):** For printing operations with `color_units`:
     `passes = ceil(colors_front / color_units) + ceil(colors_back / color_units)` (minimum 1). For non-printing operations, default `1`.

   * **Plates (`planned_plates`):** `0` if `job_order.reuse_tooling` is true or non-offset; otherwise `colors_front + colors_back` (multiplied by signatures if book text component has `pages` > 0).

   * **Waste (`planned_waste_sheets`):** `(machine.setup_waste * passes) + (net_sheets * run_waste_percent)`.

   * **Total Quantity (`planned_quantity`):** `net_sheets + planned_waste_sheets` (or finished `job_order.quantity` for binding/gluing).

   * **Setup Time (`planned_setup_minutes`):** `machine.setup_time_minutes * passes`.

   * **Run Time (`planned_run_minutes`):** `ceil(((planned_quantity * passes) / machine.production_speed) * 60)` (guard against division by zero if `production_speed <= 0`).

   * **Total Time (`planned_minutes`):** `planned_setup_minutes + planned_run_minutes`.

   * **Planned Cost (`planned_machine_cost`):** `(planned_minutes / 60) * (machine.hourly_cost + machine.electricity_cost)` (hidden from operators).

### Filament UI Enhancements

* Reactive `ProductionPlanResource`: selecting `JobOrder` → `Component` (auto-selected if only 1 component) → `Machine` immediately populates all planned fields and displays human-readable duration (e.g., `2h 40m`), while still allowing manual supervisor override.

* **Live Weekly Machine Capacity Summary:** Per-machine progress bar on the `ProductionPlan` page showing `Booked Hours / Weekly Capacity Hours` and percentage.

* **Guardrail Badges:** Highlight **Overbooked** (`> 100%` weekly capacity) and **Late Risk** (`scheduled_date > job_order.due_date`).

### Acceptance Criteria (Phase 4)

* \[ \] Selecting a `JobOrder` (+ `JobOrderComponent` for multi-stock jobs) and `Machine` auto-populates `planned_rounds`, `planned_plates`, `planned_waste_sheets`, `planned_quantity`, `planned_setup_minutes`, `planned_run_minutes`, and `planned_minutes`.

* \[ \] A book job can schedule its `Cover` on a 4C press and its `Inner Text` on a 2C press independently in the same weekly `ProductionPlan`.

* \[ \] Unit tests for `ProductionTimeCalculator` cover 1C/2C/4C presses, double-sided jobs, multi-signature book text components, repeat jobs (`reuse_tooling = true`), and zero-speed edge cases.

* \[ \] Weekly capacity bar accurately sums booked minutes per machine and flags overbooking and late-due-date risks.

## Phase 5: Weekly `ProductionReport` (Reflection & Actuals), `Dispatch` Gate & Job Profitability

### Objectives

* Keep `ProductionReport` **weekly (1:1 paired with `ProductionPlan`)** so Production and Management can review weekly productivity, downtime root causes, and waste variance together.

* Eliminate repetitive data entry by pre-filling the weekly report from the approved `ProductionPlan`.

* Auto-advance `JobOrder` progress from actual floor output and close the loop with `Dispatch` balance checks and owner-only **Estimated vs. Actual Profitability**.

### Database & Model Changes

1. **Extend `production_report_items`:**

   * Keep `production_report_id` (FK → weekly `production_reports`, paired 1:1 with `production_plan_id`), `production_plan_item_id`, and `date` (so multi-day runs within the week can log daily entries against the same weekly plan item).

   * Add `actual_waste_sheets` (decimal 15,2, default 0).

   * Add `actual_minutes` (unsignedInteger, default 0).

   * Add `downtime_minutes` (unsignedInteger, default 0).

   * Add `downtime_reason` (nullable enum/string: `power_outage`, `paper_jam`, `plate_remake`, `waiting_for_stock`, `machine_maintenance`, `color_adjustment`, `other`).

   * Add `is_completed` (boolean, default false).

2. **Pre-Filled Weekly Report Workflow:**

   * Action **"Generate Weekly Report"** on an approved `ProductionPlan` (or auto-created on plan approval) pre-populates the paired `ProductionReport` with all `ProductionPlanItem`s for that week (showing component name, machine, and planned targets).

   * Each row has a 1-click **"Ran as Planned"** toggle that copies planned qty/plates/rounds/minutes into actuals; supervisors only edit variances and downtime.

3. **Weekly Productivity & Reflection Summary (Management + Production View):**

   * Display a live summary header/widgets on `ProductionReportResource` showing:

     * **Plan Adherence:** % of planned items completed within the week & Planned vs. Actual total sheets.

     * **Machine Efficiency:** Planned Hours vs. Actual Run Hours vs. Total Downtime Hours per machine.

     * **Downtime Breakdown:** Grouped hours by `downtime_reason` (e.g. Power Outage vs. Plate Remake vs. Paper Jam) so management can target bottlenecks.

     * **Waste Variance:** Planned Waste Sheets vs. Actual Waste Sheets per machine.

     * **Carry-Over to Next Week:** Uncompleted items (`is_completed = false`) automatically flagged with remaining quantity so a 1-click **"Carry Over to Next Week's Plan"** action rolls them forward without re-entry.

4. **Automatic Rollups on Report Submission:**

   * **Job Status Sync:** When all planned operations across all components (and assembly/binding) for a `JobOrder` are marked completed, automatically transition `JobOrder.status` to `ready_for_dispatch` (and update parent `SalesOrder.status` when all child `JobOrder`s are ready).

5. **Dispatch Balance Warning Gate:**

   * On `DispatchResource`, link deliveries directly to `JobOrder` (supporting partial deliveries and tracking `delivered_qty` vs. `ordered_qty`).

   * Display a prominent warning banner if parent `SalesOrder.payment_status !== 'paid'` (showing remaining balance due to authorized roles, or a generic "Finance clearance required" hold to operators/storekeepers).

6. **Owner-Only Job Profitability View:**

   * Add a **Profitability** tab/infolist section on `SalesOrderResource` (restricted to Owner/Finance roles) comparing:

     * **Agreed Revenue:** `SalesOrder.subtotal` (pre-VAT)

     * **Estimated Cost:** Sum of linked `CostEstimate` costs (or `— (Direct Order)` when created directly without an estimate)

     * **Actual Cost:** Issued `MaterialRequest` stock cost (across all components) + `ProductionReportItem` actual machine cost (`(actual_minutes / 60) * (hourly_cost + electricity_cost)`) + actual waste/extra plates

     * **Actual Gross Margin (ETB & %)** and **Variance vs. Estimate**.

### Acceptance Criteria (Phase 5)

* \[ \] Approving a weekly `ProductionPlan` generates/pre-fills its paired weekly `ProductionReport` with all scheduled items and component labels.

* \[ \] Weekly `ProductionReport` displays Plan Adherence, Machine Efficiency (Planned vs. Actual vs. Downtime hours), Downtime by Reason, Waste Variance, and a 1-click Carry-Over action for unfinished items.

* \[ \] Submitting a weekly report updates `JobOrder` progress/status automatically once all components + binding steps finish, and feeds into the `SalesOrder` Profitability summary (including graceful handling of Direct Orders where `cost_estimate_id` is null).

* \[ \] `Dispatch` warns when releasing goods on an unpaid `SalesOrder` without exposing prices to shop-floor roles that shouldn't see them.

* \[ \] Full Pest test suite (unit + feature) passes with zero regressions.