<?php
/**
 * Who must pass the second sign-in step, and the authenticator app rules that
 * LoginRestTest does not cover: other login forms, the lock, a broken secret.
 *
 * @package WP_User_Frontend
 */

use PragmaRX\Google2FA\Google2FA;
use WeDevs\Wpuf\TwoFactor\Rate_Limiter;

class TwoFactorSignInRulesTest extends WP_UnitTestCase {

    /** @var WP_User */
    private $user;

    /** @var string */
    private $secret;

    public function set_up() {
        parent::set_up();

        update_option(
            'wpuf_2fa',
            [
                'enable_2fa'         => 'on',
                'active_2fa_methods' => [ 'totp' => 'totp' ],
            ]
        );

        $this->user   = self::factory()->user->create_and_get( [ 'user_pass' => 'Right-Pass-1' ] );
        $this->secret = ( new Google2FA() )->generateSecretKey( 32 );
        unset( $_POST['wpuf_login'] );
    }

    private function enroll() {
        wpuf()->two_factor->storage->set_method_secret( $this->user->ID, 'totp', $this->secret );
    }

    /**
     * A password sign-in from any form but WPUF's.
     *
     * @return WP_User|WP_Error
     */
    private function other_form() {
        return wp_authenticate( $this->user->user_login, 'Right-Pass-1' );
    }

    public function test_another_login_form_cannot_skip_the_code() {
        $this->assertInstanceOf( WP_User::class, $this->other_form(), 'Without two-factor the password is enough.' );

        $this->enroll();
        $this->assertSame( 'wpuf_2fa_login_form_required', $this->other_form()->get_error_code() );
    }

    public function test_the_step_is_asked_only_while_the_feature_and_the_method_are_on() {
        $this->enroll();
        $login = wpuf()->two_factor->login;
        $this->assertTrue( $login->user_requires_challenge( $this->user->ID ) );
        $this->assertFalse( $login->user_requires_challenge( self::factory()->user->create() ), 'A member who never set it up.' );

        update_option( 'wpuf_2fa', [ 'enable_2fa' => 'on', 'active_2fa_methods' => [] ] );
        $this->assertFalse( $login->user_requires_challenge( $this->user->ID ) );

        update_option( 'wpuf_2fa', [ 'enable_2fa' => 'off', 'active_2fa_methods' => [ 'totp' => 'totp' ] ] );
        $this->assertFalse( $login->user_requires_challenge( $this->user->ID ) );
        $this->assertInstanceOf( WP_User::class, $this->other_form() );
    }

    public function test_a_code_works_once_and_five_misses_lock() {
        $this->enroll();
        $method = wpuf()->two_factor->registry->get( 'totp' );
        $code   = ( new Google2FA() )->getCurrentOtp( $this->secret );

        $this->assertTrue( $method->verify( $this->user->ID, $code ) );
        $this->assertSame( 'wpuf_2fa_replay', $method->verify( $this->user->ID, $code )->get_error_code() );

        for ( $i = 1; $i < Rate_Limiter::MAX_FAILURES; $i++ ) {
            $this->assertWPError( $method->verify( $this->user->ID, 'abc' ) );
        }

        $this->assertSame( 'wpuf_2fa_locked_out', $method->verify( $this->user->ID, $code )->get_error_code() );
    }

    public function test_setup_needs_a_right_code() {
        $method = wpuf()->two_factor->registry->get( 'totp' );
        $setup  = $method->start_enrollment( $this->user->ID, [] );

        $this->assertStringStartsWith( 'otpauth://totp/', $setup['otpauth_uri'] );
        $this->assertStringContainsString( '<svg', $setup['qr_svg'] );
        $this->assertWPError( $method->confirm_enrollment( $this->user->ID, [ 'code' => '12345' ] ) );
        $this->assertFalse( $method->is_enrolled( $this->user->ID ) );

        $this->assertTrue( $method->confirm_enrollment( $this->user->ID, [ 'code' => ( new Google2FA() )->getCurrentOtp( $setup['secret'] ) ] ) );
        $this->assertTrue( $method->is_enrolled( $this->user->ID ) );
    }

    public function test_a_secret_that_cannot_be_read_never_lets_anyone_in() {
        update_user_meta( $this->user->ID, '_wpuf_2fa_method_totp_secret', 'from another AUTH_KEY' );

        $this->assertTrue( wpuf()->two_factor->login->user_requires_challenge( $this->user->ID ) );
        $this->assertSame( 'wpuf_2fa_secret_unreadable', wpuf()->two_factor->registry->get( 'totp' )->verify( $this->user->ID, '123456' )->get_error_code() );
    }
}
