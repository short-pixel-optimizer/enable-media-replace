<?php
/**
 * Tests for the filesystem module (FileModel, DirectoryModel) on a path
 * that lives on a PHP stream wrapper, as the uploads folder does on
 * WordPress VIP (`vip://wp-content/uploads`) or with a plugin that keeps
 * the uploads on `s3://` or `gs://`.
 *
 * The wrapper is EMR_TestStreamWrapper (tests/StreamWrapperTestDoubles.php):
 * `emrvip://<path>` is the file `<sandbox>/<path>` on disk, and every file
 * function is passed on to it. PHP and WordPress therefore read, write,
 * copy, rename and delete through the wrapper as on a regular folder; each
 * test proves that first, as its precondition, and then shows what the
 * module makes of the same path.
 *
 * The module takes every path that contains `://` for a URL
 * (FileSystemController::pathIsUrl()), and a URL that is not of this site
 * for a remote ("virtual") file that does not exist, unless a plugin
 * answers the `emr/image/urltopath` filter. The pinned tests below describe
 * what follows from that; the regular tests describe what works: writing to
 * the wrapper from a local file, and the two filters with which a host can
 * tell the module that the files are there.
 *
 * Every test works in its own sandbox under the system temp dir, removed in
 * tear_down(); the wrapper is unregistered and the filters a test adds are
 * removed there too.
 *
 * @package Enable_Media_Replace
 */

require_once dirname( __DIR__ ) . '/StreamWrapperTestDoubles.php';

use EnableMediaReplace\FileSystem\Model\File\DirectoryModel;
use EnableMediaReplace\FileSystem\Model\File\FileModel;

class FileSystemStreamWrapperTest extends WP_UnitTestCase {

	/** The uploads month folder, as a wrapper path. */
	const FOLDER = 'emrvip://wp-content/uploads/2026/12';

	/** @var string Sandbox directory behind the wrapper. */
	private $sandbox;

	/** @var array Filters added by the test: array( hook, callback, priority ). */
	private $added_filters = array();

	public function set_up() {
		parent::set_up();
		$this->sandbox = sys_get_temp_dir() . '/emr-streamwrapper-' . uniqid();
		mkdir( $this->sandbox . '/wp-content/uploads/2026/12', 0755, true );
		EMR_TestStreamWrapper::register( $this->sandbox );
		$this->assertTrue( wp_is_stream( self::FOLDER ), 'Precondition: WordPress knows the path as a stream.' );
		$this->assertTrue( is_dir( self::FOLDER ), 'Precondition: PHP sees the folder through the wrapper.' );
	}

	public function tear_down() {
		foreach ( $this->added_filters as $filter ) {
			remove_filter( $filter[0], $filter[1], $filter[2] );
		}
		$this->added_filters = array();
		EMR_TestStreamWrapper::unregister();
		if ( is_dir( $this->sandbox ) ) {
			$this->recursive_rmdir( $this->sandbox );
		}
		parent::tear_down();
	}

	private function recursive_rmdir( $dir ) {
		foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $name ) {
			$entry = $dir . '/' . $name;
			if ( is_dir( $entry ) ) {
				$this->recursive_rmdir( $entry );
			} else {
				unlink( $entry );
			}
		}
		rmdir( $dir );
	}

	private function add_test_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		add_filter( $hook, $callback, $priority, $args );
		$this->added_filters[] = array( $hook, $callback, $priority );
	}

	/**
	 * Writes a file through the wrapper and returns its wrapper path, after
	 * checking that PHP finds it there.
	 */
	private function make_stream_file( $name, $contents = 'on the wrapper' ) {
		$path = self::FOLDER . '/' . $name;
		$this->assertSame( strlen( $contents ), file_put_contents( $path, $contents ) );
		$this->assertTrue( file_exists( $path ) && is_file( $path ), 'Precondition: PHP finds the file through the wrapper.' );
		$this->assertSame( $contents, file_get_contents( $this->disk( $path ) ), 'Precondition: the bytes are on disk.' );
		return $path;
	}

	/** The file on disk behind a wrapper path. */
	private function disk( $path ) {
		return EMR_TestStreamWrapper::path( $path );
	}

	/** Writes a local file (not on the wrapper) and returns its path. */
	private function make_local_file( $name, $contents = 'local bytes' ) {
		$path = $this->sandbox . '/' . $name;
		file_put_contents( $path, $contents );
		return $path;
	}

	/** `emr/file/exists` callback: what PHP says for a path on the wrapper. */
	public function exists_as_php_says( $exists, $path ) {
		if ( is_string( $path ) && 0 === strpos( $path, EMR_TestStreamWrapper::SCHEME . '://' ) ) {
			return file_exists( $path ) && is_file( $path );
		}
		return $exists;
	}

	/**
	 * Runs a callback with PHP warnings collected instead of thrown, as they
	 * are in production, and returns array( result, messages ).
	 */
	private function with_warnings_collected( $callback ) {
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
	// What works.
	// ---------------------------------------------------------------------

	/**
	 * A local file is copied to the wrapper: only the source has to exist
	 * for the module, and PHP's copy() writes through the wrapper. This is
	 * the one step of a replace that works there.
	 */
	public function test_copy_from_a_local_file_to_a_stream_wrapper_writes_the_file() {
		$source = new FileModel( $this->make_local_file( 'upload.tmp', 'the new bytes' ) );
		$target = new FileModel( self::FOLDER . '/copied.txt' );

		$this->assertTrue( $source->copy( $target ) );
		$this->assertSame( 'the new bytes', file_get_contents( $this->disk( self::FOLDER . '/copied.txt' ) ) );
	}

	/** The module leaves the wrapper path as it is and reads the file through it. */
	public function test_file_on_a_stream_wrapper_keeps_its_path_and_is_read() {
		$path = $this->make_stream_file( 'read.txt', 'read me' );
		$file = new FileModel( $path );

		$this->assertSame( $path, $file->getFullPath() );
		$this->assertSame( 'read.txt', $file->getFileName() );
		$this->assertSame( 'read me', $file->getContents() );
	}

	/** An existing folder on the wrapper: its path, and check() accepts it. */
	public function test_existing_directory_on_a_stream_wrapper_is_accepted() {
		$directory = new DirectoryModel( self::FOLDER . '/some.jpg' );

		$this->assertSame( self::FOLDER . '/', $directory->getPath(), 'The file name is stripped, the wrapper path kept.' );
		$this->assertTrue( $directory->is_virtual() );
		$this->assertTrue( $directory->exists() );
		$this->assertTrue( $directory->check() );
	}

	/**
	 * A host can tell the module that the files of its wrapper are there:
	 * with `emr/file/exists` answered by PHP's own file_exists(), copy, move
	 * and delete work on the wrapper, and a missing file still counts as
	 * missing.
	 */
	public function test_the_file_exists_filter_makes_copy_move_and_delete_work_on_a_stream_wrapper() {
		$this->add_test_filter( 'emr/file/exists', array( $this, 'exists_as_php_says' ), 10, 2 );

		$path = $this->make_stream_file( 'staged.tmp', 'staged bytes' );
		$file = new FileModel( $path );
		$this->assertTrue( $file->exists() );
		$this->assertFalse( ( new FileModel( self::FOLDER . '/not-there.txt' ) )->exists(), 'A missing file is still missing.' );

		$this->assertTrue( $file->copy( new FileModel( self::FOLDER . '/copy.txt' ) ) );
		$this->assertSame( 'staged bytes', file_get_contents( $this->disk( self::FOLDER . '/copy.txt' ) ) );

		$this->assertTrue( $file->move( new FileModel( self::FOLDER . '/moved.txt' ) ) );
		$this->assertSame( 'staged bytes', file_get_contents( $this->disk( self::FOLDER . '/moved.txt' ) ) );
		$this->assertFileDoesNotExist( $this->disk( $path ), 'The source of the move is gone.' );

		$this->assertTrue( ( new FileModel( self::FOLDER . '/copy.txt' ) )->delete() );
		$this->assertFileDoesNotExist( $this->disk( self::FOLDER . '/copy.txt' ) );
	}

	/**
	 * The filter the offload integrations use, `emr/image/urltopath`: an
	 * answer of true makes the module take the file for existing, and a move
	 * on the wrapper works.
	 */
	public function test_the_urltopath_filter_makes_a_move_work_on_a_stream_wrapper() {
		$this->add_test_filter( 'emr/image/urltopath', '__return_true' );

		$path = $this->make_stream_file( 'staged.tmp', 'staged bytes' );
		$file = new FileModel( $path );
		$this->assertTrue( $file->is_virtual() );
		$this->assertTrue( $file->exists() );

		$this->assertTrue( $file->move( new FileModel( self::FOLDER . '/moved.txt' ) ) );
		$this->assertSame( 'staged bytes', file_get_contents( $this->disk( self::FOLDER . '/moved.txt' ) ) );
		$this->assertFileDoesNotExist( $this->disk( $path ) );
	}

	// ---------------------------------------------------------------------
	// Pinned defects.
	// ---------------------------------------------------------------------

	/**
	 * Defect: a file that is there on a stream wrapper counts as missing.
	 * The constructor takes the path for a URL (it contains `://`),
	 * UrlToPath() does not find the site's URL in it and, with no answer on
	 * `emr/image/urltopath`, sets the file to virtual, not existing and not
	 * readable; the size is -1 and the file is not writable.
	 *
	 * Fixed when a file on a registered local wrapper is checked with PHP's
	 * file functions: exists(), is_readable() and is_writable() are true and
	 * getFileSize() is the size on disk (14 here).
	 */
	public function test_existing_file_on_a_stream_wrapper_counts_as_missing_pinned_for_deferred_fix() {
		$file = new FileModel( $this->make_stream_file( 'here.txt', 'on the wrapper' ) );

		$this->assertTrue( $file->is_virtual() );
		$this->assertFalse( $file->exists() );
		$this->assertFalse( $file->is_readable() );
		$this->assertFalse( $file->is_writable() );
		$this->assertSame( -1, $file->getFileSize() );
		// What the module does not doubt: the path is a file, and it can be read.
		$this->assertTrue( $file->is_file() );
		$this->assertSame( 'on the wrapper', $file->getContents() );
	}

	/**
	 * Defect: after a copy that succeeded, the destination on the wrapper
	 * counts as missing. copy() resets the destination and reads its file
	 * info again, which sets it to "virtual, not existing" once more. Only a
	 * forced check, exists( true ), asks PHP and finds the file.
	 *
	 * Fixed when the destination of a successful copy exists without the
	 * check being forced.
	 */
	public function test_destination_on_a_stream_wrapper_counts_as_missing_after_a_successful_copy_pinned_for_deferred_fix() {
		$source = new FileModel( $this->make_local_file( 'upload.tmp', 'the new bytes' ) );
		$target = new FileModel( self::FOLDER . '/copied.txt' );

		$this->assertTrue( $source->copy( $target ), 'Precondition: the copy succeeds.' );
		$this->assertTrue( file_exists( self::FOLDER . '/copied.txt' ), 'Precondition: PHP finds the copy through the wrapper.' );

		$this->assertFalse( $target->exists() );
		$this->assertTrue( $target->exists( true ), 'A forced check asks PHP, which finds the file.' );
	}

	/** Targets of a copy from the wrapper: array( target path builder ). */
	public function copy_targets() {
		return array(
			'to the same stream wrapper' => array( 'stream' ),
			'to a local folder'          => array( 'local' ),
		);
	}

	/**
	 * Defect: copy() from a file on a stream wrapper is refused, whatever
	 * the target. copy() starts with "does the source exist", which is false
	 * (see above), so PHP's copy() is never tried and nothing is written.
	 *
	 * Fixed when copy() returns true and the target holds the bytes.
	 *
	 * @dataProvider copy_targets
	 */
	public function test_copy_from_a_stream_wrapper_is_refused_pinned_for_deferred_fix( $kind ) {
		$path   = $this->make_stream_file( 'source.txt', 'source bytes' );
		$target = ( 'stream' === $kind ) ? self::FOLDER . '/target.txt' : $this->sandbox . '/target.txt';
		$check  = ( 'stream' === $kind ) ? self::FOLDER . '/php-copy.txt' : $this->sandbox . '/php-copy.txt';
		$this->assertTrue( copy( $path, $check ), 'Precondition: PHP copies from the wrapper to this kind of target.' );
		$this->assertSame( 'source bytes', file_get_contents( $check ) );

		$this->assertFalse( ( new FileModel( $path ) )->copy( new FileModel( $target ) ) );
		$this->assertFalse( file_exists( $target ), 'Nothing is written.' );
		$this->assertSame( 'source bytes', file_get_contents( $this->disk( $path ) ), 'The source is untouched.' );
	}

	/**
	 * Defect: move() of a file on a stream wrapper is refused and the source
	 * stays where it is. move() is copy() and then delete(); the copy is
	 * refused as above. This is the step a replace fails on: the uploaded
	 * file is staged next to the target, on the wrapper, and then moved.
	 *
	 * Fixed when move() returns true, the target holds the bytes and the
	 * source is gone.
	 */
	public function test_move_on_a_stream_wrapper_is_refused_and_leaves_the_source_pinned_for_deferred_fix() {
		$path = $this->make_stream_file( '.emr-replace-1a2b3c.tmp', 'staged bytes' );
		$this->assertTrue( rename( $this->make_stream_file( 'php-a.txt' ), self::FOLDER . '/php-b.txt' ), 'Precondition: PHP renames on the wrapper.' );

		$this->assertFalse( ( new FileModel( $path ) )->move( new FileModel( self::FOLDER . '/image.jpg' ) ) );
		$this->assertFileDoesNotExist( $this->disk( self::FOLDER . '/image.jpg' ), 'The target is not written.' );
		$this->assertSame( 'staged bytes', file_get_contents( $this->disk( $path ) ), 'The source is left behind.' );
	}

	/**
	 * Defect: delete() of a file on a stream wrapper removes nothing and
	 * answers false. It only calls wp_delete_file() for a file that exists
	 * for the module, then finds the file still there.
	 *
	 * Fixed when delete() returns true and the file is gone.
	 */
	public function test_delete_on_a_stream_wrapper_leaves_the_file_pinned_for_deferred_fix() {
		$path  = $this->make_stream_file( 'delete-me.txt' );
		$other = $this->make_stream_file( 'php-delete.txt' );
		$this->assertTrue( unlink( $other ), 'Precondition: PHP deletes on the wrapper.' );
		$this->assertFileDoesNotExist( $this->disk( $other ) );

		$this->assertFalse( ( new FileModel( $path ) )->delete() );
		$this->assertFileExists( $this->disk( $path ) );
	}

	/**
	 * Defect: a folder that is not there on a stream wrapper counts as
	 * existing, so check() does not create it; on the way check() raises a
	 * PHP warning, because it asks the (missing) parent for its permissions.
	 * The constructor sets every `://` folder to "virtual, exists".
	 *
	 * Fixed when exists() is false for the missing folder and check()
	 * creates it without a warning.
	 */
	public function test_missing_directory_on_a_stream_wrapper_counts_as_existing_and_is_not_created_pinned_for_deferred_fix() {
		$folder = 'emrvip://wp-content/uploads/2031/05';
		$this->assertFalse( is_dir( $folder ), 'Precondition: the folder is not there.' );
		$this->assertTrue( mkdir( 'emrvip://wp-content/uploads/2032/06', 0755, true ), 'Precondition: PHP creates folders on the wrapper, parents included.' );
		$this->assertDirectoryExists( $this->disk( 'emrvip://wp-content/uploads/2032/06' ) );

		$directory = new DirectoryModel( $folder . '/' );
		$this->assertTrue( $directory->exists() );

		list( $checked, $warnings ) = $this->with_warnings_collected(
			function () use ( $directory ) {
				return $directory->check();
			}
		);

		$this->assertTrue( $checked );
		$this->assertSame( array( 'fileperms(): stat failed for emrvip://wp-content/uploads/2031/' ), $warnings );
		$this->assertDirectoryDoesNotExist( $this->disk( $folder ) );
	}
}
