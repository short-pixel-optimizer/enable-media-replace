<?php
/**
 * Cross-plugin compatibility: the AI image SEO data of ShortPixel Image
 * Optimizer (SPIO) around an EMR replace.
 *
 * Runs with the REAL shortpixel-image-optimiser plugin active
 * (bin/test.sh --compat downloads + activates it). SPIO keeps the texts its
 * AI generated for an attachment (alt text, caption, description, title) in
 * two places: a record in its own table `shortpixel_aipostmeta` (the
 * generated values and the values the fields had before), and the WordPress
 * fields themselves (`_wp_attachment_image_alt`, post_excerpt, post_content,
 * post_title). A replace swaps the picture, so both describe an image that
 * no longer exists. SPIO reacts on EMR's two contract hooks:
 *
 *   - `wp_handle_replace`, before the swap: SPIO deletes the AI record with
 *     its optimisation data;
 *   - `enable-media-replace-upload-done`, after the swap: with SPIO's
 *     "auto AI" setting on, SPIO queues a new AI request for the attachment
 *     (`handleAiReplaceEnqueue`), chained behind the optimisation when
 *     auto-optimise is on too.
 *
 * The texts in the WordPress fields stay: EMR leaves them in a plain replace
 * and SPIO does not empty them. The new AI request overwrites them, unless
 * SPIO's "preserve existing data" setting (`aiPreserve`) is on: SPIO then
 * takes the old image's AI texts for content to keep (see the two pinned
 * tests at the end).
 *
 * The AI record is seeded through SPIO's own AiDataModel::handleNewData(),
 * the method that stores an API answer. As in test-CompatShortPixel.php, the
 * queue tests wire exactly the upload-done listeners SPIO's initHooks() adds
 * under each setting and remove its `wp_generate_attachment_metadata`
 * listeners, so a queue entry is attributable to EMR's contract hook. No
 * request leaves the machine: the tests read the queued item, they never
 * run the queue.
 *
 * @package Enable_Media_Replace
 */

require_once dirname( __DIR__ ) . '/Integration/ReplaceFlowHelpers.php';

class CompatShortPixelAiTest extends EMR_IntegrationTestCase {

	use EMR_ReplaceFlowHelpers;

	/** The SPIO settings the tests set, restored afterwards. */
	const AI_SETTINGS = array( 'enable_ai', 'autoAI', 'aiPreserve', 'ai_gen_alt', 'ai_gen_caption', 'ai_gen_description', 'ai_gen_post_title', 'ai_gen_filename' );

	/** The texts seeded as the old image's AI data. */
	const OLD_ALT         = 'Red bicycle leaning on a brick wall';
	const OLD_CAPTION     = 'A red bicycle in the old town';
	const OLD_DESCRIPTION = 'A red city bicycle parked against a brick wall on a sunny day.';
	const OLD_TITLE       = 'Red bicycle brick wall';

	/** @var array SPIO setting values before the test, by name. */
	private $savedSettings = array();

	/** @var bool|null SPIO's is_autoprocess flag before the test. */
	private $savedAutoprocess = null;

	/** @var int[] Attachments that got an AI record in the test. */
	private $aiAttachments = array();

	public function set_up() {
		if ( ! defined( 'SHORTPIXEL_PLUGIN_FILE' ) ) {
			$this->markTestSkipped( 'ShortPixel Image Optimizer is not loaded — run via bin/test.sh --compat.' );
		}
		if ( ! class_exists( 'ShortPixel\Model\AiDataModel' ) ) {
			$this->markTestSkipped( 'This ShortPixel Image Optimizer version has no AI image SEO data.' );
		}
		parent::set_up();
		$this->flowSetUp();
		$this->ensureSpioHooksWired();

		$settings = \wpSPIO()->settings();
		foreach ( self::AI_SETTINGS as $name ) {
			$this->savedSettings[ $name ] = $settings->$name;
		}
		$this->savedAutoprocess = \wpSPIO()->env()->is_autoprocess;

		// The AI feature on, the four text fields generated, no file rename.
		$settings->enable_ai          = true;
		$settings->ai_gen_alt         = true;
		$settings->ai_gen_caption     = true;
		$settings->ai_gen_description = true;
		$settings->ai_gen_post_title  = true;
		$settings->ai_gen_filename    = false;
		$settings->aiPreserve         = false;
		$this->setSpioAuto( false, false );
	}

	public function tear_down() {
		global $wpdb;
		foreach ( $this->aiAttachments as $id ) {
			$wpdb->delete( $this->aiTable(), array( 'attach_id' => $id ), array( '%d' ) );
			\ShortPixel\Model\AiDataModel::flushModelCache( $id );
		}
		$this->aiAttachments = array();

		$this->flowTearDown();

		$settings = \wpSPIO()->settings();
		foreach ( $this->savedSettings as $name => $value ) {
			$settings->$name = $value;
		}
		$this->savedSettings             = array();
		\wpSPIO()->env()->is_autoprocess = $this->savedAutoprocess;
		parent::tear_down();
	}

	// -------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------

	/**
	 * SPIO wires its EMR listeners on `init`; fire it once when the listener
	 * is missing, as test-CompatShortPixel.php does.
	 */
	private function ensureSpioHooksWired(): void {
		$admin = \ShortPixel\Controller\AdminController::getInstance();
		if ( ! has_action( 'wp_handle_replace', array( $admin, 'handleReplaceHook' ) ) ) {
			do_action( 'init' );
		}
		$this->assertNotFalse(
			has_action( 'wp_handle_replace', array( $admin, 'handleReplaceHook' ) ),
			'Precondition: SPIO listens to wp_handle_replace.'
		);
	}

	/**
	 * Wires SPIO's automatic processing for the test: the "auto AI" setting
	 * and the auto-optimise flag, and on `enable-media-replace-upload-done`
	 * exactly the listeners SPIO's initHooks() adds under each of them, in
	 * SPIO's order. SPIO's upload listeners on
	 * `wp_generate_attachment_metadata` (which EMR's replace also triggers)
	 * are removed in every state, so a queue entry can only come from EMR's
	 * contract hook (hooks are restored by WP_UnitTestCase).
	 */
	private function setSpioAuto( bool $auto_ai, bool $auto_optimise ): void {
		$admin = \ShortPixel\Controller\AdminController::getInstance();

		\wpSPIO()->settings()->autoAI    = $auto_ai;
		\wpSPIO()->env()->is_autoprocess = $auto_optimise;
		$this->assertSame(
			$auto_ai,
			\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->isAutoAiEnabled(),
			'Precondition: SPIO reports the auto AI state the test asked for.'
		);

		remove_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 5 );
		remove_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleAiImageUploadHook' ), 4 );
		remove_action( 'enable-media-replace-upload-done', array( $admin, 'handleReplaceEnqueue' ), 10 );
		remove_action( 'enable-media-replace-upload-done', array( $admin, 'handleAiReplaceEnqueue' ), 10 );
		if ( $auto_optimise ) {
			add_action( 'enable-media-replace-upload-done', array( $admin, 'handleReplaceEnqueue' ), 10, 3 );
		}
		if ( $auto_ai ) {
			add_action( 'enable-media-replace-upload-done', array( $admin, 'handleAiReplaceEnqueue' ), 10, 3 );
		}
	}

	/** SPIO's AI data table. */
	private function aiTable(): string {
		global $wpdb;
		return $wpdb->prefix . 'shortpixel_aipostmeta';
	}

	/** The number of AI records SPIO holds for the attachment, read from its table. */
	private function aiRecordCount( int $attachment_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $this->aiTable() . ' WHERE attach_id = %d', $attachment_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * The four WordPress fields SPIO's AI writes, read from the database.
	 *
	 * @return array alt, caption, description, title.
	 */
	private function seoFields( int $attachment_id ): array {
		clean_post_cache( $attachment_id );
		$post = get_post( $attachment_id );
		return array(
			'alt'         => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'caption'     => $post->post_excerpt,
			'description' => $post->post_content,
			'title'       => $post->post_title,
		);
	}

	/**
	 * Uploads a JPEG and gives it AI data the way SPIO stores an API answer:
	 * the record in SPIO's table and the four WordPress fields. Verifies both.
	 *
	 * @return int The attachment id.
	 */
	private function uploadWithAiData( string $name ): int {
		$id                    = $this->uploadJpeg( $name . '.jpg', 640, 480 );
		$this->aiAttachments[] = $id;

		\ShortPixel\Model\AiDataModel::getModelByAttachment( $id )->handleNewData(
			array(
				'alt'         => self::OLD_ALT,
				'caption'     => self::OLD_CAPTION,
				'description' => self::OLD_DESCRIPTION,
				'post_title'  => self::OLD_TITLE,
			)
		);

		$this->assertSame( 1, $this->aiRecordCount( $id ), 'Precondition: SPIO stored one AI record for the attachment.' );
		$this->assertTrue( ( new \ShortPixel\Model\AiDataModel( $id ) )->isSomeThingGenerated(), 'Precondition: SPIO reports generated AI data.' );
		$this->assertSame(
			array(
				'alt'         => self::OLD_ALT,
				'caption'     => self::OLD_CAPTION,
				'description' => self::OLD_DESCRIPTION,
				'title'       => self::OLD_TITLE,
			),
			$this->seoFields( $id ),
			'Precondition: the AI texts are in the WordPress fields.'
		);
		return $id;
	}

	/** SPIO's (non-bulk) media queue. */
	private function spioQueue() {
		$queue = ( new \ShortPixel\Controller\QueueController() )->getQueue( 'media' );
		$this->assertIsObject( $queue, 'Precondition: SPIO returns its media queue.' );
		return $queue;
	}

	/**
	 * What SPIO queued for the attachment, or null when it is not in the
	 * queue: the action, the actions chained behind it, the fields of the AI
	 * request and SPIO's per-field status.
	 *
	 * @return array|null action, next_actions, paramlist, returndatalist.
	 */
	private function queuedItem( int $attachment_id ) {
		$queue = $this->spioQueue();
		if ( ! $queue->isItemInQueue( $attachment_id ) ) {
			return null;
		}
		$item = $queue->getItem( $attachment_id );
		$this->assertIsObject( $item, 'Precondition: SPIO returns the queued item.' );
		$data = $item->data();
		// The data comes back from the queue as arrays or objects; compare as arrays.
		return json_decode(
			wp_json_encode(
				array(
					'action'         => $data->action,
					'next_actions'   => $data->next_actions,
					'paramlist'      => $data->paramlist,
					'returndatalist' => $data->returndatalist,
				)
			),
			true
		);
	}

	/** The AI fields a queued request asks the API for, sorted. */
	private function requestedFields( array $item ): array {
		$fields = array_values( array_intersect( array( 'alt', 'caption', 'file', 'image_description', 'title' ), array_keys( (array) $item['paramlist'] ) ) );
		sort( $fields );
		return $fields;
	}

	/** SPIO's per-field status of a queued AI request, by field. */
	private function fieldStatuses( array $item ): array {
		$statuses = array();
		foreach ( (array) $item['returndatalist'] as $field => $entry ) {
			$statuses[ $field ] = $entry['status'];
		}
		ksort( $statuses );
		return $statuses;
	}

	// -------------------------------------------------------------------
	// The AI record is removed on replace
	// -------------------------------------------------------------------

	/**
	 * A plain replace (MODE_REPLACE) makes SPIO delete the AI record of the
	 * attachment: the record described the old picture.
	 */
	public function test_replace_removes_the_ai_record_of_the_replaced_image() {
		$id = $this->uploadWithAiData( 'emr-ai-replace-' . $this->token() );

		$this->addHook( 'wp_handle_replace', $this->record( 'handle_replace' ), 9, 1 );
		$this->replaceMode( $id, $this->tmpJpeg( 640, 480, array( 200, 40, 40 ) ) );

		$this->assertSame( array( 'handle_replace' ), $this->eventNames(), 'EMR fired wp_handle_replace once.' );
		$this->assertSame( 0, $this->aiRecordCount( $id ), 'SPIO holds no AI record for the replaced attachment.' );
		$model = new \ShortPixel\Model\AiDataModel( $id );
		$this->assertFalse( $model->isSomeThingGenerated(), 'SPIO no longer reports generated AI data.' );
		$this->assertTrue( $model->isProcessable(), 'SPIO accepts the attachment for a new AI request.' );
	}

	/**
	 * The same for a replace-and-search (MODE_SEARCHREPLACE), where the file
	 * gets a new name.
	 */
	public function test_search_replace_removes_the_ai_record_of_the_replaced_image() {
		$name = 'emr-ai-search-' . $this->token();
		$id   = $this->uploadWithAiData( $name );

		$this->searchReplaceMode( $id, $this->tmpJpeg( 640, 480, array( 200, 40, 40 ) ), $name . '-new.jpg' );

		$this->assertSame( $name . '-new.jpg', basename( get_attached_file( $id ) ), 'The replace renamed the file.' );
		$this->assertSame( 0, $this->aiRecordCount( $id ), 'SPIO holds no AI record for the replaced attachment.' );
		$this->assertFalse( ( new \ShortPixel\Model\AiDataModel( $id ) )->isSomeThingGenerated(), 'SPIO no longer reports generated AI data.' );
	}

	/**
	 * What stays after the replace, with auto AI off: the texts in the
	 * WordPress fields. A plain replace keeps all four; SPIO removes its
	 * record only and does not put the pre-AI values back (they belonged to
	 * the old picture as well). Nothing is queued.
	 */
	public function test_replace_with_auto_ai_off_keeps_the_field_texts_and_queues_nothing() {
		$admin = \ShortPixel\Controller\AdminController::getInstance();
		$this->assertFalse( has_action( 'enable-media-replace-upload-done', array( $admin, 'handleAiReplaceEnqueue' ) ), 'Precondition: SPIO does not listen for an AI request.' );
		$id = $this->uploadWithAiData( 'emr-ai-manual-' . $this->token() );

		$this->addHook( 'enable-media-replace-upload-done', $this->record( 'upload_done' ), 9, 3 );
		$this->replaceMode( $id, $this->tmpJpeg( 640, 480, array( 200, 40, 40 ) ) );

		$this->assertSame( array( 'upload_done' ), $this->eventNames(), 'EMR fired the contract hook once.' );
		$this->assertSame(
			array(
				'alt'         => self::OLD_ALT,
				'caption'     => self::OLD_CAPTION,
				'description' => self::OLD_DESCRIPTION,
				'title'       => self::OLD_TITLE,
			),
			$this->seoFields( $id ),
			'The four fields still hold the texts generated for the old image.'
		);
		$this->assertNull( $this->queuedItem( $id ), 'SPIO queued nothing for the attachment.' );
	}

	/**
	 * A replace-and-search writes the new file's name into the title (EMR's
	 * own behaviour); the alt text, caption and description stay.
	 */
	public function test_search_replace_resets_the_title_and_keeps_the_other_ai_texts() {
		$name = 'emr-ai-title-' . $this->token();
		$id   = $this->uploadWithAiData( $name );

		$this->searchReplaceMode( $id, $this->tmpJpeg( 640, 480, array( 200, 40, 40 ) ), $name . '-new.jpg' );

		$this->assertSame(
			array(
				'alt'         => self::OLD_ALT,
				'caption'     => self::OLD_CAPTION,
				'description' => self::OLD_DESCRIPTION,
				'title'       => $name . '-new',
			),
			$this->seoFields( $id ),
			'The title is the new file name; the other three fields keep the old texts.'
		);
	}

	// -------------------------------------------------------------------
	// Auto AI: the new request after a replace
	// -------------------------------------------------------------------

	/**
	 * With auto AI on (and "preserve existing data" off), the
	 * `enable-media-replace-upload-done` of a plain replace makes SPIO queue
	 * an AI request that asks for all four fields again, so the answer
	 * overwrites the old image's texts.
	 */
	public function test_replace_with_auto_ai_on_queues_an_ai_request_for_all_four_fields() {
		$this->setSpioAuto( true, false );
		$id = $this->uploadWithAiData( 'emr-ai-auto-' . $this->token() );
		$this->assertNull( $this->queuedItem( $id ), 'Precondition: nothing is queued before the replace.' );

		$this->addHook( 'enable-media-replace-upload-done', $this->record( 'upload_done' ), 9, 3 );
		$this->replaceMode( $id, $this->tmpJpeg( 640, 480, array( 200, 40, 40 ) ) );

		$this->assertSame( array( 'upload_done' ), $this->eventNames(), 'EMR fired the contract hook once.' );
		$this->assertSame( $id, $this->events[0][1][2], 'The hook carries the attachment id as an int.' );

		$item = $this->queuedItem( $id );
		$this->assertIsArray( $item, 'SPIO queued the replaced attachment.' );
		$this->assertSame( 'requestAlt', $item['action'], 'The queued action is the AI request.' );
		$this->assertSame( array( 'retrieveAlt' ), $item['next_actions'], 'Followed by the retrieval of its answer.' );
		$this->assertSame( array( 'alt', 'caption', 'image_description', 'title' ), $this->requestedFields( $item ), 'The request asks for all four fields.' );
		$this->assertSame(
			array(
				'alt'         => \ShortPixel\Model\AiDataModel::F_STATUS_OK,
				'caption'     => \ShortPixel\Model\AiDataModel::F_STATUS_OK,
				'description' => \ShortPixel\Model\AiDataModel::F_STATUS_OK,
				'filename'    => \ShortPixel\Model\AiDataModel::F_STATUS_EXCLUDESETTING,
				'post_title'  => \ShortPixel\Model\AiDataModel::F_STATUS_OK,
			),
			$this->fieldStatuses( $item ),
			'SPIO marks the four fields as to be generated; the file name is off by setting.'
		);
	}

	/**
	 * The same after a replace-and-search: all four fields are asked for.
	 */
	public function test_search_replace_with_auto_ai_on_queues_an_ai_request_for_all_four_fields() {
		$this->setSpioAuto( true, false );
		$name = 'emr-ai-auto-search-' . $this->token();
		$id   = $this->uploadWithAiData( $name );

		$this->searchReplaceMode( $id, $this->tmpJpeg( 640, 480, array( 200, 40, 40 ) ), $name . '-new.jpg' );

		$item = $this->queuedItem( $id );
		$this->assertIsArray( $item, 'SPIO queued the replaced attachment.' );
		$this->assertSame( 'requestAlt', $item['action'], 'The queued action is the AI request.' );
		$this->assertSame( array( 'alt', 'caption', 'image_description', 'title' ), $this->requestedFields( $item ), 'The request asks for all four fields.' );
	}

	/**
	 * With auto-optimise and auto AI both on, SPIO queues the optimisation
	 * and chains the AI request behind it: one queue entry, two actions.
	 */
	public function test_replace_with_auto_optimise_and_auto_ai_on_chains_the_ai_request_behind_the_optimisation() {
		$this->setSpioAuto( true, true );
		$id = $this->uploadWithAiData( 'emr-ai-both-' . $this->token() );

		$this->replaceMode( $id, $this->tmpJpeg( 640, 480, array( 200, 40, 40 ) ) );

		$item = $this->queuedItem( $id );
		$this->assertIsArray( $item, 'SPIO queued the replaced attachment.' );
		$this->assertSame( 'optimize', $item['action'], 'The optimisation runs first.' );
		$this->assertSame( array( 'requestAlt' ), $item['next_actions'], 'The AI request is chained behind it.' );
		$this->assertSame( 0, $this->aiRecordCount( $id ), 'No AI record is left to block the chained request.' );
	}

	// -------------------------------------------------------------------
	// "Preserve existing data": the old AI texts block the new request
	// -------------------------------------------------------------------

	/**
	 * Pins a defect in the interplay with SPIO's "preserve existing data"
	 * setting (`aiPreserve`). After a replace-and-search with auto AI on, the
	 * alt text, caption and description still hold the AI texts of the OLD
	 * image; SPIO deleted its record of having generated them, takes them
	 * for content to preserve, and asks the API for a new title only (EMR
	 * reset the title to the file name, which SPIO never preserves). The
	 * attachment ends with a title for the new picture and three texts that
	 * describe the replaced one, and no AI record to undo them with.
	 *
	 * @todo On a replace, the fields that still hold SPIO's generated values
	 *       should not count as existing content: SPIO's `wp_handle_replace`
	 *       listener (AdminController::handleReplaceHook(), through
	 *       MediaLibraryModel::onDelete()) could empty the fields whose value
	 *       equals the record's generated value before it deletes the record,
	 *       or AiDataModel::getOptimizeData() could skip the preserve check
	 *       for a request that follows a replace.
	 *
	 * The fix is recognised when the queued request asks for all four fields
	 * (or the three fields are empty after the replace): this test then
	 * fails on the requested fields and flips to the regular expectation of
	 * test_search_replace_with_auto_ai_on_queues_an_ai_request_for_all_four_fields.
	 */
	public function test_search_replace_with_preserve_on_requests_a_new_title_only_pinned_for_deferred_fix() {
		\wpSPIO()->settings()->aiPreserve = true;
		$this->setSpioAuto( true, false );
		$name = 'emr-ai-preserve-search-' . $this->token();
		$id   = $this->uploadWithAiData( $name );

		$this->searchReplaceMode( $id, $this->tmpJpeg( 640, 480, array( 200, 40, 40 ) ), $name . '-new.jpg' );

		$this->assertSame( 0, $this->aiRecordCount( $id ), 'Precondition: SPIO deleted the AI record.' );
		$this->assertSame(
			array(
				'alt'         => self::OLD_ALT,
				'caption'     => self::OLD_CAPTION,
				'description' => self::OLD_DESCRIPTION,
				'title'       => $name . '-new',
			),
			$this->seoFields( $id ),
			'Precondition: three fields hold the old AI texts, the title is the new file name.'
		);

		$item = $this->queuedItem( $id );
		$this->assertIsArray( $item, 'SPIO queued the replaced attachment.' );
		$this->assertSame( 'requestAlt', $item['action'], 'The queued action is the AI request.' );
		$this->assertSame( array( 'title' ), $this->requestedFields( $item ), 'Defect: the request asks for the title only.' );
		$this->assertSame(
			array(
				'alt'         => \ShortPixel\Model\AiDataModel::F_STATUS_PREVENTOVERRIDE,
				'caption'     => \ShortPixel\Model\AiDataModel::F_STATUS_PREVENTOVERRIDE,
				'description' => \ShortPixel\Model\AiDataModel::F_STATUS_PREVENTOVERRIDE,
				'filename'    => \ShortPixel\Model\AiDataModel::F_STATUS_EXCLUDESETTING,
				'post_title'  => \ShortPixel\Model\AiDataModel::F_STATUS_OK,
			),
			$this->fieldStatuses( $item ),
			'Defect: SPIO preserves the old image\'s AI texts as if they were existing content.'
		);
	}

	/**
	 * Pins the same defect for a plain replace, where it is complete: EMR
	 * keeps the title too, so with "preserve existing data" on all four
	 * fields count as existing content, SPIO finds nothing to generate and
	 * queues no AI request at all, auto AI or not. The attachment keeps the
	 * four texts of the replaced image.
	 *
	 * @todo See test_search_replace_with_preserve_on_requests_a_new_title_only_pinned_for_deferred_fix.
	 *
	 * The fix is recognised when the replaced attachment is queued with a
	 * `requestAlt` for all four fields: this test then fails on the empty
	 * queue.
	 */
	public function test_replace_with_preserve_on_queues_no_ai_request_pinned_for_deferred_fix() {
		\wpSPIO()->settings()->aiPreserve = true;
		$this->setSpioAuto( true, false );
		$admin = \ShortPixel\Controller\AdminController::getInstance();
		$this->assertSame( 10, has_action( 'enable-media-replace-upload-done', array( $admin, 'handleAiReplaceEnqueue' ) ), 'Precondition: SPIO listens for an AI request.' );
		$id = $this->uploadWithAiData( 'emr-ai-preserve-' . $this->token() );

		$this->addHook( 'enable-media-replace-upload-done', $this->record( 'upload_done' ), 9, 3 );
		$this->replaceMode( $id, $this->tmpJpeg( 640, 480, array( 200, 40, 40 ) ) );

		$this->assertSame( array( 'upload_done' ), $this->eventNames(), 'Precondition: EMR fired the contract hook once.' );
		$this->assertSame( 0, $this->aiRecordCount( $id ), 'Precondition: SPIO deleted the AI record.' );
		$this->assertSame(
			array(
				'alt'         => self::OLD_ALT,
				'caption'     => self::OLD_CAPTION,
				'description' => self::OLD_DESCRIPTION,
				'title'       => self::OLD_TITLE,
			),
			$this->seoFields( $id ),
			'The four fields still hold the texts generated for the old image.'
		);
		$this->assertNull( $this->queuedItem( $id ), 'Defect: SPIO queued no AI request for the replaced attachment.' );

		$model = new \ShortPixel\Model\AiDataModel( $id );
		$this->assertFalse( $model->isProcessable(), 'Defect: SPIO finds nothing to generate.' );
		$this->assertSame( \ShortPixel\Model\AiDataModel::P_NOJOB, $model->getProcessableReason( true ), 'The reason is "no fields to generate", not an existing record.' );
	}
}
