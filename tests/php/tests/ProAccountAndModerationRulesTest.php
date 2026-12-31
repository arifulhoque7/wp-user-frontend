<?php
/**
 * Pro rules without another test: held accounts at sign-in, comments on a
 * member's own posts, restricting many posts at once and the mails around the
 * end of a pack. Runs with WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

use WeDevs\Wpuf\Pro\Admin\Bulk_Content_Restriction;
use WeDevs\Wpuf\Pro\Admin\New_User_Approve;
use WeDevs\Wpuf\Pro\Admin\Subscription;

class ProAccountAndModerationRulesTest extends WP_UnitTestCase {

    /** @var array */
    private $mails = [];

    public function set_up() {
        parent::set_up();

        if ( ! defined( 'WPUF_PRO_ROOT' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        add_filter(
            'pre_wp_mail',
            function ( $sent, $mail ) {
                unset( $sent );
                $this->mails[] = $mail;

                return true;
            },
            10,
            2
        );
    }

    public function tear_down() {
        $_REQUEST = [];

        parent::tear_down();
    }

    public function statuses() {
        return [
            'approved'                  => [ 'approved', '' ],
            'an account from before Pro' => [ '', '' ],
            'pending'                   => [ 'pending', 'wpuf_pending_user_error' ],
            'denied'                    => [ 'denied', 'wpuf_denied_user_error' ],
        ];
    }

    /**
     * @dataProvider statuses
     *
     * @param string $status Stored status
     * @param string $error  Error code, or '' when the member gets in
     */
    public function test_who_may_sign_in( $status, $error ) {
        $user = self::factory()->user->create_and_get( [ 'user_pass' => 'Right-Pass-1' ] );
        if ( $status ) {
            update_user_meta( $user->ID, 'wpuf_user_status', $status );
        }
        remove_all_filters( 'authenticate' );
        add_filter( 'authenticate', 'wp_authenticate_username_password', 20, 3 );
        new New_User_Approve();

        $result = wp_authenticate( $user->user_login, 'Right-Pass-1' );
        if ( $error ) {
            $this->assertSame( $error, $result->get_error_code() );
        } else {
            $this->assertInstanceOf( WP_User::class, $result );
        }

        $this->assertSame( 'incorrect_password', wp_authenticate( $user->user_login, 'wrong' )->get_error_code(), 'A wrong password never tells the status.' );
    }

    public function test_denying_a_member_ends_the_sessions_they_have() {
        new New_User_Approve();
        $user = self::factory()->user->create();
        WP_Session_Tokens::get_instance( $user )->create( time() + 600 );

        update_user_meta( $user, 'wpuf_user_status', 'approved' );
        $this->assertCount( 1, WP_Session_Tokens::get_instance( $user )->get_all() );

        update_user_meta( $user, 'wpuf_user_status', 'denied' );
        $this->assertCount( 0, WP_Session_Tokens::get_instance( $user )->get_all() );
    }

    /**
     * A request to the comments module.
     *
     * @param string $path  Path after /wpuf/v1/comments
     * @param array  $input Body
     *
     * @return WP_REST_Response
     */
    private function comments( $path, array $input ) {
        require_once WPUF_PRO_ROOT . '/modules/comments/comments.php';
        global $wp_rest_server;
        $wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        new WPUF_Comments();
        do_action( 'rest_api_init' );
        $request = new WP_REST_Request( 'POST', '/wpuf/v1/comments' . $path );
        $request->set_body_params( $input );

        return rest_do_request( $request );
    }

    public function test_an_author_moderates_comments_on_own_posts_only() {
        $author = self::factory()->user->create( [ 'role' => 'author' ] );
        $mine   = self::factory()->comment->create( [ 'comment_post_ID' => self::factory()->post->create( [ 'post_author' => $author ] ), 'comment_author' => 'Real Name' ] );
        $theirs = self::factory()->comment->create( [ 'comment_post_ID' => self::factory()->post->create() ] );

        wp_set_current_user( 0 );
        $this->assertSame( 401, $this->comments( "/{$mine}/status", [ 'status' => 'hold' ] )->get_status() );

        wp_set_current_user( $author );
        $this->assertSame( 403, $this->comments( "/{$theirs}/status", [ 'status' => 'hold' ] )->get_status() );
        $this->assertSame( 200, $this->comments( "/{$mine}/status", [ 'status' => 'hold' ] )->get_status() );
        $this->assertSame( 'unapproved', wp_get_comment_status( $mine ) );

        $done = $this->comments( '/bulk', [ 'action' => 'spam', 'ids' => [ $mine, $theirs ] ] )->get_data();
        $this->assertSame( 1, $done['done'] );
        $this->assertSame( 'spam', wp_get_comment_status( $mine ) );
        $this->assertSame( 'approved', wp_get_comment_status( $theirs ) );
    }

    public function test_an_author_cannot_delete_for_good_or_rename_the_commenter() {
        $author  = self::factory()->user->create( [ 'role' => 'author' ] );
        $comment = self::factory()->comment->create( [ 'comment_post_ID' => self::factory()->post->create( [ 'post_author' => $author ] ), 'comment_author' => 'Real Name' ] );
        wp_set_current_user( $author );

        $this->comments( "/{$comment}", [ 'content' => 'Edited <script>x</script>', 'author' => 'Fake' ] );
        $this->assertSame( 'Real Name', get_comment( $comment )->comment_author );
        $this->assertStringStartsWith( 'Edited', get_comment( $comment )->comment_content );
        $this->assertStringNotContainsString( '<script>', get_comment( $comment )->comment_content );

        $this->comments( "/{$comment}/status", [ 'status' => 'delete' ] );
        $this->assertSame( 'trash', wp_get_comment_status( $comment ) );

        wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
        $this->comments( "/{$comment}/status", [ 'status' => 'delete' ] );
        $this->assertNull( get_comment( $comment ) );
    }

    /**
     * Restrict posts with the bulk action.
     *
     * @param int[] $posts Posts
     * @param array $input Request values
     */
    private function restrict( array $posts, array $input ) {
        $_REQUEST = $input + [ 'wpuf_vc_nonce' => wp_create_nonce( 'wpuf_bulk_view_control' ) ]; // phpcs:ignore WordPress.Security.NonceVerification
        ( new Bulk_Content_Restriction() )->handle_bulk_action( '/', 'wpuf_view_control', $posts );
    }

    public function test_bulk_restriction_needs_an_editor_a_nonce_and_a_known_choice() {
        $posts = self::factory()->post->create_many( 2 );
        $input = [ 'wpuf_res_display' => 'subscription', 'wpuf_res_subscription' => [ '5' ] ];

        wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
        $this->restrict( $posts, $input );
        wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
        $this->restrict( $posts, $input + [ 'wpuf_vc_nonce' => 'bad' ] );
        $this->restrict( $posts, [ 'wpuf_res_display' => 'nobody' ] );
        $this->assertSame( '', get_post_meta( $posts[0], '_wpuf_res_display', true ) );

        $this->restrict( $posts, $input );
        foreach ( $posts as $post_id ) {
            $this->assertSame( 'subscription', get_post_meta( $post_id, '_wpuf_res_display', true ) );
        }
    }

    /**
     * A member whose one-time pack ends some days from now.
     *
     * @param int  $days      Days until the end, negative for the past
     * @param bool $cancelled Whether the member has cancelled
     *
     * @return int
     */
    private function member_with_pack( $days, $cancelled = false ) {
        global $wpdb;

        $pack = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription', 'post_title' => 'Gold' ] );
        update_post_meta( $pack, '_expiration_number', 30 );
        update_post_meta( $pack, '_expiration_period', 'day' );
        update_post_meta( $pack, '_billing_amount', 25 );
        $user = self::factory()->user->create( [ 'user_email' => "end{$days}@example.org" ] );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->insert( $wpdb->prefix . 'wpuf_transaction', [ 'user_id' => $user, 'pack_id' => $pack, 'status' => 'completed', 'cost' => 25, 'created' => gmdate( 'Y-m-d H:i:s', strtotime( ( $days - 30 ) . ' days' ) ) ] );
        update_user_meta( $user, '_wpuf_subscription_pack', $cancelled ? 'Cancel' : [ 'pack_id' => $pack, 'expire' => gmdate( 'Y-m-d', strtotime( "{$days} days" ) ), 'status' => 'completed', 'posts' => [] ] );

        return $user;
    }

    /**
     * Run the daily reminder.
     *
     * @param string $on Whether reminders are on
     */
    private function remind( $on = 'on' ) {
        update_option(
            'wpuf_mails',
            [
                'enable_subs_notification'   => $on,
                'pre_sub_notification_date'  => 7,
                'post_sub_notification_date' => 3,
                'pre_sub_exp_subject'        => 'Ends soon',
                'pre_sub_exp_body'           => 'Pack {sub_pack_name} costs {sub_pack_price}',
                'post_sub_exp_subject'       => 'Ended',
                'post_sub_exp_body'          => 'Pack {sub_pack_name}',
            ]
        );
        ( new ReflectionClass( Subscription::class ) )->newInstanceWithoutConstructor()->wpuf_send_subs_notification();
    }

    public function test_a_reminder_goes_once_and_only_near_the_end() {
        $this->member_with_pack( 5 );
        $this->member_with_pack( 20 );

        $this->remind( 'off' );
        $this->assertCount( 0, $this->mails );

        $this->remind();
        $this->remind();
        $this->assertSame( [ 'end5@example.org' ], wp_list_pluck( $this->mails, 'to' ) );
        $this->assertStringContainsString( 'Gold', $this->mails[0]['message'] );
    }

    public function test_the_reminder_shows_the_price_of_the_pack() {
        $this->member_with_pack( 5 );
        $this->remind();
        $this->assertCount( 1, $this->mails );

        $this->assertStringContainsString( 'costs 25', $this->mails[0]['message'] );
    }

    public function test_the_mail_after_the_end_does_not_stop_the_daily_job() {
        $this->member_with_pack( -5, true );

        $this->remind();
        $this->assertCount( 1, $this->mails );
    }

    public function test_a_member_whose_pack_ran_out_gets_the_mail_after_the_end() {
        $this->member_with_pack( -5 );
        $this->remind();

        $this->assertSame( [ 'Ended' ], wp_list_pluck( $this->mails, 'subject' ) );
    }
}
