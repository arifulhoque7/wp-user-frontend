<?php
/**
 * Who can read restricted content (testing plan annex C.1): post restriction,
 * view control, reading terms and the two restriction shortcodes, for each kind
 * of reader. Every refusal is paired with a reader who must still get through.
 * Runs with WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

use WeDevs\Wpuf\Pro\Frontend\Content_Restriction;
use WeDevs\Wpuf\Pro\Platform\Content\RestrictionStore;
use WeDevs\Wpuf\Pro\Post_View_Control\Frontend as View_Control;

class ProRestrictionMatrixTest extends WP_UnitTestCase {

    const SECRET = 'members only text';

    /** @var int */
    private $pack;

    /** @var int */
    private $other_pack;

    public function set_up() {
        parent::set_up();

        if ( ! class_exists( 'WP_User_Frontend_Pro' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        $this->pack       = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription' ] );
        $this->other_pack = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription' ] );
    }

    /**
     * Sign in as one kind of reader.
     *
     * @param string $who Reader
     */
    private function sign_in( $who ) {
        $roles = [ 'editor' => 'editor', 'admin' => 'administrator' ];

        if ( 'visitor' === $who ) {
            wp_set_current_user( 0 );

            return;
        }

        $user_id = self::factory()->user->create( [ 'role' => $roles[ $who ] ?? 'subscriber' ] );
        $packs   = [
            'pack'      => [ $this->pack, gmdate( 'Y-m-d', strtotime( '+10 days' ) ) ],
            'unlimited' => [ $this->pack, 'unlimited' ],
            'last day'  => [ $this->pack, gmdate( 'Y-m-d' ) ],
            'expired'   => [ $this->pack, gmdate( 'Y-m-d', strtotime( '-2 days' ) ) ],
            'wrong'     => [ $this->other_pack, 'unlimited' ],
        ];

        if ( isset( $packs[ $who ] ) ) {
            update_user_meta(
                $user_id,
                '_wpuf_subscription_pack',
                [
                    'pack_id' => $packs[ $who ][0],
                    'expire'  => $packs[ $who ][1],
                    'status'  => 'completed',
                    'posts'   => [],
                ]
            );
        } elseif ( 'cancelled' === $who ) {
            update_user_meta( $user_id, '_wpuf_subscription_pack', 'Cancel' );
        }

        wp_set_current_user( $user_id );
    }

    /**
     * Every reader against the ones who may read.
     *
     * @param string[] $allowed Readers who must see the text
     * @param callable $read    Returns what the reader gets
     * @param string[] $skip    Readers left out
     */
    private function assert_readers( array $allowed, callable $read, array $skip = [] ) {
        foreach ( array_diff( [ 'visitor', 'member', 'pack', 'unlimited', 'last day', 'expired', 'wrong', 'cancelled', 'editor', 'admin' ], $skip ) as $who ) {
            $this->sign_in( $who );

            $this->assertSame( in_array( $who, $allowed, true ), false !== strpos( $read(), self::SECRET ), $who );
        }
    }

    /**
     * The restricted post's content for the current reader.
     *
     * @param string $display Audience
     * @param array  $packs   Pack ids
     * @param array  $roles   Roles
     *
     * @return callable
     */
    private function restricted_post( $display, array $packs = [], array $roles = [] ) {
        $post_id = self::factory()->post->create();

        ( new RestrictionStore() )->write( $post_id, $display, $packs, $roles );
        $GLOBALS['post'] = get_post( $post_id );

        return function () {
            return $this->without_hooks( Content_Restriction::class )->the_content( self::SECRET );
        };
    }

    /**
     * An instance whose constructor (and its filters) did not run.
     *
     * @param string $class Class name
     *
     * @return object
     */
    private function without_hooks( $class ) {
        return ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
    }

    public function test_post_for_everyone() {
        $this->assert_readers(
            [ 'visitor', 'member', 'pack', 'unlimited', 'last day', 'expired', 'wrong', 'cancelled', 'editor', 'admin' ],
            $this->restricted_post( 'all' )
        );
    }

    public function test_post_for_logged_in_users_of_any_role() {
        $this->assert_readers(
            [ 'member', 'pack', 'unlimited', 'last day', 'expired', 'wrong', 'cancelled', 'editor', 'admin' ],
            $this->restricted_post( 'loggedin' )
        );
    }

    public function test_post_for_one_role() {
        $this->assert_readers( [ 'editor', 'admin' ], $this->restricted_post( 'loggedin', [], [ 'editor' ] ) );
    }

    public function test_post_for_one_pack() {
        $this->assert_readers( [ 'pack', 'unlimited', 'last day', 'admin' ], $this->restricted_post( 'subscription', [ $this->pack ] ) );
    }

    /**
     * With no pack ticked any active pack opens it (Pro ADR 0018); 4.x let every member in.
     */
    public function test_post_for_subscribers_with_no_pack_ticked_needs_any_active_pack() {
        $this->assert_readers(
            [ 'pack', 'unlimited', 'last day', 'wrong', 'admin' ],
            $this->restricted_post( 'subscription' )
        );
    }

    public function test_the_author_is_not_exempt_from_the_restriction() {
        $read = $this->restricted_post( 'subscription', [ $this->pack ] );

        $this->sign_in( 'member' );
        wp_update_post( [ 'ID' => $GLOBALS['post']->ID, 'post_author' => get_current_user_id() ] );
        $GLOBALS['post'] = get_post( $GLOBALS['post']->ID );

        $this->assertStringNotContainsString( self::SECRET, $read() );
    }

    /**
     * View control settings of the form that made the post, and who may read.
     *
     * @return array
     */
    public function view_control() {
        return [
            'off'           => [ [], [ 'visitor', 'member', 'pack', 'unlimited', 'last day', 'expired', 'wrong', 'cancelled', 'editor', 'admin' ] ],
            'role'          => [ [ 'role' ], [ 'editor', 'admin' ] ],
            'pack'          => [ [ 'pack' ], [ 'pack', 'unlimited', 'last day', 'admin' ] ],
            'role and pack' => [ [ 'role', 'pack' ], [ 'admin' ] ],
            'empty lists'   => [ [ 'empty' ], [ 'admin' ] ],
        ];
    }

    /**
     * @dataProvider view_control
     *
     * @param array    $on      Checks switched on
     * @param string[] $allowed Readers who must see the text
     */
    public function test_view_control( array $on, array $allowed ) {
        $settings = [];

        if ( array_intersect( [ 'role', 'empty' ], $on ) ) {
            $settings['view_control_role_enabled'] = 'on';
            $settings['view_control_roles']        = in_array( 'empty', $on, true ) ? [] : [ 'editor' ];
        }

        if ( in_array( 'pack', $on, true ) ) {
            $settings['view_control_subscription_enabled'] = 'on';
            $settings['view_control_subscriptions']        = [ $this->pack ];
        }

        $this->assert_readers(
            $allowed,
            $this->controlled_post( $settings ),
            in_array( 'pack', $on, true ) ? [ 'cancelled' ] : [] // Has its own test below.
        );
    }

    /**
     * The content of a post whose form has these view control settings.
     *
     * @param array $settings Form settings
     *
     * @return callable
     */
    private function controlled_post( array $settings ) {
        $form_id = self::factory()->post->create( [ 'post_type' => 'wpuf_forms' ] );
        $post_id = self::factory()->post->create();
        update_post_meta( $form_id, 'wpuf_form_settings', $settings );
        update_post_meta( $post_id, '_wpuf_form_id', $form_id );
        $GLOBALS['post'] = get_post( $post_id );

        return function () {
            return $this->without_hooks( View_Control::class )->filter_post_content( self::SECRET );
        };
    }

    /**
     * A cancelled pack is stored as the text "Cancel", which the check loops over
     * as if it were a list. The member is refused, with a PHP warning (also in 4.x).
     */
    public function test_view_control_refuses_a_cancelled_pack() {
        $read     = $this->controlled_post( [ 'view_control_subscription_enabled' => 'on', 'view_control_subscriptions' => [ $this->pack ] ] );
        $warnings = [];

        $this->sign_in( 'cancelled' );

        set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
            function ( $errno, $message ) use ( &$warnings ) {
                $warnings[] = $message;

                return true;
            }
        );

        try {
            $out = $read();
        } finally {
            restore_error_handler();
        }

        $this->assertStringNotContainsString( self::SECRET, $out );

        if ( $warnings ) {
            $this->markTestIncomplete( 'Known plugin bug, Post_View_Control\\Frontend::user_has_subscription_pack(): ' . $warnings[0] );
        }
    }

    /**
     * Restriction shortcodes and who may read. `%d` is the pack id.
     *
     * @return array
     */
    public function shortcodes() {
        $everyone = [ 'visitor', 'member', 'pack', 'unlimited', 'last day', 'expired', 'wrong', 'cancelled', 'editor', 'admin' ];
        $valid    = [ 'pack', 'unlimited', 'last day', 'admin' ];

        return [
            'partial, nothing set'        => [ 'shortcode_handler', [], $everyone ],
            'partial, role'               => [ 'shortcode_handler', [ 'roles' => 'editor' ], [ 'editor', 'admin' ] ],
            'partial, roles with a space' => [ 'shortcode_handler', [ 'roles' => 'author, editor' ], [ 'editor', 'admin' ] ],
            'partial, misspelled role'    => [ 'shortcode_handler', [ 'roles' => 'editr' ], [ 'admin' ] ],
            'partial, pack'               => [ 'shortcode_handler', [ 'subscriptions' => '%d' ], $valid ],
            'partial, role or pack'       => [ 'shortcode_handler', [ 'roles' => 'editor', 'subscriptions' => '%d' ], array_merge( $valid, [ 'editor' ] ) ],
            'restrict, logged in'         => [ 'shortcode_filter', [ 'type' => 'loggedin' ], array_values( array_diff( $everyone, [ 'visitor' ] ) ) ],
            'restrict, role'              => [ 'shortcode_filter', [ 'type' => 'role', 'role' => 'editor' ], [ 'editor' ] ],
            'restrict, pack'              => [ 'shortcode_filter', [ 'type' => 'subscription', 'pack_ids' => '%d' ], $valid ],
            'restrict, any pack'          => [ 'shortcode_filter', [ 'type' => 'subscription' ], array_merge( $valid, [ 'wrong' ] ) ],
        ];
    }

    /**
     * @dataProvider shortcodes
     *
     * @param string   $method  Shortcode callback
     * @param array    $atts    Attributes
     * @param string[] $allowed Readers who must see the text
     */
    public function test_shortcodes( $method, array $atts, array $allowed ) {
        $atts = array_map(
            function ( $value ) {
                return str_replace( '%d', (string) $this->pack, $value );
            },
            $atts
        );

        $this->assert_readers(
            $allowed,
            function () use ( $method, $atts ) {
                return $this->without_hooks( Content_Restriction::class )->$method( $atts, self::SECRET );
            }
        );
    }
}
