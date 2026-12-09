<?php
/**
 * Notice wrapper for screens
 *
 * @package WP_User_Frontend
 * @since 5.0.0
 */

namespace WeDevs\Wpuf\Admin\Screens;

/**
 * Prints the notices the registry captured for this screen.
 *
 * @since 5.0.0
 */
trait PrintsNotices {

    /**
     * Print captured notices (nothing when none were captured).
     *
     * @since 5.0.0
     *
     * @return void
     */
    protected function print_notices() {
        wpuf()->platform()->get( Registry::class )->print_notices();
    }
}
