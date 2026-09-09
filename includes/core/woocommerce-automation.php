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
}
add_action('init', 'ial_royalties_automation_setup');

/**
 * Product IDs already covered by a royalty record for this order.
 *
 * Values match what the automation stores in the `product` meta: the variation
 * ID when the line item is a variation, otherwise the parent product ID.
 *
 * @param int $order_id
 * @return int[]
 */
function ial_royalties_get_recorded_products($order_id)
{
    global $wpdb;

    $rows = $wpdb->get_col($wpdb->prepare(
        "SELECT pm_prod.meta_value
         FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->postmeta} pm_order ON (p.ID = pm_order.post_id AND pm_order.meta_key = 'order')
         INNER JOIN {$wpdb->postmeta} pm_prod ON (p.ID = pm_prod.post_id AND pm_prod.meta_key = 'product')
         WHERE p.post_type = 'ial_royalty_record'
           AND p.post_status = 'publish'
           AND pm_order.meta_value = %s",
        $order_id
    ));

    return array_map('intval', array_filter((array) $rows));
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

    // Products already covered for this order, so a re-run (or a record created
    // by hand during a recovery) never produces a duplicate.
    $already_recorded = ial_royalties_get_recorded_products($order_id);

    // Process each item in the order.
    foreach ($order->get_items() as $item) {
        $product_id = $item->get_product_id();
        $variation_id = $item->get_variation_id();
        $item_ids_to_check = array_unique(array_filter(array($product_id, $variation_id)));

        // Check each rule to see if it applies to this item.
        foreach ($rule_ids as $rule_id) {
            $rule_product_ids = get_post_meta($rule_id, 'product', false);
            $rule_product_ids = array_map('intval', $rule_product_ids);

            // Check if current item matches this specific rule.
            $matches = array_intersect($item_ids_to_check, $rule_product_ids);
            if (empty($matches)) {
                continue;
            }

            $quantity = $item->get_quantity();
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
                    $base_amount = $item->get_total();
                } else {
                    $base_amount = $item->get_subtotal() + $item->get_subtotal_tax();
                }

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

            if (in_array((int) $recorded_product_id, $already_recorded, true)) {
                ial_royalties_log("Order #{$order_id} already has a royalty record for product #{$recorded_product_id}. Skipping.");
                continue;
            }

            $record_data = array(
                'post_type' => 'ial_royalty_record',
                'post_status' => 'publish',
                'post_title' => sprintf('Royalty for %s', $item->get_name()),
                'post_author' => $order->get_customer_id() ?: 1,
            );
            $new_record_id = wp_insert_post($record_data);

            if (!is_wp_error($new_record_id)) {
                $sale_date = $order->get_date_completed() ? $order->get_date_completed()->format('Ymd') : current_time('Ymd');

                update_post_meta($new_record_id, 'collaborator_user', $collaborator_user);
                update_post_meta($new_record_id, 'product', $recorded_product_id);
                update_post_meta($new_record_id, 'order', $order_id);
                update_post_meta($new_record_id, 'units', $quantity);
                update_post_meta($new_record_id, 'royalty_per_unit', $unit_royalty);
                update_post_meta($new_record_id, 'royalty_total', $total_royalty);
                update_post_meta($new_record_id, 'sale_date', $sale_date);
                update_post_meta($new_record_id, 'paid', 0);
                update_post_meta($new_record_id, 'record_source', 'automatic');

                ial_royalties_log("Created Royalty Record #{$new_record_id} for Order #{$order_id}. Rule: #{$rule_id}, Amount: {$total_royalty}");

                // Action hook for other components (like emails).
                do_action('ial_royalty_record_created', $new_record_id, $order_id);

                // Clear admin menu badge cache.
                IdeaaLab_Royalties::clear_badge_cache();

                $records_created++;
            }
        }
    }

    // Finalize. Mark order as processed to prevent re-runs.
    $order->update_meta_data('_ial_royalty_processed', 'yes');
    $order->save();

    ial_royalties_log("Finished processing royalties for Order #{$order_id}. Records created: {$records_created}.");

    return $records_created;
}
