<?php
/**
 * Shortcodes no other test prints: [wpuf_sub_info] and Pro's [wpuf_qr].
 *
 * @package WP_User_Frontend
 */

class UncoveredShortcodesTest extends WP_UnitTestCase {

    public function test_plan_info_prints_for_visitors_and_members() {
        $this->assertTrue( shortcode_exists( 'wpuf_sub_info' ) );
        wp_set_current_user( 0 );
        $this->assertIsString( do_shortcode( '[wpuf_sub_info]' ) );

        $pack = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription', 'post_title' => 'Gold' ] );
        $user = self::factory()->user->create();
        update_user_meta(
            $user,
            '_wpuf_subscription_pack',
            [
                'pack_id' => $pack,
                'expire'  => 'unlimited',
                'status'  => 'completed',
                'posts'   => [ 'post' => 3 ],
            ]
        );
        wp_set_current_user( $user );

        $this->assertNotSame( '', trim( do_shortcode( '[wpuf_sub_info]' ) ) );
        $this->assertStringNotContainsString( '[wpuf_sub_info', do_shortcode( '[wpuf_sub_info]' ) );
    }

    public function test_a_qr_image_shows_only_from_a_post_the_reader_may_see() {
        if ( ! defined( 'WPUF_PRO_ROOT' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        require_once WPUF_PRO_ROOT . '/modules/qr-code-field/functions.php';

        $public  = self::factory()->post->create();
        $private = self::factory()->post->create( [ 'post_status' => 'private' ] );

        foreach ( [ $public, $private ] as $post_id ) {
            update_post_meta( $post_id, 'qr', [ 'image' => '<img src="https://example.org/qr.png" onerror="x()">' ] );
        }

        wp_set_current_user( 0 );
        $html = qr_shortcode_render( [ 'id' => $public, 'metakey' => 'qr' ] );
        $this->assertStringContainsString( 'qr.png', $html );
        $this->assertStringNotContainsString( 'onerror', $html );
        $this->assertSame( '', qr_shortcode_render( [ 'id' => $private, 'metakey' => 'qr' ] ) );
        $this->assertSame( '', qr_shortcode_render( [ 'id' => $public, 'metakey' => 'missing' ] ) );
        $this->assertSame( '', qr_shortcode_render( '' ) );

        wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
        $this->assertStringContainsString( 'qr.png', qr_shortcode_render( [ 'id' => $private, 'metakey' => 'qr' ] ) );
    }
}
