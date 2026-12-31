<?php
/**
 * "Limit Form Entries" at its edge, through the submit route (ADR 0021): the
 * last entry is accepted, the next one refused, and pending, scheduled and
 * private posts count as well as published ones.
 *
 * @package WP_User_Frontend
 */

class FormEntryLimitTest extends WP_UnitTestCase {

    public function set_up() {
        parent::set_up();

        $GLOBALS['wp_rest_server'] = new WP_REST_Server();
        do_action( 'rest_api_init' );

        wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
    }

    private function form( array $settings ) {
        $form_id = wpuf_create_sample_form( 'Limited Form', 'wpuf_forms' );
        update_post_meta( $form_id, 'wpuf_form_settings', array_merge( (array) wpuf_get_form_settings( $form_id ), [ 'limit_message' => 'Form is full' ], $settings ) );

        return $form_id;
    }

    private function entry( $form_id, $status ) {
        $args = [ 'post_status' => $status ];

        if ( 'future' === $status ) {
            $args['post_date'] = gmdate( 'Y-m-d H:i:s', strtotime( '+5 days' ) );
        }

        update_post_meta( self::factory()->post->create( $args ), '_wpuf_form_id', $form_id );
    }

    private function count_entries( $form_id ) {
        return count(
            get_posts(
                [
                    'post_type'   => 'post',
                    'post_status' => 'any',
                    'numberposts' => -1,
                    'meta_key'    => '_wpuf_form_id',
                    'meta_value'  => $form_id,
                ]
            )
        );
    }

    /**
     * Submit once.
     *
     * @param int $form_id Form id
     *
     * @return string The answer as JSON
     */
    private function submit( $form_id ) {
        $request = new WP_REST_Request( 'POST', "/wpuf/v1/forms/{$form_id}/submissions" );
        $request->set_param( 'post_title', 'Entry' );
        $request->set_param( 'post_content', 'Body text' );
        $request->set_param( 'page_id', 0 );
        $request->set_param( 'wpuf_nonce', wp_create_nonce( 'wpuf_form_add' ) );

        return wp_json_encode( rest_do_request( $request )->get_data() );
    }

    public function test_the_last_entry_is_accepted_and_the_next_refused() {
        $form_id = $this->form( [ 'limit_entries' => 'on', 'limit_number' => 2 ] );
        $this->entry( $form_id, 'publish' );

        $this->assertStringNotContainsString( 'Form is full', $this->submit( $form_id ) );
        $this->assertSame( 2, $this->count_entries( $form_id ) );

        $this->assertStringContainsString( 'Form is full', $this->submit( $form_id ) );
        $this->assertSame( 2, $this->count_entries( $form_id ), 'the refused entry is not stored' );
    }

    /**
     * @dataProvider counted
     *
     * @param string $status Post status
     */
    public function test_entries_that_are_not_published_count_too( $status ) {
        $form_id = $this->form( [ 'limit_entries' => 'on', 'limit_number' => 1 ] );
        $this->entry( $form_id, $status );

        $this->assertStringContainsString( 'Form is full', $this->submit( $form_id ) );
        $this->assertSame( 1, $this->count_entries( $form_id ) );
    }

    public function counted() {
        return [ [ 'publish' ], [ 'pending' ], [ 'future' ], [ 'private' ] ];
    }

    public function test_a_draft_does_not_use_up_an_entry() {
        $form_id = $this->form( [ 'limit_entries' => 'on', 'limit_number' => 1 ] );
        $this->entry( $form_id, 'draft' );

        $this->assertStringNotContainsString( 'Form is full', $this->submit( $form_id ) );
        $this->assertSame( 2, $this->count_entries( $form_id ) );
    }

    /**
     * @dataProvider no_limit
     *
     * @param array $settings Limit settings
     */
    public function test_no_limit( array $settings ) {
        $form_id = $this->form( $settings );
        $this->entry( $form_id, 'publish' );
        $this->entry( $form_id, 'publish' );

        $this->submit( $form_id );
        $this->assertSame( 3, $this->count_entries( $form_id ) );
    }

    public function no_limit() {
        return [
            'switched off' => [ [ 'limit_entries' => 'off', 'limit_number' => 1 ] ],
            'zero'         => [ [ 'limit_entries' => 'on', 'limit_number' => 0 ] ],
            'empty'        => [ [ 'limit_entries' => 'on', 'limit_number' => '' ] ],
        ];
    }

    public function test_another_form_keeps_its_own_count() {
        $full = $this->form( [ 'limit_entries' => 'on', 'limit_number' => 1 ] );
        $this->entry( $full, 'publish' );
        $open = $this->form( [ 'limit_entries' => 'on', 'limit_number' => 1 ] );

        $this->submit( $open );
        $this->assertSame( 1, $this->count_entries( $open ) );
    }
}
