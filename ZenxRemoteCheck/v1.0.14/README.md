# zenX Check Generator

**Compatibility:** Zen Cart 2.0.0–2.2.3 (v1.0.9, 2026-12-23). Zen Cart 2.0.0-2.2.3 compatibility verified (manifest widened; no functional changes).

Print remotely created checks (demand drafts) for Zen Cart check-payment
orders from **Admin → Tools → zenX Check Generator**.

- **Dashboard** — counts, due recurring drafts, awaiting-check orders.
- **Queue** — Awaiting Check Payment orders with print/track actions.
- **Quick Check** — fast manual draft.
- **Single Check** — full draft form for an order, a recurring occurrence,
  or manual; saved client/payee/bank pickers; VOID preview with sample
  bank numbers; guarded reprint.
- **Recurring** — schedules (weekly to yearly). Nothing auto-prints or
  auto-debits; each occurrence prints manually and advances the due date.
- **Clients / Banks / Payees** — saved names/addresses/default memo.
  Banks save name/address/city/state/ZIP/phone (never numbers).
- **Tracking** — printed → deposited → cleared / returned / voided.
  Cleared releases the order to Processing; returned sends it back to
  Awaiting Check Payment.
- **Alignment** — calibration sheet for blank check stock + MICR band.
- **Printing / Settings** — check style, alignment/MICR offsets, MICR
  size, payee, authorization/indemnification wording, release behavior.
- **Audit Log / Help**.

## Security

Customer check number/routing/account/fraction numbers are typed at print time only. They are
drawn into the streamed PDF and discarded: never stored in the database
(not even last-4), never logged, never in a filename, never repopulated
after an error, and long digit runs are scrubbed out of every saved
free-text field. One live draft per order; a reprint voids the first
draft, requires a reason and a destroyed confirmation, and issues a new
draft number. Deposited/cleared drafts cannot be reprinted.

The **customer check number** field copies the number from the top
right of the voided check; it prints top right above the fraction
number and is used as the MICR serial so face and MICR match. Blank
falls back to the internal draft number.

Requires blank check stock; MICR toner/ribbon for magnetic reading.
Confirm your bank accepts remotely created checks through your deposit
channel before relying on this for a large order. Deposit is not
clearance — release orders only when funds clear.

Zen Cart 2.0.0–2.2.3, encapsulated, no core edits. GPL v2.
Bundles FPDF 1.81 (permissive license in admin/includes/classes/fpdf/).


## Zen Books connection

Check Generator is a **standalone plugin** (Tools → zenX Check
Composer). When zenX Zen Books is also installed, Check Generator shows
a back-to-Zen-Books button at the far right of the header (every tab), and Zen Books (v1.0.19+)
shows a **Check Generator** tab and dashboard card linking here.

Paused drafts: the print/Quick forms **autosave as you type** (and when you click Preview or close the tab), and **Save draft & pause** saves on demand; resume from the Queue tab. **Preview opens in a new tab** — close it and you return to the filled form. Bank numbers (check number/routing/account/fraction) and confirmations are stripped before autosaving and are never saved.


## Upgrading from zenX Check Composer (pre-v1.0.9)

Install zenX Check Generator v1.0.9+ as a new plugin (folder `ZenxRemoteCheck`), enable it, then delete the old `ZenxCheckComposer` folder. The installer migrates the old registration, admin page and settings/audit tables; all drafts, paused drafts, clients/banks/payees, recurring schedules, settings and audit history are preserved.


## v1.0.14 (2026-12-30)

Hardcoded values moved to Settings, defaults shown beside each field: awaiting/release status names (used when the status ID setting is 0, including the Orders banner), order memo template (`{order_id}`), Queue/Tracking/Audit list limits, recurring frequencies offered and the default frequency, and deposit channel choices (comma list; blank keeps the free-text field). MICR/ABA print geometry and the never-store-bank-numbers security rules are unchanged.

## v1.0.13 (2026-12-30)

Banner settings in **Settings**: **Show awaiting-check banner** on/off (off = don't show the banner at all; the queue still works) and your own **Remind-me-in day choices** (comma list, 1-365 days, up to 10; default 5,10,15,20,25). Defaults are shown beside each field.

## v1.0.12 (2026-12-30)

Snooze timer on the alert banner: **Remind me in 5 / 10 / 15 / 20 / 25 days** hides the shown alert(s) for your admin account until that date, then it returns. Other alerts still show. The **× Remind me next time** button still hides it for that page view only. Snoozing changes nothing underneath.

## v1.0.11 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.

## Orders page alert

When orders are Awaiting Check Payment, the admin Orders page shows an inline banner at the top: **Check Generator: N awaiting check(s)**, linking to the Queue tab. The **× Remind me next time** button hides it for that page view only so it never covers your work; it comes back next time you open Orders until the checks are dealt with. Dismissing it does not change any order.
