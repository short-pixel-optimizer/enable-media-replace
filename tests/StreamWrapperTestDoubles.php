<?php
/**
 * A stream wrapper that stands in for an uploads folder which is not a
 * regular folder on the server, as on WordPress VIP (`vip://wp-content/uploads`)
 * or with a plugin that keeps the uploads on `s3://` or `gs://`.
 *
 * Not a test file (no `test-` prefix, so PHPUnit does not collect it); each
 * test file that needs it requires it.
 *
 * `emrvip://<path>` is the file `<root>/<path>` on disk, where the root is a
 * folder the test hands to EMR_TestStreamWrapper::register(). Every file
 * function PHP and WordPress use on an uploads folder is passed on to that
 * file: open, read, write, seek, stat, unlink, rename, mkdir, rmdir, the
 * directory listing and touch / chmod. So whatever works on the folder works
 * through the wrapper, and a test can look at the result on disk with the
 * plain file functions (EMR_TestStreamWrapper::path()).
 *
 * EMR_TestStreamWrapper::refuseOnClose() makes the wrapper behave like a
 * remote file system that uploads a file when it is closed and can refuse
 * it then (the VIP File System refuses types WordPress does not allow for
 * uploads): the bytes are written, PHP's copy() answers true, and the file
 * is not there afterwards. EMR_TestStreamWrapper::$written lists every path
 * opened for writing.
 *
 * @package Enable_Media_Replace
 */

if ( ! class_exists( 'EMR_TestStreamWrapper', false ) ) {

	/**
	 * The `emrvip://` wrapper.
	 */
	class EMR_TestStreamWrapper {

		const SCHEME = 'emrvip';

		/** @var string|null The folder on disk behind `emrvip://`, without trailing slash. */
		private static $root = null;

		/**
		 * @var callable|null Called with the wrapper path of a file that was
		 *                    opened for writing, when it is closed; a true
		 *                    answer removes the file, as a refused upload.
		 */
		private static $refuse = null;

		/** @var string[] Wrapper paths opened for writing, in order. */
		public static $written = array();

		/** @var string|null Wrapper path of the open file, when it is open for writing. */
		private $writing = null;

		/** @var resource|null Set by PHP. */
		public $context;

		/** @var resource|null The open file. */
		private $handle = null;

		/** @var resource|null The open directory. */
		private $dir = null;

		/**
		 * Registers the wrapper on a folder on disk.
		 *
		 * @param string $root An existing folder.
		 */
		public static function register( $root ) {
			self::unregister();
			self::$root = rtrim( $root, '/' );
			stream_wrapper_register( self::SCHEME, __CLASS__ );
		}

		/** Unregisters the wrapper, when it is registered. */
		public static function unregister() {
			if ( in_array( self::SCHEME, stream_get_wrappers(), true ) ) {
				stream_wrapper_unregister( self::SCHEME );
			}
			self::$root    = null;
			self::$refuse  = null;
			self::$written = array();
		}

		/**
		 * Refuses to keep the files a callback names, when they are closed
		 * after a write.
		 *
		 * @param callable|null $callback Gets the wrapper path, answers true to refuse. Null keeps every file.
		 */
		public static function refuseOnClose( $callback ) {
			self::$refuse = $callback;
		}

		/**
		 * The file on disk behind a wrapper path.
		 *
		 * @param string $uri `emrvip://a/b.jpg`.
		 * @return string `<root>/a/b.jpg`.
		 */
		public static function path( $uri ) {
			return self::$root . '/' . ltrim( substr( $uri, strlen( self::SCHEME . '://' ) ), '/' );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors

		public function stream_open( $uri, $mode, $options, &$opened_path ) {
			$handle = @fopen( self::path( $uri ), $mode );
			if ( false === $handle ) {
				return false;
			}
			$this->handle = $handle;
			if ( strpbrk( $mode, 'waxc+' ) ) {
				$this->writing   = $uri;
				self::$written[] = $uri;
			}
			return true;
		}

		public function stream_read( $count ) {
			return fread( $this->handle, $count );
		}

		public function stream_write( $data ) {
			return fwrite( $this->handle, $data );
		}

		public function stream_eof() {
			return feof( $this->handle );
		}

		public function stream_tell() {
			return ftell( $this->handle );
		}

		public function stream_seek( $offset, $whence = SEEK_SET ) {
			return 0 === fseek( $this->handle, $offset, $whence );
		}

		public function stream_flush() {
			return fflush( $this->handle );
		}

		public function stream_close() {
			fclose( $this->handle );
			$this->handle = null;
			if ( null !== $this->writing && null !== self::$refuse && call_user_func( self::$refuse, $this->writing ) ) {
				@unlink( self::path( $this->writing ) );
			}
			$this->writing = null;
		}

		public function stream_stat() {
			return fstat( $this->handle );
		}

		public function stream_lock( $operation ) {
			return true;
		}

		public function stream_truncate( $size ) {
			return ftruncate( $this->handle, $size );
		}

		public function stream_set_option( $option, $arg1, $arg2 ) {
			return false;
		}

		/**
		 * No file descriptor to hand out, as with the wrappers of object
		 * storage. Without this method PHP warns when finfo_file() (through
		 * wp_get_image_mime()) opens a file on the wrapper.
		 */
		public function stream_cast( $cast_as ) {
			return false;
		}

		public function stream_metadata( $uri, $option, $value ) {
			$path = self::path( $uri );
			if ( STREAM_META_TOUCH === $option ) {
				return empty( $value ) ? touch( $path ) : touch( $path, $value[0], isset( $value[1] ) ? $value[1] : $value[0] );
			}
			if ( STREAM_META_ACCESS === $option ) {
				return chmod( $path, $value );
			}
			return false;
		}

		public function url_stat( $uri, $flags ) {
			$path = self::path( $uri );
			if ( ! file_exists( $path ) ) {
				return false;
			}
			return ( $flags & STREAM_URL_STAT_LINK ) ? @lstat( $path ) : @stat( $path );
		}

		public function unlink( $uri ) {
			return @unlink( self::path( $uri ) );
		}

		public function rename( $from, $to ) {
			return @rename( self::path( $from ), self::path( $to ) );
		}

		public function mkdir( $uri, $mode, $options ) {
			return @mkdir( self::path( $uri ), $mode, (bool) ( $options & STREAM_MKDIR_RECURSIVE ) );
		}

		public function rmdir( $uri, $options ) {
			return @rmdir( self::path( $uri ) );
		}

		public function dir_opendir( $uri, $options ) {
			$dir = @opendir( self::path( $uri ) );
			if ( false === $dir ) {
				return false;
			}
			$this->dir = $dir;
			return true;
		}

		public function dir_readdir() {
			return readdir( $this->dir );
		}

		public function dir_rewinddir() {
			rewinddir( $this->dir );
			return true;
		}

		public function dir_closedir() {
			closedir( $this->dir );
			$this->dir = null;
			return true;
		}

		// phpcs:enable
	}
}
