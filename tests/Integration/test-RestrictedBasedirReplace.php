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
 * @package Enable_Media_Replace
 */

require_once __DIR__ . '/ReplaceFlowHelpers.php';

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
}
