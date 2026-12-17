<?php
/**
 * EMR's view on ShortPixel Image Optimizer's Debug tab.
 *
 * @package enable-media-replace
 */
namespace EnableMediaReplace\ViewController;

if (! defined('ABSPATH')) {
	exit;
}

use EnableMediaReplace\ShortPixelLogger\ShortPixelLogger as Log;
use EnableMediaReplace\Controller\DebugController;
use EnableMediaReplace\ViewController;

/**
 * Renders views/debug/view-debug.php: the environment (EnvHelper), the
 * bulk queue and the notices, with the queue and notice controls of SPIO's
 * Debug tab. The data comes from DebugController; the forms post to
 * admin-post.php, where DebugController runs the actions.
 *
 * The view is printed inside SPIO's Debug tab, so it uses that tab's markup
 * and styles (`.env .flex`, `.table`, `.table.notices`) and brings no
 * stylesheet. It never ends the request: a user without
 * DebugController::CAPABILITY gets nothing, not the error screen.
 *
 * Lifecycle: getInstance() singleton; DebugController::printSection() sets
 * the return URL and calls load().
 */
class DebugViewController extends ViewController
{
	/** @var static|null */
	protected static $instance;

	/** @var string */
	protected $view_name = 'debug/view-debug';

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
	 * The URL the forms return to after an action (DebugController::REDIRECT_FIELD).
	 *
	 * @param string $url
	 * @return static
	 */
	public function setReturnUrl($url)
	{
		$this->url = $url;
		return $this;
	}

	/**
	 * Builds the view data and prints the view.
	 *
	 * @return void
	 */
	public function load()
	{
		if (! current_user_can(DebugController::CAPABILITY)) {
			return;
		}

		$debug = DebugController::getInstance();

		$this->view->env        = $debug->getEnvData();
		$this->view->plugin     = $debug->getPluginData();
		$this->view->queue      = $debug->getQueueData();
		$this->view->notices    = $debug->getNotices();
		$this->view->triggers   = $debug->getTriggers();
		$this->view->returnUrl  = is_string($this->url) ? $this->url : '';
		$this->view->postUrl    = admin_url('admin-post.php');
		$this->view->doneAction = $this->getDoneAction();

		$this->loadView($this->view_name, false);
	}

	/**
	 * Prints the hidden fields of a debug form: the admin-post action, its
	 * nonce and the return URL.
	 *
	 * @param string $action One of DebugController::ACTIONS.
	 * @return void
	 */
	public function printFormFields($action)
	{
		$debug = DebugController::getInstance();
		echo '<input type="hidden" name="action" value="' . esc_attr($debug->getRequestAction($action)) . '">';
		wp_nonce_field($debug->getRequestAction($action), DebugController::NONCE_FIELD, false);
		echo '<input type="hidden" name="' . esc_attr(DebugController::REDIRECT_FIELD) . '" value="' . esc_url($this->view->returnUrl) . '">';
	}

	/**
	 * The action the request came back from (DebugController::DONE_ARG), when it is a known one.
	 *
	 * @return string|false
	 */
	protected function getDoneAction()
	{
		if (! isset($_GET[ DebugController::DONE_ARG ])) {
			return false;
		}
		$done = sanitize_text_field(wp_unslash($_GET[ DebugController::DONE_ARG ]));
		return in_array($done, DebugController::ACTIONS, true) ? $done : false;
	}
}
