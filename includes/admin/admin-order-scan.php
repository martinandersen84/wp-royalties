<?php

/**
 * Recovery scanner for orders that reached the trigger status without ever
 * firing `woocommerce_order_status_changed` — for example when a shipping
 * plugin writes the status straight to the database. Those orders never
 * generate royalties and do so silently, so this page finds them on demand.
 */

if (!defined('ABSPATH')) {
    exit;
}

function ial_royalties_add_scan_page()
{
    add_submenu_page(
        'edit.php?post_type=ial_user_prod_assoc',
        __('Check Missing Royalties', 'ial-royalties'),
        __('Check Missing', 'ial-royalties'),
        'manage_options',
        'ial-royalties-scan',
        'ial_royalties_render_scan_page'
    );
}
add_action('admin_menu', 'ial_royalties_add_scan_page');

/**
 * Find orders sitting in the trigger status that were never processed.
 *
 * @param int $days How far back to look.
 * @return array List of ['order' => WC_Order, 'rules' => int[]], where rules
 *               are only the ones whose record is still missing.
 */
function ial_royalties_find_unprocessed_orders($days)
{
    if (!function_exists('wc_get_orders')) {
        return array();
    }

    $trigger_key = get_option('ial_royalties_trigger_status', 'wc-completed');

    $order_ids = wc_get_orders(array(
        'status'       => $trigger_key,
        'limit'        => -1,
        'date_created' => '>=' . strtotime("-{$days} days"),
        'return'       => 'ids',
        'orderby'      => 'date',
        'order'        => 'DESC',
    ));

    $found = array();

    foreach ($order_ids as $order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            continue;
        }

        // Already handled — nothing to recover.
        if ($order->get_meta('_ial_royalty_processed', true) === 'yes') {
            continue;
        }

        $rules = ial_royalties_get_matching_rules($order);

        // Only surface orders that would actually produce royalties.
        if (empty($rules)) {
            continue;
        }

        // Records recovered by hand count as done, per collaborator and parent
        // product. An order where only one collaborator is still missing stays
        // listed, showing just the missing ones; generation skips the rest.
        $missing_rules = ial_royalties_get_missing_rules($order, $rules);
        if (empty($missing_rules)) {
            continue;
        }

        $found[] = array('order' => $order, 'rules' => $missing_rules);
    }

    return $found;
}

function ial_royalties_render_scan_page()
{
    if (!current_user_can('manage_options')) {
        wp_die(__('You do not have permission to access this page.', 'ial-royalties'));
    }

    $days = isset($_REQUEST['ial_scan_days']) ? absint($_REQUEST['ial_scan_days']) : 30;
    if ($days < 1) {
        $days = 30;
    }

    $generated = null;

    // --- Handle generation ---
    if (isset($_POST['ial_generate_nonce']) && wp_verify_nonce($_POST['ial_generate_nonce'], 'ial_royalties_generate')) {

        $selected = isset($_POST['order_ids']) ? array_map('absint', (array) $_POST['order_ids']) : array();
        $send_emails = !empty($_POST['send_emails']);

        // The creation hook normally sends collaborator + admin emails. When
        // recovering old orders that is usually unwanted, so unhook it.
        if (!$send_emails && class_exists('IdeaaLab_Royalty_Emails')) {
            remove_action(
                'ial_royalty_record_created',
                array(IdeaaLab_Royalty_Emails::get_instance(), 'send_creation_notifications'),
                10
            );
        }

        $orders_done = 0;
        $records_done = 0;
        $orders_skipped = 0;
        $trigger_status = ial_royalties_get_trigger_status();

        foreach ($selected as $order_id) {
            $order = wc_get_order($order_id);
            if (!$order) {
                continue;
            }

            // The list may be stale (the page was open while the order changed):
            // only generate for orders still in the trigger status right now.
            if (!$order->has_status($trigger_status)) {
                $orders_skipped++;
                continue;
            }

            $result = ial_royalties_process_order($order);
            if (false !== $result && $result > 0) {
                $orders_done++;
                $records_done += (int) $result;
            }
        }

        $generated = array('orders' => $orders_done, 'records' => $records_done, 'skipped' => $orders_skipped);
    }

    $trigger_label = ial_royalties_get_trigger_status();
    $results = ial_royalties_find_unprocessed_orders($days);

    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Check Missing Royalties', 'ial-royalties'); ?></h1>

        <p class="description" style="max-width:800px;">
            <?php
            printf(
                /* translators: %s: order status slug */
                esc_html__('Looks for orders in the "%s" status that were never processed for royalties. This normally means the order reached that status without a real WooCommerce status transition (some shipping plugins write the status straight to the database), so the automation never ran.', 'ial-royalties'),
                '<strong>' . esc_html($trigger_label) . '</strong>'
            );
            ?>
        </p>

        <?php if (null !== $generated): ?>
            <div class="notice notice-success is-dismissible">
                <p>
                    <?php
                    printf(
                        /* translators: 1: number of records, 2: number of orders */
                        esc_html__('%1$d royalty record(s) created across %2$d order(s).', 'ial-royalties'),
                        intval($generated['records']),
                        intval($generated['orders'])
                    );
                    ?>
                </p>
            </div>
            <?php if (!empty($generated['skipped'])): ?>
                <div class="notice notice-warning is-dismissible">
                    <p>
                        <?php
                        printf(
                            /* translators: %d: number of orders */
                            esc_html__('%d order(s) skipped: they are no longer in the trigger status.', 'ial-royalties'),
                            intval($generated['skipped'])
                        );
                        ?>
                    </p>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <form method="get" style="margin:20px 0;">
            <input type="hidden" name="post_type" value="ial_user_prod_assoc">
            <input type="hidden" name="page" value="ial-royalties-scan">
            <label for="ial_scan_days"><?php esc_html_e('Look back:', 'ial-royalties'); ?></label>
            <input type="number" min="1" max="3650" name="ial_scan_days" id="ial_scan_days"
                value="<?php echo esc_attr($days); ?>" class="small-text">
            <span><?php esc_html_e('days', 'ial-royalties'); ?></span>
            <?php submit_button(__('Scan', 'ial-royalties'), 'secondary', '', false); ?>
        </form>

        <?php if (empty($results)): ?>
            <div class="notice notice-info inline">
                <p><?php esc_html_e('No unprocessed orders found in this period. Everything is up to date.', 'ial-royalties'); ?>
                </p>
            </div>
        <?php else: ?>
            <form method="post">
                <?php wp_nonce_field('ial_royalties_generate', 'ial_generate_nonce'); ?>
                <input type="hidden" name="ial_scan_days" value="<?php echo esc_attr($days); ?>">

                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <td class="check-column"><input type="checkbox" id="ial_check_all"></td>
                            <th><?php esc_html_e('Order', 'ial-royalties'); ?></th>
                            <th><?php esc_html_e('Date', 'ial-royalties'); ?></th>
                            <th><?php esc_html_e('Customer', 'ial-royalties'); ?></th>
                            <th><?php esc_html_e('Royalties that would be generated', 'ial-royalties'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($results as $row):
                            $order = $row['order'];
                            $order_id = $order->get_id();
                            ?>
                            <tr>
                                <th class="check-column">
                                    <input type="checkbox" name="order_ids[]" value="<?php echo esc_attr($order_id); ?>"
                                        checked>
                                </th>
                                <td>
                                    <a href="<?php echo esc_url($order->get_edit_order_url()); ?>" target="_blank">
                                        #<?php echo esc_html($order->get_order_number()); ?>
                                    </a>
                                </td>
                                <td>
                                    <?php
                                    $created = $order->get_date_created();
                                    echo $created ? esc_html($created->date_i18n(get_option('date_format'))) : '—';
                                    ?>
                                </td>
                                <td><?php echo esc_html($order->get_formatted_billing_full_name()); ?></td>
                                <td>
                                    <?php
                                    foreach ($row['rules'] as $rule_id) {
                                        $u_id = get_post_meta($rule_id, 'collaborator_user', true);
                                        $p_id = get_post_meta($rule_id, 'product', true);
                                        $user = $u_id ? get_userdata($u_id) : null;
                                        printf(
                                            '<div>%s &mdash; %s</div>',
                                            esc_html($user ? $user->display_name : '—'),
                                            esc_html($p_id ? get_the_title($p_id) : '—')
                                        );
                                    }
                                    ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <p style="margin-top:15px;">
                    <label>
                        <input type="checkbox" name="send_emails" value="1">
                        <?php esc_html_e('Send the usual notification emails for the records created', 'ial-royalties'); ?>
                    </label>
                    <br>
                    <span class="description">
                        <?php esc_html_e('Off by default: these are recovered orders, so the collaborator has usually already been told.', 'ial-royalties'); ?>
                    </span>
                </p>

                <?php submit_button(__('Generate Royalties for Selected', 'ial-royalties')); ?>
            </form>

            <script>
                jQuery(document).ready(function ($) {
                    $('#ial_check_all').on('change', function () {
                        $('input[name="order_ids[]"]').prop('checked', $(this).prop('checked'));
                    });
                });
            </script>
        <?php endif; ?>
    </div>
    <?php
}
