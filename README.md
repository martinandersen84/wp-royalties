# WP Royalties

A specialized financial plugin to automate royalties and commission tracking for collaborators based on WooCommerce sales. It bridges the gap between e-commerce orders and partner payouts.

| | |
|---|---|
| **Slug** | `wp-royalties` |
| **Version** | 3.5.1 |
| **Author** | [Martin Andersen](https://martinandersen.es) |
| **Requires WP** | 5.8+ |
| **Requires PHP** | 7.4+ |
| **Requires Plugins** | WooCommerce (HPOS compatible) |
| **Text Domain** | `ial-royalties` |
| **License** | GPL-2.0-or-later |

## Features

### 1. Royalty Rules Engine

- **User-Product Associations (`ial_user_prod_assoc`):** Define rules linking a **WooCommerce Product** to a **WordPress User** (Collaborator).
- **Calculation Methods:**
  - **Fixed Amount:** A flat currency amount per unit sold.
  - **Percentage:** A percentage commission calculated on **Gross Price** or **Net Sales** (post-tax).

### 2. Automated Tracking

- **Trigger:** Hooks into `woocommerce_order_status_changed`.
- **Logic:** When an order reaches a specific status (configurable, default: `Completed`), the system scans for applicable Royalty Rules.
- **Idempotency:** Includes safeguards to ensure commissions are generated only once per order, even if the status changes multiple times.
- **Recording:** Generates a **Royalty Record (`ial_royalty_record`)** linking the Order, Product, and Collaborator.

### 3. Payout Management

- **Status Tracking:** Records are marked as **Paid** or **Unpaid**.
- **Admin Badge:** A notification badge on the admin menu shows the current count of Unpaid records.
- **Bulk Actions:** Admins can bulk select records to:
  - Mark as Paid.
  - Mark as Unpaid.
  - Add internal notes.
- **Excel Export:** Built-in tool to export filtered reports to `.xls` for accounting purposes.

### 4. Notification System

- **Transactional Emails:** Automatically emails both Admin and Collaborator when:
  - A new royalty is earned (Order Completed).
  - A payout is processed (Marked as Paid).
- **Customizable Templates:** Email subjects and bodies can be customized in **Royalties > Settings** using dynamic placeholders (e.g., `{amount}`, `{product_name}`).

### 5. Collaborator Dashboard

- **Frontend Access:** A shortcode `[ial_collaborator_dashboard]` provides partners with a transparent view of their earnings.
- **WooCommerce Integration:** Adds a **"Royalties"** tab to the WooCommerce "My Account" area for collaborators.
- **Statistics:** Displays total earned, pending payouts, and historical data tables.

## Installation

### Option A — Upload the release ZIP

1. Download the latest `wp-royalties-vX.Y.Z.zip` from the [Releases](https://github.com/martinandersen84/wp-royalties/releases) page.
2. In WordPress: **Plugins → Add New → Upload Plugin**, pick the ZIP, install, activate.

### Option B — Clone into `wp-content/plugins/`

```bash
cd wp-content/plugins/
git clone https://github.com/martinandersen84/wp-royalties.git
```

Then activate **WP Royalties** from the Plugins screen.

### Configuration

Go to **Royalties → Settings**. Select the order status that triggers the royalty calculation (usually *Completed*).

## User Guide

1. **Define a Rule:** Go to *Royalties → Add New Association*. Select the Collaborator, the Product, and define the rate (e.g., 10%).
2. **Process Orders:** Manage WooCommerce orders as usual. When an order matches the trigger status, a Royalty Record is automatically created.
3. **Payouts:**
   - Go to *Royalties → Royalty Records*.
   - Filter by *Unpaid*.
   - Select the records you have paid externally.
   - Use the **Mark as Paid** Bulk Action. This updates the status and notifies the collaborator.

## Updates

This plugin ships with [plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker) wired to this GitHub repository. New releases tagged here appear in the regular **WordPress → Updates** screen — no manual reinstall needed.

> **One-off:** the *first* version installed must be installed manually (Option A or B above). After that, every future tag pushed to this repo will be picked up automatically.

## Technical Notes

- **Caching:** Implements smart caching for the *Unpaid* admin badge to prevent DB stress on every page load.
- **Logging:** Uses `WC_Logger` for debugging automation logic (logs visible in **WooCommerce → Status → Logs**).
- **Security:** Associations and royalty records are administrator-only (`manage_options` for every capability of both post types). Payouts, the notification AJAX endpoint, the *Check Missing* page and exports also require `manage_options`, plus nonces.
- **Concurrency:** Order processing takes a MySQL lock per order (`GET_LOCK('ialroy_order_<id>')`) and payouts a lock per collaborator, so concurrent requests cannot create duplicate records or pay the same records twice.

## Changelog

### 3.5.1

- Author is now Martin Andersen, linked to https://martinandersen.es.

### 3.5.0

- **Security:** Associations and royalty records now map every capability to `manage_options`. Before, they used the regular post capabilities, so an Author could publish an association in their own favour or create manual records, and a Contributor could see amounts and every user's email in the editors.
- **Security:** Paying (manual or wallet), the *Resend / Send Paid Notification* AJAX endpoint and the unpaid badge now require `manage_options` (was `edit_others_posts` / `edit_posts`). Only published records can be paid.
- **Security:** Collaborators no longer see the internal record notes in *My Account → Royalties*.
- **Fix:** Wallet double payout under concurrency. Each payout holds a per-collaborator MySQL lock and re-checks the unpaid records straight from the database inside it, before `wsw_credit()` and before marking them paid. Manual *Mark as Paid* uses the same lock.
- **Fix:** Duplicate guard now keys on order + collaborator + parent product. Automatic records store the variation and manual ones the parent product, so both are normalized to the parent; two collaborators on the same product each get their record. New automatic records also store their `association`.
- **Fix:** Order processing holds a per-order MySQL lock, so the status hook and the scanner (or the hook firing twice) cannot create the same records twice.
- **Fix:** A record that fails to save (`wp_insert_post` error) is logged, not counted, and leaves the order unflagged so it can be retried.
- **Fix:** Royalty calculation subtracts what was already refunded on each line: refunded units, and for percentages the refunded share of the line (the gross base is still subtotal + tax before coupons).
- **Feature:** When an order is refunded or cancelled after its royalties were generated, its unpaid records are flagged for review (`needs_review` meta) with a warning in the records list and the record editor, where it can be cleared. Nothing is deleted or recalculated; paid records are untouched.
- **Fix:** *Check Missing* lists an order when only some collaborators' records are missing (showing just those), and re-checks each order's current status before generating.
- **Compatibility:** Declares HPOS (`custom_order_tables`) compatibility; order links use the HPOS-aware edit URL.
- **Compatibility:** `Requires Plugins: woocommerce` header. Without WooCommerce the plugin now loads nothing and shows an admin notice instead of a fatal error.
- **Updates:** The updater now points to `github.com/martinandersen84/wp-royalties`.

### 3.4.2
- **Security:** paying to a wallet now refuses any batch that contains a record with a negative `royalty_total`. `wsw_credit()` takes the absolute value of the amount, so a -135 € adjustment paid to wallet credited +135 €, and mixing it with positive records credited the wrong sum.

### 3.4.1

- **Fix:** Royalty generation now skips any product that already has a record for that order, so re-running the automation (or recovering an order that was fixed by hand) can no longer create duplicates.
- **Fix:** The *Check Missing* scanner hides orders that already have royalty records, even when the order was never flagged as processed.

### 3.4.0

- **Feature:** New *Check Missing* admin page — scans the last N days for orders sitting in the trigger status that were never processed for royalties, lists what would be generated, and creates the records on demand. Catches orders whose status was written straight to the database by another plugin, which never fires `woocommerce_order_status_changed` and therefore fails silently.
- **Feature:** Recovery generation can skip notification emails (off by default), since recovered orders have usually already been communicated.
- **Fix:** The status-change hook now logs when an order moves to a status other than the trigger. Previously it returned silently, leaving no trace in the log and making missed royalties very hard to diagnose.
- **Refactor:** Extracted `ial_royalties_process_order()` and `ial_royalties_get_matching_rules()` so the hook and the scanner share the same logic.

### 3.3.8

- **UI:** Rename "Automatic" source label to "Order" in the record editor.
- **Improvement:** `{records_detail}` email table now includes a Date column with each royalty's sale date.

### 3.3.7

- **UX:** Auto-fill "Royalty per Unit" from the association's standard rate (fixed types) and auto-calculate "Royalty Total" when units or per-unit values change.

### 3.3.6

- **Fix:** "Create & New" and "Create & Close" buttons now publish the record instead of saving as draft.
- **Fix:** Auto-generated title uses `Royalty for {product}` format consistently.
- **UI:** Hide "Mine" and "Published" view filters on the royalty records list.

### 3.3.5

- **UI:** Show standard rate hint next to "Royalty per Unit" and calculated total hint next to "Royalty Total" when creating manual records.
- **UI:** Rename "Publish" to "Create" for new royalty records; add "Create & New" and "Create & Close" buttons.

### 3.3.4

- **UI:** Replace separate Collaborator and Product dropdowns with a single Association picker when creating/editing royalty records.
- **UI:** Auto-generate record title (`Royalty — User — Product`) on save; title field removed from editor.
- **UI:** Disable Quick Edit for royalty records (default WordPress fields are not relevant).

### 3.3.3

- **UI:** Swap separators in WSW transaction notes — `|` now separates records, `•` separates values within each record for better readability.

### 3.3.2

- **Fix:** Auto-create wallet for collaborators that don't have one when paying to wallet, instead of silently creating orphan transactions.
- **UI:** Info notice shown when wallets are auto-created during a payout.

### 3.3.1

- **Feature:** New *Pay Pending to Wallet* bulk action on the **Associations** list — select one or more rules and pay all their unpaid royalties to the collaborator's wallet in one click.
- **Improvement:** WSW transaction notes now list each record with its ID (`RR#`), order reference, product name, units, and amount for full traceability.
- **Fix:** Stale admin notice params (`ial_bulk_errors`, etc.) from a previous bulk action no longer bleed into the next redirect URL.
- **Fix:** Removed the `wsw_is_active()` pre-check — `wsw_credit()` handles its own validation; the is-active flag is a front-end concern, not relevant when an admin pays royalties.
- **Refactor:** Extracted `ial_royalties_process_wallet_payout()` shared helper used by both Records and Associations bulk handlers.

### 3.3.0

- **Feature:** WP Simple Wallet integration — new *Pay to Wallet* and *Pay to Wallet & Note* bulk actions that credit collaborators' wallets via `wsw_credit()`. Actions appear only when WSW is installed and active.
- **Feature:** Consolidated bulk payment emails — batch payouts now send **one summary email per collaborator** (instead of one per record) with a detail table of products, units, and amounts.
- **Feature:** Payment traceability — new `payment_method` (manual / wallet) and `wsw_tx_id` meta stored on each royalty record.
- **Feature:** Four new customizable email templates for bulk payment notifications in *Royalties > Settings*, with new placeholders: `{total_amount}`, `{record_count}`, `{payment_method}`, `{records_detail}`.
- **UI:** Admin columns show "Wallet" label next to the paid indicator. Meta-box displays payment method and WSW transaction ID. Excel export includes a new *Payment Method* column.
- **UX:** Wallet bulk actions show a confirmation dialog before processing. Already-paid and duplicate records are skipped with informative admin notices.

### 3.2.8

- **Fix:** `IdeaaLab_Royalty_Emails` is now a singleton; bulk actions no longer instantiate a second copy that double-registered listeners on `ial_royalty_record_created` and `ial_royalty_paid_status_changed`.
- **Fix:** the *Mark as Paid* / *Mark as Paid & Add Note* bulk actions now fire `do_action('ial_royalty_paid_status_changed', $post_id)` like the meta-box save does — third-party listeners receive bulk events consistently, and the action only fires on real 0→1 transitions to avoid spam.
- **Fix:** the *Unpaid* admin filter now also matches records that have no `paid` meta at all (legacy / pre-3.x records), matching the menu badge count.
- **Fix:** initialize `$collab_name` in the Excel export so rows with unresolvable collaborators export as `—` instead of producing a PHP notice and an empty cell.
- **Cleanup:** remove dead JS validation block for the non-existent `ial_email_campaign` CPT.
- **Header:** rewrite the `Description:` field to clearly state that the plugin automates royalty calculation and payouts for WooCommerce product collaborators.

### 3.2.7

- **Security:** added missing `current_user_can('edit_post')` check in the meta-box `save_post` handler.
- **Security:** the *Send Test Email* button no longer silently overwrites the saved template — it now sends only the current editor content without persisting it. Click *Save Changes* explicitly to keep edits.
- **Security:** the manual *Resend / Send Paid Notification* AJAX endpoint now requires `edit_others_posts` (was `edit_posts`).
- **Hardening:** correct `wp_unslash()` ordering in the test-email AJAX handler (was `stripslashes` after sanitization).

### 3.2.6

- Initial public release on GitHub.
- Bundled GitHub-based auto-updater (plugin-update-checker v5.6).

## License

GPL-2.0-or-later. See plugin header for details.
