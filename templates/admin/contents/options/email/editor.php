<?php
/**
 * Email template editor page.
 *
 * Visual editor for a single email template type, as an admin page: the
 * editor fills the room under the page header, and a Full screen button
 * hides the admin bars (email-editor.js; styles in admin/email-editor.css).
 *
 * Variables available from OptionsPage::email_template_detail():
 * @var array $entry        — array   from EmailTemplateRegistry::entry()
 * @var SmartLicenseServer\Email\Templates\EmailTemplate  $preview      — EmailTemplate instance
 *   $preview_html — string  rendered HTML of the system default template
 * @var \SmartLicenseServer\Core\URL $current_url
 * @var string $preview_html
 * @var \SmartLicenseServer\Assets\AssetsManager $assets_manager
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var bool $fullscreen Whether the user keeps the editor in full screen.
 * @package SmartLicenseServer\templates
 * @since   0.2.0
 */

defined( 'SMLISER_ROOT' ) || exit;

$key        = $entry['key'];
$this->slot( 'admin.contents.options.email.editor.before-content', $data );
$label      = $entry['label'];
$is_enabled = $entry['is_enabled'];
$has_custom = $entry['has_custom'];
$back_url   = $current_url->remove_query_param( 'template', 'noheader', 'message' );

$templates_url = $back_url->url();

$header_args = [
	'breadcrumbs' => [
		[ 'label' => smliser__( 'Settings' ), 'url' => $urlmanager->admin_options_url()->url(), 'icon' => 'ti ti-settings' ],
		[ 'label' => smliser__( 'Email templates' ), 'url' => $templates_url ],
		[ 'label' => $label ],
	],
];
?>
<div class="smliser-admin-page smliser-email-editor-page">
	<?php smliser_print_admin_content_header( $header_args ); ?>

	<?php $assets_manager->print_style( 'email-editor' ); ?>

	<script>
		/**
		 * Email editor bootstrap data, read by email-editor.js on load:
		 * the template's blocks, styles and state, from the server, so no
		 * request is needed to start.
		 */
		window.smliserEmailEditor = {
			key:         <?php echo smliser_safe_json_encode( $key ); ?>,
			label:       <?php echo smliser_safe_json_encode( $label ); ?>,
			blocks:      <?php echo smliser_safe_json_encode( $preview->get_blocks() ); ?>,
			styles:      <?php echo smliser_safe_json_encode( $preview->resolve_styles() ); ?>,
			isEnabled:   <?php echo smliser_safe_json_encode( $is_enabled ); ?>,
			hasCustom:   <?php echo smliser_safe_json_encode( $has_custom ); ?>,
			backURL:     <?php echo smliser_safe_json_encode( $templates_url ); ?>,
			previewHTML: <?php echo smliser_safe_json_encode( $preview_html ); ?>,
			ajaxURL:     <?php echo smliser_safe_json_encode( $urlmanager->admin_url()->url() ); ?>,
			nonce:       window.smliser_var ? window.smliser_var.csrf_token : '',
		};
	</script>

<div class="email-editor" id="email-editor">

    <!-- =====================================================================
         TOOLBAR
    ====================================================================== -->
    <div class="smliser-editor-toolbar" id="smliser-editor-toolbar">

        <!-- Left — back link + template name + status badges -->
        <div class="smliser-editor-toolbar__left">

            <a href="<?php echo \escHtml( $back_url->url() ); ?>"
               class="smliser-editor-back"
               id="smliser-editor-back"
               title="<?php smliser_esc_attr_e( 'Back to Email Templates' ); ?>">
                <span class="ti ti-arrow-left"></span>
            </a>

            <div class="smliser-editor-toolbar__meta">
                <span class="smliser-editor-toolbar__name">
                    <?php echo \escHtml( $label ); ?>
                </span>

                <span class="smliser-editor-badge <?php echo $is_enabled
						? 'smliser-editor-badge--enabled'
						: 'smliser-editor-badge--disabled'; ?>"
                      id="smliser-status-badge">
                    <span class="smliser-editor-badge__dot"></span>
                    <span id="smliser-status-label">
                        <?php echo $is_enabled ? smliser__( 'Enabled' ) : smliser__( 'Disabled' ); ?>
                    </span>
                </span>

                <span class="smliser-editor-badge smliser-editor-badge--custom"
                      id="smliser-custom-badge"
                      style="<?php echo $has_custom ? '' : 'display:none;'; ?>">
                    <?php smliser_esc_html_e( 'Custom' ); ?>
                </span>

                <span class="smliser-editor-badge smliser-editor-badge--unsaved"
                      id="smliser-unsaved-badge"
                      style="display:none;">
                    <?php smliser_esc_html_e( 'Unsaved changes' ); ?>
                </span>
            </div>

        </div>

        <!-- Right — action buttons -->
        <div class="smliser-editor-toolbar__right">

            <!-- Enable / Disable -->
            <button type="button"
                    class="smliser-editor-btn smliser-editor-btn--ghost"
                    id="smliser-toggle-btn"
                    data-key="<?php echo \escHtml( $key ); ?>"
                    data-enabled="<?php echo $is_enabled ? '1' : '0'; ?>">
                <span class="ti <?php echo $is_enabled ? 'ti-eye-off' : 'ti-eye'; ?>"
                      id="smliser-toggle-icon"></span>
                <span id="smliser-toggle-label">
                    <?php echo $is_enabled ? smliser__( 'Disable' ) : smliser__( 'Enable' ); ?>
                </span>
            </button>

            <!-- Reset to default -->
            <button type="button"
                    class="smliser-editor-btn smliser-editor-btn--ghost"
                    id="smliser-fullscreen-btn"
                    aria-pressed="<?php echo $fullscreen ? 'true' : 'false'; ?>"
                    title="<?php smliser_esc_attr_e( 'Full screen (Esc to leave)' ); ?>">
                <span class="ti <?php echo $fullscreen ? 'ti-minimize' : 'ti-maximize'; ?>" id="smliser-fullscreen-icon"></span>
                <span id="smliser-fullscreen-label"><?php echo $fullscreen ? smliser_esc_html__( 'Exit full screen' ) : smliser_esc_html__( 'Full screen' ); ?></span>
            </button>

            <button type="button"
                    class="smliser-editor-btn smliser-editor-btn--danger"
                    id="smliser-reset-btn"
                    data-key="<?php echo \escHtml( $key ); ?>"
                    <?php echo ! $has_custom ? 'disabled' : ''; ?>>
                <span class="ti ti-rotate"></span>
                <?php smliser_esc_html_e( 'Reset' ); ?>
            </button>

            <!-- Save -->
            <button type="button"
                    class="smliser-editor-btn smliser-editor-btn--primary"
                    id="smliser-save-btn"
                    data-key="<?php echo \escHtml( $key ); ?>">
                <span class="ti ti-cloud-upload" id="smliser-save-icon"></span>
                <span id="smliser-save-label"><?php smliser_esc_html_e( 'Save Template' ); ?></span>
            </button>

        </div>
    </div>
    <!-- /TOOLBAR -->

    <!-- =====================================================================
         EDITOR BODY — sidebar + canvas
    ====================================================================== -->
    <div class="smliser-editor-layout">

        <!-- =================================================================
             SIDEBAR
        ================================================================== -->
        <aside class="smliser-editor-sidebar" id="smliser-editor-sidebar">

            <!-- Sidebar tabs -->
            <div class="smliser-sidebar-tabs">
                <button type="button"
                        class="smliser-sidebar-tab is-active"
                        data-tab="styles"
                        id="smliser-tab-styles">
                    <span class="ti ti-palette"></span>
                    <?php smliser_esc_html_e( 'Styles' ); ?>
                </button>
                <button type="button"
                        class="smliser-sidebar-tab"
                        data-tab="block"
                        id="smliser-tab-block">
                    <span class="ti ti-box"></span>
                    <?php smliser_esc_html_e( 'Block' ); ?>
                </button>
            </div>

            <!-- ---------------------------------------------------------
                 STYLES PANEL
            ---------------------------------------------------------- -->
            <div class="smliser-sidebar-panel is-active"
                 id="smliser-styles-panel"
                 data-panel="styles">

                <!-- Header -->
                <div class="smliser-style-group">
                    <div class="smliser-style-group__title">
                        <span class="ti ti-layout-navbar"></span>
                        <?php smliser_esc_html_e( 'Header' ); ?>
                    </div>
                    <div class="smliser-style-row">
                        <label class="smliser-style-label"><?php smliser_esc_html_e( 'Background' ); ?></label>
                        <div class="smliser-color-field">
                            <input type="color"
                                   class="smliser-color-picker"
                                   data-style="header_bg">
                            <input type="text"
                                   class="smliser-color-hex"
                                   data-style="header_bg"
                                   maxlength="7"
                                   placeholder="#1a1a2e">
                        </div>
                    </div>
                    <div class="smliser-style-row">
                        <label class="smliser-style-label"><?php smliser_esc_html_e( 'Text Color' ); ?></label>
                        <div class="smliser-color-field">
                            <input type="color"
                                   class="smliser-color-picker"
                                   data-style="header_color">
                            <input type="text"
                                   class="smliser-color-hex"
                                   data-style="header_color"
                                   maxlength="7"
                                   placeholder="<?php smliser_esc_attr_e( '#ffffff' ); ?>">
                        </div>
                    </div>
                </div>

                <!-- Body -->
                <div class="smliser-style-group">
                    <div class="smliser-style-group__title">
                        <span class="ti ti-layout-bottombar"></span>
                        <?php smliser_esc_html_e( 'Body' ); ?>
                    </div>
                    <div class="smliser-style-row">
                        <label class="smliser-style-label"><?php smliser_esc_html_e( 'Background' ); ?></label>
                        <div class="smliser-color-field">
                            <input type="color"
                                   class="smliser-color-picker"
                                   data-style="body_bg">
                            <input type="text"
                                   class="smliser-color-hex"
                                   data-style="body_bg"
                                   maxlength="7"
                                   placeholder="#f4f6f8">
                        </div>
                    </div>
                    <div class="smliser-style-row">
                        <label class="smliser-style-label"><?php smliser_esc_html_e( 'Primary Text' ); ?></label>
                        <div class="smliser-color-field">
                            <input type="color"
                                   class="smliser-color-picker"
                                   data-style="text_primary">
                            <input type="text"
                                   class="smliser-color-hex"
                                   data-style="text_primary"
                                   maxlength="7"
                                   placeholder="#334155">
                        </div>
                    </div>
                    <div class="smliser-style-row">
                        <label class="smliser-style-label"><?php smliser_esc_html_e( 'Muted Text' ); ?></label>
                        <div class="smliser-color-field">
                            <input type="color"
                                   class="smliser-color-picker"
                                   data-style="text_muted">
                            <input type="text"
                                   class="smliser-color-hex"
                                   data-style="text_muted"
                                   maxlength="7"
                                   placeholder="#64748b">
                        </div>
                    </div>
                </div>

                <!-- Accent -->
                <div class="smliser-style-group">
                    <div class="smliser-style-group__title">
                        <span class="ti ti-color-swatch"></span>
                        <?php smliser_esc_html_e( 'Accent Color' ); ?>
                    </div>
                    <div class="smliser-style-row">
                        <label class="smliser-style-label"><?php smliser_esc_html_e( 'Buttons & Links' ); ?></label>
                        <div class="smliser-color-field">
                            <input type="color"
                                   class="smliser-color-picker"
                                   data-style="accent">
                            <input type="text"
                                   class="smliser-color-hex"
                                   data-style="accent"
                                   maxlength="7"
                                   placeholder="#6366f1">
                        </div>
                    </div>
                </div>

                <!-- Footer -->
                <div class="smliser-style-group">
                    <div class="smliser-style-group__title">
                        <span class="ti ti-layout-navbar-inactive"></span>
                        <?php smliser_esc_html_e( 'Footer' ); ?>
                    </div>
                    <div class="smliser-style-row">
                        <label class="smliser-style-label"><?php smliser_esc_html_e( 'Background' ); ?></label>
                        <div class="smliser-color-field">
                            <input type="color"
                                   class="smliser-color-picker"
                                   data-style="footer_bg">
                            <input type="text"
                                   class="smliser-color-hex"
                                   data-style="footer_bg"
                                   maxlength="7"
                                   placeholder="<?php smliser_esc_attr_e( '#f8fafc' ); ?>">
                        </div>
                    </div>
                    <div class="smliser-style-row">
                        <label class="smliser-style-label"><?php smliser_esc_html_e( 'Text Color' ); ?></label>
                        <div class="smliser-color-field">
                            <input type="color"
                                   class="smliser-color-picker"
                                   data-style="footer_color">
                            <input type="text"
                                   class="smliser-color-hex"
                                   data-style="footer_color"
                                   maxlength="7"
                                   placeholder="#94a3b8">
                        </div>
                    </div>
                </div>

            </div>
            <!-- /STYLES PANEL -->

            <!-- ---------------------------------------------------------
                 BLOCK EDITOR PANEL
            ---------------------------------------------------------- -->
            <div class="smliser-sidebar-panel"
                 id="smliser-block-panel"
                 data-panel="block">

                <!-- Empty state — shown when no block is selected -->
                <div class="smliser-block-editor-empty" id="smliser-block-editor-empty">
                    <span class="ti ti-cursor-text" aria-hidden="true"></span>
                    <p><?php smliser_esc_html_e( 'Click a block on the canvas to edit it here.' ); ?></p>
                </div>

                <!-- Block editor fields — shown when a block is selected -->
                <div class="smliser-block-editor-fields"
                     id="smliser-block-editor-fields"
                     style="display:none;">

                    <!-- Block type header + close -->
                    <div class="smliser-block-editor__header">
                        <span class="smliser-block-editor__type" id="smliser-active-block-type"></span>
                        <button type="button"
                                class="smliser-block-editor__close"
                                id="smliser-block-editor-close"
                                title="<?php smliser_esc_attr_e( 'Close' ); ?>">
                            <span class="ti ti-x"></span>
                        </button>
                    </div>

                    <!-- Content — greeting, text, banner, closing -->
                    <div class="smliser-field-group" id="smliser-field-content" style="display:none;">
                        <label class="smliser-field-label"><?php smliser_esc_html_e( 'Content' ); ?></label>
                        <textarea class="smliser-field-textarea"
                                  id="smliser-block-content"
                                  rows="5"
                                  placeholder="<?php smliser_esc_attr_e( 'Block content...' ); ?>"></textarea>
                        <p class="smliser-field-help">
                            <?php /* translators: %s: a placeholder example such as {{token}}. */ printf( smliser_esc_html__( 'Use %s placeholders for dynamic values.' ), '<code>{{token}}</code>' ); ?>
                        </p>
                    </div>

                    <!-- Tone — banner only -->
                    <div class="smliser-field-group" id="smliser-field-tone" style="display:none;">
                        <label class="smliser-field-label"><?php smliser_esc_html_e( 'Tone' ); ?></label>
                        <div class="smliser-tone-picker" id="smliser-tone-picker">
                            <button type="button" class="smliser-tone-btn" data-tone="success">
                                <span class="smliser-tone-dot smliser-tone-dot--success"></span>
                                <?php smliser_esc_html_e( 'Success' ); ?>
                            </button>
                            <button type="button" class="smliser-tone-btn" data-tone="warning">
                                <span class="smliser-tone-dot smliser-tone-dot--warning"></span>
                                <?php smliser_esc_html_e( 'Warning' ); ?>
                            </button>
                            <button type="button" class="smliser-tone-btn" data-tone="error">
                                <span class="smliser-tone-dot smliser-tone-dot--error"></span>
                                <?php smliser_esc_html_e( 'Error' ); ?>
                            </button>
                            <button type="button" class="smliser-tone-btn" data-tone="info">
                                <span class="smliser-tone-dot smliser-tone-dot--info"></span>
                                <?php smliser_esc_html_e( 'Info' ); ?>
                            </button>
                        </div>
                    </div>

                    <!-- Button label + URL — button block only -->
                    <div class="smliser-field-group" id="smliser-field-button-label" style="display:none;">
                        <label class="smliser-field-label"><?php smliser_esc_html_e( 'Button Label' ); ?></label>
                        <input type="text"
                               class="smliser-field-input"
                               id="smliser-block-button-label"
                               placeholder="<?php smliser_esc_attr_e( 'Click Here' ); ?>">
                    </div>

                    <div class="smliser-field-group" id="smliser-field-button-url" style="display:none;">
                        <label class="smliser-field-label"><?php smliser_esc_html_e( 'Button URL' ); ?></label>
                        <input type="text"
                               class="smliser-field-input"
                               id="smliser-block-button-url"
                               placeholder="{{reset_url}}">
                        <p class="smliser-field-help">
                            <?php /* translators: %s: a placeholder example such as {{token}}. */ printf( smliser_esc_html__( 'Use a %s placeholder or a full URL.' ), '<code>{{token}}</code>' ); ?>
                        </p>
                    </div>

                    <!-- Detail card rows -->
                    <div class="smliser-field-group" id="smliser-field-rows" style="display:none;">
                        <label class="smliser-field-label"><?php smliser_esc_html_e( 'Rows' ); ?></label>
                        <div class="smliser-card-rows" id="smliser-card-rows"></div>
                        <p class="smliser-field-help">
                            <?php /* translators: %s: a placeholder example such as {{token}}. */ printf( smliser_esc_html__( 'Labels and values support %s placeholders.' ), '<code>{{token}}</code>' ); ?>
                        </p>
                    </div>

                </div>
                <!-- /Block editor fields -->

            </div>
            <!-- /BLOCK EDITOR PANEL -->

        </aside>
        <!-- /SIDEBAR -->

        <!-- =================================================================
             CANVAS — block list + preview
        ================================================================== -->
        <div class="smliser-editor-canvas" id="smliser-editor-canvas">

            <!-- Block list -->
            <div class="smliser-block-list-wrap">
                <div class="smliser-block-list-header">
                    <span class="ti ti-layout-list"></span>
                    <?php smliser_esc_html_e( 'Blocks' ); ?>
                    <span class="smliser-block-list-hint">
                        <?php smliser_esc_html_e( 'Drag to reorder  ·  Click to edit' ); ?>
                    </span>
                </div>
                <div class="smliser-block-list" id="smliser-block-list">
                    <!-- Populated by BlockCanvas.render() -->
                </div>
            </div>

            <!-- Preview pane -->
            <div class="smliser-preview-wrap">
                <div class="smliser-preview-header">
                    <span class="ti ti-eye"></span>
                    <?php smliser_esc_html_e( 'Preview' ); ?>
                    <span class="smliser-preview-note">
                        <?php smliser_esc_html_e( 'Placeholder values are used — live data resolves on send.' ); ?>
                    </span>
                    <div class="smliser-preview-loader" id="smliser-preview-loader" style="display:none;">
                        <span class="smliser-spinner"></span>
                        <?php smliser_esc_html_e( 'Updating preview...' ); ?>
                    </div>
                </div>

                <!-- Fake browser chrome -->
                <div class="smliser-preview-browser">
                    <div class="smliser-preview-browser__chrome">
                        <span class="smliser-preview-browser__dot smliser-preview-browser__dot--red"></span>
                        <span class="smliser-preview-browser__dot smliser-preview-browser__dot--yellow"></span>
                        <span class="smliser-preview-browser__dot smliser-preview-browser__dot--green"></span>
                        <span class="smliser-preview-browser__bar">
                            <?php echo \escHtml( $label ); ?> <?php smliser_esc_html_e( '— Preview' ); ?>
                        </span>
                    </div>
                    <iframe id="smliser-preview-frame"
                            class="smliser-preview-frame"
                            title="<?php smliser_esc_attr_e( 'Email Preview' ); ?>">
                    </iframe>
                </div>
            </div>

        </div>
        <!-- /CANVAS -->

    </div>
    <!-- /EDITOR LAYOUT -->

</div>
<!-- /EMAIL EDITOR -->

	<?php $assets_manager->print_script( 'email-editor' ); ?>
</div>
<?php $this->slot( 'admin.contents.options.email.editor.after-content', $data ); ?>
