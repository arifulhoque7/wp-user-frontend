<?php
/**
 * Reading terms a pack unlocks, and menu items by login state, role and pack.
 * Every refusal is paired with someone who must still get through. Restricted
 * text is also looked for in the REST API and in the automatic excerpt.
 * Runs with WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

use WeDevs\Wpuf\Pro\Frontend\Taxonomy_View_Restriction;
use WeDevs\Wpuf\Pro\Menu_Restriction;

class ProTaxonomyMenuRestrictionTest extends WP_UnitTestCase {

    const SECRET = 'members only text';

    /** @var int */
    private $pack;

    /** @var int */
    private $open_pack;

    /** @var int */
    private $term;

    /** @var int */
    private $post_id;

    /** @var Taxonomy_View_Restriction */
    private $restriction;

    public function set_up() {
        parent::set_up();

        if ( ! class_exists( 'WP_User_Frontend_Pro' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        $this->pack      = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription' ] );
        $this->open_pack = self::factory()->post->create( [ 'post_type' => 'wpuf_subscription' ] );
        $this->term      = self::factory()->category->create();
        $this->post_id   = self::factory()->post->create(
            [
                'post_content' => self::SECRET,
                'post_excerpt' => '',
            ]
        );

        wp_set_post_categories( $this->post_id, [ $this->term ] );
        update_post_meta( $this->pack, '_sub_view_allowed_term_ids', [ $this->term ] );
        update_option( 'wpuf_taxonomy_view_restrictions_enabled', 'yes' );

        $this->restriction = new Taxonomy_View_Restriction();
        remove_filter( 'the_content', [ $this->restriction, 'check_taxonomy_view_access' ], 20 );
        add_filter( 'the_content', [ $this->restriction, 'check_taxonomy_view_access' ], 20 );
    }

    /**
     * Sign in as one kind of reader.
     *
     * @param string $who Reader
     */
    private function sign_in( $who ) {
        if ( 'visitor' === $who ) {
            wp_set_current_user( 0 );

            return;
        }

        $user_id = self::factory()->user->create( [ 'role' => 'admin' === $who ? 'administrator' : 'subscriber' ] );
        $expire  = [
            'pack'     => gmdate( 'Y-m-d', strtotime( '+10 days' ) ),
            'last day' => gmdate( 'Y-m-d' ),
            'forever'  => 'unlimited',
            'expired'  => gmdate( 'Y-m-d', strtotime( '-2 days' ) ),
            'other'    => 'unlimited',
        ];

        if ( isset( $expire[ $who ] ) ) {
            update_user_meta(
                $user_id,
                '_wpuf_subscription_pack',
                [
                    'pack_id' => 'other' === $who ? $this->open_pack : $this->pack,
                    'expire'  => $expire[ $who ],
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
     * The post content as printed for the current reader.
     *
     * @param int $post_id Post
     *
     * @return string
     */
    private function printed( $post_id ) {
        $GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        setup_postdata( $GLOBALS['post'] );
        $html = apply_filters( 'the_content', get_the_content() );
        wp_reset_postdata();

        return $html;
    }

    public function readers() {
        return [
            'visitor'                         => [ 'visitor', false ],
            'member without a pack'           => [ 'member', false ],
            'cancelled pack'                  => [ 'cancelled', false ],
            'expired pack'                    => [ 'expired', false ],
            'pack with the term'              => [ 'pack', true ],
            'pack on its last day'            => [ 'last day', true ],
            'pack without an end'             => [ 'forever', true ],
            'pack that names no reading term' => [ 'other', true ],
            'administrator'                   => [ 'admin', true ],
        ];
    }

    /**
     * @dataProvider readers
     *
     * @param string $who     Reader
     * @param bool   $allowed Whether the text is shown
     */
    public function test_who_reads_a_post_in_a_term_a_pack_unlocks( $who, $allowed ) {
        $this->sign_in( $who );
        $html = $this->printed( $this->post_id );

        if ( $allowed ) {
            $this->assertStringContainsString( self::SECRET, $html );
        } else {
            $this->assertStringNotContainsString( self::SECRET, $html );
            $this->assertStringContainsString( 'wpuf-access-restricted', $html );
            $this->assertStringContainsString( get_the_title( $this->pack ), $html, 'The message names the pack to buy.' );
        }
    }

    public function test_a_pack_for_another_term_does_not_open_the_post() {
        update_post_meta( $this->open_pack, '_sub_view_allowed_term_ids', [ self::factory()->category->create() ] );
        $this->sign_in( 'other' );

        $this->assertStringNotContainsString( self::SECRET, $this->printed( $this->post_id ) );
    }

    public function test_a_post_in_a_term_no_pack_names_stays_public() {
        $free = self::factory()->post->create( [ 'post_content' => 'open text' ] );
        wp_set_post_categories( $free, [ self::factory()->category->create() ] );
        $this->sign_in( 'visitor' );

        $this->assertStringContainsString( 'open text', $this->printed( $free ) );
    }

    public function test_the_switch_off_opens_every_post() {
        update_option( 'wpuf_taxonomy_view_restrictions_enabled', 'no' );
        $this->sign_in( 'visitor' );

        $this->assertStringContainsString( self::SECRET, $this->printed( $this->post_id ) );
    }

    public function test_the_rest_api_and_the_excerpt_do_not_leak_the_text() {
        $this->sign_in( 'visitor' );
        $data = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $this->post_id ) )->get_data();

        $this->assertSame( $this->post_id, $data['id'], 'The post itself is public.' );
        $this->assertStringNotContainsString( self::SECRET, wp_json_encode( $data ) );

        $this->sign_in( 'pack' );
        $data = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $this->post_id ) )->get_data();

        $this->assertStringContainsString( self::SECRET, $data['content']['rendered'] );
    }

    public function test_search_engines_are_told_to_skip_a_refused_post_only() {
        $GLOBALS['post'] = get_post( $this->post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

        $this->sign_in( 'visitor' );
        $this->assertStringContainsString( 'noindex', get_echo( [ $this->restriction, 'add_noindex_for_restricted_posts' ] ) );

        $this->sign_in( 'pack' );
        $this->assertSame( '', get_echo( [ $this->restriction, 'add_noindex_for_restricted_posts' ] ) );
    }

    /**
     * A menu item as WordPress hands it to the filter.
     *
     * @param array $props Properties
     *
     * @return object
     */
    private function item( array $props ) {
        return (object) wp_parse_args(
            $props,
            [
                'ID'               => self::factory()->post->create( [ 'post_type' => 'nav_menu_item' ] ),
                'object'           => 'page',
                'menu_item_parent' => 0,
                'wpuf_which_users' => '',
                'wpuf_roles'       => [],
            ]
        );
    }

    public function menu_rules() {
        return [
            'everyone, visitor'         => [ '', [], 'visitor', true ],
            'logged in, visitor'        => [ 'logged_in', [], 'visitor', false ],
            'logged in, member'         => [ 'logged_in', [], 'member', true ],
            'logged out, visitor'       => [ 'logged_out', [], 'visitor', true ],
            'logged out, member'        => [ 'logged_out', [], 'member', false ],
            'role held'                 => [ 'logged_in', [ 'editor', 'subscriber' ], 'member', true ],
            'role not held'             => [ 'logged_in', [ 'editor' ], 'member', false ],
            'packs, visitor'            => [ 'sub_packs', [], 'visitor', false ],
            'packs, member without one' => [ 'sub_packs', [], 'member', false ],
            'packs, holder'             => [ 'sub_packs', [], 'pack', true ],
            'packs, last day'           => [ 'sub_packs', [], 'last day', true ],
            'packs, expired'            => [ 'sub_packs', [], 'expired', false ],
            'packs, cancelled'          => [ 'sub_packs', [], 'cancelled', false ],
            'packs, another pack'       => [ 'sub_packs', [], 'other', false ],
        ];
    }

    /**
     * @dataProvider menu_rules
     *
     * @param string $which Rule
     * @param array  $roles Roles
     * @param string $who   Reader
     * @param bool   $shown Whether the item stays
     */
    public function test_who_sees_a_menu_item( $which, $roles, $who, $shown ) {
        $item = $this->item(
            [
                'wpuf_which_users' => $which,
                'wpuf_roles'       => $roles,
            ]
        );

        if ( 'sub_packs' === $which ) {
            add_post_meta( $item->ID, '_menu_item_visibility', [ $this->pack ] );
        }

        $this->sign_in( $who );

        $this->assertCount( $shown ? 1 : 0, Menu_Restriction::exclude_menu_items( [ $item ] ) );
    }

    public function test_children_leave_with_a_hidden_parent() {
        $parent = $this->item( [ 'wpuf_which_users' => 'logged_in' ] );
        $child  = $this->item( [ 'menu_item_parent' => (string) $parent->ID ] );

        $this->sign_in( 'visitor' );
        $this->assertCount( 0, Menu_Restriction::exclude_menu_items( [ $parent, $child ] ) );

        $this->sign_in( 'member' );
        $this->assertCount( 2, Menu_Restriction::exclude_menu_items( [ $parent, $child ] ) );
    }

    public function test_a_child_with_its_own_rule_also_leaves_with_its_parent() {
        $parent = $this->item( [ 'wpuf_which_users' => 'logged_in' ] );
        $child  = $this->item( [ 'menu_item_parent' => (string) $parent->ID, 'wpuf_which_users' => 'logged_out' ] );
        $this->sign_in( 'visitor' );

        $this->assertCount( 0, Menu_Restriction::exclude_menu_items( [ $parent, $child ] ) );
    }

    public function test_login_and_logout_links_follow_the_session() {
        $items = [ $this->item( [ 'object' => 'wpuf_login' ] ), $this->item( [ 'object' => 'wpuf_logout' ] ) ];

        $this->sign_in( 'visitor' );
        $this->assertSame( [ 'wpuf_login' ], array_values( wp_list_pluck( Menu_Restriction::exclude_menu_items( $items ), 'object' ) ) );

        $this->sign_in( 'member' );
        $this->assertSame( [ 'wpuf_logout' ], array_values( wp_list_pluck( Menu_Restriction::exclude_menu_items( $items ), 'object' ) ) );
    }

    public function test_name_tags_in_a_menu_title_are_blank_for_visitors() {
        $this->sign_in( 'visitor' );
        $this->assertSame( 'Hi ', Menu_Restriction::user_titles( 'Hi {display_name}' ) );

        $this->sign_in( 'member' );
        $this->assertSame( 'Hi ' . wp_get_current_user()->display_name, Menu_Restriction::user_titles( 'Hi {display_name}' ) );
    }
}
