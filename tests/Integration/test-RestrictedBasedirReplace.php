<?php
/**
 * Isolated integration tests: replacing files under PHP's open_basedir.
 *
 * Member of the `IntegrationIsolated` testsuite, listed last: the tests set
 * `open_basedir`, which PHP only allows to be tightened and never lets a
 * script restore, so nothing may run after them in the same PHP process.
 *
 * The setup is the one of a host whose web root is reached through a
 * symlink (a Synology, for example): the uploads folder is used under the
 * spelling of a symlink at the file system root, `/emr-uploads-<token>`,
 * while open_basedir lists the real folders only (the temp dir, WordPress,
 * the plugin, the test library and the system folders PHP needs). PHP
 * resolves the symlink and allows the files; the filesystem module's
 * fileIsRestricted() (FileModel and DirectoryModel) must come to the same
 * answer. The symlink can only be created at the root before open_basedir
 * is set, so it is made once per process; without the rights to make it
 * (the test container runs as root) the tests are skipped.
 *
 * The tests at the end put the uploads folder on a stream wrapper
 * (EMR_TestStreamWrapper, `emrvip://`), as on WordPress VIP. PHP does not
 * check a path on a userland wrapper against open_basedir; it checks the
 * local files the wrapper opens itself. The module's fileIsRestricted()
 * gives the same answer (FileSystemController::isStreamWrapperPath()), so a
 * replace on the wrapper works under open_basedir, and a wrapper that leads
 * outside open_basedir still reaches nothing there.
 *
 * @package Enable_Media_Replace
 */

require_once __DIR__ . '/ReplaceFlowHelpers.php';
require_once dirname( __DIR__ ) . '/StreamWrapperTestDoubles.php';

use EnableMediaReplace\Controller\ReplaceController;
use EnableMediaReplace\FileSystem\Model\File\DirectoryModel;
use EnableMediaReplace\FileSystem\Model\File\FileModel;

class RestrictedBasedirReplaceTest extends EMR_IntegrationTestCase {

	use EMR_ReplaceFlowHelpers;

	/** @var string|null The symlink to the uploads folder, made once per process. */
	private static $link = null;

	/** @var string|null The real (resolved) uploads folder. */
	private static $realBase = null;

	/** @var string|null The month folder a test creates, removed in tear_down(). */
	private $folder = null;

	/** @var string[] Files a test creates outside an attachment, removed in tear_down(). */
	private $extraFiles = array();

	/** The uploads folder on the stream wrapper. */
	const WRAPPER_BASEDIR = 'emrvip://wp-content/uploads';

	public function set_up() {
		parent::set_up();
		$this->flowSetUp();
		$this->restrict();
		add_filter( 'upload_dir', array( $this, 'uploadsThroughTheLink' ) );
	}

	public function tear_down() {
		remove_filter( 'emr/file/basedir_check', '__return_true' );
		$this->flowTearDown();
		remove_filter( 'upload_dir', array( $this, 'uploadsThroughTheLink' ) );
		foreach ( $this->extraFiles as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		$this->extraFiles = array();
		if ( null !== $this->folder && is_dir( $this->folder ) ) {
			$this->removeTree( $this->folder );
		}
		parent::tear_down();
		// Last: the base class removes attachments and files through the wrapper.
		remove_filter( 'upload_dir', array( $this, 'uploadsOnTheWrapper' ) );
		EMR_TestStreamWrapper::unregister();
	}

	public static function tear_down_after_class() {
		if ( null !== self::$link ) {
			@unlink( self::$link ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		parent::tear_down_after_class();
	}

	/**
	 * Makes the symlink and sets open_basedir, once per process (see the file
	 * header), then checks the state every test relies on.
	 */
	private function restrict() {
		if ( null === self::$link ) {
			$this->assertSame( '', (string) ini_get( 'open_basedir' ), 'Precondition: no open_basedir yet.' );
			$upload         = wp_upload_dir();
			self::$realBase = realpath( $upload['basedir'] );
			$this->assertIsString( self::$realBase, 'Precondition: the uploads folder exists.' );

			$link = '/emr-uploads-' . $this->token();
			if ( ! @symlink( self::$realBase, $link ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$this->markTestSkipped( 'Needs a symlink at the file system root, outside every open_basedir entry; the test container runs as root.' );
			}
			self::$link = $link;

			$entries = array( get_temp_dir(), ABSPATH, WP_CONTENT_DIR, dirname( __DIR__, 2 ), '/usr', '/etc', '/dev', '/proc' );
			if ( is_string( getenv( 'WP_TESTS_DIR' ) ) && '' !== getenv( 'WP_TESTS_DIR' ) ) {
				$entries[] = getenv( 'WP_TESTS_DIR' );
			}
			$entries = array_values( array_unique( array_filter( array_map( 'realpath', $entries ) ) ) );
			$this->assertNotFalse( ini_set( 'open_basedir', implode( PATH_SEPARATOR, $entries ) ) ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		$this->assertNotSame( '', (string) ini_get( 'open_basedir' ) );
		foreach ( explode( PATH_SEPARATOR, ini_get( 'open_basedir' ) ) as $entry ) {
			$this->assertStringNotContainsString( $entry, self::$link, 'Precondition: no entry appears in the symlink\'s spelling, so comparing the text would count it as restricted.' );
		}
		$this->assertSame( self::$realBase, realpath( self::$link ), 'Precondition: PHP resolves the symlink to the uploads folder.' );
	}

	/** `upload_dir` callback: the uploads folder under the symlink's spelling. */
	public function uploadsThroughTheLink( $upload ) {
		$upload['basedir'] = self::$link;
		$upload['path']    = self::$link . $upload['subdir'];
		return $upload;
	}

	/** fileIsRestricted() of a fresh model, through reflection. */
	private function restricted( $model ) {
		$class = new ReflectionClass( $model );
		if ( $class->hasProperty( 'is_restricted' ) && $model instanceof FileModel ) {
			$property = $class->getProperty( 'is_restricted' );
			$property->setAccessible( true );
			$property->setValue( $model, null ); // no cached verdict
		}
		$method = $class->getMethod( 'fileIsRestricted' );
		$method->setAccessible( true );
		return $method->invoke( $model, (string) $model );
	}

	/**
	 * An image of 2017/02 in the uploads folder (under the symlink's
	 * spelling), shown in a post.
	 *
	 * @return array Keys: id, old, old_url, block, parent.
	 */
	private function imageInAPost() {
		$old          = '1079_emr-restricted-' . $this->token() . '.jpg';
		$this->folder = self::$realBase . '/2017/02';
		$this->assertDirectoryDoesNotExist( $this->folder, 'Precondition: the test owns the 2017/02 folder.' );

		$parent = self::factory()->post->create( array( 'post_date' => '2017-02-10 10:00:00', 'post_content' => 'x' ) );
		$source = $this->makeJpeg( $this->tempDir() . '/' . $old, 400, 300 );
		$bits   = wp_upload_bits( $old, null, file_get_contents( $source ), '2017/02' );
		$this->assertFalse( $bits['error'] );
		$this->assertSame( self::$link . '/2017/02/' . $old, $bits['file'], 'Precondition: WordPress writes through the symlink.' );
		$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'restricted', 'post_status' => 'inherit', 'guid' => $bits['url'] ), $bits['file'], $parent );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $bits['file'] ) );
		$this->uploadedAttachments[] = $id;
		$old_url = wp_get_attachment_url( $id );
		$this->assertSame( '2017/02/' . $old, get_post_meta( $id, '_wp_attached_file', true ), 'Precondition: the attached file.' );
		$this->assertCount( 3, glob( $this->folder . '/*.jpg' ), 'Precondition: the image and two sizes.' );

		$block = '<figure class="wp-block-image size-full"><img src="%s" alt="" class="wp-image-' . $id . '"/></figure>';
		wp_update_post( array( 'ID' => $parent, 'post_content' => sprintf( $block, $old_url ) ) );
		$this->assertSame( sprintf( $block, $old_url ), $this->rawContent( $parent ), 'Precondition: the post shows the image.' );

		return array(
			'id'      => $id,
			'old'     => $old,
			'old_url' => $old_url,
			'block'   => $block,
			'parent'  => $parent,
			'source'  => $source,
		);
	}

	/**
	 * Renames the image ("use the new file name, and update all links").
	 *
	 * @return array imageInAPost() plus new, result, error.
	 */
	private function renameTheImage() {
		$run        = $this->imageInAPost();
		$run['new'] = '1076_emr-restricted-' . $this->token() . '.jpg';

		$controller = new ReplaceController( $run['id'] );
		$params     = $this->flowParams( $run['id'], $this->tmpUpload( $run['source'] ), $run['new'], array( 'replace_type' => 'replace_and_search' ) );
		$this->assertTrue( $controller->setupParams( $params ), 'setupParams() accepts the target.' );
		$run['result'] = $controller->run();
		$run['error']  = $controller->returnLastError();
		return $run;
	}

	/**
	 * The module follows the symlink as PHP does: an existing file and a file
	 * that does not exist yet under the symlink are allowed, a path outside
	 * every entry and a relative path are not, and the filter still decides
	 * last.
	 */
	public function test_file_is_restricted_follows_symlinks_like_php() {
		$name = 'emr-restricted-check-' . $this->token() . '.txt';
		file_put_contents( self::$realBase . '/' . $name, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->extraFiles[] = self::$realBase . '/' . $name;

		$this->assertFalse( $this->restricted( new FileModel( self::$link . '/' . $name ) ), 'An existing file under the symlink.' );
		$this->assertFalse( $this->restricted( new FileModel( self::$link . '/emr-missing-' . $this->token() . '/new.jpg' ) ), 'A file and folder that do not exist yet.' );
		$this->assertTrue( $this->restricted( new FileModel( '/var/emr-outside-' . $this->token() . '.jpg' ) ), 'A path outside every entry.' );
		$this->assertTrue( $this->restricted( new FileModel( 'wp-content/uploads/emr-relative.jpg' ) ), 'A relative path.' );

		$this->assertFalse( $this->restricted( new DirectoryModel( self::$link . '/' ) ), 'The uploads folder under the symlink.' );
		$this->assertTrue( $this->restricted( new DirectoryModel( '/var/' ) ), 'A folder outside every entry.' );

		$linked = new DirectoryModel( self::$link . '/' . $name );
		$this->assertSame( self::$link . '/', $linked->getPath(), 'The file name is stripped from the folder.' );
		$this->assertTrue( $linked->exists() );
		$this->assertTrue( ( new FileModel( self::$link . '/' . $name ) )->exists() );

		add_filter( 'emr/file/basedir_check', '__return_true' );
		$this->assertTrue( $this->restricted( new FileModel( self::$link . '/' . $name ) ), 'The filter has the last word.' );
	}

	/**
	 * The folder of a file is its folder: the new file lands next to the old
	 * one, the old files are removed and the attachment points to the new
	 * file.
	 */
	public function test_a_rename_in_a_symlinked_uploads_folder_puts_the_new_file_in_the_folder_of_the_old_one() {
		$run = $this->renameTheImage();

		$this->assertTrue( $run['result'] );
		$this->assertNull( $run['error'] );

		$this->assertFileDoesNotExist( $this->folder . '/' . $run['old'] );
		$this->assertTrue( is_file( $this->folder . '/' . $run['new'] ), 'The new image is a file in the folder.' );
		$base = pathinfo( $run['new'], PATHINFO_FILENAME );
		$this->assertSame(
			array( $base . '-150x150.jpg', $base . '-300x225.jpg', $base . '.jpg' ),
			array_values( array_diff( scandir( $this->folder ), array( '.', '..' ) ) ),
			'The new image and its two sizes, nothing else (no temporary copy).'
		);
		$this->assertSame( '2017/02/' . $run['new'], get_post_meta( $run['id'], '_wp_attached_file', true ) );
	}

	/** The guid and the links in posts are the URL of the new file. */
	public function test_a_rename_in_a_symlinked_uploads_folder_points_the_links_to_the_new_file() {
		$run = $this->renameTheImage();

		$this->assertTrue( $run['result'] );
		$this->assertNull( $run['error'] );
		$this->assertTrue( is_file( $this->folder . '/' . $run['new'] ), 'Sentinel: the new image is there to link to.' );

		$url = dirname( $run['old_url'] ) . '/' . $run['new'];
		$this->assertSame( $url, get_post( $run['id'] )->guid );
		$this->assertSame( sprintf( $run['block'], $url ), $this->rawContent( $run['parent'] ) );
	}

	/**
	 * When the module counts the target folder as outside open_basedir (here
	 * through its filter), run() stops before it copies or removes anything:
	 * ERROR_DESTINATION_FAIL, and the files, the attachment and the post stay
	 * as they were.
	 */
	public function test_a_replace_into_a_folder_the_module_counts_as_restricted_changes_nothing() {
		$run    = $this->imageInAPost();
		$before = scandir( $this->folder );
		$new    = '1076_emr-restricted-' . $this->token() . '.jpg';

		$controller = new ReplaceController( $run['id'] );
		$params     = $this->flowParams( $run['id'], $this->tmpUpload( $run['source'] ), $new, array( 'replace_type' => 'replace_and_search' ) );
		$this->assertTrue( $controller->setupParams( $params ), 'setupParams() accepts the target.' );
		add_filter( 'emr/file/basedir_check', '__return_true' );
		$result = $controller->run();
		remove_filter( 'emr/file/basedir_check', '__return_true' );

		$this->assertFalse( $result );
		$this->assertSame( ReplaceController::ERROR_DESTINATION_FAIL, $controller->returnLastError() );
		$this->assertSame( 21, $controller->returnLastError() );
		$this->assertSame( $before, scandir( $this->folder ), 'Nothing is added or removed in the folder.' );
		$this->assertSame( '2017/02/' . $run['old'], get_post_meta( $run['id'], '_wp_attached_file', true ) );
		$this->assertSame( $run['old_url'], get_post( $run['id'] )->guid );
		$this->assertSame( sprintf( $run['block'], $run['old_url'] ), $this->rawContent( $run['parent'] ) );
	}

	// ---------------------------------------------------------------------
	// The uploads folder on a stream wrapper.
	// ---------------------------------------------------------------------

	/** `upload_dir` callback: the uploads folder on the wrapper, the URLs unchanged. */
	public function uploadsOnTheWrapper( $upload ) {
		$upload['basedir'] = self::WRAPPER_BASEDIR;
		$upload['path']    = self::WRAPPER_BASEDIR . $upload['subdir'];
		return $upload;
	}

	/**
	 * Moves the uploads folder to the wrapper, whose root is a temporary
	 * folder inside open_basedir, and returns the month folder (a wrapper path).
	 */
	private function uploadsOnAStreamWrapper() {
		$root = $this->tempDir();
		mkdir( $root . '/wp-content/uploads', 0755, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		EMR_TestStreamWrapper::register( $root );
		remove_filter( 'upload_dir', array( $this, 'uploadsThroughTheLink' ) );
		add_filter( 'upload_dir', array( $this, 'uploadsOnTheWrapper' ) );

		$upload = wp_upload_dir();
		$this->assertSame( self::WRAPPER_BASEDIR . $upload['subdir'], $upload['path'], 'Precondition: the uploads are on the wrapper.' );
		$this->assertTrue( wp_mkdir_p( $upload['path'] ), 'Precondition: WordPress creates the month folder through the wrapper.' );
		return $upload['path'];
	}

	/** Sorted names of what is on disk in a folder given as a wrapper path. */
	private function namesOnTheWrapper( $folder ) {
		$names = array_values( array_diff( scandir( EMR_TestStreamWrapper::path( $folder ) ), array( '.', '..' ) ) );
		sort( $names );
		return $names;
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

	/**
	 * A path on a registered stream wrapper is not restricted: the file and
	 * its folder exist for the module, as they do for PHP. A `file://` path
	 * outside open_basedir is still restricted: PHP checks it as a local file.
	 */
	public function test_a_path_on_a_stream_wrapper_is_not_restricted() {
		$month = $this->uploadsOnAStreamWrapper();
		$name  = 'emr-restricted-stream-' . $this->token() . '.txt';
		file_put_contents( EMR_TestStreamWrapper::path( $month . '/' . $name ), 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertTrue( is_file( $month . '/' . $name ), 'Precondition: PHP reaches the file through the wrapper.' );

		$file = new FileModel( $month . '/' . $name );
		$this->assertFalse( $file->is_virtual() );
		$this->assertFalse( $this->restricted( $file ), 'A file on the wrapper.' );
		$this->assertTrue( $file->exists() );

		$folder = new DirectoryModel( $month . '/' );
		$this->assertFalse( $this->restricted( $folder ), 'A folder on the wrapper.' );
		$this->assertTrue( $folder->exists() );

		$this->assertFalse( $this->restricted( new FileModel( $month . '/emr-missing-' . $this->token() . '/new.jpg' ) ), 'A file and folder that do not exist yet.' );

		$this->assertTrue( $this->restricted( new FileModel( 'file:///var/emr-outside-' . $this->token() . '.jpg' ) ), 'A file:// path outside every entry.' );
	}

	/**
	 * A wrapper that leads outside open_basedir reaches nothing there: the
	 * module lets PHP answer, and PHP refuses the local file the wrapper
	 * opens. `/var` is outside every entry (see restrict()).
	 */
	public function test_a_stream_wrapper_that_leads_outside_open_basedir_reaches_nothing() {
		foreach ( explode( PATH_SEPARATOR, ini_get( 'open_basedir' ) ) as $entry ) {
			$this->assertStringStartsNotWith( '/var', $entry, 'Precondition: /var is outside every entry.' );
		}
		EMR_TestStreamWrapper::register( '/var' );

		list( $folder, $warnings ) = $this->withWarningsCollected(
			function () {
				$folder = new DirectoryModel( 'emrvip://lib/' );
				return array( $this->restricted( $folder ), $folder->exists(), is_dir( 'emrvip://lib' ) );
			}
		);

		$this->assertSame( array( false, false, false ), $folder, 'Not restricted for the module, yet missing: PHP refuses /var/lib inside the wrapper.' );
		$this->assertNotEmpty( $warnings );
		foreach ( $warnings as $warning ) {
			$this->assertStringContainsString( 'open_basedir restriction in effect', $warning );
		}
	}

	/**
	 * Under open_basedir, a replace on a stream wrapper works: "just
	 * replace" and "use the new file name" put the new file in the folder,
	 * the old files and the staged upload are gone.
	 *
	 * @dataProvider replacesOnTheWrapper
	 */
	public function test_a_replace_on_a_stream_wrapper_works_under_open_basedir( $kind ) {
		$month = $this->uploadsOnAStreamWrapper();
		$base  = 'emr-restricted-stream-' . $this->token();
		$id    = $this->uploadJpeg( $base . '.jpg', 400, 300 );
		$this->assertSame( $month . '/' . $base . '.jpg', get_attached_file( $id ), 'Precondition: the attached file is a wrapper path.' );
		$this->assertSame( array( $base . '-150x150.jpg', $base . '-300x225.jpg', $base . '.jpg' ), $this->namesOnTheWrapper( $month ), 'Precondition: the image and its two sizes.' );

		if ( 'rename' === $kind ) {
			$newBase = 'emr-renamed-' . $this->token();
			$name    = $newBase . '.jpg';
			$params  = $this->flowParams( $id, $this->tmpJpeg( 200, 100 ), $name, array( 'replace_type' => 'replace_and_search' ) );
		} else {
			$newBase = $base;
			$name    = $base . '.jpg';
			$params  = $this->flowParams( $id, $this->tmpJpeg( 200, 100 ), 'upload.jpg' );
		}
		$md5 = md5_file( $params['uploadFile'] );

		$controller = new ReplaceController( $id );
		$this->assertTrue( $controller->setupParams( $params ), 'setupParams() resolves a target.' );
		$result = $controller->run();

		$this->assertTrue( $result );
		$this->assertNull( $controller->returnLastError() );
		$this->assertSame( array( $newBase . '-150x100.jpg', $name ), $this->namesOnTheWrapper( $month ) );
		$this->assertSame( $md5, md5_file( EMR_TestStreamWrapper::path( $month . '/' . $name ) ) );
		$this->assertSame( $month . '/' . $name, get_attached_file( $id ) );
	}

	/** The replaces of replace_on_a_stream_wrapper: array( kind ). */
	public function replacesOnTheWrapper() {
		return array(
			'same file name' => array( 'replace' ),
			'new file name'  => array( 'rename' ),
		);
	}

	/**
	 * Under open_basedir, a replace into a folder of the wrapper that does
	 * not exist yet creates the folder, without a warning, and moves the
	 * image there.
	 */
	public function test_a_replace_into_a_missing_folder_on_a_stream_wrapper_works_under_open_basedir() {
		$month = $this->uploadsOnAStreamWrapper();
		$base  = 'emr-restricted-stream-' . $this->token();
		$id    = $this->uploadJpeg( $base . '.jpg', 400, 300 );
		$this->assertSame( $month . '/' . $base . '.jpg', get_attached_file( $id ), 'Precondition: the attached file is a wrapper path.' );
		$folder = self::WRAPPER_BASEDIR . '/2031/05';
		$this->assertFalse( is_dir( $folder ), 'Precondition: the new folder does not exist.' );
		$newBase = 'emr-moved-' . $this->token();

		$params = $this->flowParams(
			$id,
			$this->tmpJpeg( 200, 100 ),
			$newBase . '.jpg',
			array(
				'replace_type' => 'replace_and_search',
				'new_location' => true,
				'location_dir' => '2031/05',
			)
		);
		$controller = new ReplaceController( $id );
		$this->assertTrue( $controller->setupParams( $params ), 'setupParams() resolves a target.' );

		list( $result, $warnings ) = $this->withWarningsCollected(
			function () use ( $controller ) {
				return $controller->run();
			}
		);

		$this->assertTrue( $result );
		$this->assertNull( $controller->returnLastError() );
		$this->assertSame( array(), $warnings );
		$this->assertSame( array( $newBase . '-150x100.jpg', $newBase . '.jpg' ), $this->namesOnTheWrapper( $folder ) );
		$this->assertSame( array(), $this->namesOnTheWrapper( $month ), 'The current files are gone from the old folder.' );
		$this->assertSame( $folder . '/' . $newBase . '.jpg', get_attached_file( $id ) );
	}
}
