# PrintOS implementation specification

**Scope** · Job entry, estimating, proformas, materials, machine setup, production and fulfillment  
**Repository** · [zubeir493/printos](https://github.com/zubeir493/printos) · [reviewed baseline 8d7833d](https://github.com/zubeir493/printos/tree/8d7833d81da072b35553e0471f795782dc5fa817)  
**Purpose** · Give a coding agent an executable plan for the existing product. This file contains all required examples.

## 1. Instructions for the coding agent

Implement Phases 0–8 in order, then complete verification and handoff. Start by reading the checkout's `AGENTS.md`, `PRODUCT.md`, dependency manifests, applicable guidelines, migrations, policies and tests. Compare current code with the baseline below. If a feature already works, verify it and extend only the missing behavior. Keep unrelated work intact.

- Retain the Laravel 12, Filament 5, Livewire 4 and Pest architecture where present. Follow the installed versions and repository conventions. Reuse the costing engine, workflows, policies, stock services and PDF generators.
- **Keep the current Job Order form.** Preserve the layout, section order, existing shortcuts and role-specific views. Redesign the controls inside **Specifications**. Add calculated rows, summaries and contextual actions to the existing sections. Keep the current resource routes usable.
- Implement one tested slice at a time. At each phase boundary, run the relevant tests, fix regressions and record the files changed, migrations, commands, results and unresolved dependencies. Continue through the requested scope unless a real blocker prevents it. No phase requires a separate design approval.
- Make migrations additive. Support historical data throughout rollout. Use isolated test databases. Keep real purchasing, email, payment, inventory operations and deployment out of automated verification.

### Release scope and cost limits

- **Defer all AI features, including free or locally hosted models.** Skip automated photo and document recognition, AI extraction, model inference and training.
- **Introduce no additional vendor or infrastructure costs.** Exclude paid APIs, subscriptions, metered services, paid datasets, commercial add-ons, trials that expire, billable overages and new hardware requirements. Keep existing shop infrastructure and business functions such as pricing, payments and accounting intact.
- Use deterministic rules, the existing database, supplier files and reusable local catalogs. Prefer existing dependencies and freely usable libraries. All new workflows must work with no outside service credentials and no paid lookup service.
- Leave deferred work for a later decision. Do not build placeholder screens, provider adapters, SDK setup, background jobs or tests for the deferred features. They are outside this release and its acceptance criteria.

### What success looks like

A salesperson opens a previous folding-carton job, changes 5,000 to 10,000 and selects a new date. The material requirement, shortage, planned operations, cost, unit price and margin update. The salesperson can generate a proforma or confirm a direct order. The storekeeper sees the correct pick list. The planner sees the proposed machine work. Nobody retypes the quantity of paper.

**Primary target** · An experienced operator prepares a straightforward repeat for confirmation in under 30 seconds, excluding customer response and external approvals. Measure it. No speed improvement has been established yet.

## 2. Delivery plan

| Phase | Deliverable | Exit check |
| --- | --- | --- |
| 0 | Baseline tests and purchase quantity correction | Stock on hand reduces suggested purchases. Existing financial and warehouse behavior stays covered. |
| 1 | Conditional Specifications and legacy adapter | A job cannot simultaneously request opposing options. Old jobs still open and print. |
| 2 | Shared calculation and application for cartons | The reference carton works through direct entry, Apply estimate and the existing single-line proforma path. |
| 3 | Quick material entry, duplication and receiving | Paste a description once, then recognize the same item at receipt. |
| 4 | Shared material and machine reference catalogs | Resolve a code or model into a reviewable local draft without copying another customer's business data. |
| 5 | Remaining products, saved setups, repeats and comparison | Books, labels and stickers round-trip. Vouchers retain safe manual handling. Repeats use current rates. |
| 6 | Versioned offers and confirmation | Accept one quantity option or multiple distinct products without duplicate jobs or repricing. |
| 7 | Parallel prepress, supply and planning | Each team receives its own actionable data and release blockers. |
| 8 | Actuals, fulfillment and profitability | Record output once. Show production, delivery and payment independently. |

**First usable release** · Phases 0–2. Demonstrate the same carton from inquiry through the existing production process before broadening the workflow. Phases 3–4 speed up onboarding. Phases 5–8 complete the operational rollout.

## 3. Design and data rules for every phase

### Keep these boundaries clear

| Record or view | Responsibility |
| --- | --- |
| Editable job specification | The current product, components, quantities, files, layout, route and pricing choices. One editor serves the entry paths below. |
| Cost estimate | Internal calculation, assumptions, formula version and breakdown. Drafts may be incomplete. Finalized versions stay frozen. |
| Proforma | The customer offer, its selected products or alternatives, commercial terms and issue history. |
| Job order | The production commitment for a selected product, with a link back to the accepted or directly confirmed version. |
| Material request, stock movement, production record, dispatch, payment | Evidence of distinct operational events with their own permissions and reversals. |

Give operators **New job** and **Repeat job**. Reuse the same product editor from a customer, estimate, quote, saved setup or completed dieline. Prefill any known customer, product, die and date. Retain searchable Estimate and Proforma lists for follow-up, revisions and advanced costing.

- **Quick inquiry** — Product or template and quantity are enough to begin. Allow an anonymous preview and a partial draft. Use an estimate draft for an uncommitted inquiry. Do not put it in the production queue or create demand.
- **Direct client order** — Allow entry of the agreed price and customer reference. Confirm without requiring a proforma. Keep existing short manual job drafts usable. If the editor already owns a job draft, update it in place when confirming.
- **Quoted order** — Preview the offer from the editor, issue a revision, record customer acceptance and open the resulting job. Reuse the same mapped specification throughout.
- **Internal run** — Use `make_to_stock`. Hide and clear client billing fields, preserve cost and production requirements, and end with the reviewed finished-stock receipt. Keep `make_to_order` for customer work.
- **Repeat** — Start a fresh draft linked to the source. Show what changed and refresh current rates and stock.

### One calculation, several consumers

Use a versioned input contract per **product line**. Reuse the existing `services.product`, `components`, `finishing`, `consumables` and `commercial` structures. Keep schema version separate from `services.costing_version`. Keep customer, description, quantity and due dates at the appropriate record or line level. Do not create a second editable copy of calculated fields.

A component is a physical part of a product, such as a book cover. An operation is a manufacturing step. A quantity option is a mutually exclusive offer for the same product. Distinct products may be ordered together. Preserve these distinctions in storage and UI.

Use shared PHP services for these operations. Names below describe responsibilities and can follow the checkout's naming conventions.

1. **Normalize** current and legacy inputs into one typed structure. Resolve stable component and operation identifiers. Reject conflicting modes and cross-customer references.
2. **Preview** the normalized input through the existing calculator. Return results, provenance, incomplete fields and actionable warnings. Overlay fresh, warehouse-scoped availability.
3. **Project** the result into allowed views for the editor, customer offer, job ticket, stock plan and machine plan. Each consumer gets only the fields it needs.
4. **Commit** after authorization and validation. Re-read sources for new pricing, compare against the reviewed preview, persist the exact approved input and output, and create or update linked records transactionally. Accepting a previously issued quote uses its frozen commercial values.

Use the existing estimate inputs, lines and `calculation_snapshot` where they fit. Add stable links, a schema version, source revision, timestamps and immutable snapshots where needed. Include the selected layout, rate and tax assumptions, overrides with reasons, and a calculation fingerprint. Preserve the distinction between a frozen calculation and today's live stock. Never use the last preview sent by the browser as the authority for a write.

### Common behavior

- Update on a meaningful selection, a short typing pause or blur. Ignore stale responses. Keep keyboard focus, scroll position, expanded panels and user edits. Reuse request-scoped lookups for quantity comparisons. Refresh authoritative data at commit.
- Preview creates no operational records, reservations, postings, notifications or queue entries. If autosaving, update only the owned draft and show save status. Detect concurrent edits and offer a reload or comparison before replacing a newer version.
- Give each generated value a source such as template, die, calculation, catalog or manual override. Show the differences before applying an estimate to a populated draft. Preserve independent notes and explicit overrides. Provide **Use calculated value**.
- A missing input leaves affected outputs pending. Example — show sheet demand and “Ink rate missing” together. Never present an incomplete calculation as a zero-price job. Point each issue to the control or person that can resolve it.
- Apply permissions in policies, queries, Livewire actions and server-side services. Restrict warehouse availability and customer history to authorized records. Keep financial details out of unauthorized HTML, Livewire state, downloads and shop tickets. Use existing private file access.
- Retain the compact Filament style, keyboard navigation, persistent labels, accessible error text and responsive layout. No full-screen replacement, compulsory multi-step wizard or new dashboard is required.

## 4. Phase 0 — Protect existing work and fix purchase quantities

Review the following integration points before changing behavior. Paths are relative to the repository root. The baseline is a guide to the relevant code.

| Area | Entry points | Current behavior to cover |
| --- | --- | --- |
| Job entry | `app/Filament/Resources/JobOrders/Schemas/JobOrderForm.php`, `Pages/CreateJobOrder.php`, `Pages/EditJobOrder.php`, `Pages/ViewJobOrder.php` under that resource | Run changes clear the estimate link. The job calculates totals from a typed unit price. Material availability primarily appears after saving. |
| Estimate application | `app/Services/JobOrders/JobProductionCosting.php`, `app/Services/Costing/CostEstimateService.php` | Direct linking applies cost categories. Conversion carries some materials but uses older size keys and initially empty deliverables. |
| Quotation conversion | `app/Services/Proformas/ProformaWorkflowService.php`, `app/Models/ProformaTask.php` | The estimate link is applied only for a single matching line. Product family and services are read from the header. |
| Lifecycle | `app/Models/JobOrder.php`, `app/Observers/JobOrderObserver.php`, `app/Services/JobOrders/JobOrderWorkflow.php`, `app/Policies/JobOrderPolicy.php` | Existing price locks, release checks, cost review, completion and journal posting must survive. |
| Warehouse | `app/Filament/Resources/JobOrders/Actions/JobOrderActions.php`, `app/Filament/Support/MaterialRequestActionForms.php` | Generate PO uses remaining unissued demand. Request defaults reuse the original requirement. |
| Production | `app/Filament/Resources/ProductionPlans/Schemas/ProductionPlanForm.php`, `app/Filament/Resources/ProductionPlans/Pages/ViewProductionPlan.php`, `app/Filament/Resources/ProductionPlans/Tables/ProductionPlansTable.php` | Planned fields start at zero. Report creation copies plan figures into actual fields in more than one place. |

First reproduce the purchase defect in a failing test. Fix both action visibility and generation. Recompute shortage for the intended supply warehouse or authorized supply pool inside the transaction. Convert **only the uncovered amount** to supplier purchase units. Preserve the separate contingency policy in Phase 7. Hide or explain a zero-shortage action and prevent an empty PO. Never send or post a PO automatically.

Capture baseline behavior for new jobs, old jobs, estimated and manual jobs, PDF output, pricing locks, tax allocation, over-issue, dispatch reversal, payments and internal receipts. Time a representative repeat and quote with a real operator when available.

**Exit tests** · With 653 required, zero contingency, zero issues and 600 usable sheets, suggest 53 before pack rounding. With 653 or 900 usable sheets, suggest zero. Exclude stock in unauthorized warehouses.

## 5. Phase 1 — Replace Specifications inside the current form

Keep **Job details**, **Materials and files**, **Notes** and **Dates and costing** in their current positions. Retain run quantity and finished size in **Specifications**. Keep relevant independent choices, including typing, cover design and proof requirements. Replace contradictory checkbox groups with single-select controls.

| Field | Control and choices | Conditional behavior |
| --- | --- | --- |
| Artwork | Single-select `ToggleButtons` for Print-ready, New design, Redesign | Print-ready requests supplied files. New design creates a brief requirement. Redesign lets the operator select the previous version and describe changes. |
| Dieline | Existing or New, only for relevant products | Existing opens a searchable die or dieline selector and prefills known dimensions. New shows editable dimensions and **Create dieline**. Allow a verified measured blank where supplied. |
| Print sides | One side, Both sides, Unprinted | One side uses the front only. Choosing Both sides reveals back inks. Unprinted removes active inks, plates and print passes while keeping cutting and finishing. |
| Ink per printed face | Black, CMYK, Pantone, Custom | Black means K. CMYK supplies all four process inks. Pantone shows one `TagsInput` for spot codes. Only Custom shows individual process inks and optional spot tags together. |
| Back inks | Same as front or Different | Default to Same as front. Mirror front changes live while linked. Different opens a separate selector. |
| Printing method | Advanced single select | Show compatible two-sided methods only. Work-and-turn requires a verified imposition and supported costing. Treat unsupported choices as requiring manual review. |
| Colors and yield | Derived text | Show front/back notation and ink names. Show print, die-cut and numbering yields only where relevant. Use one result for equal yields. |

Use one active mode per decision. Exclude values belonging to inactive modes from validation, saved active inputs, the ticket and pricing. Temporary inactive edits may stay in unsaved UI memory. Collapsing a panel or hiding a field by permission must preserve the underlying authorized data. Enforce the same rules for direct Livewire submissions and imports. Use radio or segmented controls for mutually exclusive choices, searchable selects for records, numeric fields with units for dimensions, and checkboxes for independent services.

### Example input fragment

This fragment describes the two printed faces of one carton component inside `services`. Keep the selected die reference and existing material, press, geometry, coverage and route inputs alongside it.

```json
{
  "spec_version": 1,
  "costing_version": "sheetfed-v2",
  "product": {
    "artwork_source": "redesign",
    "dieline_source": "existing",
    "requires_gluing": true
  },
  "components": [
    {
      "role": "stock",
      "print_sides": "both",
      "front": { "mode": "cmyk" },
      "back": { "mode": "spot", "spots": ["186 C", "123 C"] }
    }
  ]
}
```

Normalize duplicate spot codes by case and whitespace. Preserve coated and uncoated suffixes as distinct identities. Require a nonempty spot list in Pantone mode and at least one ink in Custom. Store `same_as_front` as an explicit linked choice or equivalent. Compute effective front and back ink sets server-side and project `front_colors` and `back_colors` into the calculator. The example yields **4/2**. A count alone cannot identify an ink, its cost or the correct plate layout.

The baseline calculator uses one ink item per component. Preserve its existing verified path. For independently priced spot inks, support item and coverage per separation or require a reviewed manual ink cost. Never silently price an unconfigured specialty ink as a generic process ink. Avoid charging both aggregate and per-ink lines.

### Legacy behavior

Read the old `new_design`, `redesign`, `new_dielines`, `old_dielines`, `one_side_print`, `back_side_print`, `work_and_turn`, `full_color`, `colors_used`, `amount_of_colors` and `panton_no1` through `panton_no3` keys. Map only unambiguous cases. Flag contradictory choices or uncertain back-side semantics for review on the next editable draft. Keep original records printable without rewriting them on read. Update `app/Services/JobOrderPrintPdf.php` to present allowed fields explicitly. Never flatten nested services into raw text or expose pricing.

**Exit tests** · Switching New design to Redesign leaves one value. CMYK → Pantone → CMYK removes active spot entries. Two duplicate spot codes count once. Verify 4/0, 4/4, 4/1, 2/0, 5/1 and unprinted. Switching both sides to one clears the active back. Verify the same results after save, reload and PDF generation.

## 6. Phase 2 — Calculate the job as it is entered

### Wire the existing estimator into the form

Reuse `EstimatorRecipe`, `EstimatorRequestContext`, `SheetLayoutCalculator`, `SheetfedCostCalculator`, `CostingResult`, `EstimateArithmetic` and `CostEstimateService` under `app/Services/Costing/`. Extract reusable behavior from `app/Filament/Resources/CostEstimates/Pages/Concerns/HasEstimatorWorkspace.php` and the resource's `Schemas/EstimatorWorkspace.php`. Keep the standalone estimator for advanced work. Both entry points call the same PHP calculation.

- Start with **folding cartons**. Enter a saved die or assembled dimensions, quantity, board, print, finish, glue and packing changes. Generate the technical defaults from the product recipe. Select a unique compatible configured machine automatically. Present a choice when multiple eligible machines remain and no verified shop default applies.
- Integrate `app/Services/Dielines/`, `Dieline` and `DielineImposition`. Launch the generator from the draft and return to the same draft. Preserve customer and quantity. Allow starting a job from a completed layout. Save a reference and frozen geometry or revision. Reusing a die must preserve the original job association.
- Keep assembled dimensions separate from flat blank dimensions including tabs and flaps. Require compatible completed placements or a confirmed measured blank for reliable yield. Validate stock orientation, margins, grain, caliper, printable sides, bleed, gaps, press and finishing limits. Never infer exact yield from the assembled box alone.
- Rank valid layouts with the existing engine. Show a small sheet diagram, stock and press sheet sizes, pieces per sheet, cuts per parent and alternative layouts. Keep technical choices, setup, waste, coverage and machine overrides inside **Advanced production details**. Make overrides auditable and reversible.
- Keep a verified layout on quantity-only changes where it still fits. Invalidate affected confirmations when geometry, die revision, stock, machine, grain or finishing allowances change. Recalculate the affected route, stock and pricing on all relevant changes. Preserve manual rows and intentional zero overrides with their reasons.

### Apply one result consistently

| Existing target | Source and rule |
| --- | --- |
| Job name, customer, family, run, dates | Use the reviewed line and customer context. Keep production deadline, proof due, offer expiry and payment due separate. |
| `size`, `services`, `deliverables` | Project structured finished dimensions, product-specific fields, selected processes and file requirements. Preserve operator instructions and file references. |
| `paper` | Project `material_consumption` grouped by inventory ID and compatible base unit. Populate `inventory_item_id`, `required_quantity`, `reserve_quantity` and unit. Keep component details for explanations. Keep reusable tooling separate. |
| `estimated_production_costs` | Reuse the existing production-cost categories. Count overhead once. Preserve the estimate ID and source calculation revision. |
| Selling subtotal, tax, total | For sheetfed calculations, use `commercial.net_sell` or the explicit agreed net amount, then the applicable tax and total. The estimate's raw `subtotal` represents cost. |
| Machine plan | Carry stable operation identity, component, sequence, machine, workload, basis, plates, passes, setup time and run time. |

Make **Apply estimate** work from creation, edit and the existing link action. Show matching finalized estimates with description, dimensions, customer, quantity and date. Check compatibility beyond the current family, customer and run filter. Explicitly resolve conflicts. An accepted or locked job cannot be overwritten. Changing quantity on a draft forks or refreshes the calculation while retaining its source, instead of merely clearing the estimate ID.

### Pricing and availability

Extend the current sidebar with a compact, permission-aware live summary. Show cost, net unit price, net total, configured VAT, customer total, margin, shortage and missing decisions. Clicking a quantity opens its breakdown. Preserve existing manual pricing and internal production.

- Support **Target margin**, **Markup** and **Agreed unit price**. Retain fixed and percentage overhead and discount. Margin uses selling price as denominator. Markup uses cost. Apply discounts once. Treat an agreed net unit price as final after discount. Calculate its actual margin whenever costs are complete.
- Preserve commercial overrides on draft changes and visibly flag them for reconfirmation when their basis changes. Warn on negative margin and route the exception through applicable cost review. Allow a negotiated amount to be captured while cost is unknown. Display margin as pending. Never silently release an unreviewed job.
- Use decimal arithmetic, existing currency settings and rounding rules. Preserve accepted line totals and tax at their stored precision. Never recompute a locked line from its rounded display price. Respect the existing currency and VAT settings per shop.
- Calculate the availability overlay from the selected issuing location and authorized balances. A draft shortage is a warning. It creates no pick, purchase or reservation.

### Reference fixture A — The demo question

Use a single printed carton component. Parent sheet 700 × 1,000 mm, two 700 × 500 mm press sheets per parent, four cartons per press sheet, one pass, 2% running loss and 30 setup sheets. Assume a verified layout, zero additional handling and finishing losses, zero contingency and 600 usable parent sheets. These are test inputs only.

| Measure | 5,000 cartons | 10,000 cartons |
| --- | ---: | ---: |
| Good press sheets | 1,250 | 2,500 |
| After running loss, rounded up | 1,276 | 2,552 |
| Including setup | 1,306 | 2,582 |
| Parent sheets required | 653 | 1,291 |
| Short before purchase rounding | 53 | 691 |

For this fixture only, calculate `ceil(run / 4)`, then `ceil(good / 0.98) + 30`, then `ceil(gross / 2)`. Keep the engine's reverse operation sequence, per-pass losses, signatures, precutting and weight conversion for real work. Never add modeled waste again as a reserve.

**Exit tests** · Run the fixture through the estimator, direct job, Apply estimate and a single-line quote conversion. They agree on inputs, materials, costs and price. A missing ink rate leaves valid sheet counts visible. A changed stock revokes stale layout confirmation. With full cost 750 and no discount or tax, 25% margin gives 1,000, 25% markup gives 937.50, and a negotiated net total of 900 gives 16.67% margin.

## 7. Phase 3 — Quick entry for materials and receipts

Extend `app/Filament/Resources/InventoryItems/Schemas/InventoryItemForm.php`, `app/Filament/Imports/InventoryItemImporter.php`, `app/Models/InventoryItem.php` and existing purchase and receipt selectors. In `app/Filament/Resources/GoodsReceipts/Pages/ListGoodsReceipts.php`, integrate with the direct receipt picker. Keep `PostDirectGoodsReceipt` as the authority for posting.

### One lookup field

Accept the local SKU, linked barcode or GTIN, supplier item code, manufacturer article, product name or pasted description. Support typing, pasting and an existing scanner that sends keystrokes followed by Enter. Match against local records. Generate labels locally and let staff type the same code without buying equipment.

1. Search authorized local items first. Prefer exact identifier matches within the selected supplier or manufacturer. A known item selects the existing SKU and focuses received quantity. Show the pack size and base-unit equivalent.
2. Search verified catalog matches when available. Show the issuer, description, size, weight and unit to distinguish variants. Multiple plausible matches require a choice.
3. If unmatched, parse explicitly supplied text with unit patterns and a controlled dictionary of material abbreviations. Allow direct paste from a supplier invoice or datasheet. Populate a reviewable draft and ask only for missing or conflicting details. Let an authorized operator **Create and select** without leaving the receipt or job. Preserve the originating form state. Other users can request setup without gaining creation permission.
4. Offer **Duplicate as variant**. Copy reusable attributes, propose a unique editable local SKU and name, and review values affected by a changed weight or format. Clear old codes, balances, movements, purchase history and acquisition costs.
5. Confirm a new item once. Save its supplier mapping and support printing a local barcode label. Product setup creates no initial balance. Only an explicit receipt or existing opening-stock workflow moves inventory.

### Parsing and units

| Sample input | Expected draft |
| --- | --- |
| `FBB 350gsm 70x100cm LG` | Board, 350 g/m², 70 × 100 cm, long grain |
| `Offset 80 g/m² 700 × 1000 mm SG` | Paper, 80 g/m², 70 × 100 cm, short grain |
| `FBB 305gsm 720x1020mm 500mic` | Board, 305 g/m², 72 × 102 cm, 0.500 mm thickness |
| `Ivory 350 70x100` | Keep original text. Ask for missing units and ambiguous weight. |
| `Ink Black 1 kg` | Ink and an explicit pack mass. Hide paper geometry. Leave coverage and density unverified. |

Accept common separators, capitalization, decimal notation and explicit units. Only apply a format preset if it is unambiguous. Flag conflicting sources. Never infer caliper solely from GSM, grain from numeric orientation, printable sides from appearance, or a 500-sheet conversion from the word “ream”. Keep unknown values distinct from zero.

- Inventory width and height currently use **cm**. Product geometry, machine limits and caliper use **mm**. Convert at one boundary. The existing sheet layout calculator already multiplies inventory dimensions by ten. Test for double conversion.
- Preserve dimension order and stock grain. Support sheet and kg base units, pack or ream purchase units, and approved conversion factors. For verified stock, a 700 × 1,000 mm sheet at 350 g/m² has a theoretical mass of 0.245 kg. Use the existing base-unit cost rules.
- Keep fields specific to each material category. Include paper, board, self-adhesive stock, liner, plates, ink, coatings, glue, foil, film, wire, dies and packing. Expose density and calibrated consumption only when relevant. Keep shop waste allowances separate from supplier properties.
- Allow receiving in packs or base units. Show both. Convert exactly once before calling a service that expects base units. Preserve source reference deduplication and the existing inventory valuation rules. A supplier price list cannot overwrite a weighted average acquisition cost.

### Bulk onboarding

Extend the existing CSV importer with explicit dimension units, caliper, grain, printable sides, adhesive status, relevant density and consumption fields, issuer and external identifiers. Preserve legacy headers and local SKU matching. Add a reusable column mapping per supplier for CSV and XLSX price lists. Parse both on the existing server with a no-cost reader. Validate file size and type, enforce import permissions, restrict access to source files and treat spreadsheet cells as data. Keep supplier offers, currency, minimum order quantities, pack increments and effective dates separate from local stock.

Provide preview counts for create, update, duplicate, conflict and invalid rows. Show reason and row number. Apply only reviewed changes. Blank cells cannot erase verified fields. Keep import permissions and existing image-import support. Re-importing the same supplier file must be safe.

**Exit tests** · A code with leading zeros survives import and scanning. A previously mapped SKU resolves without re-entering specifications. Two verified packs of 100 sheets add exactly 200 sheets on posting. A repeated receipt reference cannot add another 200. A duplicated variant has no stock or old barcode. Verify that a shared supply catalog cannot expose another shop's pricing or inventory.

## 8. Phase 4 — Shared catalogs and local machine setup

Keep manufacturer data reusable across installations. Keep the shop's prices, supplier relationships, customers, stock, transactions, rates and machine performance private. Use a versioned, read-only reference dataset that each installation can import or refresh from a local file. Use the current authorization and deployment boundaries. This work does not require a new tenancy architecture.

| Concept | Required behavior |
| --- | --- |
| Reference material | Stable reference ID, brand or mill, grade, category, variant, dimensions with units, GSM, caliper, finish, packing, verified attributes and source provenance. |
| External identifier | Track type, issuer, code as a string and pack level. Distinguish global trade codes, manufacturer articles, supplier SKUs and internal labels. Scope supplier mappings to the company and supplier. A shipment or batch ID must not silently become a product code. |
| Local inventory item | Keep the existing unique SKU. Link the reference version and local overrides. Multiple approved aliases may resolve to the same local item. |
| Reference machine model | Manufacturer, exact model and variant, operation, published size limits, image area, substrate limits, rated output, configuration options, source and revision. |
| Installed machine | Keep a distinct local asset code, optional serial, model reference, installed options, effective limits and shop-specific costing configuration. Two presses of the same model remain separate assets. |

Support lookup by code or name from the existing material and machine forms. Record each source's URL or document reference, revision, verification state and last review. Allow corrections and reviewed local overrides. On catalog refresh, show a field-level difference and preserve intentional overrides and historical snapshots. Never auto-publish private imports to the shared catalog.

### Maintaining the catalog

Use the same review, deduplication and approval process for a bundled reference file, supplier spreadsheet or manually entered manufacturer data. Support versioned JSON for machine profiles and material variants. Verify units and reuse permissions before distributing a dataset. Keep imported prices local to the shop.

Staff can use free, authorized sources such as [Arctic Paper article lists](https://www.arcticpaper.com/support/article-lists/), [Fedrigoni product information](https://specialpapers.fedrigoni.com/paper-products/paper-selector/) and manufacturer specifications from [Heidelberg](https://www.heidelberg.com/global/en/print_and_packaging/products/offset_printing/format_70_x_100/speedmaster_cx_104/technical_data/technical_data_cx_104.jsp) or [Komori](https://www.komori.com/en/global/product/press/offset/40-inch/lithrone_g40_advance.html). Treat these links as references for preparing local data. Product entry and costing must work without contacting those sites.

### Machine setup

Extend `app/Filament/Resources/Machines/Schemas/MachineForm.php` and `app/Models/Machine.php`. Search by brand, model or alias. Prefill published values and expose uncertain options. Confirm installed print units, perfecting, feed orientation, gripper and margins where applicable. Hide offset-only fields on cutters, folders, gluers and other finishing machines. Keep operation-specific units for sheets, finished pieces and surface area.

Collect actual effective speed, hourly rate, setup time, setup waste, running rejects, minimum run and applicable baseline rounds from the shop. Show rated speed separately. Leave `costing_configured` false until local review. Exclude inactive, incompatible or unverified equipment from automatic selection. An unknown model can be created locally or duplicated from an existing profile with a new asset identity.

### Standalone test records

Use these as development fixtures. They carry no local prices, verified stock balances or permissions. The previously prepared `printos-catalog-sample.json` and `printos-materials-demo.csv` are optional. This project must work without either file. Use demo-prefixed SKUs only in development. Preserve source identifiers separately.

| Lookup | Expected source values | Must remain subject to review |
| --- | --- | --- |
| Arctic Paper · `350286` | Munken Premium Cream 13, 80 gsm, 70 × 100 cm, 0.104 mm, BP/500 | Purchase unit, grain, printable sides |
| Premier Paper · `SEP72500A` | Scancote Elegance GC1, 305 gsm, 720 × 1,020 mm, 0.500 mm, pack of 100 | Feed orientation and actual purchase increment |
| Heidelberg Speedmaster CX 104 | Sheet range 340 × 480 to 720 × 1,040 mm, image up to 710 × 1,020 mm, rated 15,000 or optional 16,500 sheets/hour | Installed variant, margins and measured speed |
| Komori Lithrone G40 advance | Sheet up to 750 × 1,050 mm, image up to 710 × 1,020 mm, published maximum 17,200 sheets/hour | Installed units and actual production speed |
| POLAR N 92 PLUS | 920 mm cut width, 920 mm feed depth, 130 mm maximum lift | Turning clearance and actual lift throughput. These dimensions describe a cutter. |

**Exit tests** · Identical supplier codes under two issuers stay separate. Conflicting matches require selection. A refresh cannot modify a confirmed job. A CX 104 profile never sets `production_speed` from its advertised maximum. A second local CX 104 has its own identity and performance.

## 9. Phase 5 — Product recipes, repeats and quantity alternatives

### Product support

| Family | Preserve or capture | Generate and validate |
| --- | --- | --- |
| Books | Trim, text pages excluding cover, binding, text and cover stocks, inks per component, edition, copies per pack and independent design services | Text signatures and cover separately. Saddle stitch adds wire, perfect binding adds glue, hardcover adds case, boards and endsheets. Include spine allowance only when verified. Derive relevant proof slots and routing. |
| Folding cartons | Phase 2 inputs, die reuse or new tooling, glue, coatings and packing | Verified blank, imposition, precut, printing, finishing, die cutting, folding/gluing and packing as applicable. |
| Sheet labels | Size, shape, stock, ink, finish and run | Spacing, bleed, yield and trim or die cutting. |
| Stickers | Label choices plus composite adhesive stock and liner | Validate self-adhesive stock and kiss cutting. Avoid double-charging a liner already in the stock cost. |
| Vouchers | Size, stock, sets, parts, numbering, numbering yield and operator-approved pricing | Keep manual costing and reusable specifications until a dedicated recipe is verified. Never fall through to a label calculator. |

Align product options across job, estimate, proforma, filters, reports, imports, validation and PDFs. Guard the fallback in `CostingRegistry` and `EstimatorRecipe`. Map `services.product.page_count` and `services.product.binding` to the fields currently read as `services.page_no` and `services.binding_type` at legacy boundaries. Use one authoritative value for each. A book's cover and text are components of one deliverable product.

### Saved setups and Repeat job

Let authorized staff save a reusable setup from a reviewed job. Store product defaults, component references, route, verified layout conditions, usual allowances, required files and pricing policy. Resolve current rates when applied. Start with the shop's most frequent products. Show suggested compatible equipment, stock and layouts with a reason for any missing choice.

Extend `app/Services/JobOrders/DuplicateJobOrder.php`. Find prior work by customer, phone, job number or product. Show recent specifications, authorized prior prices and artwork revision. Preselect the previous specification and focus quantity. Preserve source references, never transfer approval. Refresh rates and availability. Show old versus proposed price and margin to authorized users. Reuse of the old price requires an explicit choice.

Reset dates to fresh defaults, financial and approval links, reviewed costs, assignments, stock allocations, orders, requests, issues, output, deliveries, payments and completion timestamps. Preserve allowed references to existing tooling and internal output products. Leave the source job untouched.

### Compare quantities

Use the existing comparison logic for the current run and up to three alternatives. Recalculate fixed costs, waste, machine hours, material demand, shortages, net unit price, total and margin for each valid quantity. Highlight the selected option. Typing a new quantity must never simply multiply the previous unit price unless the operator chose fixed negotiated pricing.

**Exit tests** · Verify all product families and the 68-page book example with four 16-page forms and one four-page form. Verify separate cover requirements. Changing a binding preserves relevant manual work and flags incompatible retained items. A repeat with changed rates and an unchanged die refreshes cost without retyping inputs or carrying over approvals.

## 10. Phase 6 — Offers, revisions and order confirmation

Extend `CostEstimateService`, `ProformaWorkflowService`, `ProformaPdfService`, the Proforma resource, `Proforma` and `ProformaTask`. Preserve the current single-line flow while adding line-level data.

- **Preview proforma** shows only customer-facing description, scope, dimensions, quantity, prices, discount where applicable, taxes, total, validity, delivery and payment terms. Prefill the known customer. Require customer details for issue. Avoid duplicating the job's technical material and file editors in the proforma.
- **Issue** validates the selected revision, stores the final input, output, customer terms and document, and retains existing private download and email actions. Editing a sent, finalized or accepted version creates a new linked revision. Keep superseded documents accessible as history.
- **Record acceptance** captures the exact issued revision, chosen options, responsible user, time and available customer reference. Keep internal approval and customer acceptance distinct. Expired, rejected, cancelled and superseded offers cannot create new demand. Revise or reissue when appropriate.
- **Confirm order** supports direct orders and accepted offers through the same projection. Update an existing eligible draft or create each required job once, show the resulting job immediately and retain links in both directions. For multiple jobs show only the resulting group with clear links.

### Line and revision integrity

Store family, estimate revision, input snapshot, calculation result, material plan, deliverables, agreed amounts and deadline per product line. Reuse existing task inputs, cost breakdown and rate snapshot columns where appropriate. Add option group and selection identity where needed. Use the header fields only as a fallback for historical single-family records.

Give each issued revision its own immutable identity and parent reference. The baseline `CostEstimate::proforma()` relation and `CostEstimateService::createProforma()` assume one linked offer. Distinguish an explicit revision from a retry of the same creation command. Keep the original offer accessible. Restrict `Proforma::recalculateTotals()` to editable versions. For new direct orders, capture the agreed sale and confirmation time explicitly so a draft or design status cannot unlock a confirmed price.

For one line with three quantity alternatives, exactly one alternative contributes to the accepted order. Never sum alternatives into a customer total. For a carton line plus a label line, create two independently tracked jobs when both are accepted. Snapshot the agreed totals for the accepted selection. Keep the existing cent-level tax reconciliation for selected lines, including residual pennies.

Preserve the unique `proforma_task_id` protection. Replace blanket early returns on any linked job with a check of the committed selection. Lock the source and enforce uniqueness for each accepted line and for direct-order retries. Replaying the same command returns its original result. Conflicting retries fail clearly. Roll back the entire conversion on an invalid line. Queue notifications after successful commit.

Recheck current capacity and stock on acceptance. Show any internal cost change separately. Do not reprice a frozen offer using current VAT, machine or paper rates. A production-only substitution requires a revised plan and applicable technical or cost review. A changed customer commitment requires a new commercial revision. Preserve posted history and use established adjustments if financial activity already exists.

**Exit tests** · Accept the 10,000 option from a 5,000/10,000 offer twice. Exactly one job for 10,000 exists. Accept a mixed-family quote and verify independent plans and exact aggregate tax. Simulate a bad second line and concurrent acceptance. Verify the customer PDF, production PDF and restricted-role responses contain no private cost breakdown.

## 11. Phase 7 — Prepare production in parallel

After confirmation, continue through the existing draft, design, production, completed and cancelled states. Reuse the existing next-action behavior in `ViewJobOrder`. Make the current blocker, owner and resolution visible. A confirmed commercial order does not itself authorize a press run.

| Team | Generated work | Decision or input |
| --- | --- | --- |
| Design and prepress | Brief, file slots, die, layout and previous file references | Assign work, upload proof, approve the exact revision |
| Warehouse | Per-SKU requirements, location, open picks, shortages | Confirm actual issue, return or request an exception |
| Purchasing | Consolidated uncovered demand by SKU, location and needed date | Select supplier, approve quantity and price, review draft PO |
| Planning | Proposed operations with machines, workload and duration | Resolve conflicts, assign slots and confirm schedule |
| Finance | Cost review, overrides, margin changes and missing rates | Apply existing approval policy and resolve exceptions |

### Materials and sourcing

Use a single service for live availability, saved job summaries, request defaults and purchase proposals. Keep stock calculations in base units. Group by SKU and compatible unit while retaining the consuming component and operation. Use the same warehouse scope in the estimator and job. An unselected location can show clearly labeled permitted totals until an issuing location is chosen.

| Symbol | Meaning |
| --- | --- |
| P | Reviewed planned consumption including modeled waste |
| C | Explicit extra contingency above P. Track physical reservations separately. |
| I | Net quantity issued to this job after returns |
| R | Open, unissued request balance for this job, including quantities awaiting approval exactly once |
| F | Usable on-hand quantity free of all firm allocations |
| A | This job's unissued firm allocation already excluded from F |
| B | Confirmed inbound quantity assigned to this demand, due in time and still outstanding |

- Routine request default = `max(0, P − I − R)`. A normal pick requires no typed explanation. Record the generated reason internally. Keep reasons for extra requests, replacements and manual exceptions. Track rejected, cancelled and partial requests so they cannot suppress valid demand.
- Current shortage = `max(0, P − I − F − A)`. Purchase need = `max(0, P − I − F − A − B)`. Show contingency-inclusive readiness separately using `P + C`. Include contingency in purchasing only when explicitly selected. Requests never count as supply.
- Where firm allocation or inbound assignment is unavailable, use zero for that adjustment and label on-hand figures indicative. Pool shared stock only once across jobs in a consolidated proposal. Check again under lock at commitment. Never promise the same sheets twice.
- Purchase only the gap. Apply verified conversion, supplier pack increments and minimum order rules at the end. For a gap of 53 sheets with full 100-sheet packs, propose one pack and display 47 excess. Link draft PO lines to demand so retrying reopens or updates that draft. A draft counts as neither on-hand stock nor confirmed inbound supply.
- Generate a pick list from the reviewed plan. A storekeeper performs the actual issue through `MaterialIssueService`. Preserve cumulative excess approval above P, even when extra contingency exists. Use `ReturnJobMaterials` for returns to the source warehouse at recorded cost. Reconcile open requests after a return. Never create an issue from a quote or a form preview.
- Align quantity precision across the estimate, requests, approvals, movements and output checks. The baseline has six-decimal estimate quantities and two-decimal request quantities. Prefer end-to-end precision for fractional units or define one explicit issuance increment and apply it consistently. Keep sheet counts integral. Test 0.003392 L so it cannot become a zero request or a permanent shortage.

### Scheduling and release

Project the production route in execution order. Use operation IDs and explicit units to distinguish parent sheets, press sheets, impressions, finished pieces and area. Support the same job on multiple machines or shifts. Replace inappropriate global uniqueness checks with operation and assignment identities. Do not equate rounds with passes or impressions unless the shop defines the conversion.

Offer a proposed queue while prepress is underway. Keep unreleased work distinct from a runnable machine assignment. Prefill planned quantity, plate count, setup and running duration where supported. Flag missing rates, conflicts and due-date risk. A planner confirms the actual assignment.

Extend `productionReleaseIssues()` and reuse the workflow's server checks. Verify required date and specification, current proofs, verified routing, applicable cost approval and material readiness. A changed file revokes its approval. A changed plan reopens affected checks. Preserve existing direct-client cost approval and internal receipt controls. For quoted jobs require configured technical and financial reviews without inventing a blanket extra approval.

Keep the current planned-issue check in `LogJobOrderProduction` until a batch-based issue policy has been explicitly implemented and tested. Distinguish readiness to schedule, readiness to issue and permission to record output. Prevent circular conditions that require output before issue or release before the only permitted preparation step.

**Exit tests** · At P = 653, I = 400, R = 100, F = 200 and A = B = 0, request 153 and source 53. With 53 assigned inbound due in time, purchase zero and show the arrival as pending. Also test returns, repeated requests, unauthorized warehouses, simultaneous pick attempts, full stock, proof replacement and cancellation.

## 12. Phase 8 — Record actual work once and close the loop

- **Shop floor** — Show instructions, approved files, machine, planned quantity and unit. Record good output, rejects, elapsed time, actual plates and applicable rounds once per operation or batch. Mark unreported figures pending. Remove automatic copying of planned numbers into actuals from both report creation paths. A deliberate “Confirm as planned” must record who confirmed and when.
- **Finished output** — Consume operation records in reports. Only a final good-output event may call the existing production-output service. Use a stable event key so a retry cannot post a second movement. Keep intermediate press sheets out of finished stock. Preserve reversal and reopening behavior. Avoid adding a second write via `JobOrderOutput`.
- **Dispatch** — Reuse `SaveDispatch` and `DispatchStockService`. Prefill the lesser of good output still unshipped and the selected warehouse's dispatchable balance. Confirm quantities, support partial shipments, distinguish dispatched from delivered and preserve reversal on cancellation. Never move the same stock again when marking delivery.
- **Finance** — Prepare invoice lines from accepted amounts, account for deposits, allocations, withholding and voids, and show the remaining balance. Keep recording payment and posting journals under existing authorization and transaction rules. An internal job receives reviewed finished stock through `JobProductionCosting::receiveFinishedStock()` without a customer sale.
- **Progress** — Show produced, dispatched, delivered and paid progress separately. A produced job leaves the floor queue even with an unpaid balance. A paid, produced job can still have pending delivery. Keep existing completion and journal triggers intact. Derive an “all settled” display separately if needed.
- **Profitability** — Compare approved versus actual material quantities, net issue cost, machine time, finishing, overhead and net margin. Never count included shop overhead twice. Label incomplete actuals. Surface prior variances when repeating, without changing saved rates automatically.

**Exit tests** · Produce 5,000, deliver 3,000 and leave an unpaid balance. Show 2,000 still to deliver and zero production remaining. Verify payment before and after output, partial shipments, voids, output corrections and internal stock receipt. Each valid business event posts once.

## 13. Verification, rollout and handoff

### No-cost implementation checks

- With external lookup traffic blocked and no provider credentials, verify material creation from pasted text, CSV and XLSX imports, machine profile selection, repeat orders, recalculation and document generation. Use local fixtures for source data.
- Verify that a missing catalog entry, ambiguous barcode or invalid file leaves manual entry available and creates no unreviewed records. A failed catalog refresh preserves the last verified dataset.
- Review added dependencies, configuration and background tasks. Confirm the release introduces no model runtime, paid service, billing setup or required equipment purchase.

### Regression coverage

Extend the relevant existing Pest suites under `tests/Feature/`. Add focused tests for the new behaviors. Start with the following suites.

| Concern | Existing test files |
| --- | --- |
| Specifications, tickets and repeats | `JobOrderFormTest.php`, `JobOrderPrintTest.php`, `JobOrderReorderTest.php`, `JobOrderUnifiedDeliverablesTest.php` |
| Costing, recipes and layouts | `SheetfedCostingTest.php`, `EstimatorConfiguratorTest.php`, `EstimatorWorkspaceTest.php`, `EstimatorPerformanceTest.php`, `DielineImpositionTest.php` |
| Pricing and confirmation | `CostEstimateWorkflowTest.php`, `ProformaWorkflowTest.php`, `JobOrderProductionCostingTest.php`, `ProductionReleaseFlowsTest.php` |
| Catalogs, receiving and valuation | `InventoryItemMediaAndImportTest.php`, `InventoryItemRawMaterialsTest.php`, `DirectGoodsReceiptTest.php`, `GoodsReceiptImportExportTest.php`, `InventoryAverageCostTest.php` |
| Stock, planning and approvals | `MaterialRequestReasonTest.php`, `MaterialRequestIssueActionTest.php`, `MaterialIssueApprovalWorkflowTest.php`, `ProductionPlanningTest.php`, `PurchaseReceivingWorkflowTest.php` |
| Lifecycle and financial integrity | `JobOrderWorkflowIntegrityTest.php`, `DispatchProductionReadinessTest.php`, `ProductionWorkflowTest.php`, `WorkflowIntegrityTest.php`, `AccountingWorkflowTest.php`, `MysqlFinancialConcurrencyTest.php` |

Example targeted commands from the project root, with the project's test environment configured.

```bash
php artisan test --compact tests/Feature/JobOrderFormTest.php tests/Feature/JobOrderPrintTest.php
php artisan test --compact tests/Feature/SheetfedCostingTest.php tests/Feature/EstimatorPerformanceTest.php
php artisan test --compact tests/Feature/CostEstimateWorkflowTest.php tests/Feature/ProformaWorkflowTest.php
php artisan test --compact tests/Feature/InventoryItemMediaAndImportTest.php tests/Feature/DirectGoodsReceiptTest.php
```

Run the affected suites after each change, the repository formatter on changed PHP, the frontend build when assets change, and the complete applicable suite before handoff. Exercise concurrency using a disposable database. At the reviewed baseline `phpunit.mysql.xml` targets `printos_audit_testing` and its tests rebuild that database. Confirm it is isolated before running. Report skipped coverage honestly.

### Migration and release

- Test fresh installs and upgrades with representative legacy jobs, quotes, materials and machines. Introduce nullable references, versioned readers and indexes before switching writes. Backfill only unambiguous data in restartable batches. Report unresolved records without overwriting them.
- Keep historical prices, proofs, payments, material movements, invoices, dispatches and journals intact. Test that reopening an old record has no write side effects. Preserve links to legacy grouped jobs.
- Roll out the new editor and calculation projections incrementally. Keep the existing manual route available during transition. Support returning to a compatible UI without discarding new snapshots or posting duplicate events. Defer destructive cleanup.
- Check keyboard-only entry, narrow and wide screens, error recovery, duplicate submissions, slow responses and roles with limited money or warehouse access. Review the generated customer and shop PDFs.

### Final operator demonstration

1. Register a board from a description. Link the supplier code. Receive an additional pack without retyping its specifications. Select a machine profile and verify local settings.
2. Quote the Phase 2 carton at both run sizes. Change inks, switch back to CMYK and inspect the computed ticket. Confirm only one option.
3. Verify the shortage, draft purchase and pick quantities. Approve the required files, resolve the shortage, assign a machine and issue material.
4. Log one partial batch, dispatch part of it and record a partial payment. Finish the run, reconcile materials and complete delivery and settlement. Confirm there is one set of stock and financial entries.
5. Repeat the job at a different quantity. Compare time to first reliable price, time to ready-to-run handoff, repeated inputs, corrections and later reconciliation against the old UI and paper. Record actual results or identify the operator trial as outstanding.

**Definition of done** · A supported order moves from inquiry to a priced, approved and executable job with no repeated entry of known customer, product, size, ink, material, yield, quantity or price data. Operators confirm physical events, exceptions and approvals. Every accepted commercial version can be reproduced and every stock movement can be reconciled. The new workflows pass the no-cost implementation checks above.
