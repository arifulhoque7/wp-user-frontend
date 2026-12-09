<?php
/**
 * Rate limiter contract
 *
 * @package WP_User_Frontend
 * @since 5.0.0
 */

namespace WeDevs\Wpuf\Platform\Contracts;

/**
 * Counts requests per actor (user or IP) and key in a time window, for the
 * public REST routes. Resolved from the container by this interface.
 *
 * @since 5.0.0
 */
interface Rate_Limiter {

    /**
     * Count one request; false once the actor passed the limit.
     *
     * @since 5.0.0
     *
     * @param string $key    What is limited
     * @param int    $limit  Requests allowed in the window
     * @param int    $window Window in seconds
     *
     * @return bool
     */
    public function allow( $key, $limit = 20, $window = MINUTE_IN_SECONDS );

    /**
     * Who is counted: the user id, or a hash of the IP.
     *
     * @since 5.0.0
     *
     * @return string
     */
    public function actor();
}
