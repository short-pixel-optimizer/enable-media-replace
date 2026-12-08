<?php
/**
 * Tests for EnableMediaReplace\ViewController\DebugViewController
 * (classes/ViewController/DebugViewController.php) and its template
 * views/debug/view-debug.php, printed through
 * DebugController::printSection() as SPIO's
 * `shortpixel/settings/debug/sections` action does.
 *
 * @package Enable_Media_Replace
 */

require_once dirname( __DIR__ ) . '/Controller/Bulk/BulkTestHelpers.php';

use EnableMediaReplace\Controller\DebugController;
use EnableMediaReplace\Notices\NoticeController as Notices;

class DebugViewControllerTest extends WP_UnitTestCase {

	const TAB_URL = 'options-general.php?page=wp-shortpixel-settings&part=debug';

	/** Installs the shared queue table outside the test transaction (see BulkViewControllerTest). */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		( new \EnableMediaReplace\ShortQ\ShortQ( \EnableMediaReplace\InstallHelper::QUEUE_SLUG ) )->getQueue( \EnableMediaReplace\InstallHelper::QUEUE_NAME )->install();
	}

	use EMR_BulkTestHelpers;

	/** @var int */
	private $savedUser;

	/** @var array */
	private $savedGet;

	public function set_up() {
		parent::set_up();
		$this->bulkSetUp();
		$this->savedUser = get_current_user_id();
		$this->savedGet  = $_GET;
		$this->clearNotices();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET = $this->savedGet;
		wp_set_current_user( $this->savedUser );
		$this->clearNotices();
		$this->bulkTearDown();
		parent::tear_down();
	}

	/** Empties the notice store and the notices loaded in this request. */
	private function clearNotices() {
		Notices::resetNotices();
		new Notices();
	}

	private function render( $url = null ) {
		ob_start();
		DebugController::getInstance()->printSection( null === $url ? admin_url( self::TAB_URL ) : $url );
		return ob_get_clean();
	}

	/** @return DOMXPath */
	private function xpath( $html ) {
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>' );
		libxml_clear_errors();
		return new DOMXPath( $doc );
	}

	public function test_a_user_without_manage_options_gets_nothing() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render() );
	}

	public function test_the_environment_shows_each_envhelper_flag_as_name_and_value() {
		$x = $this->xpath( $this->render() );

		$names = array();
		foreach ( $x->query( '//div[contains(@class,"emr-debug")]/div[@class="env"][1]/div[@class="flex"][1]/span[position() mod 2 = 1]' ) as $span ) {
			$names[] = $span->textContent;
		}
		$this->assertSame( array_keys( get_object_vars( emr()->env() ) ), $names );
	}

	public function test_every_form_posts_to_admin_post_with_its_own_action_nonce_and_return_url() {
		$x     = $this->xpath( $this->render() );
		$forms = $x->query( '//form' );
		$this->assertSame( 4, $forms->length );

		$actions = array();
		foreach ( $forms as $form ) {
			$this->assertSame( 'post', $form->getAttribute( 'method' ) );
			$this->assertSame( admin_url( 'admin-post.php' ), $form->getAttribute( 'action' ) );

			$action = $x->query( './/input[@name="action"]', $form )->item( 0 )->getAttribute( 'value' );
			$nonce  = $x->query( './/input[@name="' . DebugController::NONCE_FIELD . '"]', $form )->item( 0 )->getAttribute( 'value' );
			$return = $x->query( './/input[@name="' . DebugController::REDIRECT_FIELD . '"]', $form )->item( 0 )->getAttribute( 'value' );

			$this->assertSame( 1, wp_verify_nonce( $nonce, $action ), $action );
			$this->assertSame( add_query_arg( 'debug-view', 'emr', admin_url( self::TAB_URL ) ), $return );
			$this->assertSame( 0, $x->query( './/input[@name="_wp_http_referer"]', $form )->length, 'No referer field: the return URL is explicit.' );
			$actions[] = $action;
		}
		$this->assertSame( array( 'emr_debug_resetQueue', 'emr_debug_removeProcessorKey', 'emr_debug_resetNotices', 'emr_debug_triggerNotice' ), $actions );
	}

	public function test_the_return_url_drops_a_previous_done_argument() {
		$x      = $this->xpath( $this->render( add_query_arg( 'emr-debug-done', 'resetNotices', admin_url( self::TAB_URL ) ) ) );
		$return = $x->query( '//input[@name="' . DebugController::REDIRECT_FIELD . '"]' )->item( 0 )->getAttribute( 'value' );
		$this->assertStringNotContainsString( 'emr-debug-done', $return );
	}

	public function test_the_notices_table_lists_the_stored_notices() {
		Notices::makePersistent( Notices::addNormal( 'debug test' ), 'EMR-DEBUG-TEST' );

		$x   = $this->xpath( $this->render() );
		$ids = array();
		foreach ( $x->query( '//div[contains(@class,"table notices")]/div[not(@class="head")]/span[1]' ) as $span ) {
			$ids[] = $span->textContent;
		}
		$this->assertContains( 'EMR-DEBUG-TEST', $ids );
	}

	public function test_the_trigger_select_offers_the_triggers() {
		$x      = $this->xpath( $this->render() );
		$values = array();
		foreach ( $x->query( '//select[@name="notice"]/option' ) as $option ) {
			$values[] = $option->getAttribute( 'value' );
		}
		$this->assertSame( array_keys( DebugController::getInstance()->getTriggers() ), $values );
	}

	public function test_a_known_done_action_shows_its_message_and_an_unknown_one_nothing() {
		$_GET['emr-debug-done'] = 'resetNotices';
		$this->assertSame( 1, $this->xpath( $this->render() )->query( '//div[contains(@class,"emr-debug-done")]' )->length );

		$_GET['emr-debug-done'] = '<script>';
		$this->assertSame( 0, $this->xpath( $this->render() )->query( '//div[contains(@class,"emr-debug-done")]' )->length );
	}
}
