<?php
/**
 * Pro modules that send something out after a registration or a post: what
 * leaves the site, to whom, and when nothing may leave. No real service is
 * called. Runs with WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

class ProModuleDeliveryTest extends WP_UnitTestCase {

    /** @var array Requests caught, as [ url, args ] */
    private $requests = [];

    /** @var array Contacts given to a stand-in e-mail list service */
    public static $contacts = [];

    /** @var int */
    private $user;

    public function set_up() {
        parent::set_up();

        if ( ! defined( 'WPUF_PRO_ROOT' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        self::$contacts = [];
        $this->user     = self::factory()->user->create( [ 'user_email' => 'new@example.org' ] );

        add_filter(
            'pre_http_request',
            function ( $answer, $args, $url ) {
                unset( $answer );
                $this->requests[] = [ $url, $args ];

                return [
                    'headers'  => [],
                    'cookies'  => [],
                    'filename' => '',
                    'response' => [ 'code' => 200, 'message' => 'OK' ],
                    'body'     => '{"messages":[{"id":"1","status":"0"}]}',
                ];
            },
            10,
            3
        );
    }

    public function tear_down() {
        $_POST = [];

        parent::tear_down();
    }

    /**
     * Load a module's main file.
     *
     * @param string $file File under modules/
     */
    private function load( $file ) {
        require_once WPUF_PRO_ROOT . '/modules/' . $file;
    }

    /**
     * A registration or post form with settings.
     *
     * @param array  $settings Settings
     * @param string $type     Post type
     *
     * @return int
     */
    private function form( array $settings, $type = 'wpuf_profile' ) {
        $id = self::factory()->post->create( [ 'post_type' => $type ] );
        update_post_meta( $id, 'wpuf_form_settings', $settings );

        return $id;
    }

    public function test_zapier_gets_the_answers_but_never_a_password_or_a_token() {
        $this->load( 'zapier/zapier.php' );
        $_POST    = [
            'action'               => 'wpuf_submit_register',
            '_wpnonce'             => 'n',
            'user_email'           => 'new@example.org',
            'city'                 => 'ঢাকা',
            'pass1'                => 'Secret-1',
            'pass2'                => 'Secret-1',
            'user_password'        => 'Secret-1',
            'my_nonce'             => 'n',
            'g-recaptcha-response' => 'token',
        ];
        $settings = [
            'enable_zapier'  => 'yes',
            'zapier_webhook' => 'https://example.org/hook',
        ];

        remove_all_actions( 'wpuf_after_register' );
        new WPUF_Zapier();
        do_action( 'wpuf_after_register', $this->user, 1, $settings );

        $this->assertCount( 1, $this->requests );
        $this->assertSame( 'https://example.org/hook', $this->requests[0][0] );
        $this->assertSame(
            [
                'user_email' => 'new@example.org',
                'city'       => 'ঢাকা',
            ],
            json_decode( $this->requests[0][1]['body'], true )
        );
    }

    public function closed_zaps() {
        return [
            'switched off'  => [ [ 'enable_zapier' => 'no', 'zapier_webhook' => 'https://example.org/hook' ] ],
            'never set'     => [ [ 'zapier_webhook' => 'https://example.org/hook' ] ],
            'no address'    => [ [ 'enable_zapier' => 'yes' ] ],
            'not https'     => [ [ 'enable_zapier' => 'yes', 'zapier_webhook' => 'http://example.org/hook' ] ],
            'private host'  => [ [ 'enable_zapier' => 'yes', 'zapier_webhook' => 'https://192.168.1.10/hook' ] ],
        ];
    }

    /**
     * @dataProvider closed_zaps
     *
     * @param array $settings Form settings
     */
    public function test_zapier_sends_nothing( $settings ) {
        $this->load( 'zapier/zapier.php' );
        remove_all_actions( 'wpuf_after_register' );
        new WPUF_Zapier();
        $_POST = [ 'action' => 'wpuf_submit_register', 'user_email' => 'new@example.org' ];

        do_action( 'wpuf_after_register', $this->user, 1, $settings );

        $this->assertCount( 0, $this->requests );
    }

    public function sms_gateways() {
        return [
            'SMS Global' => [ 'smsglobal', 'api.smsglobal.com' ],
            'Clickatell' => [ 'clickatell', 'platform.clickatell.com' ],
            'Nexmo'      => [ 'nexmo', 'rest.nexmo.com' ],
        ];
    }

    /**
     * SMS module with keys for every gateway.
     *
     * @return WPUF_Admin_sms
     */
    private function sms() {
        $this->load( 'sms-notification/wpuf-sms.php' );
        update_option(
            'wpuf_sms',
            [
                'smsglobal_api_key'    => 'k',
                'smsglobal_api_secret' => 's',
                'clickatell_api_key'   => 'k',
                'nexmo_api_key'        => 'k',
                'nexmo_api_Secret'     => 's',
            ]
        );
        foreach ( [ 'smsglobal', 'clickatell', 'nexmo', 'twilio' ] as $gateway ) {
            remove_all_actions( 'wpuf_sms_via_' . $gateway );
        }
        new wpuf_SMS_Gateways();

        return new WPUF_Admin_sms();
    }

    /**
     * Form settings with SMS.
     *
     * @param array $extra Other settings
     *
     * @return array
     */
    private function sms_settings( array $extra = [] ) {
        return $extra + [
            'sms_enable' => 'on',
            'mob_number' => '+8801700000000',
            'sms_body'   => 'New post & member',
            'gateway'    => 'nexmo',
        ];
    }

    /**
     * @dataProvider sms_gateways
     *
     * @param string $gateway Gateway
     * @param string $host    Its host
     */
    public function test_an_sms_goes_to_the_chosen_gateway_once( $gateway, $host ) {
        $settings = $this->sms_settings( [ 'gateway' => $gateway ] );
        $sms      = $this->sms();

        $sms->send_sms_after_registration( $this->user, $this->form( $settings ), $settings );

        $this->assertCount( 1, $this->requests );
        $this->assertSame( $host, wp_parse_url( $this->requests[0][0], PHP_URL_HOST ) );
        $sent = $this->requests[0][0] . wp_json_encode( $this->requests[0][1]['body'] ?? '' );
        $this->assertStringContainsString( '8801700000000', $sent );
    }

    public function test_no_sms_when_it_is_off_or_has_no_number() {
        $sms = $this->sms();

        foreach ( [ [ 'sms_enable' => 'off' ], [ 'sms_enable' => '' ], [ 'mob_number' => '' ] ] as $extra ) {
            $settings = $this->sms_settings( $extra );
            $sms->send_sms_after_registration( $this->user, $this->form( $settings ), $settings );
        }

        $this->assertCount( 0, $this->requests );
    }

    public function test_a_post_sends_an_sms_only_when_it_is_live_and_new() {
        $sms      = $this->sms();
        $settings = $this->sms_settings();
        $form     = $this->form( $settings, 'wpuf_forms' );

        $sms->send_sms_after_post( self::factory()->post->create( [ 'post_status' => 'pending' ] ), $form, $settings, [] );
        $this->assertCount( 0, $this->requests, 'A post waiting for review.' );

        $live = self::factory()->post->create();
        $sms->send_sms_after_post( $live, $form, $settings, [] );
        $this->assertCount( 1, $this->requests );

        $sms->mark_post_updated( $live );
        $sms->send_sms_after_post( $live, $form, $settings, [] );
        $this->assertCount( 1, $this->requests, 'An edit.' );
    }

    public function test_kit_and_getresponse_add_the_member_only_when_switched_on() {
        if ( ! class_exists( 'ConvertKit' ) ) {
            $kit = new class() {
                public function __construct( $key = '' ) {
                    unset( $key );
                }

                public function subscribeToAForm( $form, $email ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- the service's own name.
                    ProModuleDeliveryTest::$contacts[] = [ 'kit', $form, $email ];
                }
            };
            class_alias( get_class( $kit ), 'ConvertKit' );
        }
        if ( ! class_exists( 'GetResponse' ) ) {
            $getresponse = new class() {
                public function __construct( $key = '' ) {
                    unset( $key );
                }

                public function addContact( $contact ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- the service's own name.
                    ProModuleDeliveryTest::$contacts[] = [ 'getresponse', $contact->campaign['campaignId'], $contact->email ];
                }
            };
            class_alias( get_class( $getresponse ), 'GetResponse' );
        }

        $this->load( 'convertkit/convertkit.php' );
        // The classic copy has the same class and may be loaded by another test.
        if ( ! class_exists( 'WPUF_GetResponse' ) ) {
            $this->load( 'getresponse/getresponse.php' );
        }
        update_option( 'wpuf_convertkit_api_key', 'k' );
        update_option( 'wpuf_getresponse_api_key', 'k' );
        $kit         = new WPUF_ConvertKit();
        $getresponse = new WPUF_GetResponse();

        foreach ( [ 'no', null ] as $off ) {
            $kit->subscribe_user( $this->user, 1, [ 'enable_convertkit' => $off, 'convertkit_list' => '7' ] );
            $getresponse->subscribe_user( $this->user, 1, [ 'enable_getresponse' => $off, 'getresponse_list' => 'L' ] );
        }
        $kit->subscribe_user( $this->user, 1, [ 'enable_convertkit' => 'yes', 'convertkit_list' => '' ] );
        $getresponse->subscribe_user( $this->user, 1, [ 'enable_getresponse' => 'yes' ] );
        $this->assertSame( [], self::$contacts );

        $kit->subscribe_user( $this->user, 1, [ 'enable_convertkit' => 'yes', 'convertkit_list' => '7' ] );
        $getresponse->subscribe_user( $this->user, 1, [ 'enable_getresponse' => 'yes', 'getresponse_list' => 'L' ] );
        $this->assertSame( [ [ 'kit', '7', 'new@example.org' ], [ 'getresponse', 'L', 'new@example.org' ] ], self::$contacts );
    }
}
