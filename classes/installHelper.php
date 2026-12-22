<?php
/**
 * Plugin activation, deactivation and uninstall handling.
 *
 * @package enable-media-replace
 */
namespace EnableMediaReplace;
use EnableMediaReplace\ShortPixelLogger\ShortPixelLogger as Log;
use EnableMediaReplace\Notices\NoticeController as Notices;
use EnableMediaReplace\Controller\Bulk\BulkController;
use EnableMediaReplace\Controller\Bulk\CronController;
use EnableMediaReplace\Controller\Bulk\BulkAjaxController;
use EnableMediaReplace\Controller\Bulk\QueueController;
use EnableMediaReplace\PromoBanner\PromoBanner;

/**
 * Activation, deactivation and uninstall routines.
 *
 * Static-only; never instantiated. The root plugin file registers
 * activatePlugin() with register_activation_hook(),
 * deactivatePlugin() with register_deactivation_hook() and unInstallPlugin()
 * with register_uninstall_hook().
 */
class InstallHelper
{
		/**
		 * ShortQ plugin slug under which EMR stores its rows in the shared
		 * `{prefix}shortpixel_queue` table. SPIO uses 'SPIO', RTA uses 'rta';
		 * rows are scoped by (plugin_slug, queue_name), so the three plugins
		 * share the table without touching each other's items. Also the suffix
		 * of the queue status option, `shortqwp_emr`.
		 *
		 * @var string
		 */
		const QUEUE_SLUG = 'emr';

		/**
		 * Name of the single EMR queue (bulk operations).
		 *
		 * @var string
		 */
		const QUEUE_NAME = 'bulk';

	 	/**
		 * Uninstall callback: deletes the plugin's options.
		 *
		 * Deletes `enable_media_replace` (the last-used replace and
		 * remove-background form settings), and `emr_news` and `emr_url_cache`,
		 * which no current code reads or writes. Then removes the bulk state:
		 * the queue (its rows in the shared `shortpixel_queue` table and the
		 * `shortqwp_emr` option; ShortQ drops the table itself only when no
		 * rows of any plugin remain, so an active SPIO or RTA install keeps
		 * its queue), the bulk logs option, the cached plan check, the bulk
		 * processor key and the cached AI credits (as SPIO deletes `bulk-secret`
		 * and `quotaData` on both hooks) and the promo banner dismissals option
		 * (the module's own uninstall()). Last, the debug logs (deleteLogs()).
		 *
		 * Registered from the root file as 'uninstallPlugin'; the declared name
		 * differs only in case, which PHP resolves.
		 *
		 * @return void
		 *
		 * @todo It does not delete the `emr_shortpixel_api_key` option (the
		 *       remove-background API key, stored in plain text), the
		 *       `emr_remote_notice` transient, the `EnableMediaReplace-notices`
		 *       option (only deleted on deactivation), or the
		 *       `_emr_replace_author` post meta. Add delete_option() /
		 *       delete_transient() calls for the first three and decide whether
		 *       the post meta should go too.
		 */
	 	public static function unInstallPlugin()
		{
			delete_option( 'enable_media_replace' );
			delete_option( 'emr_news' );
			delete_option( 'emr_url_cache');

			QueueController::uninstallPlugin();
			BulkController::uninstallPlugin();
			delete_transient( QueueController::PLAN_TRANSIENT );
			delete_transient( BulkAjaxController::SECRET_TRANSIENT );
			ApiKeyManager::getInstance()->forgetAiCredits();
			wp_clear_scheduled_hook( CronController::EVENT );
			PromoBanner::uninstall(EnableMediaReplacePlugin::PROMO_PREFIX);

			self::deleteLogs();
		}

		/**
		 * Deactivation callback: clears the stored admin notices, the bulk cron
		 * event, the bulk processor key, the cached plan check and the cached AI
		 * credits, and deletes the debug logs (deleteLogs()).
		 *
		 * NoticeController::resetNotices() deletes the `EnableMediaReplace-notices`
		 * option, which holds persistent notices and their dismissal state, so a
		 * dismissed notice (for example the feature notice) shows again after
		 * reactivation. The processor key and the AI credits go the way SPIO
		 * drops `bulk-secret` and `quotaData` on deactivation: a stale key would
		 * block every bulk tab after reactivation, and the credits belong to a
		 * key and plan that may change while the plugin is off.
		 *
		 * @return void
		 */
		public static function deactivatePlugin()
		{
			Notices::resetNotices();
			wp_clear_scheduled_hook( CronController::EVENT );
			delete_transient( BulkAjaxController::SECRET_TRANSIENT );
			delete_transient( QueueController::PLAN_TRANSIENT ); // as SPIO drops its quota cache on deactivation too
			ApiKeyManager::getInstance()->forgetAiCredits();

			self::deleteLogs();
		}

		/**
		 * Activation callback: deletes the debug logs. WordPress does not run it
		 * on a plugin update.
		 *
		 * @return void
		 */
		public static function activatePlugin()
		{
			 self::deleteLogs();
		}

		/**
		 * Deletes the debug log with its key, and the unprotected `emr_log` that
		 * earlier versions wrote in the uploads base directory.
		 *
		 * Both paths are built from the uploads base directory of the current
		 * site, the one emr() points the logger at.
		 *
		 * @return void
		 *
		 * @todo Only activation, deactivation and uninstall call this, and
		 *       WordPress runs none of them on a plugin update. A site that is
		 *       updated keeps the unprotected `emr_log` of the earlier version,
		 *       which can be requested by URL and may hold the API key (earlier
		 *       versions logged the request body). Suggested fix: delete the
		 *       legacy file once after an update too, for example on `admin_init`
		 *       behind a stored version number.
		 * @todo On multisite every site has its own uploads base directory and
		 *       so its own log; a network-wide deactivation or the uninstall
		 *       only deletes the log of the site it runs on. Suggested fix: loop
		 *       over the sites, as for the options.
		 */
		private static function deleteLogs()
		{
			$uploaddir = wp_upload_dir(null, false, false);
            if (isset($uploaddir['basedir'])) {
                $legacy_path = trailingslashit($uploaddir['basedir']) . "/emr_log"; 
				if (file_exists($legacy_path))
				{
					@unlink($legacy_path);
				}
				
				$logPath = trailingslashit($uploaddir['basedir']) . "sp-logs/emr_log"; 
				Log::deleteLog(($logPath));

            }
        

		}
}
