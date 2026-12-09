<?php
/**
 * Platform container: unknown service
 *
 * @package WP_User_Frontend
 * @since 5.0.0
 */

namespace WeDevs\Wpuf\Platform;

/**
 * Thrown by Container::get() for an id that is not registered.
 *
 * @since 5.0.0
 */
class NotFoundException extends \RuntimeException {
}
