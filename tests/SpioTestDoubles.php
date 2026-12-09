<?php
/**
 * Stand-ins for ShortPixel Image Optimizer (SPIO), for the tests of the key
 * suggestion (EnableMediaReplace\Integration\Spio).
 *
 * Not a test file (no `test-` prefix, so PHPUnit does not collect it); each
 * test file that needs it requires it.
 *
 * SPIO is not loaded in the unit and integration suites, and nothing here
 * declares a class or function of SPIO's: other tests rely on its absence.
 * Instead EMR_TestSpio replaces the methods of the integration that look
 * for and fetch SPIO's controllers and that read SPIO's settings, and hands
 * out the fakes below, which answer the methods the integration calls and
 * count the calls. Everything else of the integration is the production
 * code. The real controllers are covered
 * with the real plugin in tests/Compat/test-CompatShortPixel.php.
 *
 * @package Enable_Media_Replace
 */

use EnableMediaReplace\Integration\Spio;

if ( ! class_exists( 'EMR_TestSpio', false ) ) {

	/**
	 * What the integration uses of SPIO's ApiKeyController.
	 */
	class EMR_FakeSpioKeyController {

		/** @var mixed The key SPIO holds. */
		public $key = '';

		/** @var bool SPIO hides its key (SHORTPIXEL_HIDE_API_KEY). */
		public $hidden = false;

		/** @var mixed SPIO has verified the key. */
		public $verified = true;

		/** @var bool Throw from every method, as a broken SPIO would. */
		public $broken = false;

		/** @var string[] The methods called, in order. */
		public $calls = array();

		public function keyIsVerified() {
			$this->calls[] = __FUNCTION__;
			if ( $this->broken ) {
				throw new Error( 'SPIO key controller failed' );
			}
			return $this->verified;
		}

		public function getKeyForDisplay() {
			$this->calls[] = __FUNCTION__;
			if ( $this->broken ) {
				throw new Error( 'SPIO key controller failed' );
			}
			return $this->hidden ? false : $this->key;
		}

		/** SPIO's raw getter, which also answers a hidden key: the integration must not use it. */
		public function forceGetApiKey() {
			$this->calls[] = __FUNCTION__;
			return $this->key;
		}
	}

	/**
	 * What the integration uses of SPIO's QuotaController.
	 */
	class EMR_FakeSpioQuotaController {

		/** @var mixed What getQuota() answers; by default SPIO's object with `unlimited`. */
		public $quota;

		/** @var bool Throw from getQuota(), as a broken SPIO would. */
		public $broken = false;

		/** @var int Number of getQuota() calls. */
		public $calls = 0;

		public function __construct( $unlimited = true ) {
			$this->quota = (object) array( 'unlimited' => $unlimited, 'AIUnlimited' => false );
		}

		public function getQuota() {
			$this->calls++;
			if ( $this->broken ) {
				throw new Error( 'SPIO quota controller failed' );
			}
			return $this->quota;
		}
	}

	/**
	 * The integration with replaceable SPIO controllers. Null for either one
	 * is "SPIO is not loaded".
	 */
	class EMR_TestSpio extends Spio {

		/** @var EMR_FakeSpioKeyController|null */
		public $fakeKey = null;

		/** @var EMR_FakeSpioQuotaController|null */
		public $fakeQuota = null;

		/** @var bool SPIO's first-time redirect to its settings is behind it. */
		public $onboarded = true;

		protected function hasController( $name ) {
			return ( 'ApiKeyController' === $name ) ? ( null !== $this->fakeKey ) : ( null !== $this->fakeQuota );
		}

		protected function isOnboarded() {
			return $this->onboarded;
		}

		protected function keyController() {
			return $this->fakeKey;
		}

		protected function quotaController() {
			return $this->fakeQuota;
		}

		/**
		 * A double for an active SPIO with a verified, visible key.
		 *
		 * @param string $key       The key SPIO holds.
		 * @param bool   $unlimited Whether SPIO's quota says Unlimited.
		 * @return EMR_TestSpio
		 */
		public static function active( $key, $unlimited = true ) {
			$spio                 = new self();
			$spio->fakeKey        = new EMR_FakeSpioKeyController();
			$spio->fakeKey->key   = $key;
			$spio->fakeQuota      = new EMR_FakeSpioQuotaController( $unlimited );
			return $spio;
		}

		/**
		 * Makes $spio the singleton Spio::getInstance() answers and returns the
		 * one it replaces (null: none yet), for restore().
		 *
		 * @param Spio|null $spio
		 * @return Spio|null
		 */
		public static function install( $spio ) {
			$previous       = Spio::$instance;
			Spio::$instance = $spio;
			return $previous;
		}

		/**
		 * Puts back what install() returned.
		 *
		 * @param Spio|null $previous
		 */
		public static function restore( $previous ) {
			Spio::$instance = $previous;
		}

		/**
		 * Runs $callback with an active SPIO holding $key, on a fresh
		 * ApiKeyManager; the integration and the manager are put back
		 * afterwards.
		 *
		 * @param string   $key       The key SPIO holds.
		 * @param callable $callback  The test body; gets the double.
		 * @param bool     $unlimited Whether SPIO's quota says Unlimited.
		 * @return mixed What $callback returns.
		 */
		public static function with( $key, $callback, $unlimited = true ) {
			$manager = new ReflectionProperty( \EnableMediaReplace\ApiKeyManager::class, 'instance' );
			$manager->setAccessible( true );
			$spio     = self::active( $key, $unlimited );
			$previous = self::install( $spio );
			$manager->setValue( null, null );
			try {
				return $callback( $spio );
			} finally {
				self::restore( $previous );
				$manager->setValue( null, null );
			}
		}
	}
}
