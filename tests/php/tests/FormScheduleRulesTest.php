<?php
/**
 * "Schedule Form": the form takes entries between its dates only, on the
 * screen (the locked button of the schema) and on the submit route.
 *
 * @package WP_User_Frontend
 */

use WeDevs\Wpuf\Frontend\Forms\Form_Schema;

class FormScheduleRulesTest extends WP_UnitTestCase {

    public function set_up() {
        parent::set_up();

        $GLOBALS['wp_rest_server'] = new WP_REST_Server();
        do_action( 'rest_api_init' );

        wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
    }

    /**
     * A form open between two times ('' for not set).
     */
    private function form( $start, $end ) {
        $time    = function ( $shift ) {
            return '' === $shift ? '' : gmdate( 'Y-m-d H:i:s', strtotime( $shift, current_time( 'timestamp' ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- the clock of the product check.
        };
        $form_id = wpuf_create_sample_form( 'Scheduled Form', 'wpuf_forms' );

        update_post_meta(
            $form_id,
            'wpuf_form_settings',
            array_merge(
                (array) wpuf_get_form_settings( $form_id ),
                [
                    'schedule_form'  => 'on',
                    'schedule_start' => $time( $start ),
                    'schedule_end'   => $time( $end ),
                ]
            )
        );

        return $form_id;
    }

    private function locked( $form_id ) {
        $method = new ReflectionMethod( Form_Schema::class, 'submit_locked' );
        $method->setAccessible( true );

        return $method->invoke( ( new ReflectionClass( Form_Schema::class ) )->newInstanceWithoutConstructor(), $form_id, wpuf_get_form_settings( $form_id ) );
    }

    /**
     * Submit once.
     *
     * @return int New entries of the form
     */
    private function submit( $form_id ) {
        $request = new WP_REST_Request( 'POST', "/wpuf/v1/forms/{$form_id}/submissions" );
        $request->set_param( 'post_title', 'Entry' );
        $request->set_param( 'post_content', 'Body text' );
        $request->set_param( 'page_id', 0 );
        $request->set_param( 'wpuf_nonce', wp_create_nonce( 'wpuf_form_add' ) );
        rest_do_request( $request );

        return wpuf_form_posts_count( $form_id );
    }

    public function test_open_between_its_dates() {
        $form_id = $this->form( '-1 day', '+1 day' );

        $this->assertFalse( $this->locked( $form_id ) );
        $this->assertSame( 1, (int) $this->submit( $form_id ) );
    }

    /**
     * @dataProvider closed
     */
    public function test_closed_outside_its_dates( $start, $end ) {
        $form_id = $this->form( $start, $end );

        $this->assertTrue( $this->locked( $form_id ), 'the button' );

        $this->assertSame( 0, (int) $this->submit( $form_id ) );
    }

    public function closed() {
        return [
            'ended'       => [ '-2 days', '-1 day' ],
            'not started' => [ '+1 day', '+2 days' ],
        ];
    }

    public function test_a_start_without_an_end_stays_open() {
        $form_id = $this->form( '-1 day', '' );

        $this->assertFalse( $this->locked( $form_id ) );
    }
}
