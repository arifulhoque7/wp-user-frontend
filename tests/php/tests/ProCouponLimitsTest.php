<?php
/**
 * Who gets a coupon's discount and when (Pro ADR 0016): packs, dates, usage
 * limit, e-mail list, amounts, and coupons as 4.x stored them. Runs with
 * WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

class ProCouponLimitsTest extends WP_UnitTestCase {

    /**
     * A pack of 20.00.
     *
     * @var int
     */
    private $pack;

    public function set_up() {
        parent::set_up();

        if ( ! class_exists( '\WeDevs\Wpuf\Pro\Coupons' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        $this->pack = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription' ] );
        update_post_meta( $this->pack, '_billing_amount', 20 );
        wp_set_current_user( self::factory()->user->create( [ 'user_email' => 'bob@example.com' ] ) );
    }

    /**
     * The price after a coupon, or the refusal.
     *
     * @param array  $meta   Coupon meta over the defaults (null: not stored)
     * @param string $status Coupon status
     *
     * @return float|string
     */
    private function price( array $meta = [], $status = 'publish' ) {
        $coupon = self::factory()->post->create( [ 'post_type' => 'wpuf_coupon', 'post_status' => $status ] );
        $meta   = array_merge( [ '_type' => 'amount', '_amount' => 5, '_package' => [ 'all' ] ], $meta );

        foreach ( $meta as $key => $value ) {
            if ( null !== $value ) {
                update_post_meta( $coupon, $key, $value );
            }
        }

        $result = ( new ReflectionClass( '\WeDevs\Wpuf\Pro\Coupons' ) )->newInstanceWithoutConstructor()->coupon_validation( 20, $coupon, $this->pack );

        return is_wp_error( $result ) ? $result->get_error_message() : (float) $result;
    }

    /**
     * @dataProvider amounts
     */
    public function test_amount( $type, $amount, $expected ) {
        $this->assertSame( $expected, $this->price( [ '_type' => $type, '_amount' => $amount ] ) );
    }

    public function amounts() {
        return [
            'amount'             => [ 'amount', 5, 15.0 ],
            'cents'              => [ 'amount', '0.50', 19.5 ],
            'whole price'        => [ 'amount', 20, 0.0 ],
            'more than the pack' => [ 'amount', 25, 0.0 ],
            'percent'            => [ 'percent', 25, 15.0 ],
            'all of it'          => [ 'percent', 100, 0.0 ],
            'nothing'            => [ 'amount', 0, 20.0 ],
        ];
    }

    public function test_only_its_packs() {
        $this->assertSame( 15.0, $this->price( [ '_package' => [ (string) $this->pack ] ] ) );
        $this->assertSame( 'Coupon is not availiable for this package!', $this->price( [ '_package' => [ (string) ( $this->pack + 1 ) ] ] ) );
    }

    /** A coupon saved on 4.x with no pack picked holds the text "all", and worked there. */
    public function test_a_4x_coupon_with_no_pack_picked_applies_to_every_pack() {
        $this->assertSame( 15.0, $this->price( [ '_package' => 'all' ] ) );
    }

    /** 4.x refused a coupon without a stored pack list; it never broke the checkout. */
    public function test_a_coupon_without_a_pack_list_is_refused_without_an_error() {
        $this->assertSame( 'Coupon is not availiable for this package!', $this->price( [ '_package' => null ] ) );
    }

    /** The first and the last day are included. */
    public function test_dates() {
        $day = function ( $shift ) {
            return ( new DateTimeImmutable( $shift, wp_timezone() ) )->format( 'Y-m-d 00:00:00' );
        };

        $this->assertSame( 15.0, $this->price( [ '_start_date' => $day( 'today' ), '_end_date' => $day( 'today' ) ] ) );
        $this->assertSame( 'Sorry, this coupon is not start!', $this->price( [ '_start_date' => $day( '+1 day' ) ] ) );
        $this->assertSame( 'Sorry, this coupon has been expired!', $this->price( [ '_end_date' => $day( '-1 day' ) ] ) );
    }

    public function test_usage_limit() {
        $this->assertSame( 15.0, $this->price( [ '_usage_limit' => 2, '_coupon_used' => 1 ] ), 'the last use' );
        $this->assertSame( 'Coupon usage limit exceeded!', $this->price( [ '_usage_limit' => 2, '_coupon_used' => 2 ] ) );
        $this->assertSame( 15.0, $this->price( [ '_usage_limit' => '', '_coupon_used' => 99 ] ), 'no limit' );
    }

    public function test_email_list() {
        $refused = 'You are not allowed to use this coupon!';

        $this->assertSame( 15.0, $this->price( [ '_access' => [ 'amy@example.com', 'bob@example.com' ] ] ) );
        $this->assertSame( 15.0, $this->price( [ '_access' => [ '' ] ] ), 'an empty list is no list' );
        $this->assertSame( $refused, $this->price( [ '_access' => [ 'amy@example.com' ] ] ) );

        wp_set_current_user( 0 );
        $this->assertSame( $refused, $this->price( [ '_access' => [ 'bob@example.com' ] ] ), 'a visitor' );
    }

    public function test_email_list_ignores_letter_case() {
        wp_set_current_user( self::factory()->user->create( [ 'user_email' => 'Amy@Example.com' ] ) );

        $this->assertSame( 15.0, $this->price( [ '_access' => [ 'amy@example.com' ] ] ) );
    }

    public function test_only_a_published_coupon() {
        foreach ( [ 'draft', 'trash' ] as $status ) {
            $this->assertSame( 'Sorry invalid coupon code!', $this->price( [], $status ), $status );
        }
    }
}
