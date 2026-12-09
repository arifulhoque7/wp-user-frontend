<?php
/**
 * Subscriptions screen
 *
 * @package WP_User_Frontend
 * @since 5.0.0
 */

namespace WeDevs\Wpuf\Admin\Screens;

/**
 * User Frontend > Subscriptions (React). Notices stay removed there
 * (Admin_Subscription::remove_notices()).
 *
 * @since 5.0.0
 */
class Subscriptions extends Screen {

    /**
     * Menu slug
     *
     * @since 5.0.0
     *
     * @return string
     */
    public function slug() {
        return 'wpuf_subscription';
    }

    /**
     * The React subscriptions screen scopes its Tailwind utilities to this class.
     *
     * @since 5.0.0
     *
     * @return string
     */
    public function body_class() {
        return 'wpuf-admin-screen';
    }

    /**
     * Load step: the `wpuf_load_subscription_page` hook (assets, notices, footer).
     *
     * @since 5.0.0
     *
     * @return void
     */
    public function load() {
        /**
         * Backdoor for calling the menu hook.
         * This hook won't get translated even the site language is changed
         */
        do_action( 'wpuf_load_subscription_page' );
    }

    /**
     * Admin app route of the subscriptions screen (task 5d).
     *
     * @since 5.0.0
     *
     * @return array[]
     */
    public function app_routes() {
        return [
            [
                'id'             => 'subscriptions',
                'path'           => '/subscriptions',
                'title'          => __( 'Subscriptions', 'wp-user-frontend' ),
                'app'            => 'subscriptions',
                'boot'           => 'subscriptions',
                'in_app'         => true,
                'menuLink'       => true,
                'container'      => 'wpuf-subscription-page',
                'containerClass' => 'px-[20px]',
                'notices'        => true,
                'page'           => 'admin.php?page=wpuf_subscription',
            ],
        ];
    }

    /**
     * App route of a subscriptions page request: `/subscriptions` with its
     * view (list status and page, edit or new).
     *
     * @since 5.0.0
     *
     * @return string
     */
    public function app_route_for_request() {
        $query = [];

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view state.
        foreach ( [ 'action', 'id', 'post_status', 'p' ] as $key ) {
            if ( isset( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) {
                $query[ $key ] = sanitize_key( wp_unslash( $_GET[ $key ] ) );
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        return '/subscriptions' . ( $query ? '?' . http_build_query( $query ) : '' );
    }
}
