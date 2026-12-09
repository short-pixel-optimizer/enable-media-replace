<?php
/**
 * EMR's view on ShortPixel Image Optimizer's Debug tab.
 *
 * Printed inside SPIO's `section#tab-debug`, so it uses that tab's markup
 * and styles: `.env .flex` for the name / value pairs, `.table` (with a
 * `.head` row) for the tables, `.table.notices` for the notices. Every form
 * posts to admin-post.php with its own action and nonce
 * (DebugViewController::printFormFields()); DebugController runs it and
 * returns here.
 *
 * Variables in scope:
 * - $view->env        array  EnvHelper's flags, by property name.
 * - $view->plugin     array  EMR's constants and state, label => value.
 * - $view->queue      object DebugController::getQueueData().
 * - $view->notices    array  NoticeModel objects of EMR's notice store.
 * - $view->triggers   array  value => label of the notices that can be queued again.
 * - $view->postUrl    string admin-post.php.
 * - $view->doneAction string|false The action the request came back from.
 * - $controller       DebugViewController
 */
namespace EnableMediaReplace;

if (! defined('ABSPATH')) {
	exit;
}

$emr_export = function ($value) {
	return esc_html(var_export($value, true));
};

$emr_done_messages = array(
	'resetQueue'         => __('The bulk queue has been reset.', 'enable-media-replace'),
	'removeProcessorKey' => __('The processor key has been removed.', 'enable-media-replace'),
	'resetNotices'       => __('The notices have been reset.', 'enable-media-replace'),
	'triggerNotice'      => __('The notice has been triggered. It shows on the next Enable Media Replace screen.', 'enable-media-replace'),
);

$emr_stats = $view->queue->stats;
?>
<div class="emr-debug">
	<h2><?php esc_html_e('Enable Media Replace', 'enable-media-replace'); ?></h2>

	<?php if (false !== $view->doneAction && isset($emr_done_messages[ $view->doneAction ])) : ?>
		<div class="notice notice-success inline emr-debug-done"><p><?php echo esc_html($emr_done_messages[ $view->doneAction ]); ?></p></div>
	<?php endif; ?>

	<div class="env">
		<h3><?php esc_html_e('Environment', 'enable-media-replace'); ?></h3>
		<div class="flex">
			<?php foreach ($view->env as $emr_name => $emr_value) : ?>
				<span><?php echo esc_html($emr_name); ?></span><span><?php echo $emr_export($emr_value); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $emr_export. ?></span>
			<?php endforeach; ?>
		</div>
		<div class="flex">
			<?php foreach ($view->plugin as $emr_name => $emr_value) : ?>
				<span><?php echo esc_html($emr_name); ?></span><span><?php echo $emr_export($emr_value); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $emr_export. ?></span>
			<?php endforeach; ?>
		</div>
	</div>

	<h3><?php esc_html_e('Bulk queue', 'enable-media-replace'); ?></h3>
	<div class="table queue-stats">
		<div class="head">
			<span><?php esc_html_e('Name', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Operation', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('In Queue', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('In process', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Errors', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Fatal', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Done', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Total', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Custom operation', 'enable-media-replace'); ?></span>
		</div>
		<div>
			<span title="<?php echo $emr_export($view->queue->options); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $emr_export. ?>"><u><?php echo esc_html($view->queue->name); ?></u></span>
			<span><?php echo esc_html($emr_stats->operation); ?></span>
			<span><?php echo esc_html($emr_stats->in_queue); ?></span>
			<span><?php echo esc_html($emr_stats->in_process); ?></span>
			<span><?php echo esc_html($emr_stats->errors); ?></span>
			<span><?php echo esc_html($emr_stats->fatal_errors); ?></span>
			<span><?php echo esc_html($emr_stats->done); ?></span>
			<span><?php echo esc_html($emr_stats->total); ?></span>
			<span><?php echo $emr_export($view->queue->customOperation); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $emr_export. ?></span>
		</div>
	</div>

	<div class="env">
		<div class="flex">
			<span><?php esc_html_e('Preparing', 'enable-media-replace'); ?></span><span><?php echo $emr_export($emr_stats->is_preparing); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			<span><?php esc_html_e('Running', 'enable-media-replace'); ?></span><span><?php echo $emr_export($emr_stats->is_running); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			<span><?php esc_html_e('Finished', 'enable-media-replace'); ?></span><span><?php echo $emr_export($emr_stats->is_finished); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			<span><?php esc_html_e('Bulk running', 'enable-media-replace'); ?></span><span><?php echo $emr_export($emr_stats->bulk_running); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			<span><?php esc_html_e('Processor key set', 'enable-media-replace'); ?></span><span><?php echo $emr_export($view->queue->processorKey); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
		</div>
	</div>

	<div class="emr-debug-queue">
		<form method="post" action="<?php echo esc_url($view->postUrl); ?>">
			<?php $controller->printFormFields('resetQueue'); ?>
			<button class="button" type="submit"><?php esc_html_e('Reset ShortQ', 'enable-media-replace'); ?></button>
			<label><input type="checkbox" name="use_uninstall" value="1"> <?php esc_html_e('Uninstall', 'enable-media-replace'); ?></label>
		</form>
		<p></p>
		<form method="post" action="<?php echo esc_url($view->postUrl); ?>">
			<?php $controller->printFormFields('removeProcessorKey'); ?>
			<button class="button" type="submit"><?php esc_html_e('Reset Processor Key', 'enable-media-replace'); ?></button>
		</form>
	</div>

	<h3><?php printf(esc_html__('Notices (%s)', 'enable-media-replace'), esc_html(count($view->notices))); ?></h3>
	<div class="table notices">
		<div class="head">
			<span><?php esc_html_e('ID', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Done', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Dismissed', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Persistent', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Exclude', 'enable-media-replace'); ?></span>
			<span><?php esc_html_e('Include', 'enable-media-replace'); ?></span>
		</div>
		<?php foreach ($view->notices as $emr_notice) :
			$emr_exclude = $emr_notice->_debug_getvar('exclude_screens');
			$emr_include = $emr_notice->_debug_getvar('include_screens');
			$emr_exclude = is_array($emr_exclude) ? implode(',', $emr_exclude) : $emr_exclude;
			$emr_include = is_array($emr_include) ? implode(',', $emr_include) : $emr_include;
			?>
			<div>
				<span><?php echo esc_html($emr_notice->getID()); ?></span>
				<span><?php echo $emr_notice->isDone() ? 'Y' : 'N'; ?></span>
				<span><?php echo $emr_notice->isDismissed() ? 'Y' : 'N'; ?></span>
				<span><?php echo $emr_notice->isPersistent() ? 'Y' : 'N'; ?></span>
				<span><?php echo esc_html((string) $emr_exclude); ?></span>
				<span><?php echo esc_html((string) $emr_include); ?></span>
			</div>
		<?php endforeach; ?>
	</div>

	<div class="emr-debug-notices">
		<form method="post" action="<?php echo esc_url($view->postUrl); ?>">
			<?php $controller->printFormFields('resetNotices'); ?>
			<button class="button" type="submit"><?php esc_html_e('Reset Notices', 'enable-media-replace'); ?></button>
		</form>
		<p></p>
		<form method="post" action="<?php echo esc_url($view->postUrl); ?>">
			<?php $controller->printFormFields('triggerNotice'); ?>
			<select name="notice">
				<?php foreach ($view->triggers as $emr_value => $emr_label) : ?>
					<option value="<?php echo esc_attr($emr_value); ?>"><?php echo esc_html($emr_label); ?></option>
				<?php endforeach; ?>
			</select>
			<button class="button" type="submit"><?php esc_html_e('Trigger this Notice', 'enable-media-replace'); ?></button>
		</form>
	</div>
</div>
