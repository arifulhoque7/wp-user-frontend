<?php
/**
 * The data updates an old site gets on the way to 5.0.0: who may start them,
 * which ones run, and what they do to stored forms, mails and packs.
 *
 * @package WP_User_Frontend
 */

use WeDevs\Wpuf\Admin\Upgrades;

class UpgradeRoutinesTest extends WP_UnitTestCase {

    public function tear_down() {
        unset( $_GET['nonce'], $_GET['wpuf_do_update'] );

        parent::tear_down();
    }

    /**
     * Click "Run the updater" as a user of a role.
     *
     * @param string $role Role
     */
    private function run_updater( $role ) {
        wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
        $_GET['nonce']          = wp_create_nonce( 'wpuf_do_update' );
        $_GET['wpuf_do_update'] = '1';

        ( new Upgrades() )->perform_updates();
    }

    public function versions() {
        return [
            'no stored version (fresh)' => [ '', false ],
            '4.0.10'                    => [ '4.0.10', true ],
            '4.3.8'                     => [ '4.3.8', true ],
            '4.3.9'                     => [ '4.3.9', false ],
            '4.3.16'                    => [ '4.3.16', false ],
        ];
    }

    /**
     * @dataProvider versions
     *
     * @param string $stored Stored version
     * @param bool   $asked  Whether the notice asks for an update
     */
    public function test_which_sites_are_asked_to_update( $stored, $asked ) {
        update_option( 'wpuf_version', $stored );

        $this->assertSame( $asked, ( new Upgrades() )->needs_update() );
    }

    public function test_only_someone_who_may_update_plugins_can_run_it() {
        update_option( 'wpuf_version', '4.1.6' );
        $pack = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription' ] );

        $this->run_updater( 'editor' );
        $this->assertSame( '4.1.6', get_option( 'wpuf_version' ) );
        $this->assertSame( '', get_post_meta( $pack, '_sort_order', true ) );
    }

    public function test_an_old_site_gets_its_forms_and_packs_updated_and_nothing_else_changes() {
        update_option( 'wpuf_version', '4.0.10' );

        $settings = [
            'post_type'    => 'post',
            'submit_text'  => 'Send 100%',
            'notification' => [
                'new'      => 'on',
                'new_body' => 'Hi, %author% wrote "%post_title%" (%permalink%), 50% done',
            ],
        ];
        $form     = self::factory()->post->create( [ 'post_type' => 'wpuf_forms' ] );
        update_post_meta( $form, 'wpuf_form_settings', $settings );
        $new_pack = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription' ] );
        $old_pack = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription' ] );
        update_post_meta( $old_pack, '_sort_order', 7 );

        $this->run_updater( 'administrator' );

        $expected                             = $settings;
        $expected['notification']['new_body'] = 'Hi, {author} wrote "{post_title}" ({permalink}), 50% done';
        $this->assertSame( $expected, get_post_meta( $form, 'wpuf_form_settings', true ) );
        $this->assertSame( '1', get_post_meta( $new_pack, '_sort_order', true ) );
        $this->assertSame( '7', get_post_meta( $old_pack, '_sort_order', true ), 'An order the admin set stays.' );
        $this->assertSame( WPUF_VERSION, get_option( 'wpuf_version' ) );
        $this->assertFalse( ( new Upgrades() )->needs_update() );
    }
}
