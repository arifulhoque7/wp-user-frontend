<?php

namespace WeDevs\Wpuf\Legacy\Screens;

use WeDevs\Wpuf\Legacy\Admin\List_Table_Transactions;

/**
 * Classic Transactions screen: develop's WP_List_Table page, copied as it was (ADR 0010).
 *
 * @since 5.0.0
 */
class Transactions {

    /**
     * @var List_Table_Transactions|null
     */
    private $table = null;

    /**
     * Develop's load step (Menu::transactions_screen_option()).
     *
     * @since 5.0.0
     *
     * @return void
     */
    public function load() {
        $option = 'per_page';
        $args   = [
            'label'   => __( 'Number of items per page:', 'wp-user-frontend' ),
            'default' => 20,
            'option'  => 'transactions_per_page',
        ];

        add_screen_option( $option, $args );

        $this->table = new List_Table_Transactions();

        add_action( 'admin_enqueue_scripts', [ Assets::class, 'enqueue_common' ], 20 );
    }

    /**
     * @since 5.0.0
     *
     * @return void
     */
    public function render() {

        $wpuf_legacy_transactions = $this->table ? $this->table : new List_Table_Transactions();

        include WPUF_INCLUDES . '/Legacy/views/transactions-list-table-view.php';
    }
}
