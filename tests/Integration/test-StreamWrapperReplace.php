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
 * run() copies the upload next to the target under a temporary name,
 * removes the current file and its sizes, and then moves the temporary copy
 * to the target. The filesystem module checks a path on a registered wrapper
 * with PHP's file functions (tests/Modules/test-FileSystemStreamWrapper.php),
 * so every step works through the wrapper: "just replace", "use the new file
 * name", a new folder (existing or not), a document, and the backup of the
 * bulk. The tests at the end show that a host which already answers one of
 * the module's filters for its wrapper keeps working.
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

	// ---------------------------------------------------------------------
	// Replaces on the wrapper.
	// ---------------------------------------------------------------------

	/** The replaces of the form: array( kind ). */
	public function replacesOfTheForm() {
		return array(
			'an image, same file name'   => array( 'replace' ),
			'an image, new file name'    => array( 'rename' ),
			'a document, same file name' => array( 'document' ),
		);
	}

	/**
	 * On a stream wrapper every replace of the form works: run() answers
	 * true without an error, the attached file holds the uploaded bytes, the
	 * old files are gone (unless the new file has the same name) and no
	 * staged `.tmp` file is left.
	 *
	 * @dataProvider replacesOfTheForm
	 */
	public function test_a_replace_on_a_stream_wrapper_replaces_the_file( $kind ) {
		$name = null;
		if ( 'document' === $kind ) {
			$file   = $this->documentOnTheWrapper();
			$name   = $file['name'];
			$params = $this->flowParams( $file['id'], $this->tmpText( "the new text, longer\n" ), $name );
			$expect = array( $name );
		} elseif ( 'rename' === $kind ) {
			$file   = $this->imageOnTheWrapper();
			$base   = 'emr-renamed-' . $this->token();
			$name   = $base . '.jpg';
			$params = $this->flowParams( $file['id'], $this->tmpJpeg( 200, 100 ), $name, array( 'replace_type' => 'replace_and_search' ) );
			$expect = array( $base . '-150x100.jpg', $name );
		} else {
			$file   = $this->imageOnTheWrapper();
			$name   = $file['name'];
			$params = $this->flowParams( $file['id'], $this->tmpJpeg( 200, 100 ), 'upload.jpg' );
			$expect = array( $file['base'] . '-150x100.jpg', $name );
		}

		$run = $this->attempt( $file['id'], $params );

		$this->assertTrue( $run['result'] );
		$this->assertNull( $run['error'] );
		$this->assertSame( $expect, $this->namesIn( $this->month ), 'The new file (and its size); the old files and the staged upload are gone.' );
		$this->assertSame( $run['upload_md5'], md5_file( $this->disk( $this->month . '/' . $name ) ) );
		$this->assertSame( $this->month . '/' . $name, get_attached_file( $file['id'] ) );
		if ( 'document' !== $kind ) {
			$this->assertSame( 200, wp_get_attachment_metadata( $file['id'] )['width'], 'The metadata is the one of the new image.' );
		}
	}

	/**
	 * A replace that moves the file to another folder of the uploads that
	 * exists: the new folder holds the image and its size, the old folder is
	 * empty, the attachment points to the new file.
	 */
	public function test_a_replace_into_another_existing_folder_on_a_stream_wrapper_moves_the_file() {
		$file   = $this->imageOnTheWrapper();
		$folder = self::BASEDIR . '/2032/06';
		$this->assertTrue( wp_mkdir_p( $folder ), 'Precondition: the new folder exists.' );
		$base = 'emr-moved-' . $this->token();

		$params = $this->flowParams(
			$file['id'],
			$this->tmpJpeg( 200, 100 ),
			$base . '.jpg',
			array(
				'replace_type' => 'replace_and_search',
				'new_location' => true,
				'location_dir' => '2032/06',
			)
		);
		$run    = $this->attempt( $file['id'], $params );

		$this->assertTrue( $run['result'] );
		$this->assertNull( $run['error'] );
		$this->assertSame( array(), $this->namesIn( $this->month ), 'The current files are gone from the old folder.' );
		$this->assertSame( array( $base . '-150x100.jpg', $base . '.jpg' ), $this->namesIn( $folder ), 'The new image and its size; no staged upload.' );
		$this->assertSame( $run['upload_md5'], md5_file( $this->disk( $folder . '/' . $base . '.jpg' ) ) );
		$this->assertSame( $folder . '/' . $base . '.jpg', get_attached_file( $file['id'] ) );
	}

	/**
	 * A replace into a folder of the uploads that does not exist yet: the
	 * folder is created through the wrapper, without a PHP warning, and holds
	 * the new image.
	 */
	public function test_a_replace_into_a_missing_folder_on_a_stream_wrapper_creates_the_folder() {
		$file   = $this->imageOnTheWrapper();
		$folder = self::BASEDIR . '/2031/05';
		$this->assertFalse( is_dir( $folder ), 'Precondition: the new folder does not exist.' );
		$base = 'emr-moved-' . $this->token();

		$params = $this->flowParams(
			$file['id'],
			$this->tmpJpeg( 200, 100 ),
			$base . '.jpg',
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

		$this->assertTrue( $run['result'] );
		$this->assertNull( $run['error'] );
		$this->assertSame( array(), $warnings );
		$this->assertDirectoryExists( $this->disk( $folder ) );
		$this->assertSame( array( $base . '-150x100.jpg', $base . '.jpg' ), $this->namesIn( $folder ) );
		$this->assertSame( array(), $this->namesIn( $this->month ), 'The current files are gone from the old folder.' );
		$this->assertSame( $folder . '/' . $base . '.jpg', get_attached_file( $file['id'] ) );
	}

	/**
	 * The bulk (Bulk Enhance) backs up an image on a stream wrapper:
	 * BackupController::backup() returns the relative backup path and the
	 * copy is in the backup folder on the wrapper; the image is untouched.
	 */
	public function test_the_bulk_backup_copies_an_image_on_a_stream_wrapper() {
		$file  = $this->imageOnTheWrapper();
		$image = BulkImage::getById( $file['id'] );
		$this->assertInstanceOf( BulkImage::class, $image, 'Precondition: the attachment is an image for the bulk.' );
		$this->assertSame( self::BASEDIR . '/EMR_Backups', untrailingslashit( BackupController::getBackupPath() ), 'Precondition: the backup folder is on the wrapper too.' );
		$this->assertDirectoryDoesNotExist( $this->disk( self::BASEDIR . '/EMR_Backups' ), 'Precondition: no backup folder yet.' );

		$this->assertTrue( $image->getFile()->exists() );
		$backup = BackupController::backup( $image );

		$subdir = ltrim( wp_upload_dir()['subdir'], '/' );
		$this->assertSame( $subdir . '/' . $file['name'], $backup );
		$this->assertSame(
			md5_file( $this->disk( $this->month . '/' . $file['name'] ) ),
			md5_file( $this->disk( self::BASEDIR . '/EMR_Backups/' . $backup ) ),
			'The backup is a copy of the image.'
		);
		$this->assertSame( $file['files'], $this->namesIn( $this->month ), 'The image and its sizes are untouched.' );
	}

	// ---------------------------------------------------------------------
	// A wrapper that refuses a file when it is closed (a remote file system).
	// ---------------------------------------------------------------------

	/**
	 * refuseOnClose() callback in the manner of the VIP File System: refuses
	 * a hidden file and a file of a type WordPress does not allow for uploads.
	 */
	public function refusesWhatUploadsWouldRefuse( $path ) {
		$name  = wp_basename( $path );
		$check = wp_check_filetype( $name );
		return '.' === $name[0] || empty( $check['ext'] );
	}

	/** refuseOnClose() callback: refuses the temporary copy of run(), whatever its name. */
	public function refusesTheStagedCopy( $path ) {
		return false !== strpos( wp_basename( $path ), 'emr-replace-' );
	}

	/**
	 * Wrapper paths opened for writing in a folder, in order. Other folders
	 * are left out: the debug log writes to its own folder of the uploads.
	 */
	private function writtenIn( $folder ) {
		$paths = array();
		foreach ( EMR_TestStreamWrapper::$written as $path ) {
			if ( dirname( $path ) === $folder ) {
				$paths[] = $path;
			}
		}
		return $paths;
	}

	/** The replaces on a file system that refuses what uploads would refuse: array( kind ). */
	public function replacesOnAFileSystemThatChecksTypes() {
		return array(
			'an image, same file name' => array( 'replace' ),
			'a document'               => array( 'document' ),
		);
	}

	/**
	 * A file system that refuses files of types WordPress does not allow for
	 * uploads, and hidden files, as the VIP File System does: "just replace"
	 * works, because run() writes its temporary copy as an `emr-replace-<id>`
	 * file with the target's extension. The file holds the uploaded bytes and
	 * no temporary copy is left.
	 *
	 * @dataProvider replacesOnAFileSystemThatChecksTypes
	 */
	public function test_a_replace_on_a_file_system_that_refuses_other_types_replaces_the_file( $kind ) {
		if ( 'document' === $kind ) {
			$file   = $this->documentOnTheWrapper();
			$params = $this->flowParams( $file['id'], $this->tmpText( "the new text, longer\n" ), $file['name'] );
			$expect = array( $file['name'] );
			$ext    = 'txt';
		} else {
			$file   = $this->imageOnTheWrapper();
			$params = $this->flowParams( $file['id'], $this->tmpJpeg( 200, 100 ), 'upload.jpg' );
			$expect = array( $file['base'] . '-150x100.jpg', $file['name'] );
			$ext    = 'jpg';
		}
		EMR_TestStreamWrapper::refuseOnClose( array( $this, 'refusesWhatUploadsWouldRefuse' ) );
		EMR_TestStreamWrapper::$written = array();

		$run = $this->attempt( $file['id'], $params );

		$this->assertTrue( $run['result'] );
		$this->assertNull( $run['error'] );
		$this->assertSame( $expect, $this->namesIn( $this->month ), 'The new file (and its size); no temporary copy is left.' );
		$this->assertSame( $run['upload_md5'], md5_file( $this->disk( $this->month . '/' . $file['name'] ) ) );
		$this->assertSame( $this->month . '/' . $file['name'], get_attached_file( $file['id'] ) );

		$written = $this->writtenIn( $this->month );
		$this->assertNotEmpty( $written, 'Precondition: the wrapper saw the writes in the target folder.' );
		$staged = $written[0];
		$this->assertMatchesRegularExpression( '/^emr-replace-[0-9a-f]+\.' . $ext . '$/', wp_basename( $staged ), 'The temporary copy has the extension of the target and no leading dot.' );
	}

	/**
	 * A file system that takes the bytes of the temporary copy and then
	 * refuses to store it: PHP's copy() answers true, but the copy is not
	 * there. run() checks the copy on the file system before it removes
	 * anything, so it ends with ERROR_COPY_FAILED and the attachment keeps
	 * its file, its sizes and its metadata.
	 */
	public function test_a_temporary_copy_the_file_system_refuses_keeps_the_current_file() {
		$file   = $this->imageOnTheWrapper();
		$id     = $file['id'];
		$meta   = wp_get_attachment_metadata( $id );
		$hashes = array();
		foreach ( $file['files'] as $name ) {
			$hashes[ $name ] = md5_file( $this->disk( $this->month . '/' . $name ) );
		}
		$params = $this->flowParams( $id, $this->tmpJpeg( 200, 100 ), 'upload.jpg' );
		EMR_TestStreamWrapper::refuseOnClose( array( $this, 'refusesTheStagedCopy' ) );
		EMR_TestStreamWrapper::$written = array();

		$run = $this->attempt( $id, $params );

		$written = $this->writtenIn( $this->month );
		$this->assertNotEmpty( $written, 'Precondition: run() wrote in the target folder through the wrapper.' );
		$this->assertTrue( $this->refusesTheStagedCopy( $written[0] ), 'Precondition: the first write there is the temporary copy, which the wrapper refused.' );
		$this->assertFalse( $run['result'] );
		$this->assertSame( ReplaceController::ERROR_COPY_FAILED, $run['error'] );
		$this->assertSame( $file['files'], $this->namesIn( $this->month ), 'The image and its sizes stay; no temporary copy is left.' );
		foreach ( $hashes as $name => $md5 ) {
			$this->assertSame( $md5, md5_file( $this->disk( $this->month . '/' . $name ) ), "$name is unchanged." );
		}
		$this->assertSame( $this->month . '/' . $file['name'], get_attached_file( $id ) );
		$this->assertSame( $meta, wp_get_attachment_metadata( $id ), 'The metadata stays.' );
	}

	// ---------------------------------------------------------------------
	// A host that answers one of the module's filters keeps working.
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
