<?php
/**
 * A module package upload form: Themes > Upload and Extensions > Upload.
 *
 * The file fields first, then each option as a labelled switch with its
 * help underneath. modules.js posts the form to admin/json/<kind>s/upload.
 *
 * @author Callistus Nwachukwu
 * @var string                     $upload_title Panel title.
 * @var string                     $upload_lead  What the package must hold.
 * @var list<array<string, mixed>> $form_fields  Fields, as smliser_render_input_field() takes them;
 *                                               checkboxes become switches.
 */
$this->slot( 'admin.contents.modules.upload.before-content', $data + [ 'upload_title' => $upload_title ?? '', 'upload_lead' => $upload_lead ?? '', 'form_fields' => $form_fields ?? [] ] );

?>
<section class="smliser-modules-panel">
	<header class="smliser-modules-panel-header">
		<h2><?php echo escHtml( $upload_title ); ?></h2>
		<p><?php echo escHtml( $upload_lead ); ?></p>
	</header>

	<form class="smliser-form-container" data-module-form="upload" enctype="multipart/form-data">
		<div class="smliser-modules-panel-body">
			<div class="smliser-flex-form">
				<?php foreach ( $form_fields as $field ) : ?>
					<?php if ( 'checkbox' !== $field['input']['type'] ) : ?>
						<?php smliser_render_input_field( $field ); ?>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>

			<div class="smliser-modules-options">
				<?php foreach ( $form_fields as $field ) : ?>
					<?php if ( 'checkbox' === $field['input']['type'] ) :
						$option_id = 'smliser-module-option-' . $field['input']['name'];
						?>
						<div class="smliser-modules-option">
							<?php smliser_render_toggle_switch( $field['input'] + [ 'id' => $option_id ] ); ?>
							<div class="smliser-modules-option-text">
								<label for="<?php echo escAttr( $option_id ); ?>"><?php echo escHtml( $field['label'] ); ?></label>
								<?php if ( '' !== $field['help'] ) : ?>
									<p><?php echo escHtml( $field['help'] ); ?></p>
								<?php endif; ?>
							</div>
						</div>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
		</div>

		<footer class="smliser-modules-panel-footer">
			<button type="submit" class="smliser-btn smliser-btn-primary">
				<i class="ti ti-upload"></i> <?php smliser_esc_html_e( 'Upload and install' ); ?>
			</button>
		</footer>
	</form>
</section>
<?php $this->slot( 'admin.contents.modules.upload.after-content', $data + [ 'upload_title' => $upload_title ?? '', 'upload_lead' => $upload_lead ?? '', 'form_fields' => $form_fields ?? [] ] ); ?>
