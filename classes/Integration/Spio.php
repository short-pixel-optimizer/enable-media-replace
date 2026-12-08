<?php
/**
 * Integration with ShortPixel Image Optimizer: its API key and plan.
 *
 * @package enable-media-replace
 */
namespace EnableMediaReplace\Integration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the API key and the plan of ShortPixel Image Optimizer (SPIO) through SPIO's
 * own controllers, for the key suggestion of the account row
 * (ApiKeyManager::hasSpioKeySuggestion(), views/shortpixel-account.php).
 *
 * Nothing is read from SPIO's options or constants here, and this class never calls
 * the ShortPixel API: where SPIO keeps its key and how it caches its quota is SPIO's
 * business. The key comes from `ApiKeyController::getKeyForDisplay()`, which answers
 * false for a key SPIO hides (SHORTPIXEL_HIDE_API_KEY), and the plan from
 * `QuotaController::getQuota()`, the quota SPIO shows on its own screens (cached by
 * SPIO for an hour; with a cold cache SPIO refreshes it from the API itself, under its
 * own lock).
 *
 * SPIO counts as active when its `wpSPIO()` accessor and both controllers are loaded.
 * A SPIO that fails while answering (a Throwable) counts as having no key, so a
 * problem there never breaks a screen of this plugin.
 *
 * First-time SPIO: when SPIO's key controller is created without a key, SPIO sends
 * the user to its settings once and ends the request (ApiKeyModel::checkRedirect()).
 * On SPIO's own screens that happens before any output. Here the key is asked for
 * while a screen is being printed, so until SPIO's settings say that step is behind
 * it (`redirectedSettings`, see isOnboarded()), its controllers are left alone and
 * there is no key to offer.
 */
class Spio
{
	/**
	 * The singleton instance.
	 *
	 * @var Spio|null
	 */
	protected static $instance = null;

	/**
	 * Returns the singleton.
	 *
	 * @return Spio
	 */
	public static function getInstance()
	{
		if (is_null(static::$instance)) {
			static::$instance = new static();
		}
		return static::$instance;
	}

	/**
	 * Whether ShortPixel Image Optimizer is loaded with the controllers this class uses.
	 *
	 * @return bool
	 */
	public function isActive()
	{
		return ($this->hasController('ApiKeyController') && $this->hasController('QuotaController'));
	}

	/**
	 * SPIO's API key, when SPIO is active, past its first-time redirect (isOnboarded()),
	 * has verified the key and does not hide it.
	 *
	 * For use on the server only (ApiKeyManager::useSpioKey()) and, masked, for display.
	 *
	 * @return string The key, or ''.
	 */
	public function getApiKey()
	{
		if (! $this->isActive() || ! $this->isOnboarded()) {
			return '';
		}

		try {
			$controller = $this->keyController();
			if (true !== $controller->keyIsVerified()) {
				return '';
			}
			$key = $controller->getKeyForDisplay(); // false for a hidden key
		} catch (\Throwable $e) {
			return '';
		}

		return is_string($key) ? trim($key) : '';
	}

	/**
	 * Whether SPIO has a key (getApiKey()) and its quota says the key is on an Unlimited
	 * plan, the plan ApiKeyManager::saveAndVerify() asks of a key.
	 *
	 * @return bool
	 */
	public function hasUnlimitedKey()
	{
		if ('' === $this->getApiKey()) {
			return false;
		}

		try {
			$quota = $this->quotaController()->getQuota();
		} catch (\Throwable $e) {
			return false;
		}

		return (is_object($quota) && isset($quota->unlimited) && true === $quota->unlimited);
	}

	/**
	 * Whether SPIO's first-time redirect to its settings is behind it: the
	 * `redirectedSettings` setting is set by that redirect and by SPIO's settings screen.
	 * Before that, creating SPIO's key controller may redirect and end the request (see
	 * the class description).
	 *
	 * @return bool
	 */
	protected function isOnboarded()
	{
		try {
			return (bool) \wpSPIO()->settings()->redirectedSettings;
		} catch (\Throwable $e) {
			return false;
		}
	}

	/**
	 * SPIO's key controller, or null when SPIO is not loaded. Creating it is what may
	 * redirect (isOnboarded()), so isActive() only looks for the class.
	 *
	 * @return \ShortPixel\Controller\ApiKeyController|null
	 */
	protected function keyController()
	{
		if (! $this->hasController('ApiKeyController')) {
			return null;
		}
		return \ShortPixel\Controller\ApiKeyController::getInstance();
	}

	/**
	 * SPIO's quota controller, or null when SPIO is not loaded.
	 *
	 * @return \ShortPixel\Controller\QuotaController|null
	 */
	protected function quotaController()
	{
		if (! $this->hasController('QuotaController')) {
			return null;
		}
		return \ShortPixel\Controller\QuotaController::getInstance();
	}

	/**
	 * Whether SPIO is loaded with the given controller class, without creating it.
	 *
	 * @param string $name Class name inside \ShortPixel\Controller.
	 * @return bool
	 */
	protected function hasController($name)
	{
		return (function_exists('wpSPIO') && class_exists('\ShortPixel\Controller\\' . $name));
	}
}
