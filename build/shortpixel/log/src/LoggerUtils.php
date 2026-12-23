<?php
/**
 * Helpers of the log module.
 *
 * @package EnableMediaReplace\ShortPixelLogger
 */
declare(strict_types=1);
namespace EnableMediaReplace\ShortPixelLogger;

if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}


/**
 * Static helpers of ShortPixelLogger: formatting, and keeping the log file
 * unreadable for anyone who requests it directly.
 *
 * Protection of a log file:
 * - it is a PHP file that starts with GUARD, so a direct request prints
 *   nothing on any server;
 * - a directory created by the logger gets a .htaccess that denies access;
 * - a random key in a guarded file next to the log is the password for
 *   ShortPixelLogger::outputLog().
 *
 * Fires no hooks and registers none.
 *
 * Bundling: the build tool rewrites the namespace; nothing else in this file
 * depends on the consuming plugin.
 */
class LoggerUtils
{
  /**
   * First line of the log file and the key file.
   *
   * exit() ends a direct request. __halt_compiler() keeps PHP from parsing
   * what follows: without it, logged text that contains a PHP tag is compiled
   * and can raise a parse error that shows part of the log.
   *
   * @var string
   */
  const GUARD = "<?php exit(); __halt_compiler(); ?>\n";

  /**
   * Contents of the .htaccess file in a directory created by the logger, for
   * Apache 2.4 and 2.2.
   *
   * @var string
   */
  const HTACCESS = "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
    . "<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n";

  /**
   * Formats a byte count with a `K`/`M`/`G`/`T` suffix.
   *
   * @param int $size      Bytes.
   * @param int $precision Decimals to keep.
   * @return string Formatted size, or '0' for zero or a non-finite result.
   */
  public static function formatBytes($size, $precision = 2): string
  {
    $base = log($size, 1024);
    $suffixes = array('', 'K', 'M', 'G', 'T');

    if (0 === $size) {
      return '0';
    }

    $calculation = pow(1024, $base - floor($base));
    if (is_nan($calculation)) {
      return '0';
    }

    $rounded_number = round($calculation, $precision); 

    $formattedString = $rounded_number . ' ' . $suffixes[intval(floor($base))]; 

    return $formattedString; 
  }

    /**
   * Converts a php.ini size such as `256M` to bytes.
   *
   * Recognises the `K`, `M` and `G` suffixes; a bare number is returned as
   * is.
   *
   * @param string $s Size with optional unit suffix.
   * @return int Bytes.
   */
  public static function unitToInt($s): int
  {
    return (int)preg_replace_callback('/(\-?\d+)(.?)/', function ($m) {
      return $m[1] * pow(1024, strpos('BKMG', $m[2]));
    }, strtoupper($s));
  }

  /**
   * Returns the path with a `.php` extension, adding it when missing.
   *
   * The comparison is case-sensitive on purpose: servers commonly map only
   * the lower-case extension to PHP and would serve `log.PHP` as text.
   *
   * @param string $logPath Absolute path of the log file.
   * @return string
   */
  public static function ensurePhpExtension(string $logPath): string
  {
    return ('php' === pathinfo($logPath, PATHINFO_EXTENSION)) ? $logPath : $logPath . '.php';
  }

  /**
   * Returns the path of the file that holds the key of a log file:
   * `<log name>-key.php`, next to the log.
   *
   * One key per log file, because several plugins can keep their log in the
   * same directory.
   *
   * @param string $logPath Absolute path of the log file, with extension.
   * @return string
   */
  public static function getKeyPath(string $logPath): string
  {
    return preg_replace('/\.php$/', '', $logPath) . '-key.php';
  }

  /**
   * Reads the key of a log file. Never creates one.
   *
   * @param string $logPath Absolute path of the log file, with extension.
   * @return string 32 hexadecimal characters, or an empty string when there
   *                is no valid key.
   */
  public static function readKey(string $logPath): string
  {
    $keyPath = self::getKeyPath($logPath);
    if (! is_file($keyPath) || ! is_readable($keyPath)) {
      return '';
    }

    $contents = (string) file_get_contents($keyPath);
    if (0 !== strpos($contents, self::GUARD)) {
      return '';
    }

    $key = trim(substr($contents, strlen(self::GUARD)));
    return (1 === preg_match('/^[a-f0-9]{32}$/', $key)) ? $key : '';
  }

  /**
   * Returns the key of a log file, creating the key file on first use.
   *
   * The key is random, not derived from the path or the site, and the file
   * carries the same guard as the log, so it cannot be read over HTTP either.
   *
   * @param string $logPath Absolute path of the log file, with extension.
   * @return string The key, or an empty string when it could not be stored.
   */
  public static function getUniqueKey(string $logPath): string
  {
    $key = self::readKey($logPath);
    if ('' !== $key) {
      return $key;
    }

    $contents = self::GUARD . bin2hex(random_bytes(16)) . PHP_EOL;
    if (false === @file_put_contents(self::getKeyPath($logPath), $contents)) {
      error_log('ShortpixelLogger: Log key could not be written : ' . self::getKeyPath($logPath));
      return '';
    }

    return self::readKey($logPath);
  }

  /**
   * Creates the log directory, with any missing parents, and secures it.
   *
   * The new directories get the permissions of the nearest existing parent,
   * whatever the umask is, so that a web server and a WP-CLI user that share
   * the uploads directory through its group can both write their log. Only the
   * log directory itself gets a .htaccess, not the parents.
   *
   * @param string $dirPath Absolute path of the directory.
   * @return bool False when the directory could not be created or secured.
   */
  public static function createLogDir(string $dirPath): bool
  {
    // Silenced: directly under a stream wrapper root wp_mkdir_p() also runs chmod() on a path that does not exist.
    if (false === @wp_mkdir_p($dirPath)) {
      clearstatcache();
      return is_dir($dirPath); // a parallel request can have created it.
    }

    return self::secureDir($dirPath);
  }

  /**
   * Denies direct access to the directory on Apache with a .htaccess file.
   *
   * Only for a directory that is dedicated to logs: called on the uploads
   * directory itself this would block all media. An existing .htaccess is
   * left alone.
   *
   * @param string $dirPath Absolute path of the directory.
   * @return bool True when the .htaccess file is in place.
   */
  private static function secureDir(string $dirPath): bool
  {
    $path = $dirPath . '/.htaccess';
    if (file_exists($path)) {
      return true;
    }

    return false !== @file_put_contents($path, self::HTACCESS);
  }

  /**
   * Deletes a log file and its key, and the directory when it was created by
   * createLogDir() and nothing else is left in it.
   *
   * Only files that start with the guard are deleted, so a wrong path cannot
   * remove a real PHP file.
   *
   * @param string $logPath Absolute path of the log file, with extension.
   * @return bool False when a file could not be deleted or has no guard.
   */
  public static function deleteLogFiles(string $logPath): bool
  {
    $deleted = true;
    foreach (array($logPath, self::getKeyPath($logPath)) as $path) {
      if (! file_exists($path)) {
        continue;
      }
      $start = is_file($path) ? @file_get_contents($path, false, null, 0, strlen(self::GUARD)) : false;
      if (self::GUARD !== $start || false === @unlink($path)) {
        error_log('ShortpixelLogger: Log file could not be deleted : ' . $path);
        $deleted = false;
      }
    }

    self::removeLogDir(dirname($logPath));

    return $deleted;
  }

  /**
   * Removes a directory that holds nothing but the .htaccess of secureDir().
   *
   * That file marks a directory as created by the logger; any other directory,
   * such as the uploads directory, is left alone.
   *
   * @param string $dirPath Absolute path of the directory.
   * @return void
   */
  private static function removeLogDir(string $dirPath)
  {
    $htaccess = $dirPath . '/.htaccess';
    $entries = is_dir($dirPath) ? @scandir($dirPath) : false;

    if (false === $entries || array('.htaccess') !== array_values(array_diff($entries, array('.', '..')))) {
      return;
    }

    if (self::HTACCESS === @file_get_contents($htaccess) && @unlink($htaccess)) {
      @rmdir($dirPath);
    }
  }

  /**
   * Opens a log file for appending and makes sure it starts with the guard.
   *
   * A new or empty file gets the guard. A file with other contents that does
   * not start with it is refused: logged data would be executable there, and
   * the path may point at a real PHP file. No locking: two first requests can
   * both write the guard, which is harmless because the first one ends PHP.
   *
   * @param string $logPath Absolute path of the log file, with extension.
   * @return resource|false Stream in append mode, or false.
   */
  public static function openLogFile(string $logPath)
  {
    $file = fopen($logPath, 'a+');
    if (false === $file) {
      return false;
    }

    $stat = fstat($file);
    if (0 === $stat['size']) {
      $guarded = (strlen(self::GUARD) === fwrite($file, self::GUARD));
      fflush($file);
    } else {
      rewind($file);
      $guarded = (self::GUARD === fread($file, strlen(self::GUARD)));
    }

    if (false === $guarded) {
      fclose($file);
      return false;
    }

    return $file;
  }

  /**
   * Prints a log file without its guard.
   *
   * Does no access check; ShortPixelLogger::outputLog() verifies the key
   * first.
   *
   * @param string $logPath Absolute path of the log file, with extension.
   * @return bool False when the file is not a readable, guarded log file.
   */
  public static function printLogFile(string $logPath): bool
  {
    if (! is_file($logPath) || ! is_readable($logPath)) {
      return false;
    }

    $file = fopen($logPath, 'r');
    if (false === $file) {
      return false;
    }

    $guarded = (self::GUARD === fread($file, strlen(self::GUARD)));
    if (true === $guarded) {
      fpassthru($file);
    }
    fclose($file);

    return $guarded;
  }
}
