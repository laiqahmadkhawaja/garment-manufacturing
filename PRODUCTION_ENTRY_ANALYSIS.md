# Production Entry Analysis & Redesign Guide
**Source:** Client's Excel Workbook (`TestBook-1_(1).xlsb`) vs. Current Garment ERP (`c:\xampp\htdocs\Garment`)  
**Scope:** Keep existing modules untouched (Products, Workers & Ledgers, Customers, Suppliers, Payments). Focus **only** on fixing and aligning **Production Entry** (`modules/production/index.php`) with the client's actual factory workflow.

---

## 1. Client's Factory Workflow Overview (Excel Workbook Structure)

The client runs a **Knitwear / Sweater Factory** (flat knitting machines: China, CNC, CMS 430, TC, 402/422). The Excel workbook has **12 sheets**, of which only **4 are daily entry sheets** and **8 are master/auto-calculated sheets**:

| Sheet | Role | Daily Entry? |
|---|---|---|
| `Order Book` | Lot creation + Machine Knitting (element-wise operator production) | **Yes** |
| `DarziDetail` | All post-knitting work (Katai, Darzi, Safty, Tankay, Kaj, Button, Muramtiya, Packing, Ready Count) | **Yes** |
| `LALA` | Panel Press (`Front`, `Back`, `Bazo`, `Pocket`, `Tape`) weighted calculation | **Yes** |
| `Payment` | Weekly worker payments (horizontal grid: 1 date row × all workers) | **Yes** |
| `NAMES` | Master data: 17 Machines, Master monthly salary formula, Complete Work Rate List | Master |
| `KATAI` | Style split (`Gersi`, `Sendo`, `Coati`, `Jacket`, `Shawl`, etc.) → auto required qty per operation | Auto |
| `Dashboard` | Operator balances (with Partner mapping), Darzi balances, Product/Size/Yarn totals | Auto |
| `Workers`, `Stock`, `Print`, `Lot`, `LALA_ok` | Formula-driven summary & print reports | Auto |

---

## 2. Exact Production Entry Mechanism (4 Core Rules)

### Rule 1: Operator (Knitting) Entry — Single Shift vs. Double Shift

- **Operator–Partner Pairing (`Dashboard`):** Each main machine operator can have a 2nd-shift Partner (e.g., `Butt ↔ Naveed`, `Adnan ↔ Arshad`, `Asad ↔ Maaz`, `Hashim ↔ Adnan`).
- **Per-Element Inputs (`Order Book`):**
  - `Time (T)`: Machine time in **minutes per piece** (e.g., Front `29` min, Back `15.5` min, Bazo `16` min, Pocket `6` min).
  - `Sh1 (Z)`: Pieces knitted in Shift 1 (Day Operator).
  - `Sh2 (AA)`: Pieces knitted in Shift 2 (Night / Partner Operator, optional).
  - *(Optional `SH3 (AB)`: 3rd shift if ever used, same rate as Sh2.)*

#### Case A: Single Shift (`Sh2 = 0` or empty)
- **Rate:** **Rs. 0.90 / minute**
- **Formula:**
  $$\text{Shift 1 Amount} = \text{Sh1} \times \text{Time} \times 0.90$$
- **Example (Lot 1, `Pocket`, Operator: Molvi):**  
  `108 pcs × 6 min × 0.90 = Rs. 583.20`

#### Case B: Double Shift (`Sh2 > 10` pieces)
- **Rate:** When 2nd shift runs (`Sh2 > 10` pcs), **BOTH shifts earn Rs. 0.95 / minute**!
- **Excel Formulas:**
  1. `Sh1 Base (AE)` = `Sh1 × Time × 0.90`
  2. `Rate Difference (AI)` = `IF(Sh2 > 10, Sh1, 0) × 0.05 × Time` *(extra Rs. 0.05/min credited to Shift 1 Operator)*
  3. `Sh2 Amount (AF)` = `Sh2 × Time × 0.95` *(credited to Shift 2 / Partner Operator)*
- **Net Payout:**
  - **Shift 1 Operator:** `Sh1 × Time × 0.95` (`AE + AI`)
  - **Shift 2 Operator (Partner):** `Sh2 × Time × 0.95` (`AF`)
- **Example (Lot 1, `Front`, Operator: Butt + Partner, `Time = 29 min`, `Sh1 = 200`, `Sh2 = 16`):**
  - Butt (Shift 1): `200 × 29 × 0.90 (5,220)` + `200 × 29 × 0.05 (290)` = **Rs. 5,510.00**
  - Partner (Shift 2): `16 × 29 × 0.95` = **Rs. 440.80**
- **Edge Case (`0 < Sh2 <= 10`):** Shift 1 stays at `0.90/min` (no `+0.05` bonus), Shift 2 gets `0.95/min`.
- **Direct Per-Piece Rate Shortcut (`U`):** Sometimes client enters per-piece rate `U` instead of minutes; Excel back-calculates `Time = U / 0.90`.

> **CRITICAL RULE:** Shift (`Single` vs `Double`) and Operator are **PER ELEMENT**, NOT locked to the whole Lot!  
> Example: In Lot 1, `Front/Back/Bazo` were made by **Butt** (Double Shift), while `Pocket` of the **same Lot 1** was made by **Molvi** (Single Shift). In Lot 4, `Front` = Adnan, `Back/Bazo` = Arshad, `Pocket` = Molvi.

---

### Rule 2: Element-Wise (Part-Wise) Entry Rules

1. **Element-wise entry applies ONLY to 2 stages:**
   - **Knitting (`Order Book`)**: `Front`, `Back`, `Bazo`, `Pocket`, `Moday`, `V`, `Gala` (or `Front1` / `Front2` when a lot has 2 designs).
   - **Panel Press (`LALA`)**: `Front`, `Back`, `Bazo`, `Pocket`, `Tape`, `Back2`.
   - **All other operations** (`Katai`, `Darzi`, `Safty`, `Tankay`, `Kaj`, `Button`, `Muramtiya`, `Packing`) are entered on **whole garment pieces** (NOT element-wise).
2. **Each Element has its own Target Qty (`PC per color × Colors`):**
   - Element qty is **not always equal** to Lot total pieces:
     - Lot 1 (`18 DZ = 216 pcs`, 6 colors): `Front = 36×6 (216)`, `Back = 36×6 (216)`, `Bazo = 72×6 (432)` *(2 sleeves/pc)*, `Pocket = 18×6 (108)`, `Moday = 0` *(skipped)*.
     - Lot 2 (`18 DZ = 216 pcs`, 6 colors): `Front1 = 18×6 (108)`, `Front2 = 18×6 (108)`, `Back = 216`, `Bazo = 0` *(sleeveless)*, `V = 108×6 (648)`.
     - Lot 5 (`36 DZ = 432 pcs`, 6 colors): `Front1/2 = 432`, `Back = 432`, `Bazo = 432`, `Pocket = 216`, `Moday = 432`, `Gala = 432`.
3. **Completion Check:** Per element row → `Pending = Target Qty - Sh1 - Sh2`. When `0`, status = `COMPLETE`.

---

### Rule 3: Rate Systems Across All Operations

| Operation / Stage | Rate Type | Exact Formula / Rates (from `NAMES`, `Order Book`, `LALA`) |
|---|---|---|
| **Knitting (Operator)** | **Per Minute** | Single Shift = **Rs. 0.90/min**; Double Shift (`Sh2 > 10`) = **Rs. 0.95/min** (both shifts). Make `0.90` & `0.95` configurable in settings/worker! |
| **Panel Press (`LALA`)** | **Per Dozen (Weighted Panels)** | `Total = (Front+Back+Bazo)×Color/2.5 + Pocket×Color/4 + Tape×Color/12 + Back2×Color` → `Dozens = Total / 12` → `Amount = Dozens × Rs. 72` |
| **Katai** | **Per Piece** | `Katai = Rs. 12/pc`, `Ekatai (Export) = Rs. 24/pc` |
| **Safty** | **Per Piece** | `Safty = Rs. 10/pc`, `Esafty (Export) = Rs. 20/pc` |
| **Darzi (Stitching)** | **Per Piece (Work-Code Based)** | Depends on specific work code (see table below) |
| **Tankay** | **Per Dozen (÷ 12)** | `Rs. 60/dz` = **Rs. 5.00/pc** |
| **Kaj** | **Per Dozen (÷ 12)** | `Rs. 80/dz` = **Rs. 6.67/pc** |
| **Button** | **Per Dozen (÷ 12)** | `Rs. 84/dz` = **Rs. 7.00/pc** (`Button6 = 100/12`, `ButtonShawl = 96/12 = Rs. 8/pc`) |
| **Muramtiya** | **Per Piece** | `Muramtiya = Rs. 8/pc`, `ShawlMuramay = Rs. 10/pc` |
| **Packing** | **Per Piece** | `P+C (Packing + Checking) = Rs. 8/pc`, `P (Packing Only) = Rs. 5/pc` |
| **Kadhari (Embroidery)** | **Per Piece (Custom)** | Variable per design (e.g., `Rs. 110 – 120/pc`) |
| **MallPress** | **Tracking Only (Rs. 0)** | Logged in `DarziDetail` at `Rs. 0` just to track status; money is calculated in `LALA` |
| **PC (Ready Stock)** | **Count Only (Rs. 1)** | Dummy `Rs. 1` in Excel just to sum ready stock per lot |
| **Master (e.g. Yousaf)** | **Monthly Salary** | `60,000 / WorkingDays × (WorkingDays - Holidays)` |

#### Darzi / Work Code Rate Reference (from `NAMES` sheet)
| Code | Detail | Rate (Rs/pc) |
|---|---|---|
| `coati` | Pocket Jati Slik Gala V + Gol + Label | 45 |
| `CoatiOP` | Coati Open Pocket | 38 |
| `CoatiOPD` | Coati Open Pocket Design | 42 |
| `CoatiGolP` | Coati Gol Pocket Design | 42 |
| `Aline` | Aline Kanda Pocket Label Salai | 50 |
| `Fulzip` | Pocket Gents Zip Golgala Label Tanka | 65 |
| `FurShawl` | Shawl Fur | 60 |
| `Sendo` | Mithu Sendo | 32 |
| `ChakGala` | Shirt Chak Gala | 31 |
| `EGG` | Golgala Export | 35 |
| `GML` | Gol Moda Label | 25 |
| `ThelaPocket` | Thela Pocket | 24 |
| `Sultani` | Open Pocket + Label + Thoka | 23 |
| `OPS` / `GolPocket` | Open Pocket Design Single / Gol Pocket | 23 |
| `GM` | Gol Moda | 22 |
| `GolgalaLadies` | Golgala Ladies | 21 |
| `OPD` / `KLS` | Open Pocket Design / Kiyari Label Thoka | 20 |
| `OP` / `SSL` / `gersi` | Open Pocket / Shawl Salai Label / Mithu Gersi | 16 |
| `moday` | Moday | 15 |
| `CSL` | Cut Shawl Label | 14 |
| `KL` | Kiyari Label | 12 |
| `LM` | Link Moda Thoka Label | 9 |
| `Label` | Cut Shawl Label / Label | 3 |

---

### Rule 4: Post-Knitting Operations Entry (`DarziDetail` Mechanism)

1. **Minimal 5-Field Entry:** `Date` | `Worker` | `Lot #` *(+ optional Sub-lot/Design #)* | `Work Code / Operation` | `Qty (pieces)`.
   - **No Color × Size matrix** is entered here — just total pieces for the Lot.
2. **Multiple Work Codes & Split Workers per Lot:**
   - One worker can do multiple work codes on the same lot (e.g., `Asad2` does `OP` 216 pcs AND `KL` 216 pcs on Lot 1).
   - One work code can be split across multiple workers (e.g., Lot 5: `Arif` does Design 1 `coati` 216 pcs, `Asad2` does Design 2 `coati` 216 pcs).
3. **No Strict Stage Blocking:**
   - Entries happen in whatever order worker slips arrive (e.g., `Tankay` can be entered before `Safty` is recorded).
4. **Quantity Cap / Warning:**
   - System compares `Sum(Qty for this Lot + Work Code)` against `Lot Total Pieces (DZ × 12)` and shows `Pending`, `CLEAR`, or `Extra` (warning/block on over-entry).

---

## 3. Root Causes of Issues in Current Software (`modules/production/index.php`)

1. **Shift & Operator locked at Lot level:** Current code reads `shift_type` from `lots` and forces `nightWorkerId = null` on Single Shift lots. In reality, each **element** can have a different operator and its own Single/Double shift.
2. **Wrong Minute Rate & Missing `Sh2 > 10` Upgrade:** Current code defaults to `2.50/min` and does not apply the `0.90/min` (Single) → `0.95/min` (Double Shift when `Sh2 > 10`) rule.
3. **Forced Color × Size Matrix for Post-Knitting Ops:** Client never enters Color/Size for Katai, Darzi, Safty, Tankay, Kaj, Button, Muramtiya, or Packing — only Lot # + Qty.
4. **Overly Complex Single Page (7,700+ lines):** Mixing `operator_initial`, `cutting`, `matrix`, and `single` modes in one giant file makes every fix fragile.
5. **Missing Weighted Panel Press (`LALA`) Calculator:** No screen currently calculates weighted panel dozens × Rs. 72.

---

## 4. Implementation Plan (When You Start Coding)

Good news: **`database/schema.sql` already has the required tables!**
- `lot_operator_element_entries` (`lot_id`, `element_id`, `operator1_id`, `operator1_pieces`, `operator2_id`, `operator2_pieces`, `palay_press_pieces`, `minutes_spent`)
- `production_entries` (`lot_id`, `operation_id`, `worker_id`, `shift`, `color_id NULL`, `size_id NULL`, `good_qty`, `rate`, `minutes_per_piece`, `worker_minute_rate`, `total_minutes`, `labour_amount`)
- `worker_ledger` (auto-credit labour earned)

### Redesign `modules/production/index.php` into 3 Clean Tabs

#### Tab 1: Operator / Knitting Entry (Element-Wise)
- **Step 1:** Select `Date` and `Lot #`.
- **Step 2:** Load all elements of that Lot (`Front`, `Back`, `Bazo`, `Pocket`, `Moday`, etc.) in an inline editable table:
  - Columns: `Element` | `Target Qty (editable)` | `Already Done` | `Remaining` | `Time (min)` | `Shift 1 Operator` | `Sh1 Qty` | `Shift 2 Operator (optional)` | `Sh2 Qty` | `Auto Amount (Sh1 / Sh2)`.
- **Step 3:** Auto-calculation logic (JS live preview + PHP server-side verification):
  - Default rates: `single_min_rate = 0.90`, `double_min_rate = 0.95`, `double_threshold = 10` (editable/configurable).
  - If `Sh2 > 10`:
    - `Sh1 Amount = Sh1 × Time × 0.95`
    - `Sh2 Amount = Sh2 × Time × 0.95`
  - Else:
    - `Sh1 Amount = Sh1 × Time × 0.90`
    - `Sh2 Amount = Sh2 × Time × 0.95` (if `Sh2 > 0`)
- **Step 4:** On Save:
  - Insert into `lot_operator_element_entries`.
  - Insert 1 `production_entries` row for Shift 1 Operator (if `Sh1 > 0`) and 1 row for Shift 2 Operator (if `Sh2 > 0`).
  - Credit each operator's `worker_ledger` atomically inside a DB transaction.

#### Tab 2: General Work Entry (`DarziDetail` Style)
- Covers: **Katai, Darzi (all work codes), Safty, Tankay, Kaj, Button, Muramtiya, Kadhari, Packing (`P+C`, `P`)**.
- **Excel-like Multi-Row Fast Grid** (Add Row / Tab-Tab-Enter):
  - Columns: `Date` | `Lot #` | `Sub-Lot/Design (optional)` | `Worker` | `Operation / Work Code` | `Rate (auto-filled, editable)` | `Qty (pcs)` | `Amount (auto)` | `Lot Status (Pending / Clear / Extra)`.
- **Rules:**
  - `color_id = NULL`, `size_id = NULL` (no Color × Size matrix required).
  - Support both **Per Piece** rates and **Per Dozen** rates (`dozen_rate / 12` auto-converted).
  - Show live warning if `Already Done + Qty > Lot Total Pieces` (with optional override checkbox if client intentionally splits/adjusts).
  - On Save: Insert into `production_entries` + auto-credit `worker_ledger`.

#### Tab 3: Panel Press Entry (`LALA` Style)
- Inputs: `Date` | `Lot #` | `Worker (default: LALA)` | `Colors` | `Front` | `Back` | `Bazo` | `Pocket` | `Tape` | `Back2` | `Rate/Dz (default: 72)`.
- Live Auto-Calculation:
  - `Weighted Pcs = (Front+Back+Bazo)×Colors/2.5 + Pocket×Colors/4 + Tape×Colors/12 + Back2×Colors`
  - `Dozens = Weighted Pcs / 12`
  - `Amount = Dozens × Rate/Dz`
- On Save: Insert into `production_entries` (for Press operation) + auto-credit `worker_ledger`.

---

### Quick Verification Checklist Before Showing Client
- [ ] Lot 1 Test: `Front` (`29 min`, `Sh1=200`, `Sh2=16`) → Shift 1 gets `Rs. 5,510`, Shift 2 gets `Rs. 440.80`.
- [ ] Lot 1 Test: `Pocket` (`6 min`, `Sh1=108`, `Sh2=0`) on the **same Lot 1** with a **different operator** → gets `Rs. 583.20`.
- [ ] DarziDetail Test: Enter `Katai (216 @ 12)`, `Asad2 OP (216 @ 16)`, `Asad2 KL (216 @ 12)`, `Latif Tankay (216 @ 5)`, `Latif Kaj (216 @ 6.67)` on Lot 1 without selecting any Color or Size.
- [ ] Panel Press Test: Lot 1 (`Colors=6`, `Front=48`, `Back=48`, `Bazo=48`, `Rate=72`) → `28.8 Dozens = Rs. 2,073.60`.
- [ ] Verify all entries reflect accurately in `worker_ledger` and Worker Statements.
