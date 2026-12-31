<?php
/**
 * Two-factor codes by e-mail: setup, sign-in, wrong, reused and expired codes,
 * the lock after five misses and the limit on new codes.
 * Runs with WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

use WeDevs\Wpuf\Pro\TwoFactor\Email_OTP_Method;
use WeDevs\Wpuf\TwoFactor\Rate_Limiter;

class ProEmailTwoFactorTest extends WP_UnitTestCase {

    /** @var Email_OTP_Method */
    private $method;

    /** @var int */
    private $user;

    /** @var array */
    private $mails = [];

    /** @var bool */
    private $mail_works = true;

    public function set_up() {
        parent::set_up();

        if ( ! class_exists( 'WP_User_Frontend_Pro' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        $this->method = new Email_OTP_Method( wpuf()->two_factor->storage, wpuf()->two_factor->rate_limiter );
        $this->user   = self::factory()->user->create( [ 'user_email' => 'member@example.org' ] );

        add_filter(
            'pre_wp_mail',
            function ( $sent, $mail ) {
                unset( $sent );
                $this->mails[] = $mail;

                return $this->mail_works;
            },
            10,
            2
        );
    }

    /**
     * The code in the last mail.
     *
     * @return string
     */
    private function mailed_code() {
        $mail = end( $this->mails );
        $this->assertSame( 'member@example.org', $mail['to'] );
        $this->assertSame( 1, preg_match( '/\b(\d{6})\b/', $mail['message'], $found ) );

        return $found[1];
    }

    /**
     * A code that is not the mailed one.
     *
     * @return string
     */
    private function wrong_code() {
        return '000000' === $this->mailed_code() ? '111111' : '000000';
    }

    private function enroll() {
        $this->assertIsArray( $this->method->start_enrollment( $this->user, [] ) );
        $this->assertTrue( $this->method->confirm_enrollment( $this->user, [ 'code' => $this->mailed_code() ] ) );
    }

    public function test_setup_needs_the_mailed_code() {
        $started = $this->method->start_enrollment( $this->user, [] );

        $this->assertStringNotContainsString( 'member@', $started['masked_destination'], 'The address is masked.' );
        $this->assertFalse( $this->method->is_enrolled( $this->user ), 'Asking for a code does not switch it on.' );

        $refused = $this->method->confirm_enrollment( $this->user, [ 'code' => $this->wrong_code() ] );
        $this->assertSame( 'wpuf_2fa_invalid_code', $refused->get_error_code() );
        $this->assertFalse( $this->method->is_enrolled( $this->user ) );

        $this->assertTrue( $this->method->confirm_enrollment( $this->user, [ 'code' => $this->mailed_code() ] ) );
        $this->assertTrue( $this->method->is_enrolled( $this->user ) );
    }

    public function test_confirming_without_starting_is_refused() {
        $this->assertSame( 'wpuf_2fa_pending_expired', $this->method->confirm_enrollment( $this->user, [ 'code' => '123456' ] )->get_error_code() );
    }

    public function test_a_sign_in_code_works_once() {
        $this->enroll();
        $this->assertTrue( $this->method->issue_challenge( $this->user ) );
        $code = $this->mailed_code();

        $this->assertTrue( $this->method->verify( $this->user, $code ) );
        $this->assertWPError( $this->method->verify( $this->user, $code ), 'The same code again.' );
    }

    public function test_only_the_newest_code_works() {
        $this->enroll();
        $this->method->issue_challenge( $this->user );
        $old = $this->mailed_code();
        $this->method->issue_challenge( $this->user );
        $new = $this->mailed_code();

        if ( $old !== $new ) {
            $this->assertWPError( $this->method->verify( $this->user, $old ) );
        }

        $this->assertTrue( $this->method->verify( $this->user, $new ) );
    }

    public function test_an_expired_code_is_refused() {
        $this->enroll();
        $this->method->issue_challenge( $this->user );
        $code = $this->mailed_code();
        $key  = '_transient_timeout_wpuf_2fa_issued_' . Email_OTP_Method::ID . '_' . $this->user;

        $this->assertGreaterThan( time(), (int) get_option( $key ), 'The code has an end.' );
        update_option( $key, time() - 1 );

        $this->assertWPError( $this->method->verify( $this->user, $code ) );
    }

    public function test_another_members_code_is_refused() {
        $this->enroll();
        $this->method->issue_challenge( $this->user );

        $other = self::factory()->user->create();
        $this->assertWPError( $this->method->verify( $other, $this->mailed_code() ) );
    }

    public function test_five_misses_lock_even_the_right_code_until_the_window_ends() {
        $this->enroll();
        $this->method->issue_challenge( $this->user );
        $code  = $this->mailed_code();
        $wrong = $this->wrong_code();

        for ( $i = 1; $i <= Rate_Limiter::MAX_FAILURES; $i++ ) {
            $this->assertSame( 'wpuf_2fa_invalid_code', $this->method->verify( $this->user, $wrong )->get_error_code(), "Miss {$i}" );
        }

        $this->assertSame( 'wpuf_2fa_locked_out', $this->method->verify( $this->user, $code )->get_error_code() );

        update_user_meta( $this->user, Rate_Limiter::META_LOCKED, time() - 1 );
        $this->assertTrue( $this->method->verify( $this->user, $code ), 'The lock ends by itself.' );
    }

    public function test_four_misses_do_not_lock() {
        $this->enroll();
        $this->method->issue_challenge( $this->user );
        $code = $this->mailed_code();

        for ( $i = 1; $i < Rate_Limiter::MAX_FAILURES; $i++ ) {
            $this->method->verify( $this->user, $this->wrong_code() );
        }

        $this->assertTrue( $this->method->verify( $this->user, $code ) );
        $this->assertSame( '', get_user_meta( $this->user, Rate_Limiter::META_FAILURES, true ), 'A right code clears the count.' );
    }

    public function test_new_setup_codes_stop_at_the_limit_and_return_after_the_window() {
        for ( $i = 1; $i <= Email_OTP_Method::DEFAULT_RESEND_LIMIT; $i++ ) {
            $this->assertIsArray( $this->method->start_enrollment( $this->user, [] ), "Code {$i}" );
        }

        $this->assertSame( 'wpuf_2fa_email_resend_exceeded', $this->method->start_enrollment( $this->user, [] )->get_error_code() );
        $this->assertCount( Email_OTP_Method::DEFAULT_RESEND_LIMIT, $this->mails, 'The refused request sends nothing.' );

        $state                 = wpuf()->two_factor->storage->get_method_state( $this->user, Email_OTP_Method::ID );
        $state['last_send_at'] = time() - Email_OTP_Method::RESEND_WINDOW;
        wpuf()->two_factor->storage->set_method_state( $this->user, Email_OTP_Method::ID, $state );
        $this->assertIsArray( $this->method->start_enrollment( $this->user, [] ) );
    }

    public function test_a_mail_that_fails_leaves_no_usable_code() {
        $this->enroll();
        $this->mail_works = false;

        $this->assertSame( 'wpuf_2fa_email_send_failed', $this->method->issue_challenge( $this->user )->get_error_code() );
        $this->assertWPError( $this->method->verify( $this->user, $this->mailed_code() ) );
    }

    public function test_reset_switches_it_off() {
        $this->enroll();
        $this->method->reset( $this->user );

        $this->assertFalse( $this->method->is_enrolled( $this->user ) );
    }
}
