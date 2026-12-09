<?php
/**
 * Tests for EnableMediaReplace\UIHelper (classes/uihelper.php).
 *
 * The singleton holds per-request preview state (preview size, full source
 * size), so it is reset by reflection before and after every test. Images
 * are uploaded from tests/fixtures/ or generated with GD into the temp
 * directory and uploaded from there; every attachment is deleted with its
 * files in tear_down(). Placeholder HTML is asserted on its structure
 * (classes, attributes, text), not on the exact markup.
 *
 * @package Enable_Media_Replace
 */

use EnableMediaReplace\UIHelper;
use EnableMediaReplace\Notices\NoticeController;

class UIHelperTest extends WP_UnitTestCase {

	/**
	 * Attachment IDs created by the test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	private $attachments = array();

	/**
	 * Temporary files created by the test, deleted in tear_down().
	 *
	 * @var string[]
	 */
	private $temp_files = array();

	/**
	 * Snapshot of $_REQUEST.
	 *
	 * @var array
	 */
	private $saved_request = array();

	/**
	 * Snapshot of the plugin's private feature flags.
	 *
	 * @var array
	 */
	private $saved_features = array();

	/**
	 * Filters added by the test, as array( hook, callback ).
	 *
	 * @var array
	 */
	private $added_filters = array();

	public function set_up() {
		parent::set_up();
		$this->reset_ui_helper();
		$this->reset_notice_controller();
		$this->saved_request  = $_REQUEST;
		$this->saved_features = $this->features();
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		foreach ( $this->added_filters as $filter ) {
			remove_filter( $filter[0], $filter[1] );
		}
		$this->added_filters = array();
		remove_image_size( 'emr_test_preview' );
		remove_image_size( 'emr_test_zero' );
		foreach ( $this->attachments as $id ) {
			wp_delete_attachment( $id, true );
		}
		$this->attachments = array();
		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		$this->temp_files = array();
		$_REQUEST         = $this->saved_request;
		$this->set_features( $this->saved_features );
		wp_set_current_user( 0 );
		$this->reset_notice_controller();
		$this->reset_ui_helper();
		parent::tear_down();
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/** Sets the private static singleton back to null. */
	private function reset_ui_helper() {
		$prop = new ReflectionProperty( UIHelper::class, 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/** Clears the static state of the notices module. */
	private function reset_notice_controller() {
		$values = array(
			'instance'   => null,
			'notices'    => array(),
			'newNotices' => array(),
		);
		foreach ( $values as $name => $value ) {
			$prop = new ReflectionProperty( NoticeController::class, $name );
			$prop->setAccessible( true );
			$prop->setValue( null, $value );
		}
	}

	/** Returns the plugin's private feature flags. */
	private function features() {
		$prop = new ReflectionProperty( get_class( emr() ), 'features' );
		$prop->setAccessible( true );
		return $prop->getValue( emr() );
	}

	/**
	 * Replaces the plugin's private feature flags.
	 *
	 * @param array $features Flags.
	 */
	private function set_features( $features ) {
		$prop = new ReflectionProperty( get_class( emr() ), 'features' );
		$prop->setAccessible( true );
		$prop->setValue( emr(), $features );
	}

	/**
	 * Sets the background feature flag, as adminInit() would.
	 *
	 * @param bool $enabled Flag value.
	 */
	private function set_background_feature( $enabled ) {
		$this->set_features(
			array(
				'replace'       => true,
				'background'    => $enabled,
				'upscale'       => true,
				'remote_notice' => true,
			)
		);
	}

	/** Sets the plugin's feature flags with the given upscale (and background) value. */
	private function set_upscale_feature( $enabled, $background = true ) {
		$this->set_features(
			array(
				'replace'       => true,
				'background'    => $background,
				'upscale'       => $enabled,
				'remote_notice' => true,
			)
		);
	}

	/** An image attachment post with the given metadata width (no file on disk). */
	private function image_of_width( $width, $file = 'emr-up.jpg', $mime = 'image/jpeg' ) {
		$id = $this->attachment_object( $file, $mime );
		wp_update_attachment_metadata( $id, array( 'width' => $width, 'height' => 100, 'file' => $file, 'sizes' => array() ) );
		$this->assertSame( $width, wp_get_attachment_metadata( $id )['width'], 'Precondition: the width is stored.' );
		return $id;
	}

	/**
	 * Reads a protected property of a UIHelper.
	 *
	 * @param UIHelper $helper Instance.
	 * @param string   $name   Property.
	 * @return mixed
	 */
	private function prop( UIHelper $helper, $name ) {
		$prop = new ReflectionProperty( UIHelper::class, $name );
		$prop->setAccessible( true );
		return $prop->getValue( $helper );
	}

	/**
	 * Writes a protected property of a UIHelper.
	 *
	 * @param UIHelper $helper Instance.
	 * @param string   $name   Property.
	 * @param mixed    $value  Value.
	 */
	private function set_prop( UIHelper $helper, $name, $value ) {
		$prop = new ReflectionProperty( UIHelper::class, $name );
		$prop->setAccessible( true );
		$prop->setValue( $helper, $value );
	}

	/**
	 * Calls the protected getImageSizes().
	 *
	 * @param int    $attach_id Attachment ID.
	 * @param string $size      Size name.
	 * @return array|false
	 */
	private function image_sizes( $attach_id, $size ) {
		$helper = UIHelper::getInstance();
		$method = new ReflectionMethod( UIHelper::class, 'getImageSizes' );
		$method->setAccessible( true );
		return $method->invoke( $helper, $attach_id, $size );
	}

	/**
	 * Adds a filter that tear_down() removes.
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 */
	private function filter( $hook, $callback ) {
		add_filter( $hook, $callback );
		$this->added_filters[] = array( $hook, $callback );
	}

	/**
	 * Uploads a copy of a fixture as an attachment.
	 *
	 * @param string $fixture File name under tests/fixtures/.
	 * @return int Attachment ID.
	 */
	private function upload_fixture( $fixture ) {
		return $this->upload( dirname( __DIR__ ) . '/fixtures/' . $fixture );
	}

	/**
	 * Uploads a file as an attachment.
	 *
	 * @param string $path Absolute path; the file is copied, not moved.
	 * @return int Attachment ID.
	 */
	private function upload( $path ) {
		$id = self::factory()->attachment->create_upload_object( $path );
		$this->assertIsInt( $id, 'Precondition: upload of ' . basename( $path ) . ' succeeded.' );
		$this->attachments[] = $id;
		return $id;
	}

	/**
	 * Generates a JPEG of the given size with GD and uploads it.
	 *
	 * @param int  $width          Width in pixels.
	 * @param int  $height         Height in pixels.
	 * @param bool $with_subsizes  Whether WordPress generates the registered sizes.
	 * @return int Attachment ID.
	 */
	private function upload_generated( $width, $height, $with_subsizes = false ) {
		$path = get_temp_dir() . 'emr-uihelper-' . $width . 'x' . $height . '.jpg';
		$image = imagecreatetruecolor( $width, $height );
		imagejpeg( $image, $path );
		$this->temp_files[] = $path;

		if ( ! $with_subsizes ) {
			$this->filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
		}
		$id = $this->upload( $path );
		if ( ! $with_subsizes ) {
			remove_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
		}
		return $id;
	}

	/**
	 * Returns a FileModel of an attachment's file.
	 *
	 * @param int $attach_id Attachment ID.
	 * @return object
	 */
	private function file_of( $attach_id ) {
		return emr()->filesystem()->getFile( get_attached_file( $attach_id ) );
	}

	/**
	 * Parses the query string of a URL.
	 *
	 * @param string $url URL.
	 * @return array
	 */
	private function query_of( $url ) {
		$args = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return $args;
	}

	/* ------------------------------------------------------------------
	 * Singleton and URLs
	 * ------------------------------------------------------------------ */

	public function test_get_instance_returns_the_singleton_used_by_emr() {
		$helper = UIHelper::getInstance();

		$this->assertInstanceOf( UIHelper::class, $helper );
		$this->assertSame( $helper, UIHelper::getInstance() );
		$this->assertSame( $helper, emr()->uiHelper() );
	}

	public function test_get_form_url_defaults_to_the_upload_action() {
		$url  = UIHelper::getInstance()->getFormUrl( 37 );
		$args = $this->query_of( $url );

		$this->assertIsString( $url );
		$this->assertStringStartsWith( admin_url( 'upload.php' ) . '?', $url );
		$this->assertSame( 'enable-media-replace/enable-media-replace.php', $args['page'] );
		$this->assertSame( 'media_replace_upload', $args['action'] );
		$this->assertSame( '37', $args['attachment_id'] );
		$this->assertArrayNotHasKey( '_wpnonce', $args );
		$this->assertArrayNotHasKey( 'SHORTPIXEL_DEBUG', $args );
	}

	public function test_get_form_url_uses_a_custom_action() {
		$args = $this->query_of( UIHelper::getInstance()->getFormUrl( 38, 'do_background_replace' ) );

		$this->assertSame( 'do_background_replace', $args['action'] );
		$this->assertSame( '38', $args['attachment_id'] );
	}

	public function test_get_form_url_carries_a_numeric_debug_level_as_int() {
		$_REQUEST['SHORTPIXEL_DEBUG'] = '2.9';

		$args = $this->query_of( UIHelper::getInstance()->getFormUrl( 39 ) );

		$this->assertSame( '2', $args['SHORTPIXEL_DEBUG'] );
	}

	public function test_get_form_url_turns_a_non_numeric_debug_value_into_3() {
		$_REQUEST['SHORTPIXEL_DEBUG'] = 'true"><script>';

		$url  = UIHelper::getInstance()->getFormUrl( 40 );
		$args = $this->query_of( $url );

		$this->assertSame( '3', $args['SHORTPIXEL_DEBUG'] );
		$this->assertStringNotContainsString( 'script', $url );
	}

	public function test_get_succes_redirect_points_at_the_edit_screen_with_emr_replaced() {
		$url  = UIHelper::getInstance()->getSuccesRedirect( 41 );
		$args = $this->query_of( $url );

		$this->assertStringStartsWith( admin_url( 'post.php' ) . '?', $url );
		$this->assertSame( 'edit', $args['action'] );
		$this->assertSame( '41', $args['post'] );
		$this->assertSame( '1', $args['emr_replaced'] );
		$this->assertArrayNotHasKey( 'SHORTPIXEL_DEBUG', $args );
	}

	public function test_get_succes_redirect_carries_the_debug_level() {
		$_REQUEST['SHORTPIXEL_DEBUG'] = '4';
		$this->assertSame( '4', $this->query_of( UIHelper::getInstance()->getSuccesRedirect( 42 ) )['SHORTPIXEL_DEBUG'] );

		$_REQUEST['SHORTPIXEL_DEBUG'] = 'on';
		$this->assertSame( '3', $this->query_of( UIHelper::getInstance()->getSuccesRedirect( 42 ) )['SHORTPIXEL_DEBUG'] );
	}

	public function test_get_succes_redirect_passes_through_the_emr_returnurl_filter() {
		$received = array();
		$this->filter(
			'emr_returnurl',
			function ( $url ) use ( &$received ) {
				$received[] = $url;
				return 'https://example.org/emr-custom-return';
			}
		);

		$url = UIHelper::getInstance()->getSuccesRedirect( 43 );

		$this->assertSame( 'https://example.org/emr-custom-return', $url );
		$this->assertCount( 1, $received );
		$this->assertSame( '43', $this->query_of( $received[0] )['post'] );
	}

	public function test_get_background_remove_redirect_points_at_the_prepare_screen() {
		$_REQUEST['SHORTPIXEL_DEBUG'] = '4';

		$url  = UIHelper::getInstance()->getBackgroundRemoveRedirect( 44 );
		$args = $this->query_of( $url );

		$this->assertStringStartsWith( admin_url( 'upload.php' ) . '?', $url );
		$this->assertSame( 'enable-media-replace/enable-media-replace.php', $args['page'] );
		$this->assertSame( 'emr_prepare_remove', $args['action'] );
		$this->assertSame( '44', $args['attachment_id'] );
		$this->assertArrayNotHasKey( '_wpnonce', $args );
		$this->assertArrayNotHasKey( 'SHORTPIXEL_DEBUG', $args );
	}

	public function test_get_failed_redirect_carries_a_valid_media_replace_nonce() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$url  = UIHelper::getInstance()->getFailedRedirect( 45 );
		$args = $this->query_of( $url );

		$this->assertStringStartsWith( admin_url( 'upload.php' ) . '?', $url );
		$this->assertSame( 'media_replace', $args['action'] );
		$this->assertSame( '45', $args['attachment_id'] );
		$this->assertArrayHasKey( '_wpnonce', $args );
		$this->assertSame( 1, wp_verify_nonce( $args['_wpnonce'], 'media_replace' ) );
		$this->assertFalse( wp_verify_nonce( $args['_wpnonce'], 'media_replace_upload' ), 'The nonce is bound to the media_replace action.' );
	}

	public function test_get_failed_redirect_passes_through_the_emr_returnurl_failed_filter() {
		$received = array();
		$this->filter(
			'emr_returnurl_failed',
			function ( $url ) use ( &$received ) {
				$received[] = $url;
				return 'https://example.org/emr-failed';
			}
		);

		$this->assertSame( 'https://example.org/emr-failed', UIHelper::getInstance()->getFailedRedirect( 46 ) );
		$this->assertCount( 1, $received );
		$this->assertSame( '46', $this->query_of( $received[0] )['attachment_id'] );
	}

	/* ------------------------------------------------------------------
	 * Author restriction
	 * ------------------------------------------------------------------ */

	public function test_users_with_edit_others_posts_are_not_restricted() {
		foreach ( array( 'administrator', 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

			$this->assertFalse( UIHelper::getInstance()->is_author_restricted(), $role . ' must not be restricted.' );
		}
	}

	public function test_users_without_edit_others_posts_are_restricted() {
		foreach ( array( 'author', 'contributor', 'subscriber' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

			$this->assertTrue( UIHelper::getInstance()->is_author_restricted(), $role . ' must be restricted.' );
		}
	}

	public function test_a_logged_out_visitor_is_restricted() {
		$this->assertSame( 0, get_current_user_id(), 'Precondition: logged out.' );

		$this->assertTrue( UIHelper::getInstance()->is_author_restricted() );
	}

	public function test_get_max_upscale_factor_follows_the_factor_limits() {
		$helper = UIHelper::getInstance();
		$cases  = array( 1000 => 4, 1023 => 4, 1024 => 3, 1199 => 3, 1200 => 0, 5000 => 0 );
		foreach ( $cases as $width => $factor ) {
			$id = $this->image_of_width( $width, 'emr-up-' . $width . '.jpg' );
			$this->assertSame( $factor, $helper->getMaxUpscaleFactor( $id ), $width . ' px' );
		}
		$unknown = $this->attachment_object( 'emr-up-unknown.jpg', 'image/jpeg' );
		$this->assertSame( 4, $helper->getMaxUpscaleFactor( $unknown ), 'An unknown width gets the largest factor.' );
	}

	public function test_supports_upscale_ignores_the_width_but_not_the_type_or_the_feature() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_upscale_feature( true );
		$helper = UIHelper::getInstance();
		$wide   = $this->image_of_width( 5000, 'emr-up-wide.jpg' );
		$pdf    = $this->attachment_object( 'emr-up.pdf', 'application/pdf' );

		$this->assertFalse( $helper->isUpscalable( get_post( $wide ) ), 'Precondition: too wide for isUpscalable().' );
		$this->assertTrue( $helper->supportsUpscale( $wide ) );
		$this->assertTrue( $helper->supportsUpscale( get_post( $wide ) ), 'A post object works too.' );
		$this->assertFalse( $helper->supportsUpscale( $pdf ) );
		$this->assertFalse( $helper->supportsUpscale( 0 ) );

		$this->set_upscale_feature( false );
		$this->assertFalse( $helper->supportsUpscale( $wide ), 'The feature flag (and the author restriction in it) still applies.' );
	}

	public function test_get_operation_button_renders_a_link_or_an_inactive_tile() {
		$helper = UIHelper::getInstance();
		$link   = $helper->getOperationButton( array( 'id' => 'replace', 'url' => 'https://example.org/?a=1&b=2', 'icon' => 'icon-media-replace.svg', 'title' => 'T <b>', 'text' => 'X' ) );
		$this->assertStringStartsWith( '<a class="emr-operation emr-operation-replace" href="https://example.org/?a=1&#038;b=2">', $link );
		$this->assertStringContainsString( '<span class="emr-operation-title">T &lt;b&gt;</span>', $link );
		$this->assertStringNotContainsString( 'emr-operation-new', $link );

		$off = $helper->getOperationButton( array( 'id' => 'upscale', 'url' => null, 'icon' => 'icon-image-upscale.svg', 'title' => 'U', 'text' => 'Y', 'new' => true, 'tooltip' => 'Too "large"' ) );
		$this->assertStringStartsWith( '<span class="emr-operation emr-operation-upscale is-disabled" aria-disabled="true" title="Too &quot;large&quot;">', $off );
		$this->assertStringContainsString( '/img/icons/new.svg', $off );
		$this->assertStringNotContainsString( 'href=', $off );
	}

	/* ------------------------------------------------------------------
	 * Preview size lookup
	 * ------------------------------------------------------------------ */

	public function test_find_image_size_by_max_picks_the_widest_core_size_that_fits() {
		$result = UIHelper::getInstance()->findImageSizeByMax( 600 );

		$this->assertCount( 3, $result );
		$this->assertSame( 'medium', $result[0] );
		$this->assertEquals( 300, $result[1] );
		$this->assertEquals( 300, $result[2] );
	}

	public function test_find_image_size_by_max_accepts_an_exact_width_match() {
		$result = UIHelper::getInstance()->findImageSizeByMax( 150 );

		$this->assertSame( 'thumbnail', $result[0] );
		$this->assertEquals( 150, $result[1] );
	}

	public function test_find_image_size_by_max_picks_a_custom_registered_size() {
		add_image_size( 'emr_test_preview', 555, 444 );

		$this->assertSame( array( 'emr_test_preview', 555, 444 ), UIHelper::getInstance()->findImageSizeByMax( 600 ) );
	}

	public function test_find_image_size_by_max_returns_empty_when_nothing_fits() {
		add_image_size( 'emr_test_zero', 0, 500 );

		$this->assertSame( array( '', 0, 0 ), UIHelper::getInstance()->findImageSizeByMax( 100 ), 'A zero-width size never matches.' );
	}

	public function test_set_preview_sizes_stores_the_size_found_for_1024_pixels() {
		$helper = UIHelper::getInstance();
		$this->assertSame( '', $this->prop( $helper, 'preview_size' ), 'Precondition: empty until set.' );

		$this->assertNull( $helper->setPreviewSizes() );

		$this->assertSame( 'large', $this->prop( $helper, 'preview_size' ), 'The core "large" size is exactly 1024 wide.' );
		$this->assertSame( 1024, (int) $this->prop( $helper, 'preview_width' ) );
		$this->assertSame( 1024, (int) $this->prop( $helper, 'preview_height' ) );
	}

	/* ------------------------------------------------------------------
	 * Source sizes and getImageSizes()
	 * ------------------------------------------------------------------ */

	public function test_set_source_sizes_stores_the_full_dimensions() {
		$id     = $this->upload_fixture( 'codeispoetry.png' );
		$helper = UIHelper::getInstance();

		$helper->setSourceSizes( $id );

		$this->assertSame( 190, $this->prop( $helper, 'full_width' ) );
		$this->assertSame( 15, $this->prop( $helper, 'full_height' ) );
	}

	public function test_set_source_sizes_leaves_the_sizes_untouched_without_image_data() {
		$helper = UIHelper::getInstance();
		$this->set_prop( $helper, 'full_width', 77 );
		$this->set_prop( $helper, 'full_height', 66 );

		$helper->setSourceSizes( 987654 );

		$this->assertSame( 77, $this->prop( $helper, 'full_width' ) );
		$this->assertSame( 66, $this->prop( $helper, 'full_height' ) );
	}

	public function test_get_image_sizes_reads_a_registered_size_from_the_metadata() {
		$id   = $this->upload_generated( 1200, 800, true );
		$data = $this->image_sizes( $id, 'medium' );

		$this->assertIsArray( $data );
		$this->assertSame( 300, $data[1] );
		$this->assertSame( 200, $data[2] );
		$this->assertStringEndsWith( '-300x200.jpg', $data[0] );
	}

	public function test_get_image_sizes_falls_back_to_the_full_image() {
		$id   = $this->upload_fixture( 'test-image.jpg' );
		$data = $this->image_sizes( $id, 'full' );

		$this->assertIsArray( $data );
		$this->assertSame( wp_get_attachment_url( $id ), $data[0] );
		$this->assertSame( 50, $data[1] );
		$this->assertSame( 50, $data[2] );

		$meta = wp_get_attachment_metadata( $id );
		$this->assertArrayNotHasKey( 'medium', $meta['sizes'], 'Precondition: 50x50 has no medium size.' );
		$medium = $this->image_sizes( $id, 'medium' );
		$this->assertSame( 50, $medium[1], 'A size missing from the metadata falls back to the full image.' );
		$this->assertSame( 50, $medium[2] );
	}

	public function test_get_image_sizes_returns_false_for_a_missing_attachment() {
		$this->assertFalse( $this->image_sizes( 987654, 'full' ) );
	}

	/**
	 * UIHelper::getImageSizes() decides whether to read an SVG's size from the
	 * file (fixSVGSize()) by testing the MIME type from wp_get_image_mime().
	 * That function detects types with exif_imagetype() / getimagesize(),
	 * which do not recognise SVG before PHP 8.5 and return false, so on those
	 * PHP versions the SVG branch never runs: an SVG attachment comes back as
	 * 0 x 0 although its root element declares 321 x 123. PHP 8.5's
	 * getimagesize() recognises SVG, so there the branch runs and the
	 * dimensions are correct; this test asserts the correct values on that
	 * version. The correct behaviour on every version is to take the MIME
	 * type from the attachment (get_post_mime_type() or wp_check_filetype())
	 * so that fixSVGSize() fills in 321 and 123.
	 *
	 * How to recognise the fix: on PHP below 8.5 $data[1] and $data[2] become
	 * 321 and 123 and the assertSame( 0, ... ) assertions fail.
	 */
	public function test_get_image_sizes_ignores_the_svg_dimensions_pinned_for_deferred_fix() {
		$this->filter(
			'upload_mimes',
			function ( $mimes ) {
				$mimes['svg'] = 'image/svg+xml';
				return $mimes;
			}
		);
		$id = $this->upload_fixture( 'test-vector.svg' );
		$this->assertSame( 'image/svg+xml', get_post_mime_type( $id ), 'Precondition: uploaded as SVG.' );
		$detected = wp_get_image_mime( get_attached_file( $id ) );

		$data = $this->image_sizes( $id, 'full' );

		$this->assertIsArray( $data );
		if ( false === $detected ) {
			// PHP below 8.5: getimagesize() does not know SVG, the branch is skipped.
			$this->assertSame( 0, $data[1] );
			$this->assertSame( 0, $data[2] );
		} else {
			$this->assertSame( 'image/svg+xml', $detected, 'Precondition: PHP detects SVG.' );
			$this->assertSame( 321, $data[1] );
			$this->assertSame( 123, $data[2] );
		}
	}

	/* ------------------------------------------------------------------
	 * Preview boxes
	 * ------------------------------------------------------------------ */

	public function test_get_preview_image_renders_a_found_image() {
		$id     = $this->upload_fixture( 'test-image.jpg' );
		$helper = UIHelper::getInstance();

		$html = $helper->getPreviewImage( $id, $this->file_of( $id ) );

		$this->assertMatchesRegularExpression( "/<div class='image_placeholder is_image\s*' data-filetype=\"image\/jpeg\"/", $html );
		$this->assertStringContainsString( "<img src='" . esc_url( wp_get_attachment_url( $id ) ) . "'", $html );
		$this->assertStringContainsString( "<span class='upload-title'>Current</span>", $html );
		$this->assertStringContainsString( "<div class='image_size'>2 KB</div>", $html );
		$this->assertStringContainsString( "width='150' height='150'", $html, 'The 50x50 image is raised to 150.' );
		$this->assertStringNotContainsString( 'style=', $html, 'The pane and the image carry no inline style.' );
		$this->assertSame( 50, $this->prop( $helper, 'preview_width' ), 'The stored preview size is the unscaled one.' );
		$this->assertSame( 50, $this->prop( $helper, 'preview_height' ) );
	}

	public function test_get_preview_image_scales_a_wide_image_to_1024_pixels() {
		$id     = $this->upload_generated( 2048, 1536 );
		$helper = UIHelper::getInstance();

		$html = $helper->getPreviewImage( $id, $this->file_of( $id ) );

		$this->assertStringContainsString( "width='1024' height='768'", $html );
		$this->assertStringNotContainsString( 'style=', $html );
		$this->assertSame( 1024.0, $this->prop( $helper, 'preview_width' ) );
		$this->assertSame( 768.0, $this->prop( $helper, 'preview_height' ) );
	}

	public function test_get_preview_image_scales_by_the_larger_ratio() {
		$id     = $this->upload_generated( 1536, 2560 );
		$helper = UIHelper::getInstance();

		$html = $helper->getPreviewImage( $id, $this->file_of( $id ) );

		$this->assertStringContainsString( "width='614' height='1024'", $html, '2560 / 1024 = 2.5: 1536 / 2.5 = 614.4, floored.' );
		$this->assertSame( 614.0, $this->prop( $helper, 'preview_width' ) );
		$this->assertSame( 1024.0, $this->prop( $helper, 'preview_height' ) );
	}

	public function test_get_preview_image_does_not_scale_exactly_1024_pixels() {
		$id     = $this->upload_generated( 1024, 300 );
		$helper = UIHelper::getInstance();

		$html = $helper->getPreviewImage( $id, $this->file_of( $id ) );

		$this->assertStringContainsString( "width='1024' height='300'", $html );
		$this->assertSame( 1024, $this->prop( $helper, 'preview_width' ) );
	}

	public function test_get_preview_image_uses_the_preview_size() {
		$id     = $this->upload_generated( 1200, 800, true );
		$helper = UIHelper::getInstance();
		$helper->setPreviewSizes();
		$this->assertSame( 'large', $this->prop( $helper, 'preview_size' ), 'Precondition: large is the preview size.' );

		$html = $helper->getPreviewImage( $id, $this->file_of( $id ) );

		$this->assertStringContainsString( '-1024x683.jpg', $html );
		$this->assertStringContainsString( "width='1024' height='683'", $html );
		$this->assertStringContainsString( "data-zoom-src='", $html, 'The full-size file for the magnifier.' );
		$this->assertMatchesRegularExpression( "/data-zoom-src='[^']*\/[^'\/]+\.jpg'/", $html );
		$this->assertDoesNotMatchRegularExpression( "/data-zoom-src='[^']*-1024x683\.jpg'/", $html, 'Not the preview size.' );
	}

	public function test_get_preview_image_args_override_the_defaults() {
		$id = $this->upload_fixture( 'test-image.jpg' );

		$html = UIHelper::getInstance()->getPreviewImage( $id, $this->file_of( $id ), array( 'remove_bg_ui' => true ) );

		$this->assertStringContainsString( "<span class='upload-title'>Preview</span>", $html );
		$this->assertStringContainsString( 'id="overlay"', $html );
	}

	public function test_get_preview_image_for_attach_id_minus_one_is_an_empty_placeholder() {
		$file = emr()->filesystem()->getFile( get_temp_dir() . 'emr-missing-file.jpg' );

		$html = UIHelper::getInstance()->getPreviewImage( -1, $file );

		$this->assertMatchesRegularExpression( "/<div class='image_placeholder not_image\s*'\s*>/", $html );
		$this->assertStringContainsString( "<div class='dashicons '>", $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( 'data-filetype', $html );
	}

	public function test_get_preview_image_with_a_missing_file_shows_the_error_icon() {
		$id   = $this->upload_fixture( 'test-image.jpg' );
		$file = emr()->filesystem()->getFile( get_temp_dir() . 'emr-missing-file.jpg' );
		$this->assertFalse( $file->exists(), 'Precondition: the file does not exist.' );

		$html = UIHelper::getInstance()->getPreviewImage( $id, $file );

		$this->assertStringContainsString( 'not_image', $html );
		$this->assertStringContainsString( "<div class='dashicons dashicons-no'>", $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	public function test_get_preview_image_falls_back_to_the_file_preview_for_a_pdf() {
		$id   = self::factory()->attachment->create_object(
			array(
				'file'           => 'emr-document.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		$file = emr()->filesystem()->getFile( get_temp_dir() . 'emr-document.pdf' );

		$html = UIHelper::getInstance()->getPreviewImage( $id, $file );

		$this->assertStringContainsString( 'is_document', $html );
		$this->assertStringContainsString( 'data-filetype="application/pdf"', $html );
		$this->assertStringNotContainsString( 'style=', $html );
		$this->assertStringContainsString( 'dashicons-media-document', $html );
	}

	public function test_get_preview_error_is_a_non_image_box_with_the_error_icon() {
		$helper = UIHelper::getInstance();
		$this->set_prop( $helper, 'preview_width', 300 );
		$this->set_prop( $helper, 'preview_height', 100 );

		$html = $helper->getPreviewError( -1 );

		$this->assertStringContainsString( 'not_image', $html );
		$this->assertStringContainsString( "<div class='dashicons dashicons-no'>", $html );
		$this->assertStringNotContainsString( 'style=', $html, 'The stored preview size is not printed on the pane.' );
	}

	public function test_get_preview_file_shows_name_mime_and_size() {
		$id     = $this->upload_fixture( 'test-image.jpg' );
		$helper = UIHelper::getInstance();
		$helper->setSourceSizes( $id );
		$file = $this->file_of( $id );

		$html = $helper->getPreviewFile( $id, $file );

		$this->assertStringContainsString( 'not_image is_document', $html );
		$this->assertStringContainsString( 'data-filetype="image/jpeg"', $html );
		$this->assertStringContainsString( "<span class='textlayer'>" . $file->getFileName() . '</span>', $html );
		$this->assertStringContainsString( "<div class='image_size'>2 KB</div>", $html );
		$this->assertStringNotContainsString( 'style=', $html );
	}

	public function test_get_preview_file_falls_back_to_the_post_mime_type() {
		$path = get_temp_dir() . 'emr-notes.emrtest';
		file_put_contents( $path, 'not a known file type' );
		$this->temp_files[] = $path;
		$id   = self::factory()->attachment->create_object(
			array(
				'file'           => $path,
				'post_mime_type' => 'application/x-emr-test',
			)
		);
		$file = emr()->filesystem()->getFile( $path );
		$this->assertFalse( $file->getMime(), 'Precondition: the server cannot detect the type.' );

		$html = UIHelper::getInstance()->getPreviewFile( $id, $file );

		$this->assertStringContainsString( 'data-filetype="application/x-emr-test"', $html );
	}

	public function test_get_preview_file_as_upload_zone() {
		$file = emr()->filesystem()->getFile( get_temp_dir() . 'emr-missing-file.jpg' );

		$html = UIHelper::getInstance()->getPreviewFile( -1, $file, array( 'is_upload' => true ) );

		$this->assertStringContainsString( 'upload-file-action', $html );
		$this->assertStringContainsString( '<input type="file" name="userfile" id="upload-file" />', $html );
		$this->assertStringContainsString( "<span class='upload-title'>New</span>", $html );
	}

	/* ------------------------------------------------------------------
	 * getPlaceHolder()
	 * ------------------------------------------------------------------ */

	public function test_placeholder_defaults() {
		$html = UIHelper::getInstance()->getPlaceHolder( array() );

		$this->assertIsString( $html );
		$this->assertMatchesRegularExpression( "/^<div class='image_placeholder is_image\s*'\s*>/", $html );
		$this->assertStringContainsString( "<span class='upload-title'>Current</span>", $html );
		$this->assertStringContainsString( "<div class='dashicons dashicons-media-document'>", $html );
		$this->assertStringContainsString( "<div class='image_size'></div>", $html );
		$this->assertStringNotContainsString( 'data-filetype', $html );
		$this->assertStringNotContainsString( 'textlayer', $html );
		$this->assertStringNotContainsString( 'overlay', $html );
		$this->assertStringEndsWith( '</div>', $html );
	}

	public function test_placeholder_prints_no_inline_size_whatever_width_and_height_are_passed() {
		$helper = UIHelper::getInstance();

		foreach ( array( array(), array( 'width' => 10, 'height' => 149 ), array( 'width' => 400, 'height' => 151 ) ) as $args ) {
			$html = $helper->getPlaceHolder( $args );
			$this->assertMatchesRegularExpression( "/^<div class='image_placeholder is_image\s*'\s*>/", $html );
			$this->assertStringNotContainsString( 'style=', $html );
			$this->assertStringNotContainsString( 'px', $html, 'The stylesheets size the pane.' );
		}
	}

	public function test_placeholder_classes_follow_the_flags() {
		$helper = UIHelper::getInstance();

		$this->assertStringContainsString( "image_placeholder not_image'", $helper->getPlaceHolder( array( 'is_image' => false ) ) );
		$this->assertStringContainsString( "image_placeholder is_image is_document'", $helper->getPlaceHolder( array( 'is_document' => true ) ) );
		$this->assertStringContainsString( "image_placeholder not_image is_document upload-file-action'", $helper->getPlaceHolder( array( 'is_image' => false, 'is_document' => true, 'is_upload' => true ) ) );
	}

	public function test_placeholder_upload_interface_needs_is_upload_strictly_true() {
		$html = UIHelper::getInstance()->getPlaceHolder( array( 'is_upload' => 1, 'image' => '<img class="emr-probe" />' ) );

		$this->assertStringContainsString( 'upload-file-action', $html, 'The class uses a loose comparison.' );
		$this->assertStringNotContainsString( 'name="userfile"', $html, 'The upload interface uses a strict comparison.' );
		$this->assertStringContainsString( '<img class="emr-probe" />', $html );
	}

	public function test_placeholder_upload_interface_replaces_title_and_image() {
		$html = UIHelper::getInstance()->getPlaceHolder( array( 'is_upload' => true, 'image' => '<img class="emr-probe" />' ) );

		$this->assertStringContainsString( "<span class='upload-title'>New</span>", $html );
		$this->assertStringContainsString( 'name="userfile"', $html );
		$this->assertStringContainsString( 'drag-and-drop-title', $html );
		$this->assertStringNotContainsString( 'emr-probe', $html );
		$this->assertStringNotContainsString( 'Current', $html );
	}

	public function test_placeholder_writes_the_mime_type_to_data_filetype() {
		$html = UIHelper::getInstance()->getPlaceHolder( array( 'mime_type' => 'image/png' ) );

		$this->assertStringContainsString( 'data-filetype="image/png"', $html );
	}

	public function test_placeholder_shows_the_layer_only_when_full_sizes_are_known() {
		$helper = UIHelper::getInstance();
		$this->assertStringNotContainsString( 'textlayer', $helper->getPlaceHolder( array( 'layer' => 'emr-layer' ) ) );

		$this->set_prop( $helper, 'full_width', 640 );
		$this->assertStringNotContainsString( 'textlayer', $helper->getPlaceHolder( array() ), 'Width alone is not enough.' );

		$this->set_prop( $helper, 'full_height', 480 );
		$this->assertStringContainsString( "<span class='textlayer'>640 x 480</span>", $helper->getPlaceHolder( array() ) );
		$this->assertStringContainsString( "<span class='textlayer'>emr-layer</span>", $helper->getPlaceHolder( array( 'layer' => 'emr-layer' ) ) );
	}

	public function test_placeholder_remove_bg_ui_adds_the_overlay_and_preview_title() {
		$html = UIHelper::getInstance()->getPlaceHolder( array( 'remove_bg_ui' => true ) );

		$this->assertStringContainsString( '<div class="overlay" id="overlay">', $html );
		$this->assertStringContainsString( 'lds-spinner', $html );
		$this->assertStringContainsString( '<h3>Removing background…</h3>', $html );
		$this->assertStringContainsString( "<span class='upload-title'>Preview</span>", $html );
	}

	public function test_placeholder_upscale_ui_adds_the_upscaling_overlay_and_preview_title() {
		$html = UIHelper::getInstance()->getPlaceHolder( array( 'upscale_ui' => true ) );

		$this->assertStringContainsString( '<div class="overlay" id="overlay">', $html );
		$this->assertStringContainsString( 'lds-spinner', $html );
		$this->assertStringContainsString( '<h3>Upscaling image…</h3>', $html );
		$this->assertStringNotContainsString( 'Removing background', $html );
		$this->assertStringContainsString( "<span class='upload-title'>Preview</span>", $html );
		$this->assertStringNotContainsString( "<span class='upload-title'>Current</span>", $html );
	}

	public function test_placeholder_upscale_ui_wins_over_remove_bg_ui() {
		$html = UIHelper::getInstance()->getPlaceHolder( array( 'remove_bg_ui' => true, 'upscale_ui' => true ) );

		$this->assertSame( 1, substr_count( $html, 'id="overlay"' ), 'One overlay.' );
		$this->assertStringContainsString( '<h3>Upscaling image…</h3>', $html );
		$this->assertStringNotContainsString( 'Removing background', $html );
	}

	public function test_placeholder_without_either_ui_flag_has_no_overlay() {
		$html = UIHelper::getInstance()->getPlaceHolder( array( 'upscale_ui' => false, 'remove_bg_ui' => false ) );

		$this->assertStringNotContainsString( 'id="overlay"', $html );
		$this->assertStringContainsString( "<span class='upload-title'>Current</span>", $html );
	}

	public function test_placeholder_formats_the_file_size() {
		$helper = UIHelper::getInstance();

		$this->assertStringContainsString( "<div class='image_size'>1 KB</div>", $helper->getPlaceHolder( array( 'file_size' => 1024 ) ) );
		$this->assertStringContainsString( "<div class='image_size'>3 MB</div>", $helper->getPlaceHolder( array( 'file_size' => 3 * MB_IN_BYTES ) ) );
		$this->assertStringContainsString( "<div class='image_size'></div>", $helper->getPlaceHolder( array( 'file_size' => 0 ) ) );
	}

	/**
	 * The MIME type is printed into the data-filetype attribute through
	 * esc_attr(): a double quote in the value does not end the attribute.
	 * A regular type comes out as it is, for js/emr_admin.js to compare.
	 */
	public function test_placeholder_escapes_the_mime_type() {
		$helper = UIHelper::getInstance();

		$html = $helper->getPlaceHolder( array( 'mime_type' => 'image/x" data-emr-injected="1' ) );

		$this->assertStringContainsString( 'data-filetype="image/x&quot; data-emr-injected=&quot;1"', $html );
		$this->assertStringNotContainsString( 'data-emr-injected="1"', $html );
		$this->assertStringContainsString( 'data-filetype="image/svg+xml"', $helper->getPlaceHolder( array( 'mime_type' => 'image/svg+xml' ) ) );
	}

	/**
	 * The layer (a file name when it comes from getPreviewFile()) is printed
	 * through esc_html(): a file name with markup stays text.
	 */
	public function test_placeholder_escapes_the_layer() {
		$helper = UIHelper::getInstance();
		$this->set_prop( $helper, 'full_width', 640 );
		$this->set_prop( $helper, 'full_height', 480 );

		$html = $helper->getPlaceHolder( array( 'layer' => '<b class="emr-injected">x"y.pdf</b>' ) );

		$this->assertStringContainsString( "<span class='textlayer'>&lt;b class=&quot;emr-injected&quot;&gt;x&quot;y.pdf&lt;/b&gt;</span>", $html );
		$this->assertStringNotContainsString( '<b class="emr-injected">', $html );
	}

	/**
	 * A document pane has the text layer without image dimensions: the file
	 * name for an attachment, escaped; nothing for an image pane.
	 */
	public function test_placeholder_of_a_document_has_the_layer_without_full_sizes() {
		$helper = UIHelper::getInstance();
		$this->set_prop( $helper, 'full_width', 0 );
		$this->set_prop( $helper, 'full_height', 0 );

		$document = $helper->getPlaceHolder( array( 'is_image' => false, 'is_document' => true, 'layer' => 'plan <2027>.xlsx' ) );
		$image    = $helper->getPlaceHolder( array( 'layer' => 'plan.xlsx' ) );

		$this->assertStringContainsString( "<span class='textlayer'>plan &lt;2027&gt;.xlsx</span>", $document );
		$this->assertStringNotContainsString( 'textlayer', $image );
	}

	/**
	 * The document panes of the replace screen for a file that is not an
	 * image: "Current" names the file and gives its size, "New" has an empty
	 * layer for the script to fill and no size, since no file is chosen yet.
	 */
	public function test_get_preview_file_of_a_document_names_it_and_the_upload_zone_starts_empty() {
		$path = get_temp_dir() . 'emr-sheet.xlsx';
		file_put_contents( $path, str_repeat( 'x', 2048 ) );
		$this->temp_files[] = $path;
		$id   = self::factory()->attachment->create_object(
			array(
				'file'           => $path,
				'post_mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			)
		);
		$file   = emr()->filesystem()->getFile( $path );
		$helper = UIHelper::getInstance();
		$helper->setSourceSizes( $id );

		$current = $helper->getPreviewFile( $id, $file );
		$upload  = $helper->getPreviewFile( -1, $file, array( 'is_upload' => true ) );

		$this->assertStringContainsString( 'not_image is_document', $current );
		$this->assertStringContainsString( "<span class='textlayer'>emr-sheet.xlsx</span>", $current );
		$this->assertStringContainsString( "<div class='image_size'>2 KB</div>", $current );
		$this->assertStringContainsString( 'not_image is_document upload-file-action', $upload );
		$this->assertStringContainsString( "<span class='textlayer'></span>", $upload );
		$this->assertStringContainsString( "<div class='image_size'></div>", $upload, 'Not the size of the current file.' );
		$this->assertStringNotContainsString( 'emr-sheet.xlsx', $upload );
	}

	/**
	 * The icon class is printed into the single-quoted class attribute
	 * through esc_attr(): a single quote in the value does not end the
	 * attribute.
	 */
	public function test_placeholder_escapes_the_icon() {
		$html = UIHelper::getInstance()->getPlaceHolder( array( 'icon' => "dashicons-no' data-emr-injected='1" ) );

		$this->assertStringContainsString( "<div class='dashicons dashicons-no&#039; data-emr-injected=&#039;1'>", $html );
		$this->assertStringNotContainsString( "data-emr-injected='1'", $html );
	}

	/* ------------------------------------------------------------------
	 * isBackgroundRemovable()
	 * ------------------------------------------------------------------ */

	/**
	 * Creates an attachment post with a given file name and MIME type.
	 *
	 * @param string $file File name.
	 * @param string $mime MIME type.
	 * @return int
	 */
	private function attachment_object( $file, $mime ) {
		return self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => $mime,
			)
		);
	}

	public function test_background_removable_for_jpeg_and_png_images() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_background_feature( true );
		$helper = UIHelper::getInstance();

		foreach ( array( 'emr-bg.jpg' => 'image/jpeg', 'emr-bg.jpeg' => 'image/jpeg', 'emr-bg.png' => 'image/png', 'emr-bg-legacy.jpg' => 'image/jpg' ) as $file => $mime ) {
			$id = $this->attachment_object( $file, $mime );
			$this->assertTrue( wp_attachment_is_image( $id ), 'Precondition: ' . $file . ' is an image.' );

			$this->assertTrue( $helper->isBackgroundRemovable( $id ), $mime . ' must be removable.' );
		}
		$this->assertTrue( $helper->isBackgroundRemovable( get_post( $id ) ), 'A WP_Post is accepted as well as an ID.' );
	}

	public function test_background_not_removable_for_gif_and_webp_images() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_background_feature( true );
		$helper = UIHelper::getInstance();

		foreach ( array( 'emr-bg.gif' => 'image/gif', 'emr-bg.webp' => 'image/webp' ) as $file => $mime ) {
			$id = $this->attachment_object( $file, $mime );
			$this->assertTrue( wp_attachment_is_image( $id ), 'Precondition: ' . $file . ' is an image.' );

			$this->assertFalse( $helper->isBackgroundRemovable( $id ), $mime . ' must not be removable.' );
		}
	}

	public function test_background_not_removable_for_a_non_image() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_background_feature( true );
		$id = $this->attachment_object( 'emr-bg.pdf', 'application/pdf' );

		$this->assertFalse( UIHelper::getInstance()->isBackgroundRemovable( $id ) );
	}

	public function test_background_not_removable_when_the_feature_is_off() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_background_feature( false );
		$id = $this->attachment_object( 'emr-bg-off.jpg', 'image/jpeg' );

		$this->assertFalse( UIHelper::getInstance()->isBackgroundRemovable( $id ) );
	}

	public function test_background_not_removable_for_an_author_restricted_user() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->set_background_feature( true );
		$id = $this->attachment_object( 'emr-bg-author.jpg', 'image/jpeg' );

		$this->assertFalse( UIHelper::getInstance()->isBackgroundRemovable( $id ) );
	}

	/* ------------------------------------------------------------------
	 * getUpscaleFactors() / isUpscalable()
	 * ------------------------------------------------------------------ */

	public function test_upscale_factors_map_each_factor_to_its_maximum_source_width() {
		$factors = UIHelper::getInstance()->getUpscaleFactors();

		$this->assertSame( array( 2 => 1200, 3 => 1200, 4 => 1024 ), $factors );
		$this->assertSame( 1200, max( $factors ), 'The overall limit isUpscalable() applies.' );
	}

	public function test_upscalable_for_jpeg_and_png_images_below_the_width_limit() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_upscale_feature( true );
		$helper = UIHelper::getInstance();

		foreach ( array( 'emr-up.jpg' => 'image/jpeg', 'emr-up.jpeg' => 'image/jpeg', 'emr-up.png' => 'image/png', 'emr-up-legacy.jpg' => 'image/jpg' ) as $file => $mime ) {
			$id = $this->image_of_width( 800, $file, $mime );
			$this->assertTrue( wp_attachment_is_image( $id ), 'Precondition: ' . $file . ' is an image.' );

			$this->assertTrue( $helper->isUpscalable( get_post( $id ) ), $mime . ' must be upscalable.' );
		}
	}

	public function test_not_upscalable_for_gif_webp_and_non_images() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_upscale_feature( true );
		$helper = UIHelper::getInstance();

		foreach ( array( 'emr-up.gif' => 'image/gif', 'emr-up.webp' => 'image/webp' ) as $file => $mime ) {
			$id = $this->image_of_width( 300, $file, $mime );
			$this->assertTrue( wp_attachment_is_image( $id ), 'Precondition: ' . $file . ' is an image.' );

			$this->assertFalse( $helper->isUpscalable( get_post( $id ) ), $mime . ' must not be upscalable.' );
		}
		$pdf = $this->attachment_object( 'emr-up.pdf', 'application/pdf' );
		$this->assertFalse( $helper->isUpscalable( get_post( $pdf ) ) );
	}

	public function test_not_upscalable_when_the_upscale_feature_is_off() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_upscale_feature( false );
		$id = $this->image_of_width( 300 );

		$this->assertFalse( UIHelper::getInstance()->isUpscalable( get_post( $id ) ) );
		$this->assertTrue( UIHelper::getInstance()->isBackgroundRemovable( $id ), 'The background flag is independent.' );
	}

	public function test_upscalable_when_only_the_background_feature_is_off() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_upscale_feature( true, false );
		$id = $this->image_of_width( 300 );

		$this->assertTrue( UIHelper::getInstance()->isUpscalable( get_post( $id ) ) );
		$this->assertFalse( UIHelper::getInstance()->isBackgroundRemovable( $id ) );
	}

	public function test_not_upscalable_for_an_author_restricted_user() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->set_upscale_feature( true );
		$id = $this->image_of_width( 300 );

		$this->assertFalse( UIHelper::getInstance()->isUpscalable( get_post( $id ) ) );
	}

	public function test_not_upscalable_above_the_largest_factor_width() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_upscale_feature( true );
		$helper = UIHelper::getInstance();

		$this->assertFalse( $helper->isUpscalable( get_post( $this->image_of_width( 1201 ) ) ) );
		$this->assertFalse( $helper->isUpscalable( get_post( $this->image_of_width( 4000, 'emr-up-4k.jpg' ) ) ) );
		$this->assertTrue( $helper->isUpscalable( get_post( $this->image_of_width( 1199, 'emr-up-1199.jpg' ) ) ) );
		$this->assertTrue( $helper->isUpscalable( get_post( $this->image_of_width( 1100, 'emr-up-1100.jpg' ) ) ), 'Only 4x is unavailable at 1100 px; the image is still upscalable.' );
	}

	public function test_upscalable_only_looks_at_the_width_and_passes_without_metadata() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_upscale_feature( true );
		$helper = UIHelper::getInstance();

		$tall = $this->attachment_object( 'emr-up-tall.jpg', 'image/jpeg' );
		wp_update_attachment_metadata( $tall, array( 'width' => 300, 'height' => 5000, 'file' => 'emr-up-tall.jpg', 'sizes' => array() ) );
		$this->assertTrue( $helper->isUpscalable( get_post( $tall ) ), 'The height is not limited.' );

		$bare = $this->attachment_object( 'emr-up-bare.jpg', 'image/jpeg' );
		$this->assertFalse( wp_get_attachment_metadata( $bare ), 'Precondition: no metadata.' );
		$this->assertTrue( $helper->isUpscalable( get_post( $bare ) ) );
	}

	/**
	 * isUpscalable() uses `>` against the largest factor width (1200), while
	 * views/prepare-upscale.php disables a factor when its width is `<=` the
	 * image width: for an image exactly 1200 px wide every entry point is
	 * offered, but the screen has every factor disabled and says the image
	 * is too big. Both should agree, so the entry points disappear at 1200.
	 *
	 * How to recognise the fix: isUpscalable() returns false at 1200 px and
	 * the assertTrue below fails.
	 */
	public function test_upscalable_at_exactly_the_width_limit_pinned_for_deferred_fix() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_upscale_feature( true );
		$helper = UIHelper::getInstance();
		$id     = $this->image_of_width( 1200 );
		foreach ( $helper->getUpscaleFactors() as $factor => $max_width ) {
			$this->assertLessThanOrEqual( 1200, $max_width, 'Precondition: the screen disables ' . $factor . 'x at 1200 px.' );
		}

		$this->assertTrue( $helper->isUpscalable( get_post( $id ) ) );
	}

	/**
	 * isBackgroundRemovable() accepts an attachment ID or a WP_Post;
	 * isUpscalable() reads `$post->ID` directly, so an ID raises
	 * "Attempt to read property "ID" on int" (PHP 8; a notice on 7.4) and
	 * the metadata lookup then runs against the global post. It should
	 * resolve the argument with get_post() like the rest of the helper.
	 *
	 * How to recognise the fix: no error is raised and isUpscalable( $id )
	 * returns true like isUpscalable( get_post( $id ) ).
	 */
	public function test_upscalable_rejects_an_attachment_id_pinned_for_deferred_fix() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_upscale_feature( true );
		$helper = UIHelper::getInstance();
		$id     = $this->image_of_width( 300 );
		$this->assertTrue( $helper->isUpscalable( get_post( $id ) ), 'Sentinel: the post object form works.' );
		$this->assertTrue( $helper->isBackgroundRemovable( $id ), 'Sentinel: the sibling check accepts an ID.' );

		$error = null;
		try {
			$helper->isUpscalable( $id );
		} catch ( \PHPUnit\Framework\Error\Error $e ) {
			$error = $e;
		}

		$this->assertInstanceOf( PHP_VERSION_ID >= 80000 ? \PHPUnit\Framework\Error\Warning::class : \PHPUnit\Framework\Error\Notice::class, $error );
		$this->assertMatchesRegularExpression( '/property.*ID/', $error->getMessage() );
	}

	/* ------------------------------------------------------------------
	 * getRelPathNow() and featureNotice()
	 * ------------------------------------------------------------------ */

	public function test_get_rel_path_now_strips_the_leading_slash_of_the_subdir() {
		$this->filter(
			'upload_dir',
			function ( $dir ) {
				$dir['subdir'] = '/2024/05';
				return $dir;
			}
		);

		$this->assertSame( '2024/05', UIHelper::getInstance()->getRelPathNow() );
	}

	public function test_get_rel_path_now_matches_the_current_month_folder() {
		$this->assertMatchesRegularExpression( '#^\d{4}/\d{2}$#', UIHelper::getInstance()->getRelPathNow() );
	}

	public function test_get_rel_path_now_is_empty_without_month_folders() {
		$this->filter(
			'upload_dir',
			function ( $dir ) {
				$dir['subdir'] = '';
				return $dir;
			}
		);

		$this->assertSame( '', UIHelper::getInstance()->getRelPathNow() );
	}

	public function test_get_rel_path_now_is_false_without_a_subdir_entry() {
		$this->filter(
			'upload_dir',
			function ( $dir ) {
				unset( $dir['subdir'] );
				return $dir;
			}
		);

		$this->assertFalse( UIHelper::getInstance()->getRelPathNow() );
	}

	public function test_feature_notice_adds_the_persistent_bulk_enhance_notice_for_an_administrator() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		UIHelper::getInstance()->featureNotice();

		$notice = NoticeController::getInstance()->getNoticeByID( UIHelper::NOTICE_BULK_ENHANCE );

		$this->assertSame( 'EMR002', UIHelper::NOTICE_BULK_ENHANCE );
		$this->assertIsObject( $notice );
		$this->assertTrue( $notice->isPersistent() );
		$this->assertSame( 2 * YEAR_IN_SECONDS, $notice->_debug_getvar( 'suppress_period' ) );
		$stored = get_option( 'EnableMediaReplace-notices' );
		$this->assertCount( 1, $stored );
		$this->assertSame( 'EMR002', $stored[0]->getID() );
	}

	/**
	 * With Bulk Enhance switched off (`emr/feature/bulk`) there is no page to
	 * announce: nothing is queued, and an announcement stored earlier is
	 * removed.
	 */
	public function test_feature_notice_queues_nothing_and_removes_a_stored_one_when_bulk_is_switched_off() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$helper = UIHelper::getInstance();

		add_filter( 'emr/feature/bulk', '__return_false' );
		$helper->featureNotice();
		$queued_while_off = NoticeController::getInstance()->getNoticeByID( UIHelper::NOTICE_BULK_ENHANCE );
		remove_filter( 'emr/feature/bulk', '__return_false' );

		$helper->featureNotice();
		$queued_while_on = NoticeController::getInstance()->getNoticeByID( UIHelper::NOTICE_BULK_ENHANCE );
		$stored_while_on = get_option( 'EnableMediaReplace-notices' );

		add_filter( 'emr/feature/bulk', '__return_false' );
		$helper->featureNotice();
		$after = NoticeController::getInstance()->getNoticeByID( UIHelper::NOTICE_BULK_ENHANCE );
		remove_filter( 'emr/feature/bulk', '__return_false' );

		$this->assertFalse( $queued_while_off );
		$this->assertIsObject( $queued_while_on, 'Control: queued without the filter.' );
		$this->assertCount( 1, $stored_while_on );
		$this->assertFalse( $after, 'The announcement is removed.' );
		$this->assertSame( 0, NoticeController::getInstance()->countNotices() );
	}

	public function test_feature_notice_is_idempotent() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$helper = UIHelper::getInstance();

		$helper->featureNotice();
		$helper->featureNotice();
		$helper->featureNotice();

		$this->assertSame( 1, NoticeController::getInstance()->countNotices() );
		$this->assertCount( 1, get_option( 'EnableMediaReplace-notices' ) );
	}

	public function test_feature_notice_announces_bulk_enhance_and_links_to_its_page() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		UIHelper::getInstance()->featureNotice();

		$notice = NoticeController::getInstance()->getNoticeByID( UIHelper::NOTICE_BULK_ENHANCE );

		$this->assertIsObject( $notice );
		$this->assertStringContainsString( 'New: Bulk Enhance', $notice->message );
		$this->assertStringContainsString( 'Open Bulk Enhance', $notice->message );
		$this->assertStringContainsString( 'upload.php?page=emr-bulk', $notice->message );
		$this->assertStringNotContainsString( 'New beta feature', $notice->message );
	}

	public function test_feature_notice_adds_nothing_for_a_user_without_manage_options() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		UIHelper::getInstance()->featureNotice();

		$this->assertFalse( NoticeController::getInstance()->getNoticeByID( UIHelper::NOTICE_BULK_ENHANCE ) );
		$this->assertSame( 0, NoticeController::getInstance()->countNotices() );
	}

	/* ------------------------------------------------------------------
	 * formatNumber() / formatTS() (SPIO's UiHelper formatters).
	 * ------------------------------------------------------------------ */

	public function test_format_number_localizes_and_drops_a_trailing_double_zero() {
		$this->assertSame( '1,234', UIHelper::formatNumber( 1234 ) );
		$this->assertSame( '1,234', UIHelper::formatNumber( 1234.0 ) );
		$this->assertSame( '33.33', UIHelper::formatNumber( 100 / 3 ) );
		$this->assertSame( '33', UIHelper::formatNumber( 33.333, 0 ) );
		$this->assertSame( '0', UIHelper::formatNumber( 0 ) );
		$this->assertSame( '2,000', UIHelper::formatNumber( '2000' ) );
		$this->assertTrue( UIHelper::formatNumber( true ), 'A non-numeric value passes through untouched.' );
		$this->assertSame( 'n/a', UIHelper::formatNumber( 'n/a' ) );
	}

	public function test_format_number_replaces_a_non_breaking_thousands_separator_with_a_space() {
		global $wp_locale;
		$saved                                     = $wp_locale->number_format;
		$wp_locale->number_format['thousands_sep'] = '&nbsp;';
		$wp_locale->number_format['decimal_point'] = ',';

		$this->assertSame( '1 234', UIHelper::formatNumber( 1234 ) );
		$this->assertSame( '1 234,5', UIHelper::formatNumber( 1234.5, 1 ) );

		$wp_locale->number_format = $saved;
	}

	public function test_format_ts_joins_the_site_date_and_time_formats_with_an_at_sign() {
		$saved = array( 'date_format' => get_option( 'date_format' ), 'time_format' => get_option( 'time_format' ), 'timezone_string' => get_option( 'timezone_string' ), 'gmt_offset' => get_option( 'gmt_offset' ) );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		update_option( 'timezone_string', 'UTC' );

		$this->assertSame( '2023-11-14 @ 22:13', UIHelper::formatTS( 1700000000 ) );

		update_option( 'timezone_string', 'Europe/Bucharest' );
		$this->assertSame( '2023-11-15 @ 00:13', UIHelper::formatTS( 1700000000 ), 'The site timezone, not UTC.' );

		foreach ( $saved as $name => $value ) {
			update_option( $name, $value );
		}
	}

	/*
	 * The review button, area and line.
	 */

	public function test_rate_us_button_opens_the_five_star_review_form_in_a_new_tab() {
		$html = UIHelper::getInstance()->getRateUsButton();

		$this->assertSame( 'https://wordpress.org/support/plugin/enable-media-replace/reviews/?filter=5#new-post', UIHelper::REVIEW_URL );
		$this->assertStringStartsWith( '<a class="emr-rate-us" href="https://wordpress.org/support/plugin/enable-media-replace/reviews/?filter=5#new-post" target="_blank" rel="noopener noreferrer">', $html );
		$this->assertStringContainsString( '<span class="emr-stars" aria-hidden="true">&#11088;&#11088;&#11088;&#11088;&#11088;</span>', $html );
		$this->assertSame( 5, substr_count( $html, '&#11088;' ), 'Five stars, not one as in SPIO.' );
		$this->assertStringEndsWith( '<span class="emr-rate-us-label">Rate Us!</span></a>', $html );
	}

	public function test_review_area_has_a_text_and_a_button_to_the_review_form() {
		$html = UIHelper::getInstance()->getReviewArea();

		$this->assertStringStartsWith( '<div class="emr-bulk-review"><p class="emr-bulk-review-text">Happy with Enable Media Replace? Your review helps other people find the plugin.</p>', $html );
		$this->assertStringContainsString( '<a class="button emr-bulk-review-button" href="https://wordpress.org/support/plugin/enable-media-replace/reviews/?filter=5#new-post" target="_blank" rel="noopener noreferrer">', $html );
		$this->assertSame( 5, substr_count( $html, '&#11088;' ) );
		$this->assertStringEndsWith( '<span>Rate Enable Media Replace</span></a></div>', $html );
		$this->assertSame( 1, substr_count( $html, '<a ' ) );
	}

	public function test_review_line_links_to_the_review_form_and_names_the_stars_for_screen_readers() {
		$html = UIHelper::getInstance()->getReviewLine();

		$this->assertStringStartsWith( '<p class="emr-success-review">Happy with Enable Media Replace? <a class="emr-review-link" href="https://wordpress.org/support/plugin/enable-media-replace/reviews/?filter=5#new-post" target="_blank" rel="noopener noreferrer">Leave us a ', $html );
		$this->assertSame( 5, substr_count( $html, '&#11088;' ) );
		$this->assertStringContainsString( '</span><span class="screen-reader-text">five-star</span> review</a>, it helps us a lot!</p>', $html );
		$this->assertSame( 1, substr_count( $html, '<a ' ) );
	}
}
