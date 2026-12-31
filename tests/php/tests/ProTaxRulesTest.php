<?php
/**
 * Tax: which rate a member pays, what is added to the price, and what the
 * settings screen may store. Runs with WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

use WeDevs\Wpuf\Pro\Tax;

class ProTaxRulesTest extends WP_UnitTestCase {

    /** @var Tax */
    private $tax;

    public function set_up() {
        parent::set_up();

        if ( ! class_exists( 'WP_User_Frontend_Pro' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        update_option(
            'wpuf_payment_tax',
            [
                'enable_tax'         => 'on',
                'fallback_tax_rate'  => '7',
                'prices_include_tax' => 'no',
            ]
        );
        update_option(
            'wpuf_tax_rates',
            [
                [ 'country' => 'US', 'state' => 'country_wide', 'rate' => '5' ],
                [ 'country' => 'US', 'state' => 'CA', 'rate' => '8.25' ],
                [ 'country' => 'BD', 'state' => 'country_wide', 'rate' => '15' ],
                [ 'country' => 'AE', 'state' => 'country_wide', 'rate' => '0' ],
            ]
        );
        update_option( 'wpuf_base_country_state', [ 'country' => 'BD', 'state' => '' ] );

        $this->tax = new Tax();
    }

    public function places() {
        return [
            'state with its own rate'  => [ 'US', 'CA', 8.25 ],
            'state without one'        => [ 'US', 'NY', 5.0 ],
            'whole country'            => [ 'BD', '', 15.0 ],
            // Documented (Pro ADR 0015): a rate of exactly 0 counts as no rate.
            'country set to zero'      => [ 'AE', '', 7.0 ],
            'country without a rate'   => [ 'FR', '', 7.0 ],
            'state code of another country' => [ 'FR', 'CA', 7.0 ],
        ];
    }

    /**
     * @dataProvider places
     *
     * @param string $country Country
     * @param string $state   State
     * @param float  $rate    Percent
     */
    public function test_the_rate_of_a_place( $country, $state, $rate ) {
        $this->assertSame( $rate, (float) $this->tax->wpuf_tax_rate_country_state( $country, $state ) );
    }

    public function test_the_state_rate_wins_in_any_order_of_the_list() {
        update_option( 'wpuf_tax_rates', array_reverse( get_option( 'wpuf_tax_rates' ) ) );

        $this->assertSame( 8.25, (float) $this->tax->wpuf_tax_rate_country_state( 'US', 'CA' ) );
    }

    public function test_the_fallback_applies_without_a_rate_table() {
        delete_option( 'wpuf_tax_rates' );

        $this->assertSame( 7.0, (float) $this->tax->wpuf_tax_rate_country_state( 'US', 'CA' ) );
    }

    public function test_a_member_pays_the_rate_of_the_saved_address() {
        $user = self::factory()->user->create();
        wp_set_current_user( $user );

        update_user_meta( $user, 'wpuf_address_fields', [ 'billing_country' => 'US', 'billing_state' => 'CA' ] );
        $this->assertSame( 8.25, (float) $this->tax->wpuf_current_tax_rate() );

        update_user_meta( $user, 'wpuf_address_fields', [ 'country' => '', 'state' => '' ] );
        $this->assertSame( 15.0, (float) $this->tax->wpuf_current_tax_rate(), 'An empty address uses the base country.' );
    }

    public function test_tax_is_added_once_and_after_the_discount() {
        $user = self::factory()->user->create();
        wp_set_current_user( $user );
        update_user_meta( $user, 'wpuf_address_fields', [ 'country' => 'BD', 'state' => '' ] );

        $this->assertSame( 115.0, $this->tax->wpuf_amount_with_tax( 100 ) );

        $data = $this->tax->inject_tax_into_billing_data( [ 'subtotal' => 100, 'discounted_subtotal' => 80 ] );
        $this->assertEqualsWithDelta( 92.0, $data['billing_amount'], 0.001 );

        $payment = $this->tax->add_tax_to_payment_data( [ 'amount' => 80 ], [] );
        $this->assertEqualsWithDelta( 12.0, $payment['breakdown']['tax_total'], 0.001 );
        $this->assertEqualsWithDelta( 92.0, $payment['total'], 0.001 );
    }

    public function test_no_tax_while_it_is_off() {
        update_option( 'wpuf_payment_tax', [ 'enable_tax' => 'off', 'fallback_tax_rate' => '7' ] );

        $this->assertSame( 100.0, $this->tax->wpuf_amount_with_tax( 100 ) );
        $this->assertSame( [ 'amount' => 80 ], $this->tax->add_tax_to_payment_data( [ 'amount' => 80 ], [] ) );
    }

    public function test_the_settings_screen_stores_only_rates_from_0_to_100() {
        $rates = [];
        foreach ( [ '-5', '250', 'abc', '8.25' ] as $rate ) {
            $rates[] = [ 'country' => 'US', 'state' => 'CA', 'rate' => $rate ];
        }
        $rates[] = [ 'country' => '', 'state' => '', 'rate' => '9' ];

        $this->tax->save_tax_data( [], [], [ 'tax' => [ 'rates' => $rates ] ] );

        $this->assertSame( [ '0', '100', '0', '8.25' ], wp_list_pluck( get_option( 'wpuf_tax_rates' ), 'rate' ) );
    }
}
