<?php
/**
 * Who can edit a post on the frontend (testing plan annex C.2, ADR 0019 and
 * 0047). Each refusal is paired with an editor who must still get through.
 *
 * @package WP_User_Frontend
 */

class FrontendEditPermissionTest extends WP_UnitTestCase {

    /** @var int */
    private $author;

    public function set_up() {
        parent::set_up();

        delete_option( 'wpuf_dashboard' );
        $this->author = self::factory()->user->create( [ 'role' => 'subscriber' ] );
    }

    private function post( array $args = [] ) {
        return self::factory()->post->create( array_merge( [ 'post_author' => $this->author ], $args ) );
    }

    /**
     * The answer for one user: true, or the refusal's code.
     *
     * @param int $user_id User id
     * @param int $post_id Post id
     *
     * @return true|string
     */
    private function answer( $user_id, $post_id ) {
        wp_set_current_user( $user_id );
        $answer = wpuf_user_can_edit_post( $post_id );

        return is_wp_error( $answer ) ? $answer->get_error_code() : $answer;
    }

    private function assert_only_the_author_is_refused( $code, $post_id ) {
        $this->assertSame( $code, $this->answer( $this->author, $post_id ) );
        $this->assertTrue( $this->answer( self::factory()->user->create( [ 'role' => 'editor' ] ), $post_id ), 'editor' );
        $this->assertTrue( $this->answer( self::factory()->user->create( [ 'role' => 'administrator' ] ), $post_id ), 'administrator' );
    }

    public function test_the_author_edits_an_own_published_draft_and_private_post() {
        foreach ( [ 'publish', 'draft', 'private' ] as $status ) {
            $this->assertTrue( $this->answer( $this->author, $this->post( [ 'post_status' => $status ] ) ), $status );
        }
    }

    public function test_visitors_and_other_members_are_refused() {
        $post_id = $this->post();

        $this->assertSame( 'wpuf_user_not_logged_in', $this->answer( 0, $post_id ) );
        $this->assertSame( 'wpuf_unauthorized_edit', $this->answer( self::factory()->user->create( [ 'role' => 'subscriber' ] ), $post_id ) );
        $this->assertSame( 'wpuf_unauthorized_edit', $this->answer( self::factory()->user->create( [ 'role' => 'author' ] ), $post_id ) );
    }

    public function test_a_missing_post_is_refused() {
        $this->assertSame( 'wpuf_invalid_post', $this->answer( $this->author, 0 ) );
        $this->assertSame( 'wpuf_post_not_found', $this->answer( $this->author, 99999999 ) );
    }

    public function test_the_edit_setting() {
        $post_id = $this->post();

        update_option( 'wpuf_dashboard', [ 'enable_post_edit' => 'yes' ] );
        $this->assertTrue( $this->answer( $this->author, $post_id ) );

        update_option( 'wpuf_dashboard', [ 'enable_post_edit' => 'no' ] );
        $this->assert_only_the_author_is_refused( 'wpuf_post_edit_disabled', $post_id );
    }

    public function test_pending_posts_are_closed_by_default_and_open_when_the_setting_is_off() {
        $post_id = $this->post( [ 'post_status' => 'pending' ] );

        $this->assert_only_the_author_is_refused( 'wpuf_pending_edit_disabled', $post_id );

        update_option( 'wpuf_dashboard', [ 'disable_pending_edit' => 'off' ] );
        $this->assertTrue( $this->answer( $this->author, $post_id ) );
    }

    public function test_published_posts_close_when_the_setting_is_on() {
        update_option( 'wpuf_dashboard', [ 'disable_publish_edit' => 'on' ] );

        $this->assert_only_the_author_is_refused( 'wpuf_publish_edit_disabled', $this->post() );
        $this->assertTrue( $this->answer( $this->author, $this->post( [ 'post_status' => 'draft' ] ) ) );
    }

    public function test_locks_on_the_user_and_the_post() {
        $post_id = $this->post();

        update_post_meta( $post_id, '_wpuf_lock_editing_post', 'yes' );
        $this->assert_only_the_author_is_refused( 'wpuf_post_locked', $post_id );
        $this->assertTrue( $this->answer( $this->author, $this->post() ), 'another post stays open' );

        update_user_meta( $this->author, 'wpuf_edit_postlock', 'yes' );
        $this->assertSame( 'wpuf_user_edit_locked', $this->answer( $this->author, $this->post() ) );
    }

    public function test_the_time_limit_before_and_after() {
        $post_id = $this->post();

        update_post_meta( $post_id, '_wpuf_lock_user_editing_post_time', time() + MINUTE_IN_SECONDS );
        $this->assertTrue( $this->answer( $this->author, $post_id ) );

        update_post_meta( $post_id, '_wpuf_lock_user_editing_post_time', time() - MINUTE_IN_SECONDS );
        $this->assert_only_the_author_is_refused( 'wpuf_post_lock_expired', $post_id );
    }

    public function test_a_post_waiting_for_payment_opens_once_it_is_paid() {
        $post_id = $this->post( [ 'post_status' => 'draft' ] );

        update_post_meta( $post_id, '_wpuf_payment_status', 'pending' );
        $this->assert_only_the_author_is_refused( 'wpuf_payment_incomplete', $post_id );

        update_post_meta( $post_id, '_wpuf_payment_status', 'completed' );
        $this->assertTrue( $this->answer( $this->author, $post_id ) );
    }

    public function test_an_expired_pack_refuses_edits_and_its_last_day_does_not() {
        $post_id = $this->post();
        $pack    = [
            'pack_id' => self::factory()->post->create( [ 'post_type' => 'wpuf_subscription' ] ),
            'status'  => 'completed',
            'posts'   => [ 'post' => '-1' ],
        ];

        update_user_meta( $this->author, '_wpuf_subscription_pack', $pack + [ 'expire' => gmdate( 'Y-m-d' ) ] );
        $this->assertTrue( $this->answer( $this->author, $post_id ) );

        update_user_meta( $this->author, '_wpuf_subscription_pack', $pack + [ 'expire' => gmdate( 'Y-m-d', strtotime( '-2 days' ) ) ] );
        $this->assert_only_the_author_is_refused( 'wpuf_subscription_expired', $post_id );
    }

    public function test_a_trashed_post_is_refused() {
        $post_id = $this->post();
        wp_trash_post( $post_id );

        $this->assertSame( 'wpuf_trashed_post', $this->answer( $this->author, $post_id ) );
    }

    public function test_types_no_form_makes_are_refused_for_everyone() {
        $admin = self::factory()->user->create( [ 'role' => 'administrator' ] );

        foreach ( [ 'attachment', 'nav_menu_item', 'wp_block', 'wpuf_forms', 'wpuf_subscription' ] as $type ) {
            // The test library drops plugin post types before each test.
            if ( ! post_type_exists( $type ) ) {
                register_post_type( $type );
            }

            $post_id = $this->post( [ 'post_type' => $type ] );

            $this->assertSame( 'wpuf_unauthorized_edit', $this->answer( $admin, $post_id ), $type );
            $this->assertSame( 'wpuf_unauthorized_edit', $this->answer( $this->author, $post_id ), $type );
        }
    }
}
