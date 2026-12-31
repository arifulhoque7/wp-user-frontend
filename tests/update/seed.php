<?php
/**
 * Fills a 4.x site with the data a real one has. Runs under the 4.x code, so
 * every value is stored the way 4.x stores it. Used by run.sh.
 *
 * Usage: wp eval-file seed.php
 *
 * @package WP_User_Frontend
 */

global $wpdb;

$wpuf_page = function ( $title, $content, $meta = [] ) {
    $id = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content, 'meta_input' => $meta ] );

    return $id;
};

$wpuf_form = function ( $title ) use ( $wpdb ) {
    return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s AND post_type IN ('wpuf_forms','wpuf_profile')", $title ) ); // phpcs:ignore WordPress.DB
};

// Packs, one per shape: dated, without an end, recurring, free.
$wpuf_packs = [];
foreach (
    [
        'Dated'     => [ 'expiration_number' => 30, 'expiration_period' => 'day' ],
        'Unlimited' => [ 'expiration_number' => -1, 'expiration_period' => 'day' ],
        'Recurring' => [ 'recurring_pay' => 'yes', 'billing_cycle_number' => 1, 'cycle_period' => 'month' ],
        'Free'      => [ 'billing_amount' => 0 ],
    ] as $wpuf_name => $wpuf_shape
) {
    $wpuf_id    = wp_insert_post( [ 'post_type' => 'wpuf_subscription', 'post_status' => 'publish', 'post_title' => "Update {$wpuf_name}", 'post_content' => "About {$wpuf_name}" ] );
    $wpuf_shape = array_merge(
        [
            '_billing_amount'        => isset( $wpuf_shape['billing_amount'] ) ? 0 : 20,
            '_expiration_number'     => 30,
            '_expiration_period'     => 'day',
            '_recurring_pay'         => 'no',
            '_billing_cycle_number'  => '',
            '_cycle_period'          => '',
            '_enable_billing_limit'  => 'no',
            '_billing_limit'         => '',
            '_trial_status'          => 'no',
            '_trial_duration'        => '',
            '_trial_duration_type'   => '',
            '_post_type_name'        => [ 'post' => 5, 'page' => -1 ],
            'additional_cpt_options' => [],
            '_total_feature_item'    => 2,
            '_remove_feature_item'   => 'off',
            '_sort_order'            => 1,
        ],
        array_combine( array_map( fn( $key ) => "_{$key}", array_keys( $wpuf_shape ) ), $wpuf_shape )
    );

    foreach ( $wpuf_shape as $wpuf_key => $wpuf_value ) {
        update_post_meta( $wpuf_id, $wpuf_key, $wpuf_value );
    }

    $wpuf_packs[ $wpuf_name ] = $wpuf_id;
}

// Members: one per pack, one expired, one cancelled, one without a pack.
$wpuf_users = [];
foreach ( [ 'dated', 'unlimited', 'recurring', 'free', 'expired', 'cancelled', 'nopack' ] as $wpuf_name ) {
    $wpuf_users[ $wpuf_name ] = wp_insert_user( [ 'user_login' => "upd_{$wpuf_name}", 'user_pass' => wp_generate_password(), 'user_email' => "upd_{$wpuf_name}@example.org", 'role' => 'subscriber' ] );
}
$wpuf_users['admin'] = 1;

$wpuf_pay = function ( $user, $pack, $status = 'completed', $gateway = 'bank' ) use ( $wpdb ) {
    $wpdb->insert( // phpcs:ignore WordPress.DB
        $wpdb->prefix . 'wpuf_transaction',
        [
            'user_id'        => $user,
            'status'         => $status,
            'subtotal'       => 20,
            'tax'            => 0,
            'cost'           => 20,
            'post_id'        => 0,
            'pack_id'        => $pack,
            'payer_email'    => get_userdata( $user )->user_email,
            'payment_type'   => $gateway,
            'transaction_id' => "upd-{$user}",
            'created'        => current_time( 'mysql' ),
        ]
    );
};

foreach ( [ 'dated' => 'Dated', 'unlimited' => 'Unlimited', 'recurring' => 'Recurring', 'free' => 'Free', 'expired' => 'Dated', 'cancelled' => 'Dated' ] as $wpuf_name => $wpuf_pack ) {
    $wpuf_pay( $wpuf_users[ $wpuf_name ], $wpuf_packs[ $wpuf_pack ] );
    ( new WeDevs\Wpuf\WPUF_User( $wpuf_users[ $wpuf_name ] ) )->subscription()->add_pack( $wpuf_packs[ $wpuf_pack ], 'upd-profile', 'recurring' === $wpuf_name, 'completed' );
}
$wpuf_pay( $wpuf_users['nopack'], $wpuf_packs['Dated'], 'pending_payment' );

$wpuf_old           = get_user_meta( $wpuf_users['expired'], '_wpuf_subscription_pack', true );
$wpuf_old['expire'] = gmdate( 'Y-m-d H:i:s', strtotime( '-3 days' ) );
update_user_meta( $wpuf_users['expired'], '_wpuf_subscription_pack', $wpuf_old );
update_user_meta( $wpuf_users['cancelled'], '_wpuf_subscription_pack', 'Cancel' );

// Content by restriction. The secret text must never move to the wrong reader.
$wpuf_posts = [];
foreach ( [ 'everyone', 'loggedin', 'subscription' ] as $wpuf_rule ) {
    $wpuf_posts[ $wpuf_rule ] = $wpuf_page( "Update content {$wpuf_rule}", "secret-{$wpuf_rule}", [ '_wpuf_res_display' => $wpuf_rule ] );
}
update_post_meta( $wpuf_posts['subscription'], '_wpuf_res_subscription', [ $wpuf_packs['Dated'], $wpuf_packs['Unlimited'] ] );

// A coupon with packs, as 4.x saves it.
$wpuf_coupon = wp_insert_post( [ 'post_type' => 'wpuf_coupon', 'post_status' => 'publish', 'post_title' => 'UPD5' ] );
foreach ( [ '_code' => 'UPD5', '_type' => 'amount', '_amount' => 5, '_package' => [ $wpuf_packs['Dated'] ], '_usage_limit' => '', '_start_date' => '', '_end_date' => '', '_access' => [] ] as $wpuf_key => $wpuf_value ) {
    update_post_meta( $wpuf_coupon, $wpuf_key, $wpuf_value );
}

// Posts members already own, one with an expiration, one unpaid.
$wpuf_all    = $wpuf_form( 'Update all fields' );
$wpuf_simple = $wpuf_form( 'Update simple' );
foreach ( [ 'publish', 'pending', 'draft' ] as $wpuf_status ) {
    wp_insert_post(
        [
            'post_title'   => "Update post {$wpuf_status}",
            'post_content' => 'body',
            'post_status'  => $wpuf_status,
            'post_author'  => $wpuf_users['dated'],
            'meta_input'   => [ '_wpuf_form_id' => $wpuf_simple, 'custom_text' => 'kept "quotes" \\\\ é বাংলা', 'wpuf-post_expiration_date' => gmdate( 'Y-m-d', strtotime( '+40 days' ) ), 'wpuf-expired_post_status' => 'draft' ],
        ]
    );
}

// Pages with every shortcode, and the settings a site owner changed.
$wpuf_pages = [
    'form'     => $wpuf_page( 'Update form', "[wpuf_form id=\"{$wpuf_simple}\"]" ),
    'allform'  => $wpuf_page( 'Update all form', "[wpuf_form id=\"{$wpuf_all}\"]" ),
    'register' => $wpuf_page( 'Update register', '[wpuf_profile type="registration" id="' . $wpuf_form( 'Update registration' ) . '"]' ),
    'account'  => $wpuf_page( 'Update account', '[wpuf_account]' ),
    'posts'    => $wpuf_page( 'Update dashboard', '[wpuf_dashboard]' ),
    'packs'    => $wpuf_page( 'Update packs', '[wpuf_sub_pack]' ),
    'login'    => $wpuf_page( 'Update login', '[wpuf-login]' ),
    'edit'     => $wpuf_page( 'Update edit', '[wpuf_edit]' ),
];

update_option( 'wpuf_general', array_merge( (array) get_option( 'wpuf_general', [] ), [ 'admin_access' => 'read', 'cf_show_front' => 'no' ] ) );
update_option( 'wpuf_dashboard', array_merge( (array) get_option( 'wpuf_dashboard', [] ), [ 'per_page' => 7, 'show_payment_column' => 'on' ] ) );
update_option( 'wpuf_profile', array_merge( (array) get_option( 'wpuf_profile', [] ), [ 'login_page' => $wpuf_pages['login'], 'reg_override_page' => $wpuf_pages['register'] ] ) );
update_option( 'wpuf_payment', array_merge( (array) get_option( 'wpuf_payment', [] ), [ 'enable_payment' => 'on', 'subscription_page' => $wpuf_pages['packs'], 'active_gateways' => [ 'bank' => 'bank', 'paypal' => 'paypal' ], 'gate_instruct_bank' => 'Pay "here" & wait' ] ) );
update_option( 'wpuf_mails', array_merge( (array) get_option( 'wpuf_mails', [] ), [ 'guest_email_body' => 'Hi {activation_link} 100%' ] ) );

update_option( 'upd_test', [ 'users' => $wpuf_users, 'pages' => $wpuf_pages, 'content' => $wpuf_posts ], false );
echo 'seeded with WPUF ' . esc_html( WPUF_VERSION ) . "\n";
