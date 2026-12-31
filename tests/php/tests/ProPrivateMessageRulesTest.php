<?php
/**
 * Private messages (Pro ADR 0024): who may send, what the list and the
 * search return, deleting on one side, attachments. Runs with
 * WPUF_TESTS_WITH_PRO=1.
 *
 * @package WP_User_Frontend
 */

class ProPrivateMessageRulesTest extends WP_UnitTestCase {

    private $me;

    /**
     * @var WPUF_Message_Service
     */
    private $service;

    public function set_up() {
        parent::set_up();

        if ( ! defined( 'WPUF_PRO_ROOT' ) ) {
            $this->markTestSkipped( 'Pro is not loaded (set WPUF_TESTS_WITH_PRO=1).' );
        }

        require_once WPUF_PRO_ROOT . '/modules/private-message/class-conversation.php';
        require_once WPUF_PRO_ROOT . '/modules/private-message/includes/class-message-service.php';

        // The table of WPUF_Private_Message::activate(). Loading that file would switch the
        // module on, with its REST routes, for every later test.
        global $wpdb;
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wpuf_message ( `id` int(11) NOT NULL AUTO_INCREMENT, `from` int(11) NOT NULL, `to` int(11) NOT NULL, `message` longtext, `status` bit(1) NOT NULL DEFAULT 0, `from_del` bit(1) NOT NULL DEFAULT 0, `to_del` bit(1) NOT NULL DEFAULT 0, `created` datetime NOT NULL, PRIMARY KEY (`id`) )" );

        $this->service = new WPUF_Message_Service();
        $this->me      = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        wp_set_current_user( $this->me );
    }

    private function send( $from, $to, $text ) {
        wp_set_current_user( $from );
        $sent = $this->service->send( $to, $text );
        wp_set_current_user( $this->me );

        return $sent;
    }

    /**
     * The first page of the conversations.
     *
     * @param string $search Text to match
     *
     * @return array[]
     */
    private function threads( $search = '' ) {
        return $this->service->threads( $search )['threads'];
    }

    public function test_who_can_be_written_to() {
        $other = self::factory()->user->create();

        $this->assertNotWPError( $this->send( $this->me, $other, 'Hello' ) );
        $this->assertWPError( $this->send( $this->me, $this->me, 'Me' ), 'oneself' );
        $this->assertWPError( $this->send( $this->me, 999999, 'Nobody' ), 'an unknown user' );
        $this->assertWPError( $this->send( $this->me, $other, '   ' ), 'an empty message' );
    }

    public function test_a_member_sees_only_own_conversations() {
        $amy = self::factory()->user->create();
        $bob = self::factory()->user->create();
        $this->send( $amy, $bob, 'Between us' );

        $this->assertSame( [], $this->threads() );
        $this->assertSame( [], $this->threads( 'Between' ) );
        $this->assertStringNotContainsString( 'Between us', wp_json_encode( $this->service->thread( $amy ) ) );
    }

    public function test_deleting_a_conversation_keeps_the_other_side() {
        $amy = self::factory()->user->create();
        $this->send( $this->me, $amy, 'Keep this' );
        $this->service->delete_thread( $amy );

        $this->assertSame( [], $this->threads() );
        wp_set_current_user( $amy );
        $this->assertCount( 1, $this->threads() );
    }

    public function test_every_conversation_can_be_listed() {
        foreach ( self::factory()->user->create_many( 12 ) as $user_id ) {
            $this->send( $user_id, $this->me, 'Hello' );
        }

        $this->assertCount( 10, $this->threads() );
        $this->assertTrue( $this->service->threads()['more'] );
        $this->assertCount( 2, $this->service->threads( '', 10 )['threads'], 'the next page' );
    }

    public function test_search_reads_the_messages_only() {
        $this->send( self::factory()->user->create(), $this->me, 'Good morning' );

        $this->assertCount( 1, $this->threads( 'morning' ) );
        $this->assertCount( 0, $this->threads( 'evening' ) );

        $this->assertCount( 0, $this->threads( 'text' ) );
        $this->assertCount( 0, $this->threads( 'files' ) );
    }

    public function test_the_list_shows_the_latest_message() {
        $amy = self::factory()->user->create();

        foreach ( [ 'first', 'second', 'third' ] as $text ) {
            $this->send( $amy, $this->me, $text );
        }

        $this->assertStringContainsString( 'third', wp_json_encode( $this->threads()[0]['message'] ) );
    }

    /**
     * Upload one attachment.
     *
     * @return int[]|WP_Error
     */
    private function upload( $name, $type, $content ) {
        $tmp = wp_tempnam( $name );
        file_put_contents( $tmp, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

        return $this->service->upload_files(
            [
                'name'     => [ $name ],
                'type'     => [ $type ],
                'tmp_name' => [ $tmp ],
                'error'    => [ 0 ],
                'size'     => [ strlen( $content ) ],
            ]
        );
    }

    public function test_attachments() {
        $ids = $this->upload( 'note.txt', 'text/plain', 'hello' );
        $this->assertIsArray( $ids );
        wp_delete_attachment( $ids[0], true );

        $this->assertWPError( $this->upload( 'shell.php', 'text/plain', '<?php echo 1;' ) );
        $this->assertWPError( $this->upload( 'shell.txt', 'text/plain', '<?php echo 1;' ), 'code in an allowed type' );
        $this->assertWPError( $this->upload( 'pack.zip', 'application/zip', 'PK' ) );
    }

    public function test_a_word_document_can_be_attached() {
        $path = wp_tempnam( 'letter.docx' );
        $zip  = new ZipArchive();
        $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
        // The three parts file type detection needs to see a Word file, not a plain zip.
        $zip->addFromString( '[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>' );
        $zip->addFromString( '_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>' );
        $zip->addFromString( 'word/document.xml', '<?xml version="1.0"?><document/>' );
        $zip->close();
        $content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

        $this->assertSame( 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', mime_content_type( $path ), 'the sample is a Word file' );

        $this->assertIsArray( $this->upload( 'letter.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', $content ) );
    }
}
