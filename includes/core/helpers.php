<?php

if (!defined('ABSPATH')) {
    exit;
}

function ial_sanitize_url($url)
{
    $replacements = array(
        'http://http://' => 'http://',
        'https://https://' => 'https://',
        'http://https://' => 'https://',
        'https://http://' => 'https://',
    );
    return str_replace(array_keys($replacements), array_values($replacements), $url);
}

/**
 * Take a MySQL named lock (GET_LOCK). Named locks belong to the database
 * connection, so they serialize concurrent PHP requests and are released
 * automatically if the request dies.
 *
 * @param string $name    Lock name (max 64 chars).
 * @param int    $timeout Seconds to wait for the lock.
 * @return bool|null True when acquired, false when another request still
 *                   holds it after the timeout, null when the database could
 *                   not take the lock at all (error / GET_LOCK unsupported).
 */
function ial_royalties_acquire_lock($name, $timeout = 15)
{
    global $wpdb;
    $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $timeout));

    if (null === $result) {
        return null;
    }
    return '1' === (string) $result;
}

// Release a lock taken with ial_royalties_acquire_lock().
function ial_royalties_release_lock($name)
{
    global $wpdb;
    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
}

// Admin edit URL for an order, valid with and without HPOS.
function ial_royalties_get_order_edit_url($order_id)
{
    $order_id = absint($order_id);
    if (class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
        && method_exists('\Automattic\WooCommerce\Utilities\OrderUtil', 'get_order_admin_edit_url')) {
        return \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url($order_id);
    }
    return admin_url('post.php?post=' . $order_id . '&action=edit');
}
