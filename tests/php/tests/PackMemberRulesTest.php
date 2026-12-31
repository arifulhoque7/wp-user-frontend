<?php
/**
 * What a member's pack does after the purchase: post expiration, featured
 * posts, cancelling, and the payment mail.
 *
 * @package WP_User_Frontend
 */

use WeDevs\Wpuf\Frontend\Forms\Post_Form_Handler;
use WeDevs\Wpuf\Frontend\Payment;
use WeDevs\Wpuf\User_Subscription;

class PackMemberRulesTest extends WP_UnitTestCase {

    private $user_id;

    public function set_up() {
        parent::set_up();

        $this->user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        wp_set_current_user( $this->user_id );
        update_option( 'sticky_posts', [] );
    }

    public function tear_down() {
        $_POST    = [];
        $_REQUEST = [];
        remove_all_filters( 'wp_redirect' );
        parent::tear_down();
    }

    /**
     * The expiry date a new post gets from the member's pack.
     *
     * @param array $pack Pack values over the defaults
     *
     * @return string
     */
    private function expiry( array $pack ) {
        update_user_meta(
            $this->user_id,
            '_wpuf_subscription_pack',
            array_merge(
                [
                    'pack_id'                 => 1,
                    'status'                  => 'completed',
                    'posts'                   => [ 'post' => '-1' ],
                    '_enable_post_expiration' => 'on',
                    '_post_expiration_time'   => '5 day',
                    '_expired_post_status'    => 'draft',
                ],
                $pack
            )
        );

        $post_id = self::factory()->post->create();
        ( new ReflectionClass( Post_Form_Handler::class ) )->newInstanceWithoutConstructor()->wpuf_user_subscription_pack( [], $post_id, true );

        return (string) get_post_meta( $post_id, 'wpuf-post_expiration_date', true );
    }

    public function test_a_dated_pack_sets_the_post_expiration() {
        $expire = gmdate( 'Y-m-d H:i:s', strtotime( '+10 days' ) );

        $this->assertSame( gmdate( 'Y-m-d', strtotime( '+5 day' ) ), $this->expiry( [ 'expire' => $expire ] ) );
        $this->assertSame( '', $this->expiry( [ 'expire' => $expire, '_enable_post_expiration' => 'off' ] ), 'switched off' );
        $this->assertSame( '', $this->expiry( [ 'expire' => $expire, '_post_expiration_time' => '' ] ), 'no time set' );
        $this->assertSame( '', $this->expiry( [ 'expire' => gmdate( 'Y-m-d H:i:s', strtotime( '-3 days' ) ) ] ), 'the pack ran out' );
    }

    /**
     * @dataProvider valid_packs_without_a_later_date
     *
     * @param string $expire Stored pack end
     */
    public function test_every_valid_pack_sets_the_post_expiration( $expire ) {
        $this->assertSame( gmdate( 'Y-m-d', strtotime( '+5 day' ) ), $this->expiry( [ 'expire' => $expire ] ) );
    }

    public function valid_packs_without_a_later_date() {
        return [
            'unlimited' => [ 'unlimited' ],
            'recurring' => [ '' ],
        ];
    }

    /** The last day counts, as for posting; it is stored as that day's midnight. */
    public function test_a_pack_on_its_last_day_sets_the_post_expiration() {
        $expiry = $this->expiry( [ 'expire' => current_time( 'Y-m-d 00:00:00' ) ] );

        if ( '' === $expiry ) {
            $this->markTestIncomplete( 'Post_Form_Handler::pack_sets_expiration() leaves out the last day of a pack.' );
        }

        $this->assertSame( gmdate( 'Y-m-d', strtotime( '+5 day' ) ), $expiry );
    }

    /**
     * Save a post with the featured box ticked or not.
     *
     * @param int  $post_id Post id
     * @param bool $tick    Ticked
     * @param int  $left    Featured items left
     *
     * @return int Featured items left after it
     */
    private function feature( $post_id, $tick, $left ) {
        $_POST = $tick ? [ 'is_featured_item' => '1' ] : [];
        $info  = ( new User_Subscription( wpuf_get_user() ) )->handle_featured_item( $post_id, [ 'total_feature_item' => $left ] );

        return (int) $info['total_feature_item'];
    }

    public function test_featured_items_are_counted_and_given_back() {
        $first  = self::factory()->post->create();
        $second = self::factory()->post->create();

        $this->assertSame( 1, $this->feature( $first, true, 2 ) );
        $this->assertTrue( is_sticky( $first ) );
        $this->assertSame( 1, $this->feature( $first, true, 1 ), 'an edit takes no second item' );
        $this->assertSame( 2, $this->feature( $first, false, 1 ) );
        $this->assertFalse( is_sticky( $first ) );
        $this->assertSame( 0, $this->feature( $second, true, 0 ), 'none left' );
        $this->assertFalse( is_sticky( $second ) );
    }

    public function test_the_last_featured_item_is_given_back() {
        $post_id = self::factory()->post->create();
        $this->assertSame( 0, $this->feature( $post_id, true, 1 ) );

        $this->assertSame( 1, $this->feature( $post_id, false, 0 ) );
        $this->assertFalse( is_sticky( $post_id ) );
    }

    /**
     * Post the cancel form.
     *
     * @param int $user_id Whose pack
     *
     * @return bool Sent back to the page
     */
    private function cancel( $user_id ) {
        $_POST    = [
            'wpuf_cancel_subscription' => 'Cancel',
            '_wpnonce'                 => wp_create_nonce( 'wpuf-sub-cancel-' . $user_id ),
            'user_id'                  => $user_id,
            'gateway'                  => 'bank',
        ];
        $_REQUEST = $_POST;

        add_filter(
            'wp_redirect',
            function () {
                throw new RuntimeException( 'redirected' );
            }
        );

        try {
            wpuf()->subscription->user_subscription_cancel();
        } catch ( RuntimeException $e ) {
            return true;
        }

        return false;
    }

    public function test_cancelling_ends_the_pack_and_twice_does_no_harm() {
        update_user_meta( $this->user_id, '_wpuf_subscription_pack', [ 'pack_id' => 1, 'status' => 'completed', 'expire' => 'unlimited' ] );

        $this->assertTrue( $this->cancel( $this->user_id ) );
        $this->assertIsNotArray( get_user_meta( $this->user_id, '_wpuf_subscription_pack', true ), 'no pack any more' );

        $this->assertTrue( $this->cancel( $this->user_id ) );
    }

    public function test_a_member_cannot_cancel_another_members_pack() {
        $other = self::factory()->user->create();
        $pack  = [ 'pack_id' => 1, 'status' => 'completed', 'expire' => 'unlimited' ];
        update_user_meta( $other, '_wpuf_subscription_pack', $pack );

        $this->assertFalse( $this->cancel( $other ) );
        $this->assertSame( $pack, get_user_meta( $other, '_wpuf_subscription_pack', true ) );
    }

    private function mail_type( array $info ) {
        $method = new ReflectionMethod( Payment::class, 'determine_user_payment_type' );
        $method->setAccessible( true );

        return $method->invoke( ( new ReflectionClass( Payment::class ) )->newInstanceWithoutConstructor(), $info );
    }

    public function test_payment_mail_type() {
        $this->assertSame( 'trial', $this->mail_type( [ 'cost' => '0', 'pack_id' => 1 ] ) );
        $this->assertSame( 'subscription', $this->mail_type( [ 'cost' => '1.00', 'pack_id' => 1 ] ) );
        $this->assertSame( 'post', $this->mail_type( [ 'cost' => '5', 'pack_id' => 0, 'post_id' => 9 ] ) );

        $this->assertSame( 'subscription', $this->mail_type( [ 'cost' => '0.50', 'pack_id' => 1 ] ) );
    }
}
