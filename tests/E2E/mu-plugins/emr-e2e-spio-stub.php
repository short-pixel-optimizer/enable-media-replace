<?php
/**
 * EMR E2E: a stand-in for ShortPixel Image Optimizer (SPIO) with an API key.
 *
 * SPIO is not installed on the test site. With the support option
 * `emr_e2e_spio_key` set to a key, this file declares what
 * EnableMediaReplace\Integration\Spio looks for and uses of SPIO: the
 * `wpSPIO()` accessor (its settings past the first-time redirect),
 * `ShortPixel\Controller\ApiKeyController` (a verified,
 * visible key: the option's value) and `ShortPixel\Controller\QuotaController`
 * (an Unlimited plan, unless the option `emr_e2e_spio_plan` is 'limited').
 * Without the option nothing is declared and SPIO is absent, as on any
 * other request. The options are read per call, so a test can change them
 * between two page loads. The seed (emr-e2e-support.php) removes both.
 *
 * Loaded as a must-use plugin of the E2E site only (gated on EMR_E2E, as
 * the support plugin is); never part of the plugin.
 *
 * @package Enable_Media_Replace
 */

namespace ShortPixel\Controller {

	if ( ! defined( 'ABSPATH' ) ) {
		exit;
	}

	if ( defined( 'EMR_E2E' ) && EMR_E2E && '' !== (string) \get_option( 'emr_e2e_spio_key', '' ) && ! class_exists( __NAMESPACE__ . '\ApiKeyController', false ) ) {

		class ApiKeyController {

			private static $instance = null;

			public static function getInstance() {
				if ( null === self::$instance ) {
					self::$instance = new self();
				}
				return self::$instance;
			}

			public function keyIsVerified() {
				return true;
			}

			public function getKeyForDisplay() {
				return (string) \get_option( 'emr_e2e_spio_key', '' );
			}
		}

		class QuotaController {

			private static $instance = null;

			public static function getInstance() {
				if ( null === self::$instance ) {
					self::$instance = new self();
				}
				return self::$instance;
			}

			public function getQuota() {
				return (object) array(
					'unlimited'   => ( 'limited' !== (string) \get_option( 'emr_e2e_spio_plan', '' ) ),
					'AIUnlimited' => false,
				);
			}
		}
	}
}

namespace {

	if ( defined( 'EMR_E2E' ) && EMR_E2E && '' !== (string) get_option( 'emr_e2e_spio_key', '' ) && ! function_exists( 'wpSPIO' ) ) {
		/**
		 * SPIO's accessor. The integration checks that it exists and reads
		 * `settings()->redirectedSettings` (SPIO's first-time redirect is done).
		 */
		function wpSPIO() {
			return new class() {
				public function settings() {
					return (object) array( 'redirectedSettings' => 2 );
				}
			};
		}
	}
}
