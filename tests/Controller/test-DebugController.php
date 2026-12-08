<?php
/**
 * Tests for EnableMediaReplace\Controller\DebugController
 * (classes/Controller/DebugController.php): the hooks it registers, the
 * checks of an admin-post debug request (capability, nonce per action, known
 * action), the redirect back to SPIO's Debug tab, and each debug action.
 *
 * A request runs through do_action( 'admin_post_emr_debug_<name>' ), as
 * admin-post.php does, so current_action() is the real hook name. The
 * redirect is caught on the `wp_redirect` filter, before exit.
 *
 * @package Enable_Media_Replace
 */

require_once __DIR__ . '/Bulk/BulkTestHelpers.php';

use EnableMediaReplace\Controller\Bulk\BulkAjaxController;
use EnableMediaReplace\Controller\Bulk\QueueController;
use EnableMediaReplace\Controller\DebugController;
use EnableMediaReplace\Model\Bulk\BulkImage;
use EnableMediaReplace\Notices\NoticeController as Notices;
use EnableMediaReplace\UIHelper;

/** Thrown by the `wp_redirect` filter of these tests, with the target. */
class EMR_DebugRedirect extends Exception {}

class DebugControllerTest extends WP_UnitTestCase {

	/** Installs the shared queue table outside the test transaction (see BulkViewControllerTest). */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		( new \EnableMediaReplace\ShortQ\ShortQ( \EnableMediaReplace\InstallHelper::QUEUE_SLUG ) )->getQueue( \EnableMediaReplace\InstallHelper::QUEUE_NAME )->install();
	}

	use EMR_BulkTestHelpers;

	/** @var int */
	private $savedUser;

	/** @var array */
	private $savedPost;

	public function set_up() {
		parent::set_up();
		$this->bulkSetUp();
		$this->savedUser = get_current_user_id();
		$this->savedPost = $_POST;
		$_POST           = array();
		$this->clearNotices();
		$this->freshDebugController();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
	}

	public function tear_down() {
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		$_POST = $this->savedPost;
		wp_set_current_user( $this->savedUser );
		$this->clearNotices();
		delete_transient( BulkAjaxController::SECRET_TRANSIENT );
		delete_transient( DebugController::REMOTE_NOTICE_TRANSIENT );
		$this->bulkTearDown();
		parent::tear_down();
	}

	/** Empties the notice store and the notices loaded in this request. */
	private function clearNotices() {
		Notices::resetNotices();
		new Notices();
	}

	/** Each test registers the hooks again: WP_UnitTestCase restores the hooks after every test. */
	private function freshDebugController() {
		$prop = new ReflectionProperty( DebugController::class, 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	public function catch_redirect( $location ) {
		throw new EMR_DebugRedirect( $location );
	}

	/** Posts a debug action with a valid nonce (unless given) and returns the redirect target. */
	private function post( $action, $fields = array(), $nonce = null ) {
		$_POST = array_merge(
			array(
				'action'                          => 'emr_debug_' . $action,
				DebugController::NONCE_FIELD      => ( null === $nonce ) ? wp_create_nonce( 'emr_debug_' . $action ) : $nonce,
				DebugController::REDIRECT_FIELD   => admin_url( 'options-general.php?page=wp-shortpixel-settings&part=debug' ),
			),
			$fields
		);
		try {
			do_action( 'admin_post_emr_debug_' . $action );
		} catch ( EMR_DebugRedirect $redirect ) {
			return $redirect->getMessage();
		}
		$this->fail( 'The request did not redirect.' );
	}

	/** Runs a request that must die, and returns the wp_die() exception. */
	private function postRefused( $action, $fields = array(), $nonce = null ) {
		try {
			$this->post( $action, $fields, $nonce );
		} catch ( WPDieException $die ) {
			return $die;
		}
		$this->fail( 'The request was not refused.' );
	}

	/*
	 * Hooks
	 */

	public function test_register_hooks_the_spio_section_and_one_admin_post_handler_per_action() {
		$debug = DebugController::getInstance();
		$debug->register();
		$debug->register(); // once per request, however often it is called

		$this->assertSame( 10, has_action( 'shortpixel/settings/debug/sections', array( $debug, 'printSection' ) ) );
		foreach ( array( 'resetQueue', 'removeProcessorKey', 'resetNotices', 'triggerNotice' ) as $action ) {
			$this->assertSame( 10, has_action( 'admin_post_emr_debug_' . $action, array( $debug, 'handleRequest' ) ), $action );
		}
		$this->assertFalse( has_action( 'admin_post_nopriv_emr_debug_resetQueue' ), 'Logged-out requests have no handler.' );
	}

	public function test_admin_init_registers_the_debug_controller() {
		emr()->adminInit();
		$this->assertSame( 10, has_action( 'admin_post_emr_debug_resetNotices', array( DebugController::getInstance(), 'handleRequest' ) ) );
	}

	/*
	 * Request checks
	 */

	public function test_a_user_without_manage_options_is_refused_and_nothing_changes() {
		DebugController::getInstance()->register();
		Notices::addNormal( 'keep me' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$die = $this->postRefused( 'resetNotices' );
		$this->assertStringContainsString( 'not allowed', $die->getMessage() );
		$this->assertSame( 1, Notices::getInstance()->countNotices() );
	}

	public function test_a_missing_or_invalid_nonce_is_refused_and_nothing_changes() {
		DebugController::getInstance()->register();
		Notices::addNormal( 'keep me' );

		$this->assertStringContainsString( 'nonce', $this->postRefused( 'resetNotices', array(), '' )->getMessage() );
		$this->assertStringContainsString( 'nonce', $this->postRefused( 'resetNotices', array(), 'invalid' )->getMessage() );
		$this->assertSame( 1, Notices::getInstance()->countNotices() );
	}

	public function test_the_nonce_of_one_action_does_not_open_another() {
		DebugController::getInstance()->register();
		Notices::addNormal( 'keep me' );

		$die = $this->postRefused( 'resetNotices', array(), wp_create_nonce( 'emr_debug_triggerNotice' ) );
		$this->assertStringContainsString( 'nonce', $die->getMessage() );
		$this->assertSame( 1, Notices::getInstance()->countNotices() );
	}

	public function test_an_unknown_action_is_refused() {
		add_action( 'admin_post_emr_debug_dropTables', array( DebugController::getInstance(), 'handleRequest' ) );

		$this->assertStringContainsString( 'Unknown', $this->postRefused( 'dropTables' )->getMessage() );
	}

	/*
	 * Redirect
	 */

	public function test_a_request_returns_to_the_debug_tab_on_the_emr_view_naming_the_action() {
		DebugController::getInstance()->register();

		$target = $this->post( 'removeProcessorKey' );
		$query  = array();
		wp_parse_str( (string) wp_parse_url( $target, PHP_URL_QUERY ), $query );

		$this->assertStringStartsWith( admin_url( 'options-general.php' ), $target );
		$this->assertSame( 'wp-shortpixel-settings', $query['page'] );
		$this->assertSame( 'emr', $query['debug-view'] );
		$this->assertSame( 'removeProcessorKey', $query['emr-debug-done'] );
	}

	public function test_a_foreign_redirect_target_falls_back_to_the_spio_debug_tab() {
		DebugController::getInstance()->register();

		$target = $this->post( 'removeProcessorKey', array( DebugController::REDIRECT_FIELD => 'https://evil.example/' ) );
		$this->assertStringStartsWith( admin_url( 'options-general.php?page=wp-shortpixel-settings&part=debug' ), $target );
	}

	/*
	 * Actions
	 */

	public function test_resetQueue_empties_the_bulk_queue() {
		DebugController::getInstance()->register();
		$id = $this->makeImageAttachment( 300, 200 );
		( new QueueController() )->addItemToQueue( BulkImage::getById( $id ), array( 'action' => 'remove_background' ) );
		$this->assertCount( 1, $this->queueRows( $id ) );

		$this->post( 'resetQueue' );
		$this->assertCount( 0, $this->queueRows() );
	}

	public function test_resetQueue_with_uninstall_removes_the_queue_status() {
		DebugController::getInstance()->register();
		$id = $this->makeImageAttachment( 300, 200 );
		( new QueueController() )->addItemToQueue( BulkImage::getById( $id ), array( 'action' => 'remove_background' ) );

		$this->post( 'resetQueue', array( 'use_uninstall' => '1' ) );
		$this->assertCount( 0, $this->queueRows() );
		$status = get_option( 'shortqwp_' . \EnableMediaReplace\InstallHelper::QUEUE_SLUG );
		$this->assertTrue( false === $status || ! isset( $status[ \EnableMediaReplace\InstallHelper::QUEUE_NAME ] ), 'The status of the queue is gone.' );
	}

	public function test_removeProcessorKey_deletes_the_processor_key() {
		DebugController::getInstance()->register();
		set_transient( BulkAjaxController::SECRET_TRANSIENT, 'abc', 120 );

		$this->post( 'removeProcessorKey' );
		$this->assertFalse( BulkAjaxController::getInstance()->getProcessorKey() );
	}

	public function test_resetNotices_deletes_every_stored_notice() {
		DebugController::getInstance()->register();
		Notices::addNormal( 'one' );
		Notices::addWarning( 'two' );

		$this->post( 'resetNotices' );
		$this->assertSame( 0, Notices::getInstance()->countNotices() );
	}

	public function test_triggerNotice_queues_the_bulk_enhance_announcement_again() {
		DebugController::getInstance()->register();
		$this->assertFalse( Notices::getInstance()->getNoticeByID( UIHelper::NOTICE_BULK_ENHANCE ) );

		$this->post( 'triggerNotice', array( 'notice' => 'bulk-enhance' ) );
		$this->assertNotFalse( Notices::getInstance()->getNoticeByID( UIHelper::NOTICE_BULK_ENHANCE ) );

		// Again while it is stored: replaced, not refused.
		$this->post( 'triggerNotice', array( 'notice' => 'bulk-enhance' ) );
		$ids = array_map( function ( $notice ) { return $notice->getID(); }, Notices::getInstance()->getNotices() );
		$this->assertSame( 1, count( array_keys( $ids, UIHelper::NOTICE_BULK_ENHANCE, true ) ) );
	}

	public function test_triggerNotice_remote_clears_the_remote_notice_cache() {
		set_transient( DebugController::REMOTE_NOTICE_TRANSIENT, 'true', DAY_IN_SECONDS );

		$this->assertTrue( DebugController::getInstance()->triggerNotice( 'remote' ) );
		$this->assertFalse( get_transient( DebugController::REMOTE_NOTICE_TRANSIENT ) );
	}

	public function test_triggerNotice_all_does_both() {
		set_transient( DebugController::REMOTE_NOTICE_TRANSIENT, 'true', DAY_IN_SECONDS );

		$this->assertTrue( DebugController::getInstance()->triggerNotice( 'trigger-all' ) );
		$this->assertFalse( get_transient( DebugController::REMOTE_NOTICE_TRANSIENT ) );
		$this->assertNotFalse( Notices::getInstance()->getNoticeByID( UIHelper::NOTICE_BULK_ENHANCE ) );
	}

	public function test_triggerNotice_refuses_an_unknown_notice() {
		$this->assertFalse( DebugController::getInstance()->triggerNotice( 'EMR999' ) );
		$this->assertSame( 0, Notices::getInstance()->countNotices() );
	}

	public function test_runAction_refuses_an_unknown_action() {
		$this->assertFalse( DebugController::getInstance()->runAction( 'dropTables' ) );
	}

	/*
	 * Data
	 */

	public function test_getEnvData_holds_the_envhelper_flags() {
		$env = DebugController::getInstance()->getEnvData();
		foreach ( array( 'is_multisite', 'is_mainsite', 'is_network_admin', 'is_ajaxcall', 'is_jsoncall', 'is_croncall', 'executionStart', 'executionLimit', 'memoryLimit' ) as $name ) {
			$this->assertArrayHasKey( $name, $env );
		}
	}
}
