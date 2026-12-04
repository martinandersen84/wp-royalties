<?php

if (!defined('ABSPATH')) {
    exit;
}

// Logging utility for royalties process debugging.
function ial_royalties_log($message)
{
    if (class_exists('WC_Logger') && is_callable('wc_get_logger')) {
        wc_get_logger()->info($message, array('source' => 'ial-royalties-automation'));
    }
}

// Setup automation hooks.
function ial_royalties_automation_setup()
{
    if (!class_exists('WooCommerce')) {
        return;
    }
    add_action('woocommerce_order_status_changed', 'ial_royalties_log_on_status_change', 20, 4);

    // Refunds and cancellations after the royalties were generated: flag the
    // unpaid records of the order for manual review.
    add_action('woocommerce_order_refunded', 'ial_royalties_flag_order_refunded', 10, 2);
    add_action('woocommerce_order_status_cancelled', 'ial_royalties_flag_order_cancelled', 10, 1);
}
add_action('init', 'ial_royalties_automation_setup');

/**
 * Deduplication key of a royalty record: collaborator + parent product.
 *
 * @param int|string $collaborator_id
 * @param int|string $parent_product_id
 * @return string
 */
function ial_royalties_record_key($collaborator_id, $parent_product_id)
{
    return (int) $collaborator_id . ':' . (int) $parent_product_id;
}

/**
 * Keys (collaborator:parent product) of the royalty records already created
 * for this order.
 *
 * Automatic records store the variation ID when the line item is a variation,
 * while manual records store the association's parent product, so every
 * stored product is normalized to its parent before comparing. The
 * collaborator is part of the key: two collaborators on the same product each
 * need their own record.
 *
 * Reads straight from the database (no object cache), so it is safe to call
 * while holding the order lock.
 *
 * @param int $order_id
 * @return string[]
 */
function ial_royalties_get_recorded_keys($order_id)
{
    global $wpdb;

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT pm_user.meta_value AS collaborator_id,
                CASE WHEN prod.post_type = 'product_variation' AND prod.post_parent > 0
                     THEN prod.post_parent
                     ELSE pm_prod.meta_value
                END AS parent_id
         FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->postmeta} pm_order ON (p.ID = pm_order.post_id AND pm_order.meta_key = 'order')
         INNER JOIN {$wpdb->postmeta} pm_prod ON (p.ID = pm_prod.post_id AND pm_prod.meta_key = 'product')
         LEFT JOIN {$wpdb->postmeta} pm_user ON (p.ID = pm_user.post_id AND pm_user.meta_key = 'collaborator_user')
         LEFT JOIN {$wpdb->posts} prod ON (prod.ID = CAST(pm_prod.meta_value AS UNSIGNED))
         WHERE p.post_type = 'ial_royalty_record'
           AND p.post_status = 'publish'
           AND pm_order.meta_value = %s",
        $order_id
    ), ARRAY_A);

    $keys = array();
    foreach ((array) $rows as $row) {
        $keys[] = ial_royalties_record_key($row['collaborator_id'], $row['parent_id']);
    }

    return array_values(array_unique($keys));
}

/**
 * Whether a rule applies to an order line item (parent product or variation).
 *
 * @param int                   $rule_id
 * @param WC_Order_Item_Product $item
 * @return bool
 */
function ial_royalties_rule_applies_to_item($rule_id, $item)
{
    $item_ids_to_check = array_unique(array_filter(array((int) $item->get_product_id(), (int) $item->get_variation_id())));
    $rule_product_ids = array_map('intval', get_post_meta($rule_id, 'product', false));

    return !empty(array_intersect($item_ids_to_check, $rule_product_ids));
}

/**
 * Rules of this order whose royalty record does not exist yet.
 *
 * Used by the recovery scanner: an order where only one collaborator's record
 * is missing must still be listed.
 *
 * @param WC_Order $order
 * @param int[]    $rule_ids Rules matching the order (ial_royalties_get_matching_rules()).
 * @return int[]
 */
function ial_royalties_get_missing_rules($order, $rule_ids)
{
    $recorded = ial_royalties_get_recorded_keys($order->get_id());
    $missing = array();

    foreach ($order->get_items() as $item) {
        foreach ((array) $rule_ids as $rule_id) {
            if (!ial_royalties_rule_applies_to_item($rule_id, $item)) {
                continue;
            }
            $key = ial_royalties_record_key(get_post_meta($rule_id, 'collaborator_user', true), $item->get_product_id());
            if (!in_array($key, $recorded, true)) {
                $missing[] = (int) $rule_id;
            }
        }
    }

    return array_values(array_unique($missing));
}

/**
 * Rule IDs whose product matches any line item in the order.
 *
 * @param WC_Order $order
 * @return int[]|null Matching rule IDs (may be empty), or null if the order
 *                    has no product line items at all.
 */
function ial_royalties_get_matching_rules($order)
{
    $order_product_ids = array();
    foreach ($order->get_items() as $item) {
        $order_product_ids[] = $item->get_product_id();
        $order_product_ids[] = $item->get_variation_id();
    }
    $order_product_ids = array_unique(array_filter($order_product_ids));

    if (empty($order_product_ids)) {
        return null;
    }

    // Efficient query for all rules that apply to any product in the order.
    $rules_query = new WP_Query(array(
        'post_type' => 'ial_user_prod_assoc',
        'post_status' => 'publish',
        'posts_per_page' => -1,
        'fields' => 'ids',
        'meta_query' => array(
            'relation' => 'AND',
            array(
                'key' => 'product',
                'value' => $order_product_ids,
                'compare' => 'IN',
            ),
            array(
                'key' => 'collaborator_user',
                'value' => '',
                'compare' => '!=',
            ),
        ),
    ));

    return $rules_query->posts;
}

// Returns the configured trigger status, normalized (without the 'wc-' prefix).
function ial_royalties_get_trigger_status()
{
    $trigger_status_key = get_option('ial_royalties_trigger_status', 'wc-completed');
    return str_replace('wc-', '', $trigger_status_key);
}

// Hook callback: fires on every order status transition.
function ial_royalties_log_on_status_change($order_id, $old_status, $new_status, $order)
{
    $trigger_status = ial_royalties_get_trigger_status();
    $new_status_clean = str_replace('wc-', '', $new_status);

    // Compare new status with plugin trigger status.
    if ($new_status_clean !== $trigger_status) {
        ial_royalties_log("Order #{$order_id} moved to '{$new_status_clean}'; trigger status is '{$trigger_status}'. Nothing to do.");
        return;
    }

    ial_royalties_process_order($order);
}

/**
 * Generate royalty records for one order.
 *
 * Called by the status-change hook and by the recovery scanner. Orders that
 * reach the trigger status without a real WooCommerce status transition (some
 * shipping plugins write the status straight to the database) never fire the
 * hook, so the scanner has to call this directly.
 *
 * Runs under a per-order MySQL lock so two concurrent runs (the hook firing
 * twice, or the hook and the scanner) cannot both create the same records.
 *
 * @param WC_Order $order
 * @return int|false Records created, or false when the order was skipped.
 */
function ial_royalties_process_order($order)
{
    $order_id = $order->get_id();

    // Idempotency Check: Prevent processing the same order multiple times.
    if ($order->get_meta('_ial_royalty_processed', true) === 'yes') {
        ial_royalties_log("Order #{$order_id} has already been processed for royalties. Skipping.");
        return false;
    }

    $lock = 'ialroy_order_' . $order_id;
    $locked = ial_royalties_acquire_lock($lock, 10);

    if (false === $locked) {
        ial_royalties_log("Order #{$order_id}: another royalty run holds the lock. Skipping; the scanner can retry it.");
        return false;
    }
    if (null === $locked) {
        // The database could not take the lock at all. Do not stop generating
        // royalties because of it: the per-record duplicate check still runs.
        ial_royalties_log("WARNING: Order #{$order_id}: GET_LOCK failed; processing without the order lock.");
    }

    try {
        return ial_royalties_process_order_locked($order);
    } finally {
        if ($locked) {
            ial_royalties_release_lock($lock);
        }
    }
}

// Body of ial_royalties_process_order(). Only call it holding the order lock.
function ial_royalties_process_order_locked($order)
{
    $order_id = $order->get_id();

    $rule_ids = ial_royalties_get_matching_rules($order);

    if (null === $rule_ids) {
        return false; // Order has no product line items.
    }

    if (empty($rule_ids)) {
        ial_royalties_log("No matching royalty rules found for products in Order #{$order_id}.");
        // Mark as processed even if no rules, to prevent re-checks.
        $order->update_meta_data('_ial_royalty_processed', 'yes');
        $order->save();
        return 0;
    }

    $records_created = 0;
    $had_errors = false;

    // Records already covered for this order (collaborator + parent product),
    // read inside the lock, so a re-run, a concurrent run or a record created
    // by hand during a recovery never produces a duplicate.
    $already_recorded = ial_royalties_get_recorded_keys($order_id);

    // Process each item in the order.
    foreach ($order->get_items() as $item_id => $item) {
        $product_id = $item->get_product_id(); // Parent product for variations.
        $variation_id = $item->get_variation_id();

        // Check each rule to see if it applies to this item.
        foreach ($rule_ids as $rule_id) {
            if (!ial_royalties_rule_applies_to_item($rule_id, $item)) {
                continue;
            }

            // Net of refunds. WooCommerce stores refunded quantities as negative
            // numbers and get_total_refunded_for_item() returns a positive amount.
            $ordered_qty = $item->get_quantity();
            $refunded_qty = abs($order->get_qty_refunded_for_item($item_id));
            $quantity = max(0, $ordered_qty - $refunded_qty);
            $line_total = (float) $item->get_total();
            $refunded_total = (float) $order->get_total_refunded_for_item($item_id);

            // Share of the line that was refunded, by units or by money,
            // whichever is larger.
            $refunded_share = ($ordered_qty > 0) ? $refunded_qty / $ordered_qty : 0.0;
            if ($line_total > 0) {
                $refunded_share = max($refunded_share, $refunded_total / $line_total);
            }
            $refunded_share = min(1.0, max(0.0, $refunded_share));

            $rule_type = get_post_meta($rule_id, 'royalty_type', true);
            $total_royalty = 0.0;
            $unit_royalty = 0.0;

            if ('fixed' === $rule_type || 'fixed_per_unit' === $rule_type) {
                $amount = (float) get_post_meta($rule_id, 'royalty_amount_fixed', true);
                $unit_royalty = $amount;
                $total_royalty = $quantity * $amount;
            } elseif ('percentage' === $rule_type) {
                $percentage = (float) get_post_meta($rule_id, 'royalty_amount_percentage', true);
                $base_type = get_post_meta($rule_id, 'royalty_percentage_base', true);

                if ('net' === $base_type) {
                    $base_amount = $line_total;
                } else {
                    $base_amount = $item->get_subtotal() + $item->get_subtotal_tax();
                }
                // Same base as before, minus the refunded part of the line.
                $base_amount = $base_amount * (1 - $refunded_share);

                $total_royalty = ($base_amount * $percentage) / 100;
                $unit_royalty = ($quantity > 0) ? $total_royalty / $quantity : 0;
            }

            // Round to standard currency precision.
            $total_royalty = round($total_royalty, wc_get_price_decimals());

            if ($total_royalty <= 0) {
                continue; // Do not record zero-value royalties.
            }

            // Create Royalty Record
            $collaborator_user = get_post_meta($rule_id, 'collaborator_user', true);
            $recorded_product_id = !empty($variation_id) ? $variation_id : $product_id;
            $record_key = ial_royalties_record_key($collaborator_user, $product_id);

            if (in_array($record_key, $already_recorded, true)) {
                ial_royalties_log("Order #{$order_id} already has a royalty record for collaborator #{$collaborator_user} and product #{$product_id}. Skipping.");
                continue;
            }

            $record_data = array(
                'post_type' => 'ial_royalty_record',
                'post_status' => 'publish',
                'post_title' => sprintf('Royalty for %s', $item->get_name()),
                'post_author' => $order->get_customer_id() ?: 1,
            );
            $new_record_id = wp_insert_post($record_data, true);

            if (is_wp_error($new_record_id) || !$new_record_id) {
                $had_errors = true;
                $error_message = is_wp_error($new_record_id) ? $new_record_id->get_error_message() : 'unknown error';
                ial_royalties_log("ERROR: could not create the royalty record for Order #{$order_id}, rule #{$rule_id}: {$error_message}");
                continue;
            }

            $sale_date = $order->get_date_completed() ? $order->get_date_completed()->format('Ymd') : current_time('Ymd');

            update_post_meta($new_record_id, 'collaborator_user', $collaborator_user);
            update_post_meta($new_record_id, 'product', $recorded_product_id);
            update_post_meta($new_record_id, 'order', $order_id);
            update_post_meta($new_record_id, 'association', (int) $rule_id);
            update_post_meta($new_record_id, 'units', $quantity);
            update_post_meta($new_record_id, 'royalty_per_unit', $unit_royalty);
            update_post_meta($new_record_id, 'royalty_total', $total_royalty);
            update_post_meta($new_record_id, 'sale_date', $sale_date);
            update_post_meta($new_record_id, 'paid', 0);
            update_post_meta($new_record_id, 'record_source', 'automatic');

            $refund_note = ($refunded_share > 0) ? sprintf(' (net of refunds on this line: %s unit(s), %s)', $refunded_qty, $refunded_total) : '';
            ial_royalties_log("Created Royalty Record #{$new_record_id} for Order #{$order_id}. Rule: #{$rule_id}, Amount: {$total_royalty}{$refund_note}");

            // Action hook for other components (like emails).
            do_action('ial_royalty_record_created', $new_record_id, $order_id);

            // Clear admin menu badge cache.
            IdeaaLab_Royalties::clear_badge_cache();

            $records_created++;
        }
    }

    // A record that failed to save must be retried: leave the order unflagged
    // so the scanner lists it again (dedupe skips the records that did save).
    if ($had_errors) {
        ial_royalties_log("Order #{$order_id} NOT marked as processed: some records failed. Records created: {$records_created}.");
        return $records_created;
    }

    // Finalize. Mark order as processed to prevent re-runs.
    $order->update_meta_data('_ial_royalty_processed', 'yes');
    $order->save();

    ial_royalties_log("Finished processing royalties for Order #{$order_id}. Records created: {$records_created}.");

    return $records_created;
}

// =====================================================================
//  REFUNDS / CANCELLATIONS — flag unpaid records for manual review
// =====================================================================

/**
 * Flag the unpaid royalty records of an order for manual review.
 *
 * Nothing is deleted or recalculated: the admin decides what to do. Paid
 * records are left untouched. The flag lives in the `needs_review` meta
 * (reason: 'refunded' or 'cancelled') and is shown in the records list and
 * in the record editor, where it can be cleared.
 *
 * @param int    $order_id
 * @param string $reason
 * @return int Records flagged.
 */
function ial_royalties_flag_order_records_for_review($order_id, $reason)
{
    $order_id = absint($order_id);
    if (!$order_id) {
        return 0;
    }

    $record_ids = get_posts(array(
        'post_type' => 'ial_royalty_record',
        'post_status' => 'publish',
        'posts_per_page' => -1,
        'fields' => 'ids',
        'meta_query' => array(
            'relation' => 'AND',
            array('key' => 'order', 'value' => (string) $order_id, 'compare' => '='),
            array(
                'relation' => 'OR',
                array('key' => 'paid', 'compare' => 'NOT EXISTS'),
                array('key' => 'paid', 'value' => '1', 'compare' => '!='),
            ),
        ),
    ));

    foreach ($record_ids as $record_id) {
        update_post_meta($record_id, 'needs_review', $reason);
    }

    if (!empty($record_ids)) {
        ial_royalties_log(sprintf(
            'Order #%d %s: %d unpaid royalty record(s) flagged for review (%s).',
            $order_id,
            $reason,
            count($record_ids),
            implode(', ', array_map(function ($id) {
                return 'RR#' . $id;
            }, $record_ids))
        ));
    }

    return count($record_ids);
}

// Hook callback: woocommerce_order_refunded (partial and full refunds).
function ial_royalties_flag_order_refunded($order_id, $refund_id = 0)
{
    ial_royalties_flag_order_records_for_review($order_id, 'refunded');
}

// Hook callback: woocommerce_order_status_cancelled.
function ial_royalties_flag_order_cancelled($order_id)
{
    ial_royalties_flag_order_records_for_review($order_id, 'cancelled');
}

/**
 * Human label for a `needs_review` reason.
 *
 * @param string $reason
 * @return string
 */
function ial_royalties_get_review_reason_label($reason)
{
    switch ($reason) {
        case 'refunded':
            return __('el pedido tiene un reembolso', 'ial-royalties');
        case 'cancelled':
            return __('el pedido se ha cancelado', 'ial-royalties');
        default:
            return __('pendiente de revisión', 'ial-royalties');
    }
}
