# zenX Check Generator — Instructions

**Compatibility:** Zen Cart 2.0.0–2.2.3 (v1.0.9, 2026-12-23). Zen Cart 2.0.0-2.2.3 compatibility verified (manifest widened; no functional changes).

## Before you print anything
1. Admin → Tools → zenX Check Generator → **Alignment**: print the
   calibration sheet at 100% / Actual size, overlay it on a blank check,
   adjust Align/MICR offsets in **Printing / Settings**, reprint.
2. Ask your bank whether it accepts remotely created checks (demand
   drafts) through your deposit channel. Some mobile-deposit services
   exclude them. Test with a small draft before a large order.
3. Use blank check stock and MICR toner/ribbon if your bank reads the
   MICR line magnetically.

## Order draft (normal flow)
1. Customer pays by Check Payment; the order sits in
   **Awaiting Check Payment**. Do not ship it.
2. Signed authorization + voided check come back. Verify the
   authorization covers creating a draft for that exact amount/payee
   and the name on the voided check matches.
3. **Queue → Print draft** (or Dashboard). Amount is prefilled from the
   order. Type check number/routing/account/fraction from the voided check — they are never
   saved. Copy the **customer check number** from the top right of the voided
   check too — it prints top right above the fraction number and is
   the MICR serial. Tick the confirmations. **Print draft PDF** at 100%.
4. Deposit the paper draft. **Tracking → Mark deposited** (note the
   channel). Deposit is not clearance.
5. When the bank confirms funds **cleared**, **Tracking → Mark
   cleared**. The order moves to Processing (if enabled) and may ship.
6. If the bank returns it, **Mark returned** with reason/fee; the order
   goes back to Awaiting Check Payment. Do not ship.

## Quick Check / Single Check / Recurring
- **Quick Check**: minimum-field manual draft.
- **Single Check**: full form; pick saved **Clients / Payees / Banks**
  (bank contact only) to fill fields; Preview is VOID with sample numbers.
- **Recurring**: save client/payee/amount/frequency/next due. Due items
  show on the Dashboard. Print opens Single Check prefilled; after a
  successful print the next due date advances. Nothing auto-debits.
- **Clients / Banks / Payees** tabs manage the saved lists. No routing
  or account numbers are stored anywhere — fields are digit-scrubbed.

## Reprints and mistakes
One live draft per order. If the printer jammed and the first draft was
destroyed, use the reprint confirmation + reason on the print form: the
first draft is voided and a new draft number is issued. A deposited or
cleared draft cannot be reprinted. Void a printed-but-not-deposited
draft in Tracking and destroy the paper.

## Records
Keep the signed authorization and voided-check copy with the order
record (at least two years, longer if your bank/accountant requires).
The Audit Log shows who printed/deposited/cleared/returned/voided each
draft — bank numbers never appear in it.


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
