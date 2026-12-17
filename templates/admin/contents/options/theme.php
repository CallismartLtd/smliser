<?php
/**
 * The dashboard theme choice on General settings: System, Light or Dark.
 *
 * It saves on its own, as soon as a choice is made, through
 * window.smliserPreferences (assets/js/i18n.js) and the user's preferences
 * endpoint; assets/js/dashboard-settings.js binds the form.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\templates
 * @var string                $theme           The saved theme: 'auto', 'light' or 'dark'.
 * @var array<string, string> $themes          Theme choices, value => label.
 * @var string                $preferences_url Where preferences are saved.
 */

defined( 'SMLISER_ROOT' ) || exit;
?>
<?php $this->slot( 'admin.contents.options.theme.before-content', $data ); ?>
<div class="smliser-options-form smliser-settings-form smliser-settings-theme">
	<section class="smliser-settings-section" id="settings-theme" aria-labelledby="settings-theme-title">
		<header class="smliser-settings-section-header">
			<span class="smliser-settings-section-icon" aria-hidden="true"><i class="ti ti-palette"></i></span>
			<div>
				<h2 id="settings-theme-title"><?php echo smliser_esc_html_x( 'Theme', 'color scheme' ); ?></h2>
				<p><?php smliser_esc_html_e( 'Light or dark colors for the admin and client dashboards. System follows your device\'s setting.' ); ?></p>
			</div>
		</header>

		<div class="smliser-settings-section-fields">
			<div data-settings data-preferences-url="<?php echo escUrl( $preferences_url ); ?>">
				<form method="post" action="<?php echo escUrl( $preferences_url ); ?>" data-settings-theme>
					<div class="notice" data-settings-message hidden></div>
					<fieldset class="smliser-settings-choices">
						<legend class="field-label"><?php smliser_esc_html_e( 'Dashboard theme' ); ?></legend>
						<?php foreach ( $themes as $value => $label ) : ?>
							<label class="smliser-settings-choice">
								<input type="radio" name="value" value="<?php echo escAttr( $value ); ?>"<?php echo $value === $theme ? ' checked' : ''; ?>>
								<span><?php echo escHtml( $label ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				</form>
			</div>
		</div>
	</section>
</div>
<?php $this->slot( 'admin.contents.options.theme.after-content', $data ); ?>
