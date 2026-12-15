<?php
/**
 * Integration tests: replacing files when the uploads folder is on a PHP
 * stream wrapper, as on WordPress VIP (`vip://wp-content/uploads`) or with
 * a plugin that keeps the uploads on `s3://` or `gs://`.
 *
 * The wrapper is EMR_TestStreamWrapper (tests/StreamWrapperTestDoubles.php):
 * `emrvip://<path>` is the file `<root>/<path>` on disk. The `upload_dir`
 * filter moves the uploads folder to `emrvip://wp-content/uploads`, so
 * WordPress stores the attachments, their sizes and their metadata through
 * the wrapper (the helpers check that as a precondition), and the tests look
 * at the result on disk with the plain file functions.
 *
 * The driver is the one of the other replace-flow tests
 * (ReplaceFlowHelpers.php): setupParams() and run() of a ReplaceController,
 * as UploadViewController::load() calls them. The remove background and
 * upscale screens and the bulk apply their results through the same run().
 *
 * What the pinned tests describe: run() copies the upload next to the
 * target under a temporary name (that works, the source is a local file),
 * removes the current file and its sizes, and then moves the temporary copy
 * to the target. The filesystem module takes a path with `://` for a remote
 * file that does not exist (tests/Modules/test-FileSystemStreamWrapper.php),
 * so it refuses the move: the replace fails after the current files are
 * gone. The regular tests at the end show the same replaces succeeding once
 * the module is told, through a filter, that the files are there.
 *
 * Cleanup: the wrapper's root is a temporary folder of the flow helpers,
 * removed in tear_down(); the wrapper stays registered until the base class
 * has removed the attachments and files through it.
 *
 * @package Enable_Media_Replace
 */

require_once __DIR__ . '/ReplaceFlowHelpers.php';
require_once dirname( __DIR__ ) . '/StreamWrapperTestDoubles.php';

use EnableMediaReplace\Controller\Bulk\BackupController;
use EnableMediaReplace\Controller\ReplaceController;
use EnableMediaReplace\Model\Bulk\BulkImage;

class StreamWrapperReplaceTest extends EMR_IntegrationTestCase {

	use EMR_ReplaceFlowHelpers;

	/** The uploads folder, as a wrapper path. */
	const BASEDIR = 'emrvip://wp-content/uploads';

	/** @var string The current month folder of the uploads, as a wrapper path. */
	private $month;

	public function set_up() {
		parent::set_up();
		$this->flowSetUp();

		$root = $this->tempDir();
		mkdir( $root . '/wp-content/uploads', 0755, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		EMR_TestStreamWrapper::register( $root );
		add_filter( 'upload_dir', array( $this, 'uploadsOnTheWrapper' ) );

		$upload      = wp_upload_dir();
		$this->month = $upload['path'];
		$this->assertSame( self::BASEDIR . $upload['subdir'], $this->month, 'Precondition: the uploads are on the wrapper.' );
		$this->assertTrue( wp_is_stream( $this->month ), 'Precondition: WordPress knows the path as a stream.' );
		$this->assertTrue( wp_mkdir_p( $this->month ), 'Precondition: WordPress creates the month folder through the wrapper.' );
	}

	public function tear_down() {
		$this->flowTearDown();
		parent::tear_down();
		// Last: the base class removes attachments and files through the wrapper.
		remove_filter( 'upload_dir', array( $this, 'uploadsOnTheWrapper' ) );
		EMR_TestStreamWrapper::unregister();
	}

	/** `upload_dir` callback: the uploads folder on the wrapper, the URLs unchanged. */
	public function uploadsOnTheWrapper( $upload ) {
		$upload['basedir'] = self::BASEDIR;
		$upload['path']    = self::BASEDIR . $upload['subdir'];
		return $upload;
	}

	/** `emr/file/exists` callback: what PHP says for a path on the wrapper. */
	public function existsAsPhpSays( $exists, $path ) {
		if ( is_string( $path ) && 0 === strpos( $path, EMR_TestStreamWrapper::SCHEME . '://' ) ) {
			return file_exists( $path ) && is_file( $path );
		}
		return $exists;
	}

	/** The file or folder on disk behind a wrapper path. */
	private function disk( $path ) {
		return EMR_TestStreamWrapper::path( $path );
	}

	/** Sorted names of what is on disk in a folder given as a wrapper path. */
	private function namesIn( $folder ) {
		$names = array_values( array_diff( scandir( $this->disk( $folder ) ), array( '.', '..' ) ) );
		sort( $names );
		return $names;
	}

	/**
	 * A 400x300 JPEG attachment stored through the wrapper, with its two
	 * sizes.
	 *
	 * @return array Keys: id, name, base, files (the three file names).
	 */
	private function imageOnTheWrapper() {
		$base = 'emr-stream-' . $this->token();
		$id   = $this->uploadJpeg( $base . '.jpg', 400, 300 );

		$files = array( $base . '-150x150.jpg', $base . '-300x225.jpg', $base . '.jpg' );
		$this->assertSame( $this->month . '/' . $base . '.jpg', get_attached_file( $id ), 'Precondition: the attached file is a wrapper path.' );
		$this->assertSame( $files, $this->namesIn( $this->month ), 'Precondition: the image and its two sizes are on disk behind the wrapper.' );
		$this->assertSame( 400, wp_get_attachment_metadata( $id )['width'], 'Precondition: WordPress read the image through the wrapper.' );

		return array(
			'id'    => $id,
			'name'  => $base . '.jpg',
			'base'  => $base,
			'files' => $files,
		);
	}

	/**
	 * A text attachment stored through the wrapper.
	 *
	 * @return array Keys: id, name, files.
	 */
	private function documentOnTheWrapper() {
		$name = 'emr-stream-' . $this->token() . '.txt';
		$id   = $this->uploadText( $name, "the old text\n" );
		$this->assertSame( $this->month . '/' . $name, get_attached_file( $id ), 'Precondition: the attached file is a wrapper path.' );
		$this->assertSame( array( $name ), $this->namesIn( $this->month ), 'Precondition: the document is on disk behind the wrapper.' );

		return array(
			'id'    => $id,
			'name'  => $name,
			'files' => array( $name ),
		);
	}

	/** A temporary "uploaded" text file. */
	private function tmpText( $body ) {
		$tmp               = wp_tempnam( 'emr-upload' );
		$this->flowFiles[] = $tmp;
		file_put_contents( $tmp, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $tmp;
	}

	/**
	 * setupParams() and run(), without asserting the outcome.
	 *
	 * @return array Keys: result, error, upload_md5.
	 */
	private function attempt( $post_id, array $params ) {
		$md5        = md5_file( $params['uploadFile'] );
		$controller = new ReplaceController( $post_id );
		$this->assertTrue( $controller->setupParams( $params ), 'setupParams() resolves a target (error ' . var_export( $controller->returnLastError(), true ) . ').' );
		return array(
			'result'     => $controller->run(),
			'error'      => $controller->returnLastError(),
			'upload_md5' => $md5,
		);
	}

	/**
	 * Runs a callback with PHP warnings collected instead of thrown, as they
	 * are in production, and returns array( result, messages ).
	 */
	private function withWarningsCollected( $callback ) {
		$messages = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			function ( $number, $message ) use ( &$messages ) {
				$messages[] = $message;
				return true;
			}
		);
		try {
			$result = $callback();
		} finally {
			restore_error_handler();
		}
		return array( $result, $messages );
	}

	/** Asserts the folder holds one staged upload and nothing else; returns its name. */
	private function assertOnlyTheStagedUpload( $folder, $md5 ) {
		$names = $this->namesIn( $folder );
		$this->assertCount( 1, $names, 'One file is left in the folder: ' . implode( ', ', $names ) );
		$this->assertMatchesRegularExpression( '/^\.emr-replace-[0-9a-f]+\.tmp$/', $names[0], 'It is the staged upload.' );
		$this->assertSame( $md5, md5_file( $this->disk( $folder . '/' . $names[0] ) ), 'It holds the uploaded bytes.' );
		return $names[0];
	}

	// ---------------------------------------------------------------------
	// Pinned defects.
	// ---------------------------------------------------------------------

	/** The replaces of the form: array( kind ). */
	public function replacesThatLoseTheFile() {
		return array(
			'an image, same file name'   => array( 'replace' ),
			'an image, new file name'    => array( 'rename' ),
			'a document, same file name' => array( 'document' ),
		);
	}

	/**
	 * Defect: on a stream wrapper every replace fails with ERROR_COPY_FAILED
	 * ("Copying replacement file to destination failed") after the current
	 * file and its sizes were deleted. run() stages the upload as
	 * `.emr-replace-<id>.tmp` next to the target, calls removeCurrent(), and
	 * FileModel::move() of the staged file is refused because the module
	 * takes a `://` path for a file that does not exist. The staged file is
	 * left behind, the attachment keeps the old file name and metadata, and
	 * its file is gone. Same for "just replace the file", for "use the new
	 * file name and update all links" and for a file that is not an image.
	 *
	 * Fixed when run() returns true without an error, the target holds the
	 * uploaded bytes and no `.tmp` file is left; see the regular tests at
	 * the end of this class for the complete picture.
	 *
	 * @dataProvider replacesThatLoseTheFile
	 */
	public function test_a_replace_on_a_stream_wrapper_fails_after_deleting_the_current_files_pinned_for_deferred_fix( $kind ) {
		if ( 'document' === $kind ) {
			$file   = $this->documentOnTheWrapper();
			$params = $this->flowParams( $file['id'], $this->tmpText( "the new text, longer\n" ), $file['name'] );
		} elseif ( 'rename' === $kind ) {
			$file   = $this->imageOnTheWrapper();
			$params = $this->flowParams( $file['id'], $this->tmpJpeg( 200, 100 ), 'emr-renamed-' . $this->token() . '.jpg', array( 'replace_type' => 'replace_and_search' ) );
		} else {
			$file   = $this->imageOnTheWrapper();
			$params = $this->flowParams( $file['id'], $this->tmpJpeg( 200, 100 ), 'upload.jpg' );
		}
		$metadata = wp_get_attachment_metadata( $file['id'] );

		$run = $this->attempt( $file['id'], $params );

		$this->assertFalse( $run['result'] );
		$this->assertSame( ReplaceController::ERROR_COPY_FAILED, $run['error'] );
		$this->assertSame( 22, $run['error'] );

		// The current files are gone; the upload is there, under its temporary name.
		foreach ( $file['files'] as $name ) {
			$this->assertFileDoesNotExist( $this->disk( $this->month . '/' . $name ) );
		}
		$this->assertOnlyTheStagedUpload( $this->month, $run['upload_md5'] );

		// The attachment still names the file that is no longer there.
		$attached = get_attached_file( $file['id'] );
		$this->assertSame( $this->month . '/' . $file['name'], $attached );
		$this->assertFalse( file_exists( $attached ) );
		$this->assertSame( $metadata, wp_get_attachment_metadata( $file['id'] ), 'The metadata is the one of the deleted file.' );
	}

	/**
	 * Defect: the same loss when the replace moves the file to another
	 * folder of the uploads that exists: the staged upload is left in the
	 * new folder, the current files are deleted from the old one.
	 *
	 * Fixed when run() returns true and the new folder holds the image.
	 */
	public function test_a_replace_into_another_existing_folder_on_a_stream_wrapper_fails_after_deleting_the_current_files_pinned_for_deferred_fix() {
		$file   = $this->imageOnTheWrapper();
		$folder = self::BASEDIR . '/2032/06';
		$this->assertTrue( wp_mkdir_p( $folder ), 'Precondition: the new folder exists.' );

		$params = $this->flowParams(
			$file['id'],
			$this->tmpJpeg( 200, 100 ),
			'emr-moved-' . $this->token() . '.jpg',
			array(
				'replace_type' => 'replace_and_search',
				'new_location' => true,
				'location_dir' => '2032/06',
			)
		);
		$run    = $this->attempt( $file['id'], $params );

		$this->assertFalse( $run['result'] );
		$this->assertSame( ReplaceController::ERROR_COPY_FAILED, $run['error'] );
		$this->assertSame( array(), $this->namesIn( $this->month ), 'The current files are gone.' );
		$this->assertOnlyTheStagedUpload( $folder, $run['upload_md5'] );
		$this->assertFalse( file_exists( get_attached_file( $file['id'] ) ) );
	}

	/**
	 * Defect: a replace into a folder of the uploads that does not exist yet
	 * fails on a stream wrapper with real folders, because the module takes
	 * every `://` folder for existing: DirectoryModel::check() does not
	 * create it and raises a PHP warning on the way (it asks the missing
	 * parent for its permissions), and the copy into the missing folder then
	 * fails. Here nothing is lost: the copy fails before removeCurrent().
	 * On a wrapper where folders need not be created (object storage) the
	 * copy succeeds and the replace ends as in the test above.
	 *
	 * Fixed when the folder is created, run() returns true and no warning
	 * is raised.
	 */
	public function test_a_replace_into_a_missing_folder_on_a_stream_wrapper_does_not_create_the_folder_pinned_for_deferred_fix() {
		$file   = $this->imageOnTheWrapper();
		$folder = self::BASEDIR . '/2031/05';
		$this->assertFalse( is_dir( $folder ), 'Precondition: the new folder does not exist.' );

		$params = $this->flowParams(
			$file['id'],
			$this->tmpJpeg( 200, 100 ),
			'emr-moved-' . $this->token() . '.jpg',
			array(
				'replace_type' => 'replace_and_search',
				'new_location' => true,
				'location_dir' => '2031/05',
			)
		);

		list( $run, $warnings ) = $this->withWarningsCollected(
			function () use ( $file, $params ) {
				return $this->attempt( $file['id'], $params );
			}
		);

		$this->assertFalse( $run['result'] );
		$this->assertSame( ReplaceController::ERROR_COPY_FAILED, $run['error'] );
		$this->assertContains( 'fileperms(): stat failed for ' . self::BASEDIR . '/2031/', $warnings );
		$this->assertDirectoryDoesNotExist( $this->disk( $folder ) );
		$this->assertSame( $file['files'], $this->namesIn( $this->month ), 'The current files are untouched.' );
		$this->assertTrue( file_exists( get_attached_file( $file['id'] ) ) );
	}

	/**
	 * Defect: the bulk (Bulk Enhance) cannot back up an image that is on a
	 * stream wrapper: BackupController::backup() answers false, because the
	 * image's file counts as missing for the module, so no item of a bulk
	 * run gets as far as the API result. Nothing is written or deleted.
	 *
	 * Fixed when backup() returns the relative backup path
	 * (`<yyyy>/<mm>/<name>`) and the copy is in the backup folder.
	 */
	public function test_the_bulk_backup_refuses_an_image_on_a_stream_wrapper_pinned_for_deferred_fix() {
		$file  = $this->imageOnTheWrapper();
		$image = BulkImage::getById( $file['id'] );
		$this->assertInstanceOf( BulkImage::class, $image, 'Precondition: the attachment is an image for the bulk.' );
		$this->assertTrue( file_exists( get_attached_file( $file['id'] ) ), 'Precondition: PHP finds the image through the wrapper.' );
		$this->assertSame( self::BASEDIR . '/EMR_Backups', untrailingslashit( BackupController::getBackupPath() ), 'Precondition: the backup folder is on the wrapper too.' );

		$this->assertFalse( $image->getFile()->exists() );
		$this->assertFalse( BackupController::backup( $image ) );
		$this->assertDirectoryDoesNotExist( $this->disk( self::BASEDIR . '/EMR_Backups' ) );
		$this->assertSame( $file['files'], $this->namesIn( $this->month ), 'The image and its sizes are untouched.' );
	}

	// ---------------------------------------------------------------------
	// What works: the module is told that the files are there.
	// ---------------------------------------------------------------------

	/** The filters a host can answer: array( hook, callback name or callable, accepted args ). */
	public function filtersThatMakeItWork() {
		return array(
			'emr/file/exists, answered by file_exists()' => array( 'emr/file/exists', 'existsAsPhpSays', 2 ),
			'emr/image/urltopath, answered true'         => array( 'emr/image/urltopath', '__return_true', 1 ),
		);
	}

	/**
	 * With one of the module's filters answered for the wrapper, "just
	 * replace the file" works on it: the file holds the uploaded bytes, the
	 * sizes are the ones of the new image, the old sizes are gone and no
	 * temporary file is left.
	 *
	 * @dataProvider filtersThatMakeItWork
	 */
	public function test_a_replace_on_a_stream_wrapper_works_once_a_filter_says_the_files_exist( $hook, $callback, $args ) {
		$this->addHook( $hook, is_callable( $callback ) ? $callback : array( $this, $callback ), 10, $args );
		$file = $this->imageOnTheWrapper();

		$run = $this->attempt( $file['id'], $this->flowParams( $file['id'], $this->tmpJpeg( 200, 100 ), 'upload.jpg' ) );

		$this->assertTrue( $run['result'] );
		$this->assertNull( $run['error'] );
		$this->assertSame( array( $file['base'] . '-150x100.jpg', $file['name'] ), $this->namesIn( $this->month ), 'The image and the one size of a 200x100 image; no temporary file.' );
		$this->assertSame( $run['upload_md5'], md5_file( $this->disk( $this->month . '/' . $file['name'] ) ) );
		$this->assertSame( $this->month . '/' . $file['name'], get_attached_file( $file['id'] ) );
		$metadata = wp_get_attachment_metadata( $file['id'] );
		$this->assertSame( 200, $metadata['width'] );
		$this->assertSame( array( 'thumbnail' ), array_keys( $metadata['sizes'] ) );
	}

	/**
	 * With `emr/file/exists` answered for the wrapper, "use the new file
	 * name and update all links" works on it: the new file and its size
	 * replace the old ones, the attachment and its guid follow, and the link
	 * in a post is rewritten.
	 */
	public function test_a_rename_on_a_stream_wrapper_works_once_the_exists_filter_answers_for_it() {
		$this->addHook( 'emr/file/exists', array( $this, 'existsAsPhpSays' ), 10, 2 );
		$file    = $this->imageOnTheWrapper();
		$old_url = wp_get_attachment_url( $file['id'] );
		$this->assertSame( 0, strpos( $old_url, 'http' ), 'Precondition: the URL is a regular one, not a wrapper path.' );
		$block = '<figure class="wp-block-image"><img src="%s" alt=""/></figure>';
		$post  = $this->makePost( sprintf( $block, $old_url ) );

		$base = 'emr-renamed-' . $this->token();
		$run  = $this->attempt( $file['id'], $this->flowParams( $file['id'], $this->tmpJpeg( 200, 100 ), $base . '.jpg', array( 'replace_type' => 'replace_and_search' ) ) );

		$this->assertTrue( $run['result'] );
		$this->assertNull( $run['error'] );
		$this->assertSame( array( $base . '-150x100.jpg', $base . '.jpg' ), $this->namesIn( $this->month ), 'The new image and its size; the old files and the temporary file are gone.' );
		$this->assertSame( $run['upload_md5'], md5_file( $this->disk( $this->month . '/' . $base . '.jpg' ) ) );
		$this->assertSame( $this->month . '/' . $base . '.jpg', get_attached_file( $file['id'] ) );

		$new_url = dirname( $old_url ) . '/' . $base . '.jpg';
		$this->assertSame( $new_url, get_post( $file['id'] )->guid );
		$this->assertSame( sprintf( $block, $new_url ), $this->rawContent( $post ) );
	}
}
