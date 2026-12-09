<?php
/**
 * REST route contract
 *
 * @package WP_User_Frontend
 * @since 5.0.0
 */

namespace WeDevs\Wpuf\Platform\Contracts;

/**
 * A platform service that registers REST routes. The REST manager (task 2.2)
 * calls register_routes() on `rest_api_init`.
 *
 * @since 5.0.0
 */
interface RestRoute {

    /**
     * Register the service's routes.
     *
     * @since 5.0.0
     *
     * @return void
     */
    public function register_routes();
}
