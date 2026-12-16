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
 * FileSystemController::pathIsUrl() takes a path on a registered stream
 * wrapper for a file system path, not for a URL, unless the wrapper is one
 * of PHP's own (http, ftp, phar, data, ...). The models then check such a
 * path with PHP's file functions, which go through the wrapper: files that
 * are there exist, files and folders that are not are missing, and copy,
 * move, delete and DirectoryModel::check() work on it. A host that answers
 * `emr/file/exists` for its wrapper keeps working.
 *
 * Every test works in its own sandbox under the system temp dir, removed in
 * tear_down(); the wrapper is unregistered and the filters a test adds are
 * removed there too.
 *
 * @package Enable_Media_Replace
 */

require_once dirname( __DIR__ ) . '/StreamWrapperTestDoubles.php';

use EnableMediaReplace\FileSystem\Controller\FileSystemController;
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

	/** Paths and what pathIsUrl() makes of them: array( path, is URL ). */
	public function paths_and_urls() {
		return array(
			'registered wrapper'       => array( 'emrvip://wp-content/uploads/2026/12/a.jpg', false ),
			'unregistered scheme'      => array( 'emrgone://wp-content/uploads/a.jpg', true ),
			'http'                     => array( 'http://example.org/wp-content/uploads/a.jpg', true ),
			'https'                    => array( 'https://example.org/wp-content/uploads/a.jpg', true ),
			'protocol relative'        => array( '//example.org/wp-content/uploads/a.jpg', true ),
			'ftp (PHP wrapper)'        => array( 'ftp://example.org/a.jpg', true ),
			'phar (PHP wrapper)'       => array( 'phar:///tmp/archive.phar/a.jpg', true ),
			'data (PHP wrapper)'       => array( 'data://text/plain;base64,QQ==', true ),
			'php (PHP wrapper)'        => array( 'php://memory', true ),
			'compress.zlib (PHP wrapper)' => array( 'compress.zlib:///tmp/a.gz', true ),
			'local path'               => array( '/var/www/wp-content/uploads/a.jpg', false ),
		);
	}

	/**
	 * pathIsUrl() answers false only for a registered wrapper that is not one
	 * of PHP's own: a web, ftp or PHP-internal path stays a URL, and so does
	 * a scheme nobody registered. phar:// in particular must stay a URL, so
	 * that the models never hand it to file_exists().
	 *
	 * @dataProvider paths_and_urls
	 */
	public function test_path_is_url_tells_a_registered_wrapper_from_a_url( $path, $is_url ) {
		$this->assertNotContains( 'emrgone', stream_get_wrappers(), 'Precondition: the scheme is not registered.' );
		$this->assertSame( $is_url, ( new FileSystemController() )->pathIsUrl( $path ) );
	}

	/**
	 * A local file is copied to the wrapper: PHP's copy() writes through the
	 * wrapper.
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

	/**
	 * An existing folder on the wrapper: its path, a folder of the file
	 * system (not virtual), and check() accepts it.
	 */
	public function test_existing_directory_on_a_stream_wrapper_is_accepted() {
		$directory = new DirectoryModel( self::FOLDER . '/some.jpg' );

		$this->assertSame( self::FOLDER . '/', $directory->getPath(), 'The file name is stripped, the wrapper path kept.' );
		$this->assertFalse( $directory->is_virtual() );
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
	 * `emr/image/urltopath`, the filter of the offload integrations, is for
	 * URLs; a path on a registered wrapper is not one, so the filter is not
	 * asked and cannot declare the file missing (false is its "missing"
	 * answer). The file exists and a move on the wrapper works.
	 */
	public function test_the_urltopath_filter_is_not_asked_for_a_path_on_a_stream_wrapper() {
		$asked = array();
		$this->add_test_filter(
			'emr/image/urltopath',
			function ( $result, $url ) use ( &$asked ) {
				$asked[] = $url;
				return false;
			},
			10,
			2
		);

		$path = $this->make_stream_file( 'staged.tmp', 'staged bytes' );
		$file = new FileModel( $path );
		$this->assertFalse( $file->is_virtual() );
		$this->assertTrue( $file->exists() );

		$this->assertTrue( $file->move( new FileModel( self::FOLDER . '/moved.txt' ) ) );
		$this->assertSame( 'staged bytes', file_get_contents( $this->disk( self::FOLDER . '/moved.txt' ) ) );
		$this->assertFileDoesNotExist( $this->disk( $path ) );
		$this->assertSame( array(), $asked, 'The filter was not asked.' );
	}

	/**
	 * A file that is there on a stream wrapper is a file of the file system:
	 * not virtual, it exists, can be read and written, and its size is the
	 * size on disk.
	 */
	public function test_existing_file_on_a_stream_wrapper_exists() {
		$file = new FileModel( $this->make_stream_file( 'here.txt', 'on the wrapper' ) );

		$this->assertFalse( $file->is_virtual() );
		$this->assertTrue( $file->exists() );
		$this->assertTrue( $file->is_readable() );
		$this->assertTrue( $file->is_writable() );
		$this->assertSame( 14, $file->getFileSize() );
		$this->assertTrue( $file->is_file() );
		$this->assertSame( 'on the wrapper', $file->getContents() );
	}

	/** A file that is not there on a stream wrapper is missing. */
	public function test_missing_file_on_a_stream_wrapper_is_missing() {
		$this->assertFalse( file_exists( self::FOLDER . '/not-there.txt' ), 'Precondition: the file is not there.' );
		$file = new FileModel( self::FOLDER . '/not-there.txt' );

		$this->assertFalse( $file->is_virtual() );
		$this->assertFalse( $file->exists() );
	}

	/**
	 * After a copy to the wrapper, the destination exists without the check
	 * being forced.
	 */
	public function test_destination_on_a_stream_wrapper_exists_after_a_successful_copy() {
		$source = new FileModel( $this->make_local_file( 'upload.tmp', 'the new bytes' ) );
		$target = new FileModel( self::FOLDER . '/copied.txt' );

		$this->assertTrue( $source->copy( $target ), 'Precondition: the copy succeeds.' );
		$this->assertTrue( file_exists( self::FOLDER . '/copied.txt' ), 'Precondition: PHP finds the copy through the wrapper.' );

		$this->assertTrue( $target->exists() );
	}

	/** Targets of a copy from the wrapper: array( target path builder ). */
	public function copy_targets() {
		return array(
			'to the same stream wrapper' => array( 'stream' ),
			'to a local folder'          => array( 'local' ),
		);
	}

	/**
	 * copy() from a file on a stream wrapper writes the target, on the
	 * wrapper or in a local folder, and leaves the source as it is.
	 *
	 * @dataProvider copy_targets
	 */
	public function test_copy_from_a_stream_wrapper_writes_the_target( $kind ) {
		$path   = $this->make_stream_file( 'source.txt', 'source bytes' );
		$target = ( 'stream' === $kind ) ? self::FOLDER . '/target.txt' : $this->sandbox . '/target.txt';
		$this->assertFalse( file_exists( $target ), 'Precondition: the target is not there.' );

		$this->assertTrue( ( new FileModel( $path ) )->copy( new FileModel( $target ) ) );
		$this->assertSame( 'source bytes', file_get_contents( $target ) );
		$this->assertSame( 'source bytes', file_get_contents( $this->disk( $path ) ), 'The source is untouched.' );
	}

	/**
	 * move() of a file on a stream wrapper: the target holds the bytes and
	 * the source is gone. This is the step of a replace that moves the
	 * staged upload to the target.
	 */
	public function test_move_on_a_stream_wrapper_moves_the_file() {
		$path = $this->make_stream_file( '.emr-replace-1a2b3c.tmp', 'staged bytes' );

		$this->assertTrue( ( new FileModel( $path ) )->move( new FileModel( self::FOLDER . '/image.jpg' ) ) );
		$this->assertSame( 'staged bytes', file_get_contents( $this->disk( self::FOLDER . '/image.jpg' ) ) );
		$this->assertFileDoesNotExist( $this->disk( $path ), 'The source is gone.' );
	}

	/** delete() of a file on a stream wrapper removes it and answers true. */
	public function test_delete_on_a_stream_wrapper_removes_the_file() {
		$path = $this->make_stream_file( 'delete-me.txt' );

		$this->assertTrue( ( new FileModel( $path ) )->delete() );
		$this->assertFileDoesNotExist( $this->disk( $path ) );
	}

	/**
	 * A folder that is not there on a stream wrapper is missing, and check()
	 * creates it, parents included, without a PHP warning.
	 */
	public function test_missing_directory_on_a_stream_wrapper_is_created_by_check() {
		$folder = 'emrvip://wp-content/uploads/2031/05';
		$this->assertFalse( is_dir( $folder ), 'Precondition: the folder is not there.' );
		$this->assertFalse( is_dir( 'emrvip://wp-content/uploads/2031' ), 'Precondition: its parent is not there either.' );

		$directory = new DirectoryModel( $folder . '/' );
		$this->assertFalse( $directory->is_virtual() );
		$this->assertFalse( $directory->exists() );

		list( $checked, $warnings ) = $this->with_warnings_collected(
			function () use ( $directory ) {
				return $directory->check();
			}
		);

		$this->assertTrue( $checked );
		$this->assertSame( array(), $warnings );
		$this->assertDirectoryExists( $this->disk( $folder ) );
		$this->assertTrue( $directory->exists() );
	}
}
