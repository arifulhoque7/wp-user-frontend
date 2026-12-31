<?php
/**
 * Post expiration set by a form, and the daily job that applies it. The rules of
 * a pack's own expiration are in PackMemberRulesTest.
 * Runs with WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

use WeDevs\Wpuf\Pro\Post_Expiration;

class ProPostExpirationTest extends WP_UnitTestCase {

    /** @var Post_Expiration */
    private $expiration;

    /** @var int */
    private $author;

    /** @var array */
    private $mails = [];

    public function set_up() {
        parent::set_up();

        if ( ! class_exists( 'WP_User_Frontend_Pro' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        // One object only: a second one would send every mail twice.
        remove_all_actions( 'wpuf_post_expired' );
        $this->expiration = new Post_Expiration();
        $this->author     = self::factory()->user->create( [ 'user_email' => 'author@example.org' ] );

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

    /**
     * A published post written some days ago.
     *
     * @param int $days Age
     *
     * @return int
     */
    private function post_from( $days = 30 ) {
        $date = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

        return self::factory()->post->create(
            [
                'post_author'   => $this->author,
                'post_date'     => $date,
                'post_date_gmt' => $date,
            ]
        );
    }

    /**
     * Form settings with an expiration.
     *
     * @param mixed  $value Amount
     * @param string $type  Unit
     *
     * @return array
     */
    private function settings( $value, $type = 'day' ) {
        return [
            'expiration_settings' => [
                'enable_post_expiration'    => 'on',
                'expiration_time_value'     => $value,
                'expiration_time_type'      => $type,
                'expired_post_status'       => 'draft',
                'enable_mail_after_expired' => 'on',
                'post_expiration_message'   => 'Time is up',
            ],
        ];
    }

    public function windows() {
        return [
            'days'          => [ '3', 'day', '+3 day' ],
            'weeks'         => [ '2', 'week', '+2 week' ],
            'months'        => [ '1', 'month', '+1 month' ],
            'years'         => [ '1', 'year', '+1 year' ],
            'unknown unit'  => [ '3', 'decade', '+3 day' ],
            'zero'          => [ '0', 'day', '' ],
            'negative'      => [ '-5', 'day', '' ],
            'empty'         => [ '', 'day', '' ],
            'not a number'  => [ 'soon', 'day', '' ],
        ];
    }

    /**
     * @dataProvider windows
     *
     * @param string $value    Amount
     * @param string $type     Unit
     * @param string $expected Date from today, or '' for no expiration
     */
    public function test_the_date_a_form_sets( $value, $type, $expected ) {
        $post_id = $this->post_from( 0 );
        $this->expiration->save_expiration_meta( $this->settings( $value, $type ), $post_id, [] );

        $this->assertSame(
            $expected ? gmdate( 'Y-m-d', strtotime( $expected ) ) : '',
            get_post_meta( $post_id, Post_Expiration::META_EXPIRATION_DATE, true )
        );
    }

    public function test_the_switch_off_sets_no_date() {
        $settings = $this->settings( '3' );
        $post_id  = $this->post_from( 0 );

        $settings['expiration_settings']['enable_post_expiration'] = 'off';
        $this->expiration->save_expiration_meta( $settings, $post_id, [] );

        $this->assertSame( '', get_post_meta( $post_id, Post_Expiration::META_EXPIRATION_DATE, true ) );
    }

    public function dates() {
        return [
            'yesterday' => [ '-1 day', 'draft' ],
            'today'     => [ 'now', 'draft' ],
            'tomorrow'  => [ '+1 day', 'publish' ],
        ];
    }

    /**
     * @dataProvider dates
     *
     * @param string $when   Expiration date
     * @param string $status Status after the job
     */
    public function test_the_job_moves_only_posts_that_are_due( $when, $status ) {
        $post_id = $this->post_from();
        update_post_meta( $post_id, Post_Expiration::META_EXPIRATION_DATE, gmdate( 'Y-m-d', strtotime( $when ) ) );
        update_post_meta( $post_id, Post_Expiration::META_EXPIRED_STATUS, 'draft' );
        $other = $this->post_from();

        $this->expiration->process_expired_posts();

        $this->assertSame( $status, get_post_status( $post_id ) );
        $this->assertSame( 'publish', get_post_status( $other ), 'A post without a date is left alone.' );
    }

    public function test_the_author_gets_one_mail_and_a_republished_post_stays() {
        $post_id = $this->post_from();
        update_post_meta( $post_id, Post_Expiration::META_EXPIRATION_DATE, gmdate( 'Y-m-d', strtotime( '-1 day' ) ) );
        update_post_meta( $post_id, Post_Expiration::META_EXPIRED_STATUS, 'draft' );
        update_post_meta( $post_id, Post_Expiration::META_EXPIRATION_MESSAGE, 'Time is up <script>x</script>' );

        $this->expiration->process_expired_posts();
        $this->assertCount( 1, $this->mails );
        $this->assertSame( 'author@example.org', $this->mails[0]['to'] );
        $this->assertStringContainsString( 'Time is up', $this->mails[0]['message'] );
        $this->assertStringNotContainsString( '<script>x', $this->mails[0]['message'] );

        wp_update_post(
            [
                'ID'          => $post_id,
                'post_status' => 'publish',
            ]
        );
        $this->expiration->process_expired_posts();
        $this->assertSame( 'publish', get_post_status( $post_id ) );
        $this->assertCount( 1, $this->mails );
    }

    public function test_no_message_means_no_mail() {
        $post_id = $this->post_from();
        update_post_meta( $post_id, Post_Expiration::META_EXPIRATION_DATE, gmdate( 'Y-m-d' ) );
        update_post_meta( $post_id, Post_Expiration::META_EXPIRED_STATUS, 'private' );

        $this->expiration->process_expired_posts();

        $this->assertSame( 'private', get_post_status( $post_id ) );
        $this->assertCount( 0, $this->mails );
    }

    public function test_a_new_window_expires_again() {
        $post_id = $this->post_from();
        update_post_meta( $post_id, Post_Expiration::META_ALREADY_EXPIRED, gmdate( 'c' ) );

        $this->expiration->save_expiration_meta( $this->settings( '1' ), $post_id, [] );

        $this->assertSame( '', get_post_meta( $post_id, Post_Expiration::META_ALREADY_EXPIRED, true ) );
        update_post_meta( $post_id, Post_Expiration::META_EXPIRATION_DATE, gmdate( 'Y-m-d' ) );
        $this->expiration->process_expired_posts();
        $this->assertSame( 'draft', get_post_status( $post_id ) );
    }

    public function test_a_broken_date_from_an_older_version_never_unpublishes() {
        $post_id = $this->post_from( 5 );
        update_post_meta( $post_id, Post_Expiration::META_EXPIRATION_DATE, '1970-01-01' );
        update_post_meta( $post_id, Post_Expiration::META_EXPIRED_STATUS, 'draft' );

        $this->expiration->process_expired_posts();

        $this->assertSame( 'publish', get_post_status( $post_id ) );
        $this->assertSame( '', get_post_meta( $post_id, Post_Expiration::META_EXPIRATION_DATE, true ) );
    }

    public function test_a_pack_with_its_own_expiration_wins_and_one_without_does_not() {
        $pack = [
            '_enable_post_expiration' => 'on',
            'expire'                  => gmdate( 'Y-m-d', strtotime( '+10 days' ) ),
        ];

        $kept = $this->post_from( 0 );
        $this->expiration->save_expiration_meta( $this->settings( '3' ), $kept, $pack );
        $this->assertSame( '', get_post_meta( $kept, Post_Expiration::META_EXPIRATION_DATE, true ), 'The pack set the date already.' );

        $pack['_enable_post_expiration'] = 'off';
        $form                            = $this->post_from( 0 );
        $this->expiration->save_expiration_meta( $this->settings( '3' ), $form, $pack );
        $this->assertNotSame( '', get_post_meta( $form, Post_Expiration::META_EXPIRATION_DATE, true ) );
    }
}
