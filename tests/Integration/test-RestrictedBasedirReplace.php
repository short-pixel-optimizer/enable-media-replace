<?php
/**
 * Isolated integration test: a rename while the filesystem module considers
 * the uploads folder outside PHP's open_basedir.
 *
 * Member of the `IntegrationIsolated` testsuite, listed last: the test sets
 * `open_basedir`, which PHP only allows to be tightened and never lets a
 * script restore, so nothing may run after it in the same PHP process. The
 * value used is `/`, which still permits every path; what the test needs is
 * a non-empty setting, because the module's check
 * (FileModel / DirectoryModel::fileIsRestricted()) answers "not restricted"
 * right away without one. The `emr/file/basedir_check` filter then gives the
 * answer a server gets whose uploads path is spelled differently from its
 * open_basedir entries (a symlinked web root): restricted, although PHP can
 * reach the files.
 *
 * @package Enable_Media_Replace
 */

require_once __DIR__ . '/ReplaceFlowHelpers.php';

use EnableMediaReplace\Controller\ReplaceController;

class RestrictedBasedirReplaceTest extends EMR_IntegrationTestCase {

	use EMR_ReplaceFlowHelpers;

	/** @var string|null The month folder the test creates, removed in tear_down(). */
	private $folder = null;

	/** @var bool Whether the test installed its error handler. */
	private $handler = false;

	public function set_up() {
		parent::set_up();
		$this->flowSetUp();
	}

	public function tear_down() {
		if ( $this->handler ) {
			restore_error_handler();
			$this->handler = false;
		}
		remove_filter( 'emr/file/basedir_check', '__return_true' );
		if ( null !== $this->folder && is_dir( $this->folder ) ) {
			$this->removeTree( $this->folder );
		}
		$this->flowTearDown();
		parent::tear_down();
	}

	/**
	 * Defect: with the uploads path flagged as restricted, a rename
	 * ("use the new file name, and update all links") destroys the image.
	 * DirectoryModel::__construct() does not strip the file name from a
	 * restricted path, so the folder of the current file is taken to be
	 * `<file>.jpg/` and the target becomes `<old>.jpg/<new>.jpg`.
	 * ReplaceController::run() then deletes the current file and its sizes,
	 * fails to copy the upload to that target (ERROR_COPY_FAILED), and goes
	 * on: it stores the impossible path as the attached file and guid, and
	 * rewrites the links, where the two search pairs applied one after the
	 * other turn `<old>.jpg` into `<new>.jpg/<new>.jpg`.
	 *
	 * The fix is recognised by this test failing: the folder of a file is its
	 * folder whatever the restricted flag says (the rename then succeeds, the
	 * attached file is `2017/02/<new>.jpg` and the link points to it), or
	 * run() stops before deleting anything when the target cannot be written
	 * (the old file, the attached path and the post content stay as they were).
	 */
	public function test_a_rename_under_a_restricted_basedir_deletes_the_image_and_doubles_the_file_name_in_links_pinned_for_deferred_fix() {
		$old    = '1079_emr-restricted-' . $this->token() . '.jpg';
		$new    = '1076_emr-restricted-' . $this->token() . '.jpg';
		$upload = wp_upload_dir();
		$this->folder = $upload['basedir'] . '/2017/02';
		$this->assertDirectoryDoesNotExist( $this->folder, 'Precondition: the test owns the 2017/02 folder.' );

		// An image added inside a post of February 2017: WordPress stores it under the post's date.
		$parent = self::factory()->post->create( array( 'post_date' => '2017-02-10 10:00:00', 'post_content' => 'x' ) );
		$source = $this->makeJpeg( $this->tempDir() . '/' . $old, 400, 300 );
		$bits   = wp_upload_bits( $old, null, file_get_contents( $source ), '2017/02' );
		$this->assertFalse( $bits['error'] );
		$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'restricted', 'post_status' => 'inherit', 'guid' => $bits['url'] ), $bits['file'], $parent );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $bits['file'] ) );
		$old_url = wp_get_attachment_url( $id );
		$this->assertSame( '2017/02/' . $old, get_post_meta( $id, '_wp_attached_file', true ), 'Precondition: the attached file.' );
		$this->assertFileExists( $this->folder . '/' . $old, 'Precondition: the image is on disk.' );
		$this->assertCount( 3, glob( $this->folder . '/*.jpg' ), 'Precondition: the image and two sizes.' );
		$block = '<figure class="wp-block-image size-full"><img src="%s" alt="" class="wp-image-' . $id . '"/></figure>';
		wp_update_post( array( 'ID' => $parent, 'post_content' => sprintf( $block, $old_url ) ) );
		$this->assertSame( sprintf( $block, $old_url ), $this->rawContent( $parent ), 'Precondition: the post shows the image.' );

		// The restricted state (see the file header). Not restorable: this test runs last in its process.
		$this->assertSame( '', (string) ini_get( 'open_basedir' ), 'Precondition: no open_basedir yet.' );
		$this->assertNotFalse( ini_set( 'open_basedir', '/' ) );
		$this->assertSame( '/', ini_get( 'open_basedir' ) );
		add_filter( 'emr/file/basedir_check', '__return_true' );
		// PHP warns about the path below a file; in production these warnings are only logged.
		set_error_handler(
			function () {
				return true;
			},
			E_WARNING
		);
		$this->handler = true;

		$controller = new ReplaceController( $id );
		$params     = $this->flowParams( $id, $this->tmpUpload( $source ), $new, array( 'replace_type' => 'replace_and_search' ) );
		$this->assertTrue( $controller->setupParams( $params ), 'setupParams() accepts the target.' );
		$result = $controller->run();

		restore_error_handler();
		$this->handler = false;
		remove_filter( 'emr/file/basedir_check', '__return_true' );

		// The run reports success and only records the failed copy.
		$this->assertTrue( $result );
		$this->assertSame( ReplaceController::ERROR_COPY_FAILED, $controller->returnLastError() );
		$this->assertSame( 22, $controller->returnLastError() );

		// The image is gone: the old file and its sizes are deleted, the new file was never written.
		$this->assertFileDoesNotExist( $this->folder . '/' . $old );
		$this->assertFileDoesNotExist( $this->folder . '/' . $new );
		$this->assertSame( array(), glob( $this->folder . '/*.jpg' ) );

		// The attachment points below the old file name.
		$this->assertSame( '2017/02/' . $old . '/' . $new, get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assertSame( dirname( $old_url ) . '/' . $old . '/' . $new, get_post( $id )->guid );

		// The link in the post carries the new name twice.
		$this->assertSame( sprintf( $block, dirname( $old_url ) . '/' . $new . '/' . $new ), $this->rawContent( $parent ) );
	}
}
