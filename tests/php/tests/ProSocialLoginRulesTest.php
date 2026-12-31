<?php
/**
 * Social login: who gets an account or a session from a provider's profile.
 * The provider's answer is made up; no provider is called.
 * Runs with WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

class ProSocialLoginRulesTest extends WP_UnitTestCase {

    /** @var WPUF_Social_Login */
    private $social;

    public function set_up() {
        parent::set_up();

        if ( ! defined( 'WPUF_PRO_ROOT' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        require_once WPUF_PRO_ROOT . '/modules/social-login/wpuf-social-login.php';

        $this->social = WPUF_Social_Login::init();
        $this->set( 'provider', 'Google' );
        $this->set( 'form_id', 0 );
        $this->set( 'account_page_url', home_url( '/account/' ) );
        update_option( 'users_can_register', 1 );
        wp_set_current_user( 0 );

        add_filter( 'send_auth_cookies', '__return_false' );
        add_filter( 'pre_wp_mail', '__return_true' );
        // Stop where the plugin would redirect and exit.
        add_filter(
            'wp_redirect',
            function () {
                throw new RuntimeException( 'redirected' );
            }
        );
    }

    /**
     * Set a private property.
     *
     * @param string $name  Property
     * @param mixed  $value Value
     */
    private function set( $name, $value ) {
        $property = new ReflectionProperty( WPUF_Social_Login::class, $name );
        $property->setAccessible( true );
        $property->setValue( $this->social, $value );
    }

    /**
     * Call a private method; the message of a refusal, or 'in' after a sign-in.
     *
     * @param string $method Method
     * @param mixed  $value  Argument
     *
     * @return string
     */
    private function call( $method, $value ) {
        $private = new ReflectionMethod( WPUF_Social_Login::class, $method );
        $private->setAccessible( true );

        try {
            $private->invoke( $this->social, $value );
        } catch ( WPDieException $refused ) {
            return $refused->getMessage();
        } catch ( RuntimeException $redirect ) {
            unset( $redirect );
        }

        return 'in';
    }

    /**
     * A profile from the provider.
     *
     * @param array $extra Other values
     *
     * @return object
     */
    private function profile( array $extra = [] ) {
        return (object) ( $extra + [
            'identifier'    => '1001',
            'email'         => 'social@example.org',
            'emailVerified' => 'social@example.org',
            'firstName'     => 'So',
            'lastName'      => 'Cial',
            'displayName'   => 'So Cial',
            'photoURL'      => '',
        ] );
    }

    /**
     * Register through a form with settings.
     *
     * @param array $settings Form settings
     */
    private function use_form( array $settings ) {
        $form = self::factory()->post->create( [ 'post_type' => 'wpuf_profile' ] );
        update_post_meta( $form, 'wpuf_form_settings', $settings );
        $this->set( 'form_id', $form );
    }

    public function test_a_new_person_gets_an_account_bound_to_the_provider_and_is_signed_in() {
        $this->assertSame( 'in', $this->call( 'register_new_user', $this->profile() ) );

        $user = get_user_by( 'email', 'social@example.org' );
        $this->assertSame( [ 'subscriber' ], $user->roles );
        $this->assertSame( '1001', get_user_meta( $user->ID, 'wpuf_social_google_id', true ) );
        $this->assertSame( $user->ID, get_current_user_id() );
    }

    public function test_closed_registration_makes_no_account() {
        update_option( 'users_can_register', 0 );

        $this->assertStringContainsString( 'Registration is closed', $this->call( 'register_new_user', $this->profile() ) );
        $this->assertFalse( get_user_by( 'email', 'social@example.org' ) );
    }

    public function roles() {
        return [
            'a safe role is given'        => [ 'author', 'author' ],
            'administrator is never given' => [ 'administrator', 'subscriber' ],
            'an unknown role'             => [ 'no_such_role', 'subscriber' ],
        ];
    }

    /**
     * @dataProvider roles
     *
     * @param string $asked Role in the form
     * @param string $given Role of the account
     */
    public function test_the_role_of_the_form( $asked, $given ) {
        $this->use_form( [ 'role' => $asked ] );
        $this->call( 'register_new_user', $this->profile() );

        $this->assertSame( [ $given ], get_user_by( 'email', 'social@example.org' )->roles );
    }

    public function test_admin_approval_holds_the_account() {
        $this->use_form( [ 'role' => 'subscriber', 'wpuf_user_status' => 'pending' ] );

        $this->assertStringContainsString( 'wait for admin approval', $this->call( 'register_new_user', $this->profile() ) );
        $this->assertSame( 0, get_current_user_id() );
        $this->assertSame( 'pending', get_user_meta( get_user_by( 'email', 'social@example.org' )->ID, 'wpuf_user_status', true ) );
    }

    public function test_a_form_with_e_mail_verification_takes_only_a_verified_address() {
        $this->use_form( [ 'user_notification' => 'on', 'notification_type' => 'email_verification' ] );

        foreach ( [ [ 'emailVerified' => '' ], [ 'emailVerified' => 'false' ], [ 'email' => 'twitter_5@twitter-login.local' ] ] as $extra ) {
            $this->assertStringContainsString( 'needs a verified e-mail', $this->call( 'register_new_user', $this->profile( $extra ) ) );
        }

        $this->assertSame( 'in', $this->call( 'register_new_user', $this->profile() ) );
    }

    public function test_held_denied_and_unconfirmed_accounts_get_no_session() {
        $user = self::factory()->user->create_and_get();

        foreach ( [ 'pending', 'denied' ] as $status ) {
            update_user_meta( $user->ID, 'wpuf_user_status', $status );
            $this->assertNotSame( 'in', $this->call( 'login_user', $user ), $status );
            $this->assertSame( 0, get_current_user_id() );
        }

        update_user_meta( $user->ID, 'wpuf_user_status', 'approved' );
        update_user_meta( $user->ID, '_wpuf_user_active', 0 );
        $this->assertStringContainsString( 'not active', $this->call( 'login_user', $user ) );

        update_user_meta( $user->ID, '_wpuf_user_active', 1 );
        $this->assertSame( 'in', $this->call( 'login_user', $user ) );
        $this->assertSame( $user->ID, get_current_user_id() );
    }

    public function test_two_factor_cannot_be_skipped_with_a_social_profile() {
        $user = self::factory()->user->create_and_get();
        update_option( 'wpuf_2fa', [ 'enable_2fa' => 'on', 'active_2fa_methods' => [ 'totp' => 'totp' ] ] );
        wpuf()->two_factor->storage->set_method_secret( $user->ID, 'totp', 'ABCDEFGHIJKLMNOP' );

        $this->assertStringContainsString( 'two-factor', $this->call( 'login_user', $user ) );
        $this->assertSame( 0, get_current_user_id() );
    }
}
