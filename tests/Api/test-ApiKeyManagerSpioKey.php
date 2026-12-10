<?php
/**
 * Tests for the ShortPixel Image Optimizer key suggestion:
 * EnableMediaReplace\Integration\Spio (classes/Integration/Spio.php) and the
 * two methods of EnableMediaReplace\ApiKeyManager that use it,
 * hasSpioKeySuggestion() and useSpioKey().
 *
 * ShortPixel Image Optimizer is not installed in this environment. The
 * integration reads the key and the plan from SPIO's own controllers; here
 * EMR_TestSpio (tests/SpioTestDoubles.php) hands it fakes of the two
 * controllers, which record what is asked of them. The lookup of the real
 * controllers is covered with the real plugin in
 * tests/Compat/test-CompatShortPixel.php.
 *
 * The api-status endpoint is answered by MockEmrApi; a fail-fast filter at
 * priority 9999 refuses and records every request the mock did not answer.
 * The key option, the AI credits transient, the options SPIO keeps its key
 * and quota in, and both singletons are snapshotted in set_up() and restored
 * in tear_down().
 *
 * @package Enable_Media_Replace
 */

use EnableMediaReplace\ApiKeyManager;
use EnableMediaReplace\Integration\Spio;

require_once dirname( __DIR__ ) . '/Integration/Helpers/MockEmrApi.php';
require_once dirname( __DIR__ ) . '/SpioTestDoubles.php';

class ApiKeyManagerSpioKeyTest extends WP_UnitTestCase {

	const SPIO_KEY = 'spioEFGHIJKLMNOPwxyz';

	/** Options SPIO keeps its key and quota in; the integration must not read them. */
	const SPIO_OPTIONS = array( 'spio_key', 'wp-short-pixel-apiKey', 'spio_quota_data' );

	/** @var MockEmrApi */
	private $mock;

	/** @var array Option name => value before the test (null when absent). */
	private $saved_options = array();

	/** @var mixed The AI credits transient before the test. */
	private $saved_credits;

	/** @var Spio|null The integration singleton before the test. */
	private $saved_spio;

	/** @var array URLs refused by the fail-fast filter. */
	private $blocked = array();

	/** @var array Filters added by a test: array( hook, callback, priority ). */
	private $added_filters = array();

	public function set_up() {
		parent::set_up();
		foreach ( array_merge( array( ApiKeyManager::OPTION_NAME ), self::SPIO_OPTIONS ) as $option ) {
			$this->saved_options[ $option ] = get_option( $option, null );
			delete_option( $option );
		}
		$this->saved_credits = get_transient( ApiKeyManager::CREDITS_TRANSIENT );
		delete_transient( ApiKeyManager::CREDITS_TRANSIENT );
		$this->saved_spio = EMR_TestSpio::install( null );
		$this->reset_singleton();

		$this->mock = MockEmrApi::register();
		$this->mock->reset();
		$this->blocked = array();
		add_filter( 'pre_http_request', array( $this, 'fail_fast' ), 9999, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fail_fast' ), 9999 );
		foreach ( $this->added_filters as $filter ) {
			remove_filter( $filter[0], $filter[1], $filter[2] );
		}
		$this->added_filters = array();
		MockEmrApi::unregister();

		foreach ( $this->saved_options as $option => $value ) {
			if ( null === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}
		delete_transient( ApiKeyManager::CREDITS_TRANSIENT );
		if ( false !== $this->saved_credits ) {
			set_transient( ApiKeyManager::CREDITS_TRANSIENT, $this->saved_credits );
		}
		EMR_TestSpio::restore( $this->saved_spio );
		$this->reset_singleton();

		$blocked       = $this->blocked;
		$this->blocked = array();
		parent::tear_down();
		$this->assertSame( array(), $blocked, 'A request reached the fail-fast filter.' );
	}

	/** Refuses every request nobody answered before priority 9999. */
	public function fail_fast( $preempt, $args, $url ) {
		if ( false !== $preempt ) {
			return $preempt;
		}
		$this->blocked[] = $url;
		return new WP_Error( 'http_blocked', 'Blocked unmocked request to ' . $url );
	}

	private function reset_singleton() {
		$ref = new ReflectionProperty( ApiKeyManager::class, 'instance' );
		$ref->setAccessible( true );
		$ref->setValue( null, null );
	}

	private function add_test_filter( $hook, $callback, $priority = 10 ) {
		add_filter( $hook, $callback, $priority );
		$this->added_filters[] = array( $hook, $callback, $priority );
	}

	/** A fresh manager that reads the option again. */
	private function fresh() {
		$this->reset_singleton();
		return ApiKeyManager::getInstance();
	}

	/**
	 * Installs an active SPIO with a verified, visible key as the integration
	 * and returns the double.
	 */
	private function spio_active_with( $key = self::SPIO_KEY, $unlimited = true ) {
		$spio = EMR_TestSpio::active( $key, $unlimited );
		EMR_TestSpio::install( $spio );
		return $spio;
	}

	/*
	 * Integration\Spio without the plugin.
	 */

	public function test_environment_has_no_shortpixel_image_optimizer() {
		$this->assertFalse( function_exists( 'wpSPIO' ), 'Precondition of this file: the plugin is not loaded.' );
		$this->assertFalse( class_exists( '\ShortPixel\Controller\ApiKeyController', false ) );
		$this->assertFalse( class_exists( '\ShortPixel\Controller\QuotaController', false ) );
	}

	public function test_get_instance_returns_one_integration() {
		$first = Spio::getInstance();

		$this->assertSame( Spio::class, get_class( $first ) );
		$this->assertSame( $first, Spio::getInstance() );
	}

	/**
	 * Without the plugin there is no key, whatever the options SPIO would
	 * keep it in hold: the integration reads none of them.
	 */
	public function test_without_the_plugin_there_is_no_key_whatever_its_options_hold() {
		update_option( 'spio_key', array( 'apiKey' => self::SPIO_KEY, 'verifiedKey' => true ) );
		update_option( 'wp-short-pixel-apiKey', self::SPIO_KEY );
		update_option( 'spio_quota_data', array( 'Unlimited' => true ) );
		$spio = Spio::getInstance();

		$this->assertFalse( $spio->isActive() );
		$this->assertSame( '', $spio->getApiKey() );
		$this->assertFalse( $spio->hasUnlimitedKey() );
		$this->assertFalse( $this->fresh()->hasSpioKeySuggestion() );
		$this->assertSame( array(), $this->mock->getRequests() );
	}

	/**
	 * Both controllers are needed: a SPIO that offers only one of them does
	 * not count as active, and the other one is not asked.
	 */
	public function test_the_plugin_counts_as_active_only_with_both_controllers() {
		$key_only            = EMR_TestSpio::active( self::SPIO_KEY );
		$key_only->fakeQuota = null;
		$quota_only          = EMR_TestSpio::active( self::SPIO_KEY );
		$fake_quota          = $quota_only->fakeQuota;
		$quota_only->fakeKey = null;

		$this->assertTrue( EMR_TestSpio::active( self::SPIO_KEY )->isActive(), 'Precondition: active with both.' );
		$this->assertFalse( $key_only->isActive() );
		$this->assertSame( '', $key_only->getApiKey() );
		$this->assertFalse( $key_only->hasUnlimitedKey() );
		$this->assertSame( array(), $key_only->fakeKey->calls, 'The key is not asked for.' );
		$this->assertFalse( $quota_only->isActive() );
		$this->assertFalse( $quota_only->hasUnlimitedKey() );
		$this->assertSame( 0, $fake_quota->calls, 'The quota is not asked for.' );
	}

	/*
	 * Integration\Spio::getApiKey().
	 */

	public function test_the_key_is_the_one_the_key_controller_answers_for_display() {
		$spio = $this->spio_active_with();

		$this->assertSame( self::SPIO_KEY, $spio->getApiKey() );
		$this->assertSame( array( 'keyIsVerified', 'getKeyForDisplay' ), $spio->fakeKey->calls );
		$this->assertSame( 0, $spio->fakeQuota->calls, 'Reading the key does not load the quota.' );
	}

	public function test_the_key_is_trimmed() {
		$spio = $this->spio_active_with( "  " . self::SPIO_KEY . "\n" );

		$this->assertSame( self::SPIO_KEY, $spio->getApiKey() );
	}

	/**
	 * A key SPIO hides (SHORTPIXEL_HIDE_API_KEY) is not handed out: the
	 * integration asks for the display key and never for the raw one.
	 */
	public function test_a_key_the_plugin_hides_is_not_answered() {
		$spio                  = $this->spio_active_with();
		$spio->fakeKey->hidden = true;

		$this->assertSame( '', $spio->getApiKey() );
		$this->assertFalse( $spio->hasUnlimitedKey() );
		$this->assertNotContains( 'forceGetApiKey', $spio->fakeKey->calls, 'The raw getter is never used.' );
		$this->assertSame( 0, $spio->fakeQuota->calls );
	}

	/**
	 * A SPIO that has not sent its first-time user to its settings yet would
	 * do so, and end the request, when its key controller is created. Until
	 * then the integration leaves SPIO's controllers alone: no key.
	 */
	public function test_before_the_first_time_redirect_of_the_plugin_its_controllers_are_left_alone() {
		$spio            = $this->spio_active_with();
		$spio->onboarded = false;

		$this->assertTrue( $spio->isActive(), 'Precondition: the plugin is there.' );
		$this->assertSame( '', $spio->getApiKey() );
		$this->assertFalse( $spio->hasUnlimitedKey() );
		$this->assertFalse( $this->fresh()->hasSpioKeySuggestion() );
		$this->assertSame( array(), $spio->fakeKey->calls, 'The key controller is not touched.' );
		$this->assertSame( 0, $spio->fakeQuota->calls, 'Nor the quota controller.' );
	}

	/** Values keyIsVerified() may answer that are not the boolean true. */
	public function notVerified() {
		return array(
			'false'    => array( false ),
			'null'     => array( null ),
			'int 1'    => array( 1 ),
			'string 1' => array( '1' ),
		);
	}

	/**
	 * @dataProvider notVerified
	 */
	public function test_a_key_the_plugin_has_not_verified_is_not_answered( $verified ) {
		$spio                    = $this->spio_active_with();
		$spio->fakeKey->verified = $verified;

		$this->assertSame( '', $spio->getApiKey() );
		$this->assertSame( array( 'keyIsVerified' ), $spio->fakeKey->calls, 'The key is not even read.' );
	}

	/** Values getKeyForDisplay() may answer that are no key. */
	public function noKeys() {
		return array(
			'false'        => array( false ),
			'null'         => array( null ),
			'empty string' => array( '' ),
			'spaces'       => array( '   ' ),
			'array'        => array( array( 'apiKey' => self::SPIO_KEY ) ),
			'integer'      => array( 12345678901234567890 ),
		);
	}

	/**
	 * @dataProvider noKeys
	 */
	public function test_a_value_that_is_no_key_is_answered_as_no_key( $value ) {
		$spio = $this->spio_active_with( $value );

		$this->assertSame( '', $spio->getApiKey() );
		$this->assertFalse( $spio->hasUnlimitedKey() );
		$this->assertSame( 0, $spio->fakeQuota->calls, 'Without a key the quota is not asked for.' );
	}

	/*
	 * Integration\Spio::hasUnlimitedKey().
	 */

	public function test_an_unlimited_quota_makes_an_unlimited_key_without_any_request() {
		$spio = $this->spio_active_with();

		$this->assertTrue( $spio->hasUnlimitedKey() );
		$this->assertSame( 1, $spio->fakeQuota->calls );
		$this->assertSame( array(), $this->mock->getRequests(), 'The API is not asked: the plan is the one SPIO knows.' );
	}

	/** Quota answers that do not say "Unlimited" with a boolean true. */
	public function notUnlimitedQuotas() {
		return array(
			'unlimited false'        => array( (object) array( 'unlimited' => false ) ),
			'only AI unlimited'      => array( (object) array( 'AIUnlimited' => true ) ),
			'unlimited as string'    => array( (object) array( 'unlimited' => 'true' ) ),
			'unlimited as integer'   => array( (object) array( 'unlimited' => 1 ) ),
			'an array, not an object' => array( array( 'unlimited' => true ) ),
			'false'                  => array( false ),
			'null'                   => array( null ),
		);
	}

	/**
	 * @dataProvider notUnlimitedQuotas
	 */
	public function test_any_other_quota_answer_is_not_an_unlimited_key( $quota ) {
		$spio                   = $this->spio_active_with();
		$spio->fakeQuota->quota = $quota;

		$this->assertFalse( $spio->hasUnlimitedKey() );
		$this->assertSame( 1, $spio->fakeQuota->calls, 'Precondition: the quota was asked for.' );
	}

	/**
	 * A SPIO that fails while answering counts as having no key: the error
	 * does not reach the screen that asked.
	 */
	public function test_a_failing_plugin_counts_as_having_no_key() {
		$broken_key                  = $this->spio_active_with();
		$broken_key->fakeKey->broken = true;
		$broken_quota                    = EMR_TestSpio::active( self::SPIO_KEY );
		$broken_quota->fakeQuota->broken = true;

		$this->assertSame( '', $broken_key->getApiKey() );
		$this->assertFalse( $broken_key->hasUnlimitedKey() );
		$this->assertSame( array( 'keyIsVerified', 'keyIsVerified' ), $broken_key->fakeKey->calls, 'Precondition: the failing method was reached, once per call.' );
		$this->assertSame( self::SPIO_KEY, $broken_quota->getApiKey(), 'Precondition: this one has a key.' );
		$this->assertFalse( $broken_quota->hasUnlimitedKey() );
		$this->assertSame( 1, $broken_quota->fakeQuota->calls, 'Precondition: the failing method was reached.' );
	}

	/*
	 * ApiKeyManager::hasSpioKeySuggestion().
	 */

	public function test_suggestion_for_an_unlimited_key_is_a_boolean_true_without_any_request() {
		$spio = $this->spio_active_with();

		$this->assertTrue( $this->fresh()->hasSpioKeySuggestion() );
		$this->assertSame( 1, $spio->fakeQuota->calls );
		$this->assertSame( array(), $this->mock->getRequests() );
		$this->assertFalse( get_transient( ApiKeyManager::CREDITS_TRANSIENT ), 'The AI credits cache is left alone: it belongs to the key stored here.' );
		$this->assertFalse( get_option( ApiKeyManager::OPTION_NAME ), 'Nothing is stored by asking.' );
	}

	public function test_no_suggestion_when_a_key_is_stored_here_and_the_plugin_is_not_asked() {
		update_option( ApiKeyManager::OPTION_NAME, 'zyxwVUTSRQPONMLKJIHg' );
		$spio = $this->spio_active_with();

		$this->assertFalse( $this->fresh()->hasSpioKeySuggestion() );
		$this->assertSame( array(), $spio->fakeKey->calls );
		$this->assertSame( 0, $spio->fakeQuota->calls );
		$this->assertSame( array(), $this->mock->getRequests() );
	}

	public function test_no_suggestion_when_the_plugin_is_not_active() {
		$this->assertFalse( $this->fresh()->hasSpioKeySuggestion() );
		$this->assertSame( array(), $this->mock->getRequests() );
	}

	public function test_no_suggestion_for_a_key_that_is_not_on_an_unlimited_plan() {
		$spio = $this->spio_active_with( self::SPIO_KEY, false );

		$this->assertFalse( $this->fresh()->hasSpioKeySuggestion() );
		$this->assertSame( 1, $spio->fakeQuota->calls, 'Precondition: the quota was asked for.' );
		$this->assertSame( array(), $this->mock->getRequests() );
	}

	/**
	 * `emr/spio_key/suggest` switches the suggestion off, and only an exact
	 * true keeps it on; switched off, SPIO is not asked.
	 */
	public function test_the_suggest_filter_must_answer_exactly_true() {
		$spio = $this->spio_active_with();
		$this->assertTrue( $this->fresh()->hasSpioKeySuggestion(), 'Precondition: suggested without the filter.' );
		$asked = count( $spio->fakeKey->calls );

		foreach ( array( false, 1, 'true', null ) as $answer ) {
			$filter = function () use ( $answer ) {
				return $answer;
			};
			add_filter( 'emr/spio_key/suggest', $filter );
			$suggested = $this->fresh()->hasSpioKeySuggestion();
			remove_filter( 'emr/spio_key/suggest', $filter );

			$this->assertFalse( $suggested, wp_json_encode( $answer ) );
		}
		$this->assertSame( $asked, count( $spio->fakeKey->calls ), 'Switched off, the plugin is not asked.' );
	}

	/*
	 * ApiKeyManager::useSpioKey().
	 */

	public function test_use_spio_key_saves_it_as_the_key_of_this_plugin_with_the_full_verification() {
		$this->spio_active_with();
		$manager = $this->fresh();
		$this->assertTrue( $manager->hasSpioKeySuggestion(), 'Precondition.' );

		$result = $manager->useSpioKey();

		$this->assertSame(
			array(
				'success' => true,
				'message' => 'API key saved and verified. Bulk background removal and image upscale is unlocked.',
			),
			$result
		);
		$this->assertSame( self::SPIO_KEY, get_option( ApiKeyManager::OPTION_NAME ) );
		$this->assertSame( self::SPIO_KEY, $manager->getApiKey() );
		$requests = $this->mock->requestsTo( 'api-status.php' );
		$this->assertCount( 1, $requests, 'One request: the save. The suggestion asked nothing.' );
		$this->assertSame( array( 'key', 'host', 'DomainCheck', 'Info' ), array_keys( $requests[0]['request'] ), 'The save sends the domain check, as for a typed key.' );
		$this->assertSame( self::SPIO_KEY, $requests[0]['request']['key'] );
		$this->assertFalse( $manager->hasSpioKeySuggestion(), 'With a key stored there is nothing to suggest.' );
	}

	public function test_use_spio_key_without_the_plugin_answers_a_message_without_request() {
		$result = $this->fresh()->useSpioKey();

		$this->assertSame(
			array(
				'success' => false,
				'message' => 'No ShortPixel Image Optimizer API key was found on this site.',
			),
			$result
		);
		$this->assertSame( array(), $this->mock->getRequests() );
		$this->assertFalse( get_option( ApiKeyManager::OPTION_NAME ) );
	}

	public function test_use_spio_key_does_not_take_a_key_the_plugin_hides() {
		$spio                  = $this->spio_active_with();
		$spio->fakeKey->hidden = true;

		$result = $this->fresh()->useSpioKey();

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'No ShortPixel Image Optimizer API key was found on this site.', $result['message'] );
		$this->assertSame( array(), $this->mock->getRequests() );
		$this->assertFalse( get_option( ApiKeyManager::OPTION_NAME ) );
	}

	/**
	 * The save verifies the key with the API itself, whatever SPIO's quota
	 * says: a key that is not on an Unlimited plan there is not stored.
	 */
	public function test_use_spio_key_the_api_does_not_call_unlimited_answers_the_upgrade_message_and_stores_nothing() {
		$this->spio_active_with();
		$this->mock->setKnob( 'unlimited', 'false' );

		$result = $this->fresh()->useSpioKey();

		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'This API key is not on an Unlimited plan.', $result['message'] );
		$this->assertFalse( get_option( ApiKeyManager::OPTION_NAME ) );
		$this->assertCount( 1, $this->mock->requestsTo( 'api-status.php' ), 'Precondition: the API was asked.' );
	}
}
