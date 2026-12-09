<?php

namespace WeDevs\Wpuf\Legacy\Screens;

/**
 * Classic Subscribers screen: develop's subscribers list of a pack, copied as it was (ADR 0010).
 *
 * @since 5.0.0
 */
class Subscribers {

    /**
     * @since 5.0.0
     *
     * @return void
     */
    public function load() {
        add_action( 'admin_enqueue_scripts', [ Assets::class, 'enqueue_common' ], 20 );
    }

    /**
     * @since 5.0.0
     *
     * @return void
     */
    public function render() {

        include WPUF_INCLUDES . '/Legacy/views/subscribers.php';
    }
}
