<?php
/**
 * Old name of Post_Form_Handler (kept for code that still uses it)
 *
 * @package WP_User_Frontend
 */

namespace WeDevs\Wpuf\Ajax;

/**
 * @deprecated 5.0.0 Use \WeDevs\Wpuf\Frontend\Forms\Post_Form_Handler. Requests go through the
 *             `wpuf/v1` REST routes; the class name kept "Ajax" from before.
 */
class_alias( \WeDevs\Wpuf\Frontend\Forms\Post_Form_Handler::class, __NAMESPACE__ . '\\Frontend_Form_Ajax' );
