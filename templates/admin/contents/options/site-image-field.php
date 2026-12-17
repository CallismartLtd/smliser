<?php
/**
 * A site image field of the general settings form: the favicon, the logo.
 *
 * The file input and the "remove" flag are posted with the rest of the form;
 * assets/js/admin/core.js (initSiteImageFields) previews the chosen file and
 * handles the buttons. The server validates the file again (SiteImage).
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\templates
 * @var array{
 *     kind: string,
 *     label: string,
 *     help: string,
 *     upload_name: string,
 *     remove_name: string,
 *     url: string,
 *     default_url: string,
 *     is_custom: bool,
 *     accept: string,
 *     types: string[],
 *     extensions: string[],
 *     max_bytes: int,
 *     response_key: string,
 *     upload_label: string,
 *     reset_label: string,
 *     reset_icon: string,
 *     empty_label: string,
 *     messages: array{chosen: string, reset: string, type: string, size: string}
 * } $field See OptionsPage::favicon_field() and OptionsPage::logo_field().
 */

defined( 'SMLISER_ROOT' ) || exit;

$input_id = $field['upload_name'];
$this->slot( 'admin.contents.options.site-image-field.before-content', $data );
$preview  = '' !== $field['url'] ? $field['url'] : $field['default_url'];
?>
<div
	class="smliser-form-label-row smliser-site-image-field"
	data-kind="<?php echo escAttr( $field['kind'] ); ?>"
	data-default-src="<?php echo escUrl( $field['default_url'] ); ?>"
	data-max-size="<?php echo escAttr( (string) $field['max_bytes'] ); ?>"
	data-types="<?php echo escAttr( implode( ',', $field['types'] ) ); ?>"
	data-extensions="<?php echo escAttr( implode( ',', $field['extensions'] ) ); ?>"
	data-response-key="<?php echo escAttr( $field['response_key'] ); ?>"
	data-text-chosen="<?php echo escAttr( $field['messages']['chosen'] ); ?>"
	data-text-reset="<?php echo escAttr( $field['messages']['reset'] ); ?>"
	data-text-type="<?php echo escAttr( $field['messages']['type'] ); ?>"
	data-text-size="<?php echo escAttr( $field['messages']['size'] ); ?>"
	role="group"
	aria-labelledby="<?php echo escAttr( $input_id ); ?>-label"
>
	<span class="smliser-field-label-text">
		<span id="<?php echo escAttr( $input_id ); ?>-label"><?php echo escHtml( $field['label'] ); ?></span>
		<?php smliser_render_field_help_icon( $field['help'], $input_id ); ?>
	</span>

	<div class="smliser-site-image-field_body">
		<div class="smliser-site-image-field_frame">
			<img
				class="smliser-site-image-field_preview<?php echo '' === $preview ? ' smliser-hide' : ''; ?>"
				src="<?php echo escUrl( $preview ); ?>"
				alt="<?php echo escAttr( sprintf( /* translators: %s: the image's name, e.g. "Site Logo". */ smliser__( '%s preview' ), $field['label'] ) ); ?>"
			>
			<span class="smliser-site-image-field_empty<?php echo '' === $preview ? '' : ' smliser-hide'; ?>" title="<?php echo escAttr( $field['empty_label'] ); ?>">
				<i class="ti ti-photo-off" aria-hidden="true"></i>
				<span class="screen-reader-text"><?php echo escHtml( $field['empty_label'] ); ?></span>
			</span>
		</div>

		<input
			type="file"
			name="<?php echo escAttr( $field['upload_name'] ); ?>"
			id="<?php echo escAttr( $input_id ); ?>"
			accept="<?php echo escAttr( $field['accept'] ); ?>"
			class="smliser-hide"
		>
		<input type="hidden" name="<?php echo escAttr( $field['remove_name'] ); ?>" value="" class="smliser-site-image-field_remove">

		<div class="smliser-site-image-field_main">
			<div class="smliser-site-image-field_actions">
				<button type="button" class="smliser-btn smliser-btn-secondary smliser-btn-sm smliser-site-image-field_upload" aria-controls="<?php echo escAttr( $input_id ); ?>">
					<i class="ti ti-upload" aria-hidden="true"></i>
					<span><?php echo escHtml( $field['upload_label'] ); ?></span>
				</button>

				<button type="button" class="smliser-btn smliser-btn-ghost smliser-btn-sm smliser-site-image-field_reset<?php echo $field['is_custom'] ? '' : ' smliser-hide'; ?>">
					<i class="ti <?php echo escAttr( $field['reset_icon'] ); ?>" aria-hidden="true"></i>
					<span><?php echo escHtml( $field['reset_label'] ); ?></span>
				</button>
			</div>

			<span class="smliser-site-image-field_status" aria-live="polite"></span>
		</div>
	</div>
</div>
<?php $this->slot( 'admin.contents.options.site-image-field.after-content', $data ); ?>
