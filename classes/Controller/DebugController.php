<?php
/**
 * EMR's debug data and debug actions, shown on ShortPixel Image Optimizer's Debug tab.
 *
 * @package enable-media-replace
 */
namespace EnableMediaReplace\Controller;

if (! defined('ABSPATH')) {
	exit;
}

use EnableMediaReplace\Controller\Bulk\BulkAjaxController;
use EnableMediaReplace\Controller\Bulk\QueueController;
use EnableMediaReplace\Notices\NoticeController as Notices;
use EnableMediaReplace\ShortPixelLogger\ShortPixelLogger as Log;
use EnableMediaReplace\UIHelper;
use EnableMediaReplace\ViewController\DebugViewController;

/**
 * Loads the debug data of EMR (environment, bulk queue, notices) and runs
 * the debug actions of that screen.
 *
 * EMR has no debug page of its own. ShortPixel Image Optimizer (SPIO) shows
 * an "Enable Media Replace" view on its Debug tab while EMR is active and
 * fires `shortpixel/settings/debug/sections` in it; printSection() renders
 * EMR's part there through DebugViewController. Without SPIO, or without
 * SPIO's debug mode, the action never fires and nothing shows.
 *
 * The forms of that view post to admin-post.php, never to SPIO's page:
 * action `emr_debug_<name>` reaches handleRequest() through
 * `admin_post_emr_debug_<name>`. Each action has its own nonce action
 * (`emr_debug_<name>`, field NONCE_FIELD), and every request needs
 * CAPABILITY; a request that fails either dies with 403 before anything
 * changes. After the action, the request is sent back to the `redirect_to`
 * field (the Debug tab URL SPIO passed, with `debug-view=emr` so the tab
 * opens on EMR's view) with DONE_ARG naming the action, through
 * wp_safe_redirect(); an unsafe or missing target falls back to SPIO's
 * settings page.
 *
 * Actions (SPIO's Debug tab controls, for EMR's systems):
 * - resetQueue:         empties the bulk queue; with `use_uninstall` set,
 *                       removes it instead (QueueController::uninstallPlugin()).
 * - removeProcessorKey: deletes the bulk processor key
 *                       (BulkAjaxController::SECRET_TRANSIENT).
 * - resetNotices:       deletes every stored notice (Notices::resetNotices()).
 * - triggerNotice:      `notice` is one of getTriggers(): queues the Bulk
 *                       Enhance announcement again, or clears the
 *                       remote-notice cache so the next EMR screen fetches
 *                       them, or both ('trigger-all').
 *
 * Lifecycle: getInstance() singleton; EnableMediaReplacePlugin::adminInit()
 * calls register() (admin-post.php fires admin_init too).
 *
 * @hook action shortpixel/settings/debug/sections printSection()
 * @hook action admin_post_emr_debug_<name>         handleRequest(), one per ACTIONS entry
 */
class DebugController
{
	/** @var static|null */
	protected static $instance;

	/** Capability for the debug view and every debug action. */
	const CAPABILITY = 'manage_options';

	/** Prefix of the admin-post action and of each nonce action. */
	const ACTION_PREFIX = 'emr_debug_';

	/** Name of the nonce field of the debug forms. */
	const NONCE_FIELD = 'emr-debug-nonce';

	/** Field with the URL to return to after an action. */
	const REDIRECT_FIELD = 'redirect_to';

	/** Query argument of the return URL naming the action that ran. */
	const DONE_ARG = 'emr-debug-done';

	/** SPIO's action on its Debug tab. */
	const SECTIONS_HOOK = 'shortpixel/settings/debug/sections';

	/** Query argument and value that open SPIO's Debug tab on EMR's view. */
	const VIEW_ARG   = 'debug-view';
	const VIEW_VALUE = 'emr';

	/** Transient of RemoteNoticeController::get_remote_notices(). */
	const REMOTE_NOTICE_TRANSIENT = 'emr_remote_notice';

	/** The debug actions, by name (see the class docblock). */
	const ACTIONS = array('resetQueue', 'removeProcessorKey', 'resetNotices', 'triggerNotice');

	/** @var bool Whether register() ran in this request. */
	protected $registered = false;

	/**
	 * @return static
	 */
	public static function getInstance()
	{
		if (is_null(static::$instance)) {
			static::$instance = new static();
		}
		return static::$instance;
	}

	/**
	 * Hooks the section and the admin-post handlers. Runs once per request,
	 * however often it is called.
	 *
	 * @return void
	 */
	public function register()
	{
		if (true === $this->registered) {
			return;
		}
		$this->registered = true;

		add_action(self::SECTIONS_HOOK, array($this, 'printSection'));
		foreach (self::ACTIONS as $action) {
			add_action('admin_post_' . self::ACTION_PREFIX . $action, array($this, 'handleRequest'));
		}
	}

	/**
	 * Prints EMR's debug view on SPIO's Debug tab, for users with CAPABILITY.
	 *
	 * @param string $debugTabUrl URL of SPIO's Debug tab, passed by the action.
	 * @return void
	 */
	public function printSection($debugTabUrl = '')
	{
		if (! current_user_can(self::CAPABILITY)) {
			return;
		}

		$returnUrl = is_string($debugTabUrl) && '' !== $debugTabUrl ? $debugTabUrl : $this->getFallbackUrl();
		$returnUrl = remove_query_arg(self::DONE_ARG, $returnUrl);
		$returnUrl = add_query_arg(self::VIEW_ARG, self::VIEW_VALUE, $returnUrl);

		DebugViewController::getInstance()->setReturnUrl($returnUrl)->load();
	}

	/*
	 * Data
	 */

	/**
	 * The environment flags of EnvHelper, by property name.
	 *
	 * @return array
	 */
	public function getEnvData()
	{
		return get_object_vars(\emr()->env());
	}

	/**
	 * EMR's own settings and state that are not in EnvHelper.
	 *
	 * @return array
	 */
	public function getPluginData()
	{
		return array(
			'EMR_VERSION'    => defined('EMR_VERSION') ? EMR_VERSION : 'not defined',
			'EMR_CAPABILITY' => defined('EMR_CAPABILITY') ? EMR_CAPABILITY : 'not defined',
			'Debug active'   => Log::debugIsActive(),
			'Has API key'    => \EnableMediaReplace\ApiKeyManager::getInstance()->hasApiKey(),
			'Debug URL'  =>  Log::getLogUrl(), 
		);
	}

	/**
	 * Stats and state of the bulk queue.
	 *
	 * @return \stdClass stats (BulkQueue::getStats()), options, customOperation, processorKey (bool).
	 */
	public function getQueueData()
	{
		$queue = (new QueueController(array('is_bulk' => true)))->getQueue();

		$data                  = new \stdClass();
		$data->name            = $queue->getQueueName();
		$data->stats           = $queue->getStats();
		$data->options         = $queue->getOptions();
		$data->customOperation = $queue->getCustomDataItem('customOperation');
		$data->processorKey    = (false !== BulkAjaxController::getInstance()->getProcessorKey());
		return $data;
	}

	/**
	 * The notices in EMR's notice store.
	 *
	 * @return array NoticeModel objects.
	 */
	public function getNotices()
	{
		$notices = Notices::getInstance()->getNotices();
		return is_array($notices) ? $notices : array();
	}

	/**
	 * The notices triggerNotice can queue, value => label.
	 *
	 * @return array
	 */
	public function getTriggers()
	{
		return array(
			'trigger-all'   => __('Trigger All', 'enable-media-replace'),
			'bulk-enhance'  => sprintf(__('Bulk Enhance announcement (%s)', 'enable-media-replace'), UIHelper::NOTICE_BULK_ENHANCE),
			'remote'        => __('Recheck remote notices', 'enable-media-replace'),
		);
	}

	/*
	 * Requests
	 */

	/**
	 * The admin-post.php action of a debug action.
	 *
	 * @param string $action One of ACTIONS.
	 * @return string
	 */
	public function getRequestAction($action)
	{
		return self::ACTION_PREFIX . $action;
	}

	/**
	 * `admin_post_emr_debug_<name>`: checks the request, runs the action and
	 * returns to the Debug tab.
	 *
	 * @return void Ends the request (redirect, or wp_die() on a refused request).
	 */
	public function handleRequest()
	{
		$action = $this->getActionFromHook(current_action());
		if (false === $action) {
			wp_die(esc_html__('Unknown debug action.', 'enable-media-replace'), '', array('response' => 400));
		}

		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You are not allowed to do this.', 'enable-media-replace'), '', array('response' => 403));
		}

		$nonce = isset($_POST[ self::NONCE_FIELD ]) ? sanitize_text_field(wp_unslash($_POST[ self::NONCE_FIELD ])) : '';
		if (false === wp_verify_nonce($nonce, $this->getRequestAction($action))) {
			wp_die(esc_html__('The form could not be validated (nonce). Please try again.', 'enable-media-replace'), '', array('response' => 403));
		}

		$this->runAction($action, wp_unslash($_POST));
		$this->redirect($action);
	}

	/**
	 * Runs one debug action. The caller checked capability and nonce.
	 *
	 * @param string $action One of ACTIONS.
	 * @param array  $args   The posted fields (unslashed).
	 * @return bool False for an unknown action or argument.
	 */
	public function runAction($action, $args = array())
	{
		switch ($action) {
			case 'resetQueue':
				return $this->resetQueue(! empty($args['use_uninstall']));
			case 'removeProcessorKey':
				return $this->removeProcessorKey();
			case 'resetNotices':
				return $this->resetNotices();
			case 'triggerNotice':
				$notice = isset($args['notice']) ? sanitize_key($args['notice']) : '';
				return $this->triggerNotice($notice);
		}
		return false;
	}

	/**
	 * Empties the bulk queue, or removes it.
	 *
	 * @param bool $uninstall Remove the queue (rows, status, table when empty) instead.
	 * @return bool
	 */
	public function resetQueue($uninstall = false)
	{
		if (true === $uninstall) {
			Log::addDebug('Debug: uninstalling the bulk queue');
			QueueController::uninstallPlugin();
			return true;
		}

		Log::addDebug('Debug: resetting the bulk queue');
		(new QueueController(array('is_bulk' => true)))->getQueue()->resetQueue();
		return true;
	}

	/**
	 * Deletes the bulk processor key, so the next bulk page claims a new one.
	 *
	 * @return bool
	 */
	public function removeProcessorKey()
	{
		delete_transient(BulkAjaxController::SECRET_TRANSIENT);
		return true;
	}

	/**
	 * Deletes every stored notice.
	 *
	 * resetNotices() deletes only the option; a new controller reloads the
	 * notices of this request from it (SPIO's debug reset does the same), so
	 * a later save in the request does not write the old ones back.
	 *
	 * @return bool
	 */
	public function resetNotices()
	{
		Notices::resetNotices();
		new Notices();
		return true;
	}

	/**
	 * Queues a notice again.
	 *
	 * @param string $notice A key of getTriggers().
	 * @return bool False for an unknown key.
	 */
	public function triggerNotice($notice)
	{
		if (! array_key_exists($notice, $this->getTriggers())) {
			return false;
		}

		if ('bulk-enhance' === $notice || 'trigger-all' === $notice) {
			Notices::removeNoticeByID(UIHelper::NOTICE_BULK_ENHANCE); // featureNotice() drops a copy while the id exists.
			\emr()->uiHelper()->featureNotice();
		}
		if ('remote' === $notice || 'trigger-all' === $notice) {
			delete_transient(self::REMOTE_NOTICE_TRANSIENT);
		}
		return true;
	}

	/**
	 * The debug action of an `admin_post_` hook name.
	 *
	 * @param string $hook
	 * @return string|false
	 */
	protected function getActionFromHook($hook)
	{
		$prefix = 'admin_post_' . self::ACTION_PREFIX;
		if (! is_string($hook) || 0 !== strpos($hook, $prefix)) {
			return false;
		}
		$action = substr($hook, strlen($prefix));
		return in_array($action, self::ACTIONS, true) ? $action : false;
	}

	/**
	 * Sends the request back to the posted Debug tab URL with DONE_ARG.
	 *
	 * @param string $action The action that ran.
	 * @return void Exits.
	 */
	protected function redirect($action)
	{
		$target = isset($_POST[ self::REDIRECT_FIELD ]) ? esc_url_raw(wp_unslash($_POST[ self::REDIRECT_FIELD ])) : '';
		$target = wp_validate_redirect($target, $this->getFallbackUrl());
		$target = add_query_arg(array(self::VIEW_ARG => self::VIEW_VALUE, self::DONE_ARG => $action), $target);

		wp_safe_redirect($target);
		exit;
	}

	/**
	 * SPIO's settings page, on its Debug tab.
	 *
	 * @return string
	 */
	protected function getFallbackUrl()
	{
		return admin_url('options-general.php?page=wp-shortpixel-settings&part=debug');
	}
}
