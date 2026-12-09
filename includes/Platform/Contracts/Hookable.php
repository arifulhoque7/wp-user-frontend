<?php
/**
 * Hookable contract
 *
 * @package WP_User_Frontend
 * @since 5.0.0
 */

namespace WeDevs\Wpuf\Platform\Contracts;

/**
 * A platform service that adds WordPress hooks. The bootstrap calls
 * register_hooks() once; constructors add no hooks.
 *
 * @since 5.0.0
 */
interface Hookable {

    /**
     * Add the service's actions and filters.
     *
     * @since 5.0.0
     *
     * @return void
     */
    public function register_hooks();
}
