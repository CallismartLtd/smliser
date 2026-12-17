<?php
/**
 * Date or time format field of the general settings form.
 *
 * The format is the text input: it is what the form posts. Each preset is a
 * radio that fills it in; typing in it picks "Custom". The radios are not
 * settings: the server reads only the text input. core.js
 * (initDatetimeFormatFields) wires that up and keeps the preview current.
 * Without JavaScript the text input still saves.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\templates
 * @var array{
 *     label: string,
 *     help: string,
 *     input: array{type: string, name: string, value: string},
 *     presets: array<string, string>,
 *     is_custom: bool,
 *     max_length: int,
 *     preview: string
 * } $field See OptionsPage::datetime_format_field().
 */

defined( 'SMLISER_ROOT' ) || exit;

$name     = $field['input']['name'];
$this->slot( 'admin.contents.options.datetime-format-field.before-content', $data );
$value    = $field['input']['value'];
$group    = $name . '_preset';
$input_id = $name;

/* translators: %s: field label, such as "Date format". */
$custom_label = sprintf( smliser__( '%s, custom' ), $field['label'] );
?>
<fieldset class="smliser-form-label-row smliser-format-field" data-format-field="<?php echo escAttr( $name ); ?>">
	<legend class="smliser-field-label-text">
		<span><?php echo escHtml( $field['label'] ); ?></span>
		<?php smliser_render_field_help_icon( $field['help'], $input_id ); ?>
	</legend>

	<div class="smliser-format-field_options">
		<?php foreach ( $field['presets'] as $format => $example ) : ?>
			<label class="smliser-format-field_option">
				<input type="radio" name="<?php echo escAttr( $group ); ?>" value="<?php echo escAttr( $format ); ?>" <?php checked( ! $field['is_custom'] && $value === $format, true, true ); ?>>
				<span class="smliser-format-field_example"><?php echo escHtml( $example ); ?></span>
				<code class="smliser-format-field_code"><?php echo escHtml( $format ); ?></code>
			</label>
		<?php endforeach; ?>

		<label class="smliser-format-field_option smliser-format-field_option--custom">
			<input type="radio" name="<?php echo escAttr( $group ); ?>" value="" <?php checked( $field['is_custom'], true, true ); ?>>
			<span class="smliser-format-field_example"><?php smliser_esc_html_e( 'Custom' ); ?></span>
			<input
				type="text"
				class="smliser-format-field_input"
				name="<?php echo escAttr( $name ); ?>"
				id="<?php echo escAttr( $input_id ); ?>"
				value="<?php echo escAttr( $value ); ?>"
				maxlength="<?php echo escAttr( (string) $field['max_length'] ); ?>"
				autocomplete="off"
				spellcheck="false"
				aria-label="<?php echo escAttr( $custom_label ); ?>"
			>
		</label>
	</div>

	<p class="smliser-format-field_preview" aria-live="polite">
		<span><?php smliser_esc_html_e( 'Preview:' ); ?></span>
		<output for="<?php echo escAttr( $input_id ); ?>" class="smliser-format-field_output"><?php echo escHtml( $field['preview'] ); ?></output>
	</p>
</fieldset>
<?php $this->slot( 'admin.contents.options.datetime-format-field.after-content', $data ); ?>
