<?php
/**
 * View: the Preview, Replace and Cancel buttons right under the previews of the
 * remove background and upscale screens, with a hint about the options below.
 *
 * Included by views/prepare-remove-background.php and views/prepare-upscale.php,
 * inside their form, after the two preview panes and before the buttons to the other
 * operations (views/operation-buttons.php). It repeats the buttons at the end of the
 * form, so that they are on screen without scrolling; the options that shape the
 * result are below, which the hint says.
 *
 * Variables:
 * - $emr_preview_disabled (bool, optional) the Preview button starts disabled (the
 *   upscale screen for an image that is too large). Default false. Set it before the
 *   include.
 *
 * Buttons: `#emr_preview_button_top` and `#replace_image_button_top` do what
 * `#emr_preview_button` and `#replace_image_button` at the end of the form do, and
 * js/remove_bg.js keeps the disabled state of each pair the same. Replace is a submit
 * button of the same form and starts disabled, until there is a preview. Cancel is the
 * shared `data-action="history-back"` link (js/emr_admin.js). Styles: scss/single.scss
 * (`.emr-preview-actions`).
 *
 * @package enable-media-replace
 */
namespace EnableMediaReplace;

if (! defined('ABSPATH')) {
	exit; // Exit if accessed directly.
}

$emr_preview_disabled = (isset($emr_preview_disabled) && true === $emr_preview_disabled);
?>
<div class="emr-preview-actions">
	<div class="emr-preview-actions-buttons">
		<button type="button" class="button button-primary" id="emr_preview_button_top" <?php disabled($emr_preview_disabled); ?>><?php esc_html_e('Preview', 'enable-media-replace'); ?></button>
		<button type="submit" class="button button-primary" id="replace_image_button_top" disabled><?php esc_html_e('Replace', 'enable-media-replace'); ?></button>
		<a class="button emr-cancel" href="<?php echo esc_url(admin_url('upload.php')); ?>" data-action="history-back"><?php esc_html_e('Cancel', 'enable-media-replace'); ?></a>
	</div>
	<p class="howto emr-preview-actions-hint"><?php esc_html_e('There are more settings lower on this page. It is worth checking them before you replace the image.', 'enable-media-replace'); ?></p>
</div>
