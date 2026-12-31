<?php
/**
 * Saves the WPUF data of a site, compares it with a saved copy, or opens the
 * seeded pages as each kind of visitor. Used by run.sh.
 *
 * Usage: wp eval-file check.php save|compare <file>
 *        wp eval-file check.php pages [paused]
 *
 * "paused": one of the two plugins waits for the other's update. Pack content may then
 * be closed to paying members (documented), but never open to anyone else.
 *
 * @package WP_User_Frontend
 */

global $wpdb;

$wpuf_mode = $args[0];
$wpuf_bad  = [];

if ( 'pages' === $wpuf_mode ) {
    $wpuf_test = get_option( 'upd_test' );
    $wpuf_open = function ( $url, $who ) use ( $wpuf_test ) {
        $cookies = [];

        if ( 'visitor' !== $who ) {
            $id      = $wpuf_test['users'][ $who ];
            $expire  = time() + 600;
            $token   = WP_Session_Tokens::get_instance( $id )->create( $expire );
            $cookies = [
                LOGGED_IN_COOKIE => wp_generate_auth_cookie( $id, $expire, 'logged_in', $token ),
                AUTH_COOKIE      => wp_generate_auth_cookie( $id, $expire, 'auth', $token ),
            ];
        }

        $answer = wp_remote_get( $url, [ 'cookies' => $cookies, 'timeout' => 60 ] );

        return is_wp_error( $answer ) ? [ 0, $answer->get_error_message() ] : [ (int) wp_remote_retrieve_response_code( $answer ), wp_remote_retrieve_body( $answer ) ];
    };

    // Who may read what. The same on every version.
    $wpuf_readers = [
        'everyone'     => [ 'visitor', 'nopack', 'expired', 'cancelled', 'dated', 'unlimited', 'recurring', 'admin' ],
        'loggedin'     => [ 'nopack', 'expired', 'cancelled', 'dated', 'unlimited', 'recurring', 'admin' ],
        'subscription' => [ 'dated', 'unlimited', 'admin' ],
    ];

    foreach ( $wpuf_readers as $wpuf_rule => $wpuf_allowed ) {
        foreach ( $wpuf_readers['everyone'] as $wpuf_who ) {
            list( $wpuf_code, $wpuf_html ) = $wpuf_open( get_permalink( $wpuf_test['content'][ $wpuf_rule ] ), $wpuf_who );
            $wpuf_sees = false !== strpos( $wpuf_html, "secret-{$wpuf_rule}" );

            if ( isset( $args[1] ) && ! $wpuf_sees && 200 === $wpuf_code && 'subscription' === $wpuf_rule ) {
                continue;
            }

            if ( 200 !== $wpuf_code || in_array( $wpuf_who, $wpuf_allowed, true ) !== $wpuf_sees ) {
                $wpuf_bad[] = "content {$wpuf_rule} as {$wpuf_who}: HTTP {$wpuf_code}, " . ( $wpuf_sees ? 'shown' : 'hidden' );
            }
        }
    }

    foreach ( $wpuf_test['pages'] as $wpuf_name => $wpuf_id ) {
        foreach ( [ 'visitor', 'dated', 'admin' ] as $wpuf_who ) {
            list( $wpuf_code, $wpuf_html ) = $wpuf_open( get_permalink( $wpuf_id ), $wpuf_who );

            if ( 200 !== $wpuf_code || preg_match( '/critical error|Fatal error|\[wpuf[_-][a-z_]+/', $wpuf_html ) || false === strpos( $wpuf_html, 'wpuf' ) ) {
                $wpuf_bad[] = "page {$wpuf_name} as {$wpuf_who}: HTTP {$wpuf_code}";
            }
        }
    }

    foreach ( [ 'index.php', 'plugins.php', 'admin.php?page=wpuf-post-forms', 'admin.php?page=wpuf_subscription', 'admin.php?page=wpuf-settings' ] as $wpuf_url ) {
        list( $wpuf_code, $wpuf_html ) = $wpuf_open( admin_url( $wpuf_url ), 'admin' );

        if ( 200 !== $wpuf_code || preg_match( '/critical error|Fatal error/', $wpuf_html ) ) {
            $wpuf_bad[] = "admin {$wpuf_url}: HTTP {$wpuf_code}";
        }
    }
} else {
    // phpcs:disable WordPress.DB
    $wpuf_types = "'wpuf_forms','wpuf_profile','wpuf_input','wpuf_subscription','wpuf_coupon','wpuf_user_listing','post','page'";
    $wpuf_now   = [];
    $wpuf_sets  = [
        'option'   => "SELECT option_name k, option_value v FROM {$wpdb->options} WHERE option_name LIKE 'wpuf%'",
        'post'     => "SELECT ID k, CONCAT_WS('|', post_type, post_status, post_title, post_author, post_parent, menu_order, post_content) v FROM {$wpdb->posts} WHERE post_type IN ({$wpuf_types}) AND post_status <> 'auto-draft'",
        'postmeta' => "SELECT CONCAT(m.post_id, ':', m.meta_key) k, GROUP_CONCAT(m.meta_value ORDER BY m.meta_id SEPARATOR '\n') v FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type IN ({$wpuf_types}) GROUP BY m.post_id, m.meta_key",
        'usermeta' => "SELECT CONCAT(user_id, ':', meta_key) k, GROUP_CONCAT(meta_value ORDER BY umeta_id SEPARATOR '\n') v FROM {$wpdb->usermeta} WHERE meta_key NOT IN ('session_tokens') GROUP BY user_id, meta_key",
    ];

    $wpdb->query( 'SET SESSION group_concat_max_len = 16777216' );
    foreach ( $wpuf_sets as $wpuf_set => $wpuf_sql ) {
        foreach ( $wpdb->get_results( $wpuf_sql ) as $wpuf_row ) {
            $wpuf_now[ "{$wpuf_set} {$wpuf_row->k}" ] = $wpuf_row->v;
        }
    }
    foreach ( [ 'wpuf_transaction', 'wpuf_subscribers' ] as $wpuf_table ) {
        foreach ( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}{$wpuf_table}", ARRAY_A ) as $wpuf_row ) {
            foreach ( $wpuf_row as $wpuf_column => $wpuf_value ) {
                $wpuf_now[ "{$wpuf_table} {$wpuf_row['id']}.{$wpuf_column}" ] = $wpuf_value;
            }
        }
    }
    // phpcs:enable

    if ( 'save' === $wpuf_mode ) {
        file_put_contents( $args[1], wp_json_encode( $wpuf_now ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        echo count( $wpuf_now ) . " values saved\n";

        return;
    }

    // Versions, caches and timers may move; nothing else may change or go.
    $wpuf_moves = '/^option (wpuf_version|wpuf_pro_version|wpuf_db_schema_version|wpuf_.*(_cache|_time|_notice|tracking|installed).*)$/';
    $wpuf_saved = json_decode( file_get_contents( $args[1] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions

    foreach ( $wpuf_saved as $wpuf_key => $wpuf_value ) {
        if ( preg_match( $wpuf_moves, $wpuf_key ) ) {
            continue;
        }
        if ( ! array_key_exists( $wpuf_key, $wpuf_now ) ) {
            $wpuf_bad[] = "lost: {$wpuf_key}";
        } elseif ( $wpuf_now[ $wpuf_key ] !== $wpuf_value ) {
            $wpuf_bad[] = "changed: {$wpuf_key}: " . substr( (string) $wpuf_value, 0, 160 ) . ' => ' . substr( (string) $wpuf_now[ $wpuf_key ], 0, 160 );
        }
    }

    echo count( $wpuf_saved ) . ' values compared, new: ' . esc_html( implode( ', ', array_slice( array_keys( array_diff_key( $wpuf_now, $wpuf_saved ) ), 0, 40 ) ) ) . "\n";
}

echo $wpuf_bad ? 'FAIL ' . count( $wpuf_bad ) . "\n  " . implode( "\n  ", $wpuf_bad ) . "\n" : "PASS\n"; // phpcs:ignore WordPress.Security.EscapeOutput
exit( $wpuf_bad ? 1 : 0 );
