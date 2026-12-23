<?php
/**
 * Tests for the protection of the log file: LoggerUtils and the parts of
 * ShortPixelLogger that create, guard and output the log.
 *
 * Every test works on a fresh logger in a sandbox directory; tear_down()
 * puts the shared instance back. The Apache rules themselves are not
 * exercised, only that they are written: the container has no web server.
 *
 * @package Enable_Media_Replace
 */

use EnableMediaReplace\ShortPixelLogger\LoggerUtils;
use EnableMediaReplace\ShortPixelLogger\ShortPixelLogger;

require_once dirname( __DIR__ ) . '/StreamWrapperTestDoubles.php';

class LogProtectionTest extends WP_UnitTestCase {

	/** @var ShortPixelLogger The shared logger before the test. */
	private $saved_instance;

	/** @var array Snapshot of $_REQUEST. */
	private $saved_request;

	/** @var string Previous error_log ini value. */
	private $saved_error_log;

	/** @var string Existing parent directory, without trailing slash. */
	private $sandbox;

	/** @var ShortPixelLogger The logger under test. */
	private $logger;

	public function set_up() {
		parent::set_up();
		$this->saved_request   = $_REQUEST;
		$this->saved_error_log = ini_get( 'error_log' );
		$this->sandbox         = sys_get_temp_dir() . '/emr-logprotect-' . uniqid();
		mkdir( $this->sandbox );
		ini_set( 'error_log', $this->sandbox . '/php-errors.txt' );

		$this->saved_instance = $this->instance_property()->getValue();
		$this->instance_property()->setValue( null, null );
		$this->logger = ShortPixelLogger::getInstance();
		$this->log_in_as( 'administrator' );
	}

	private function log_in_as( $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	public function tear_down() {
		$this->close_log();
		$this->instance_property()->setValue( null, $this->saved_instance );
		ini_set( 'error_log', $this->saved_error_log );
		$_REQUEST = $this->saved_request;
		wp_set_current_user( 0 );
		$this->remove_dir( $this->sandbox );
		parent::tear_down();
	}

	private function instance_property() {
		$ref = new ReflectionProperty( ShortPixelLogger::class, 'instance' );
		$ref->setAccessible( true );
		return $ref;
	}

	private function close_log() {
		$ref = new ReflectionProperty( ShortPixelLogger::class, 'logFile' );
		$ref->setAccessible( true );
		$handle = $ref->getValue( $this->logger );
		if ( is_resource( $handle ) ) {
			fclose( $handle );
		}
		$ref->setValue( $this->logger, null );
	}

	private function remove_dir( $dir ) {
		foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $name ) {
			is_dir( $dir . '/' . $name ) ? $this->remove_dir( $dir . '/' . $name ) : unlink( $dir . '/' . $name );
		}
		rmdir( $dir );
	}

	/** Runs a file the way a direct request does and returns all output. */
	private function run_php( $path ) {
		exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -d error_reporting=-1 ' . escapeshellarg( $path ) . ' 2>&1', $output, $status );
		$this->assertSame( 0, $status, implode( "\n", $output ) );
		return implode( "\n", $output );
	}

	/** Calls the entry point and returns array( result, output ). */
	private function output_log( $key ) {
		ob_start();
		$result = ShortPixelLogger::outputLog( $key );
		return array( $result, ob_get_clean() );
	}

	/** Calls the AJAX callback and returns array( output, die message, die args ). */
	private function call_ajax() {
		$died    = array();
		$handler = function () use ( &$died ) {
			return function ( $message, $title, $args ) use ( &$died ) {
				$died = array( $message, $args );
				throw new RuntimeException( 'died' );
			};
		};
		add_filter( 'wp_die_handler', $handler );
		ob_start();
		try {
			do_action( 'wp_ajax_EnableMediaReplace-log' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		} finally {
			$output = ob_get_clean();
			remove_filter( 'wp_die_handler', $handler );
		}
		$this->assertCount( 2, $died, 'The callback ends the request.' );
		return array( $output, $died[0], $died[1] );
	}

	/**
	 * @dataProvider provide_paths
	 */
	public function test_the_log_path_always_gets_a_php_extension( $given, $expected ) {
		$this->assertSame( $expected, LoggerUtils::ensurePhpExtension( $given ) );
	}

	public function provide_paths() {
		return array(
			'no extension'       => array( '/up.dir/emr_log', '/up.dir/emr_log.php' ),
			'other extension'    => array( '/up/a.log', '/up/a.log.php' ),
			'php already'        => array( '/up/a.php', '/up/a.php' ),
			'upper case'         => array( '/up/a.PHP', '/up/a.PHP.php' ),
			'php in the middle'  => array( '/up/a.php.txt', '/up/a.php.txt.php' ),
		);
	}

	public function test_a_missing_log_directory_is_created_with_htaccess_log_and_key() {
		$this->logger->setLogPath( $this->sandbox . '/log/current' );

		$this->assertSame( $this->sandbox . '/log/current.php', ShortPixelLogger::getLogPath() );
		$this->assertSame(
			array( '.htaccess', 'current-key.php', 'current.php' ),
			array_values( array_diff( scandir( $this->sandbox . '/log' ), array( '.', '..' ) ) )
		);
		$this->assertStringContainsString( 'Require all denied', file_get_contents( $this->sandbox . '/log/.htaccess' ) );
		$this->assertStringContainsString( 'Deny from all', file_get_contents( $this->sandbox . '/log/.htaccess' ) );
	}

	/** An existing directory can be the uploads directory: denying it would block all media. */
	public function test_an_existing_directory_gets_no_htaccess() {
		$this->logger->setLogPath( $this->sandbox . '/current' );

		$this->assertFileExists( $this->sandbox . '/current.php' );
		$this->assertFileDoesNotExist( $this->sandbox . '/.htaccess' );
	}

	/** Missing parents are created too; only the log directory itself is denied, not its parents. */
	public function test_missing_parents_are_created_and_only_the_log_directory_gets_htaccess() {
		$this->logger->setLogPath( $this->sandbox . '/a/b/current' );

		$this->assertSame( $this->sandbox . '/a/b/current.php', ShortPixelLogger::getLogPath() );
		$this->assertFileExists( $this->sandbox . '/a/b/current.php' );
		$this->assertFileExists( $this->sandbox . '/a/b/.htaccess' );
		$this->assertFileDoesNotExist( $this->sandbox . '/a/.htaccess' );
		$this->assertSame( array( 'b' ), array_values( array_diff( scandir( $this->sandbox . '/a' ), array( '.', '..' ) ) ) );
	}

	/** A directory that cannot be created, here because a parent is a plain file, is reported to the PHP error log. */
	public function test_a_directory_that_cannot_be_created_logs_the_reason() {
		file_put_contents( $this->sandbox . '/a', 'not a directory' );

		$this->logger->setLogPath( $this->sandbox . '/a/b/current' );

		$this->assertFalse( is_dir( $this->sandbox . '/a' ) );
		$this->assertSame( 'not a directory', file_get_contents( $this->sandbox . '/a' ) );
		$this->assertStringContainsString( 'Log Directory creation failed : ' . $this->sandbox . '/a/b', file_get_contents( $this->sandbox . '/php-errors.txt' ) );
	}

	/** Logged PHP, valid or broken, is neither executed nor parsed. */
	public function test_direct_execution_of_log_and_key_prints_nothing() {
		$this->logger->setLogPath( $this->sandbox . '/current' );
		ShortPixelLogger::addError( 'secret <?php echo "executed"; ?> <?php broken ( syntax' );

		$this->assertStringContainsString( 'executed', file_get_contents( $this->sandbox . '/current.php' ), 'Sentinel: the line is in the file.' );
		$this->assertSame( '', $this->run_php( $this->sandbox . '/current.php' ) );
		$this->assertSame( '', $this->run_php( $this->sandbox . '/current-key.php' ) );
	}

	public function test_reopening_the_log_keeps_one_guard_the_lines_and_the_key() {
		$path = $this->sandbox . '/current.php';
		$this->logger->setLogPath( $path );
		ShortPixelLogger::addError( 'first line' );
		$key = LoggerUtils::readKey( $path );
		$this->close_log();
		$this->logger->setLogPath( $path );
		ShortPixelLogger::addError( 'second line' );

		$contents = file_get_contents( $path );
		$this->assertStringStartsWith( '<?php exit();', $contents );
		$this->assertSame( 1, substr_count( $contents, '<?php' ) );
		$this->assertStringContainsString( 'first line', $contents );
		$this->assertStringContainsString( 'second line', $contents );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $key );
		$this->assertSame( $key, LoggerUtils::readKey( $path ) );
	}

	public function test_a_php_file_without_the_guard_is_never_written_or_printed() {
		$path = $this->sandbox . '/real.php';
		file_put_contents( $path, '<?php return 1;' );

		$this->logger->setLogPath( $path );
		ShortPixelLogger::addError( 'not here' );

		$this->assertSame( '<?php return 1;', file_get_contents( $path ) );
		$this->assertStringContainsString( 'has no exit() guard', file_get_contents( $this->sandbox . '/php-errors.txt' ) );
		$this->assertFalse( LoggerUtils::printLogFile( $path ) );
	}

	public function test_every_log_file_has_its_own_key() {
		$one = LoggerUtils::getUniqueKey( $this->sandbox . '/one.php' );
		$two = LoggerUtils::getUniqueKey( $this->sandbox . '/two.php' );

		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $one );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $two );
		$this->assertNotSame( $one, $two );
	}

	public function test_outputLog_prints_the_log_without_the_guard_for_the_right_key() {
		$this->logger->setLogPath( $this->sandbox . '/current' );
		ShortPixelLogger::addError( 'logged line' );

		list( $result, $output ) = $this->output_log( LoggerUtils::readKey( ShortPixelLogger::getLogPath() ) );

		$this->assertTrue( $result );
		$this->assertStringStartsWith( '[ ', $output );
		$this->assertStringContainsString( 'logged line', $output );
	}

	public function test_outputLog_refuses_any_other_key() {
		$this->logger->setLogPath( $this->sandbox . '/current' );
		ShortPixelLogger::addError( 'logged line' );

		foreach ( array( '', str_repeat( 'a', 32 ), array( 'x' ), null, true ) as $key ) {
			$this->assertSame( array( false, '' ), $this->output_log( $key ) );
		}
	}

	/** Without a key file an empty key must not match, and asking must not create one. */
	public function test_outputLog_refuses_an_empty_key_when_there_is_no_key_file() {
		$this->logger->setLogPath( $this->sandbox . '/current' );
		unlink( $this->sandbox . '/current-key.php' );

		$this->assertSame( array( false, '' ), $this->output_log( '' ) );
		$this->assertFileDoesNotExist( $this->sandbox . '/current-key.php' );
	}

	public function test_the_ajax_action_outputs_the_log_for_the_right_key() {
		$this->logger->setLogPath( $this->sandbox . '/current' );
		ShortPixelLogger::addError( 'over ajax' );
		$_REQUEST['key'] = LoggerUtils::readKey( ShortPixelLogger::getLogPath() );

		list( $output, $message ) = $this->call_ajax();

		$this->assertStringContainsString( 'over ajax', $output );
		$this->assertSame( '', $message );
	}

	public function test_the_ajax_action_answers_403_for_a_wrong_or_missing_key() {
		$this->logger->setLogPath( $this->sandbox . '/current' );
		ShortPixelLogger::addError( 'over ajax' );

		foreach ( array( null, 'wrong', array( 'x' ) ) as $key ) {
			$_REQUEST['key'] = $key;
			list( $output, $message, $args ) = $this->call_ajax();
			$this->assertSame( '', $output );
			$this->assertSame( 'Access denied', $message );
			$this->assertSame( 403, $args['response'] );
		}
	}

	public function test_the_debug_box_links_to_the_ajax_action_with_the_key() {
		$_REQUEST['SHORTPIXEL_DEBUG'] = 'true';
		$this->instance_property()->setValue( null, null );
		$this->logger = ShortPixelLogger::getInstance();
		$this->logger->setLogPath( $this->sandbox . '/current' );
		$this->logger->initView();

		ob_start();
		$this->logger->loadView();
		$html = ob_get_clean();
		wp_dequeue_script( 'jquery-ui-draggable' );

		$url = admin_url( 'admin-ajax.php' ) . '?action=EnableMediaReplace-log&key=' . LoggerUtils::readKey( ShortPixelLogger::getLogPath() ) . '&SHORTPIXEL_DEBUG=1';
		$this->assertSame( $url, ShortPixelLogger::getLogUrl() );
		$this->assertStringContainsString( "href='" . esc_url( $url ) . "'", $html );
	}

	/** The constant activates logging without a user check, so reading needs its own. */
	public function test_the_right_key_is_not_enough_without_an_administrator() {
		$this->logger->setLogPath( $this->sandbox . '/current' );
		ShortPixelLogger::addError( 'logged line' );
		$key             = LoggerUtils::readKey( ShortPixelLogger::getLogPath() );
		$_REQUEST['key'] = $key;
		$this->assertTrue( $this->output_log( $key )[0], 'Sentinel: an administrator can read it.' );
		$this->assertNotSame( '', ShortPixelLogger::getLogUrl() );

		$this->log_in_as( 'editor' );
		$this->assertSame( array( false, '' ), $this->output_log( $key ) );
		$this->assertSame( '', ShortPixelLogger::getLogUrl() );
		$this->assertSame( 403, $this->call_ajax()[2]['response'] );

		wp_set_current_user( 0 );
		$this->assertSame( array( false, '' ), $this->output_log( $key ) );
		$this->assertFalse( has_action( 'wp_ajax_nopriv_EnableMediaReplace-log' ) );
	}

	public function test_getLogUrl_is_empty_without_a_log() {
		$this->assertSame( '', ShortPixelLogger::getLogUrl() );
	}

	public function test_deleteLog_removes_log_key_and_directory_and_stops_writing() {
		$this->logger->setLogPath( $this->sandbox . '/log/current' );
		ShortPixelLogger::addError( 'logged line' );
		$this->assertFileExists( $this->sandbox . '/log/current.php' );

		$this->assertTrue( ShortPixelLogger::deleteLog() );
		ShortPixelLogger::addError( 'after the delete' );

		$this->assertFileDoesNotExist( $this->sandbox . '/log' );
		$this->assertTrue( ShortPixelLogger::deleteLog(), 'Nothing left to delete is fine.' );
	}

	/** On deactivation debugging is usually off and no path is set. */
	public function test_deleteLog_takes_the_path_the_consumer_uses() {
		$this->logger->setLogPath( $this->sandbox . '/log/current' );
		$this->close_log();
		$this->instance_property()->setValue( null, null );
		$this->logger = ShortPixelLogger::getInstance();

		$this->assertTrue( ShortPixelLogger::deleteLog( $this->sandbox . '/log/current' ) );
		$this->assertFileDoesNotExist( $this->sandbox . '/log' );
	}

	public function test_deleteLog_without_a_path_does_not_let_the_default_log_come_back() {
		$sandbox = $this->sandbox;
		add_filter(
			'upload_dir',
			function ( $dirs ) use ( $sandbox ) {
				$dirs['basedir'] = $sandbox;
				return $dirs;
			}
		);
		LoggerUtils::getUniqueKey( $sandbox . '/EnableMediaReplace.log.php' );

		$this->assertTrue( ShortPixelLogger::deleteLog() );
		ShortPixelLogger::addError( 'after the delete' );

		$this->assertSame( array(), glob( $sandbox . '/EnableMediaReplace*' ) );
		$this->assertFileExists( $sandbox, 'A directory the logger did not create stays.' );
	}

	public function test_deleteLog_keeps_other_files_and_their_directory() {
		$this->logger->setLogPath( $this->sandbox . '/log/current' );
		file_put_contents( $this->sandbox . '/log/other.txt', 'x' );

		$this->assertTrue( ShortPixelLogger::deleteLog() );

		$this->assertFileDoesNotExist( $this->sandbox . '/log/current.php' );
		$this->assertFileDoesNotExist( $this->sandbox . '/log/current-key.php' );
		$this->assertFileExists( $this->sandbox . '/log/other.txt' );
		$this->assertFileExists( $this->sandbox . '/log/.htaccess', 'The directory stays protected.' );
	}

	/** The uploads directory can be on a stream wrapper (`vip://`, `s3://`), where PHP refuses file locks. */
	public function test_the_log_works_on_a_stream_wrapper() {
		EMR_TestStreamWrapper::register( $this->sandbox );
		try {
			$this->logger->setLogPath( 'emrvip://log/current' );
			ShortPixelLogger::addError( 'on the wrapper' );
			$key = LoggerUtils::readKey( ShortPixelLogger::getLogPath() );

			$this->assertFileDoesNotExist( $this->sandbox . '/php-errors.txt', 'Nothing is reported.' );
			$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $key );
			list( $result, $output ) = $this->output_log( $key );
			$this->assertTrue( $result );
			$this->assertStringContainsString( 'on the wrapper', $output );
			$this->assertTrue( ShortPixelLogger::deleteLog() );
			$this->assertFileDoesNotExist( $this->sandbox . '/log' );
		} finally {
			$this->close_log();
			EMR_TestStreamWrapper::unregister();
		}
	}

	public function test_deleteLog_refuses_a_php_file_without_the_guard() {
		$path = $this->sandbox . '/real.php';
		file_put_contents( $path, '<?php return 1;' );

		$this->assertFalse( ShortPixelLogger::deleteLog( $path ) );
		$this->assertFileExists( $path );
	}
}
