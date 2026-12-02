<?php
/**
 * Tests for the ShortPixel Image Optimizer key suggestion of
 * EnableMediaReplace\ApiKeyManager (classes/ApiKeyManager.php):
 * getSpioApiKey(), getSpioKeySuggestion(), useSpioKey() and
 * forgetSpioKeyCheck().
 *
 * ShortPixel Image Optimizer is not installed in this environment. The tests
 * make it "active" through the `emr/spio_key/active` filter and write the
 * options it keeps its key in (`spio_key`, and `wp-short-pixel-apiKey` of
 * older versions). The SHORTPIXEL_API_KEY and SHORTPIXEL_HIDE_API_KEY
 * constants are not covered: a constant defined here would stay for the rest
 * of the process.
 *
 * The api-status endpoint is answered by MockEmrApi; a fail-fast filter at
 * priority 9999 refuses and records every request the mock did not answer.
 * The three options, the two transients and the singleton are snapshotted in
 * set_up() and restored in tear_down().
 *
 * @package Enable_Media_Replace
 */

use EnableMediaReplace\ApiKeyManager;

require_once dirname( __DIR__ ) . '/Integration/Helpers/MockEmrApi.php';

class ApiKeyManagerSpioKeyTest extends WP_UnitTestCase {

	const SPIO_KEY  = 'spioEFGHIJKLMNOPwxyz';
	const OTHER_KEY = 'zyxwVUTSRQPONMLKJIHg';
	const MASKED    = 'spio************wxyz';

	/** @var MockEmrApi */
	private $mock;

	/** @var array Option name => value before the test (null when absent). */
	private $saved_options = array();

	/** @var array Transient name => value before the test. */
	private $saved_transients = array();

	/** @var array URLs refused by the fail-fast filter. */
	private $blocked = array();

	/** @var array Filters added by a test: array( hook, callback, priority ). */
	private $added_filters = array();

	public function set_up() {
		parent::set_up();
		foreach ( array( ApiKeyManager::OPTION_NAME, ApiKeyManager::SPIO_KEY_OPTION, ApiKeyManager::SPIO_KEY_OPTION_LEGACY ) as $option ) {
			$this->saved_options[ $option ] = get_option( $option, null );
			delete_option( $option );
		}
		foreach ( array( ApiKeyManager::SPIO_KEY_TRANSIENT, ApiKeyManager::CREDITS_TRANSIENT ) as $transient ) {
			$this->saved_transients[ $transient ] = get_transient( $transient );
			delete_transient( $transient );
		}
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
		foreach ( $this->saved_transients as $transient => $value ) {
			delete_transient( $transient );
			if ( false !== $value ) {
				set_transient( $transient, $value );
			}
		}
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

	/** A fresh instance that reads the option again. */
	private function fresh() {
		$this->reset_singleton();
		return ApiKeyManager::getInstance();
	}

	/** ShortPixel Image Optimizer "active" with the given key in its current option. */
	private function spio_active_with( $key = self::SPIO_KEY ) {
		$this->add_test_filter( 'emr/spio_key/active', '__return_true' );
		if ( null !== $key ) {
			update_option(
				ApiKeyManager::SPIO_KEY_OPTION,
				array(
					'apiKey'      => $key,
					'verifiedKey' => true,
					'apiKeyTried' => '',
				)
			);
		}
	}

	private function status_requests() {
		return $this->mock->requestsTo( 'api-status.php' );
	}

	/*
	 * getSpioApiKey().
	 */

	public function test_environment_has_no_shortpixel_image_optimizer() {
		$this->assertFalse( defined( 'SHORTPIXEL_IMAGE_OPTIMISER_VERSION' ), 'Precondition of this file: the plugin is not loaded.' );
		$this->assertFalse( defined( 'SHORTPIXEL_API_KEY' ) );
		$this->assertFalse( defined( 'SHORTPIXEL_HIDE_API_KEY' ) );
	}

	public function test_spio_key_is_empty_while_the_plugin_is_not_active_whatever_the_options_hold() {
		update_option( ApiKeyManager::SPIO_KEY_OPTION, array( 'apiKey' => self::SPIO_KEY ) );
		update_option( ApiKeyManager::SPIO_KEY_OPTION_LEGACY, self::SPIO_KEY );

		$this->assertSame( '', $this->fresh()->getSpioApiKey() );
	}

	public function test_spio_key_is_read_from_the_spio_key_option() {
		$this->spio_active_with( self::SPIO_KEY );

		$this->assertSame( self::SPIO_KEY, $this->fresh()->getSpioApiKey() );
	}

	public function test_spio_key_falls_back_to_the_option_of_older_versions() {
		$this->spio_active_with( null );
		update_option( ApiKeyManager::SPIO_KEY_OPTION_LEGACY, ' ' . self::OTHER_KEY . ' ' );

		$this->assertSame( self::OTHER_KEY, $this->fresh()->getSpioApiKey(), 'Trimmed.' );
	}

	public function test_the_current_option_wins_over_the_option_of_older_versions() {
		$this->spio_active_with( self::SPIO_KEY );
		update_option( ApiKeyManager::SPIO_KEY_OPTION_LEGACY, self::OTHER_KEY );

		$this->assertSame( self::SPIO_KEY, $this->fresh()->getSpioApiKey() );
	}

	/**
	 * @return array[] name => array( value of the spio_key option )
	 */
	public function unusableStoredKeys() {
		return array(
			'an empty key'          => array( array( 'apiKey' => '' ) ),
			'a key of 19 characters' => array( array( 'apiKey' => 'spioEFGHIJKLMNOPwxy' ) ),
			'a key of 21 characters' => array( array( 'apiKey' => 'spioEFGHIJKLMNOPwxyz1' ) ),
			'a key that is no string' => array( array( 'apiKey' => array( self::SPIO_KEY ) ) ),
			'an array without a key' => array( array( 'verifiedKey' => true ) ),
			'a value that is no array' => array( 'broken' ),
		);
	}

	/**
	 * @dataProvider unusableStoredKeys
	 *
	 * @param mixed $stored Value of the spio_key option.
	 */
	public function test_spio_key_is_empty_for_a_stored_value_that_is_no_twenty_character_key( $stored ) {
		$this->spio_active_with( null );
		update_option( ApiKeyManager::SPIO_KEY_OPTION, $stored );

		$this->assertSame( '', $this->fresh()->getSpioApiKey() );
	}

	public function test_the_active_filter_must_answer_exactly_true() {
		update_option( ApiKeyManager::SPIO_KEY_OPTION, array( 'apiKey' => self::SPIO_KEY ) );
		$this->add_test_filter(
			'emr/spio_key/active',
			function () {
				return 1;
			}
		);

		$this->assertSame( '', $this->fresh()->getSpioApiKey() );
	}

	/*
	 * getSpioKeySuggestion().
	 */

	public function test_suggestion_for_an_unlimited_key_is_its_masked_form_after_one_plain_status_request() {
		$this->spio_active_with();

		$suggestion = $this->fresh()->getSpioKeySuggestion();

		$this->assertSame( array( 'masked' => self::MASKED ), $suggestion );
		$requests = $this->status_requests();
		$this->assertCount( 1, $requests );
		$this->assertSame(
			array(
				'key'  => self::SPIO_KEY,
				'host' => wp_parse_url( get_site_url(), PHP_URL_HOST ),
			),
			$requests[0]['request'],
			'A plan check: no domain check fields.'
		);
	}

	public function test_suggestion_never_holds_the_key_itself() {
		$this->spio_active_with();

		$suggestion = $this->fresh()->getSpioKeySuggestion();

		$this->assertIsArray( $suggestion );
		$this->assertStringNotContainsString( self::SPIO_KEY, wp_json_encode( $suggestion ) );
		$this->assertStringNotContainsString( self::SPIO_KEY, wp_json_encode( get_transient( ApiKeyManager::SPIO_KEY_TRANSIENT ) ), 'Nor does the cache.' );
	}

	public function test_no_suggestion_and_no_request_when_a_key_is_stored_here() {
		$this->spio_active_with();
		update_option( ApiKeyManager::OPTION_NAME, self::OTHER_KEY );

		$this->assertFalse( $this->fresh()->getSpioKeySuggestion() );
		$this->assertSame( array(), $this->mock->getRequests() );
	}

	public function test_no_suggestion_and_no_request_when_the_plugin_is_not_active() {
		update_option( ApiKeyManager::SPIO_KEY_OPTION, array( 'apiKey' => self::SPIO_KEY ) );

		$this->assertFalse( $this->fresh()->getSpioKeySuggestion() );
		$this->assertSame( array(), $this->mock->getRequests() );
	}

	public function test_no_suggestion_and_no_request_when_the_suggest_filter_says_no() {
		$this->spio_active_with();
		$this->add_test_filter( 'emr/spio_key/suggest', '__return_false' );

		$this->assertFalse( $this->fresh()->getSpioKeySuggestion() );
		$this->assertSame( array(), $this->mock->getRequests() );
	}

	public function test_no_suggestion_for_a_key_that_is_not_on_an_unlimited_plan() {
		$this->spio_active_with();
		$this->mock->setKnob( 'unlimited', 'false' );

		$this->assertFalse( $this->fresh()->getSpioKeySuggestion() );
		$this->assertCount( 1, $this->status_requests() );
	}

	public function test_no_suggestion_for_a_key_the_api_refuses() {
		$this->spio_active_with();
		$this->mock->setKnob( 'apiStatusCode', -401 );

		$this->assertFalse( $this->fresh()->getSpioKeySuggestion() );
		$this->assertCount( 1, $this->status_requests() );
	}

	public function test_the_plan_check_is_cached_per_key() {
		$this->spio_active_with();
		$manager = $this->fresh();

		$this->assertSame( array( 'masked' => self::MASKED ), $manager->getSpioKeySuggestion() );
		$this->assertSame( array( 'masked' => self::MASKED ), $manager->getSpioKeySuggestion() );
		$this->assertSame( array( 'masked' => self::MASKED ), $this->fresh()->getSpioKeySuggestion() );
		$this->assertCount( 1, $this->status_requests(), 'One request for three calls.' );
		$this->assertSame(
			array(
				'key'       => md5( self::SPIO_KEY ),
				'unlimited' => true,
			),
			get_transient( ApiKeyManager::SPIO_KEY_TRANSIENT )
		);

		update_option( ApiKeyManager::SPIO_KEY_OPTION, array( 'apiKey' => self::OTHER_KEY ) );
		$this->assertSame( array( 'masked' => 'zyxw************JIHg' ), $manager->getSpioKeySuggestion() );
		$this->assertCount( 2, $this->status_requests(), 'Another key is checked again.' );
	}

	public function test_a_negative_plan_check_is_cached_too() {
		$this->spio_active_with();
		$this->mock->setKnob( 'unlimited', 'false' );
		$manager = $this->fresh();

		$this->assertFalse( $manager->getSpioKeySuggestion() );
		$this->mock->setKnob( 'unlimited', 'true' );
		$this->assertFalse( $manager->getSpioKeySuggestion(), 'Still the cached answer.' );
		$this->assertCount( 1, $this->status_requests() );
		$this->assertSame(
			array(
				'key'       => md5( self::SPIO_KEY ),
				'unlimited' => false,
			),
			get_transient( ApiKeyManager::SPIO_KEY_TRANSIENT )
		);
	}

	/**
	 * An hour for an answer of the API, five minutes when it could not be
	 * reached, so the pages do not wait for it on every load and a key is
	 * suggested soon after the API is back.
	 */
	public function test_the_cache_lasts_an_hour_for_an_answer_and_five_minutes_for_a_network_error() {
		$this->spio_active_with();
		$lifetimes = array();
		$this->add_test_filter(
			'expiration_of_transient_' . ApiKeyManager::SPIO_KEY_TRANSIENT,
			function ( $expiration ) use ( &$lifetimes ) {
				$lifetimes[] = $expiration;
				return $expiration;
			}
		);

		$this->assertIsArray( $this->fresh()->getSpioKeySuggestion() );
		delete_transient( ApiKeyManager::SPIO_KEY_TRANSIENT );
		$this->mock->setKnob( 'wpErrorMessage', 'down' );
		$this->assertFalse( $this->fresh()->getSpioKeySuggestion() );

		$this->assertSame( array( HOUR_IN_SECONDS, 5 * MINUTE_IN_SECONDS ), $lifetimes );
	}

	public function test_the_ttl_filter_sets_the_lifetime_of_an_answer_with_a_floor_of_a_minute() {
		$this->spio_active_with();
		$lifetimes = array();
		$this->add_test_filter(
			'expiration_of_transient_' . ApiKeyManager::SPIO_KEY_TRANSIENT,
			function ( $expiration ) use ( &$lifetimes ) {
				$lifetimes[] = $expiration;
				return $expiration;
			}
		);
		$ttl = 900;
		$this->add_test_filter(
			'emr/spio_key/ttl',
			function () use ( &$ttl ) {
				return $ttl;
			}
		);

		$this->fresh()->getSpioKeySuggestion();
		delete_transient( ApiKeyManager::SPIO_KEY_TRANSIENT );
		$ttl = 5;
		$this->fresh()->getSpioKeySuggestion();

		$this->assertSame( array( 900, 60 ), $lifetimes );
	}

	public function test_the_plan_check_leaves_the_ai_credits_cache_alone() {
		$this->spio_active_with();

		$this->assertIsArray( $this->fresh()->getSpioKeySuggestion() );

		$this->assertFalse( get_transient( ApiKeyManager::CREDITS_TRANSIENT ), 'The credits cache belongs to the key stored here.' );
	}

	/*
	 * useSpioKey().
	 */

	public function test_use_spio_key_saves_it_as_the_key_of_this_plugin_with_the_full_verification() {
		$this->spio_active_with();
		$manager = $this->fresh();
		$this->assertIsArray( $manager->getSpioKeySuggestion() );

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
		$requests = $this->status_requests();
		$this->assertCount( 2, $requests, 'The plan check, then the save.' );
		$this->assertSame( array( 'key', 'host', 'DomainCheck', 'Info' ), array_keys( $requests[1]['request'] ), 'The save sends the domain check, as for a typed key.' );
		$this->assertSame( self::SPIO_KEY, $requests[1]['request']['key'] );
		$this->assertFalse( get_transient( ApiKeyManager::SPIO_KEY_TRANSIENT ), 'The plan check is dropped.' );
		$this->assertFalse( $manager->getSpioKeySuggestion(), 'With a key stored there is nothing to suggest.' );
	}

	public function test_use_spio_key_without_a_key_answers_a_message_without_request() {
		$this->add_test_filter( 'emr/spio_key/active', '__return_true' );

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

	public function test_use_spio_key_that_lost_its_unlimited_plan_answers_the_upgrade_message_and_stores_nothing() {
		$this->spio_active_with();
		set_transient(
			ApiKeyManager::SPIO_KEY_TRANSIENT,
			array(
				'key'       => md5( self::SPIO_KEY ),
				'unlimited' => true,
			),
			HOUR_IN_SECONDS
		);
		$this->mock->setKnob( 'unlimited', 'false' );

		$result = $this->fresh()->useSpioKey();

		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'This API key is not on an Unlimited plan.', $result['message'] );
		$this->assertFalse( get_option( ApiKeyManager::OPTION_NAME ) );
		$this->assertIsArray( get_transient( ApiKeyManager::SPIO_KEY_TRANSIENT ), 'A failed save keeps the cached check.' );
	}

	/*
	 * forgetSpioKeyCheck().
	 */

	public function test_forget_spio_key_check_deletes_the_transient() {
		set_transient(
			ApiKeyManager::SPIO_KEY_TRANSIENT,
			array(
				'key'       => md5( self::SPIO_KEY ),
				'unlimited' => true,
			),
			HOUR_IN_SECONDS
		);

		ApiKeyManager::getInstance()->forgetSpioKeyCheck();

		$this->assertFalse( get_transient( ApiKeyManager::SPIO_KEY_TRANSIENT ) );
	}
}
