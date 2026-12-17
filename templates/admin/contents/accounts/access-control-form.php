<?php
/**
 * Access control form page template.
 *
 * @author Callistus Nwachukwu
 * @see \SmartLicenseServer\Admin\ContentHandlers\AccessControlPage
 * @var string $title
 * @var array $form_fields
 * @var \SmartLicenseServer\Core\URL $avatar_url
 * @var string $avatar_name
 * @var array $role
 * @var string[] $allowed_roles Optional. Role slugs the role builder offers; all roles when not set.
 * @var SmartLicenseServer\Security\OwnerSubjects\Organization $organization
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\AccessControlPage $page_handler
 * @var \SmartLicenseServer\Core\AvatarManager $avatar_manager
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var string $form_slug
 * @var \SmartLicenseServer\Core\URL $back_url
 * @var array{apps: list<array{id: int, name: string, type: string, slug: string, status: string}>, selected: int[]}|null $app_scope Optional. Service account edit page only.
 * @var array{id: int, name: string, identifier: string, has_key: bool, last_used: \DateTimeImmutable|null}|null $api_key Optional. Service account edit page only.
 */

defined( 'SMLISER_ROOT' ) || exit;

$current_tab     = $request->get( 'tab' ) ?? $request->route_param( 'tab' );
$this->slot( 'admin.contents.accounts.access-control-form.before-content', $data );
$current_section = $request->query( 'section', '' );
$render_roles    = in_array( $current_tab, ['service-accounts', 'users', ], true )
	|| in_array( $current_section, ['add-new-member', 'edit-member'], true );

$render_avatar = 'owners' !== $current_tab;

$render_image_only = in_array( $current_section, ['add-new-member', 'edit-member'], true );

if ( $render_image_only ) {
	$render_avatar = false;
}

?>

<div class="smliser-admin-repository-template" role="main">
    <?php $page_handler->print_header( $request ); ?>

    <form method="post" class="smliser-access-control-form" aria-labelledby="smliser-form-title" data-slug="accounts-form-save">
        <div class="smliser-access-control-form_head">
            <h2 id="smliser-form-title"><?php echo escHtml( $title ); ?></h2>
            <a href="<?php echo escUrl( $back_url->url() ) ?>" class="smliser-btn smliser-btn-ghost smliser-btn-sm"><i class="ti ti-arrow-left" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Back to the list' ); ?></a>
        </div>
        

        <div class="smliser-two-rows">
            <div class="smliser-two-rows_left" role="group" aria-label="<?php smliser_esc_attr_e( 'Form fields' ); ?>">
                <?php foreach( $form_fields as $field ) : ?>
                    <?php smliser_render_input_field( $field ); ?>
                <?php endforeach; ?>
            </div>

            <input type="hidden" name="action" value="smliser_access_control_save">

            <?php if ( $render_avatar ) : ?>
                <div class="smliser-two-rows_right" role="region" aria-labelledby="avatar-upload-heading">

                    <div class="smliser-avatar-upload">

                        <div class="smliser-avatar-upload_image-holder">
                            <img 
                                class="smliser-avatar-upload_image-preview"
                                src="<?php echo escUrl( $avatar_url->url() ); ?>"
                                title="<?php echo escAttr( $avatar_url->basename() ); ?>"
                                alt="<?php echo smliser_esc_attr__( 'User avatar preview' ); ?>"
                            >
                        </div>

                        <div class="smliser-avatar-upload_data">

                            <input
                                type="file"
                                name="avatar"
                                id="smliser-avatar-input"
                                accept="image/*"
                                class="hidden"
                                aria-describedby="avatar-upload-help"
                            >

                            <div class="smliser-avatar-upload_buttons-row" role="group" aria-label="<?php smliser_esc_attr_e( 'Avatar actions' ); ?>">

                                <button
                                    type="button"
                                    class="smliser-btn smliser-btn-secondary add-file"
                                    aria-controls="smliser-avatar-input"
                                >
                                    <i class="ti ti-camera" aria-hidden="true"></i>
                                    <span><?php smliser_esc_html_e( 'Upload Image' ); ?></span>
                                </button>

                                <button
                                    type="button"
                                    class="smliser-btn smliser-btn-ghost clear smliser-hide"
                                    aria-label="<?php smliser_esc_attr_e( 'Clear selected avatar image' ); ?>"
                                >
                                    <i class="ti ti-x" aria-hidden="true"></i>
                                    <span><?php smliser_esc_html_e( 'Clear' ); ?></span>
                                </button>

                            </div>

                            <em id="avatar-upload-help">
                                <?php smliser_esc_html_e( 'Upload an image (170 x 170 pixels recommended).' ); ?>
                            </em>

                            <span 
                                class="smliser-avatar-upload_data-filename"
                                aria-live="polite"
                            >
                                <?php echo escHtml( $avatar_name ); ?>
                            </span>

                        </div>

                    </div>
                </div>

            <?php elseif ( $render_image_only ) : ?>

                <div class="smliser-two-rows_right" role="region" aria-label="<?php smliser_esc_attr_e( 'Current avatar' ); ?>">
                    <div class="smliser-avatar-upload">
                        <div class="smliser-avatar-upload_image-holder">
                            <img
                                class="smliser-avatar-upload_image-preview avatar-only"
                                src="<?php echo escUrl( $avatar_url->url() ); ?>"
                                alt="<?php echo smliser_esc_attr__( 'Current avatar image' ); ?>"
                            >
                        </div>
                    </div>
                </div>

            <?php endif; ?>
        </div>

        <div 
            class="smliser-spinner" 
            role="status" 
            aria-live="polite" 
            aria-label="<?php smliser_esc_attr_e( 'Processing' ); ?>"
        ></div>

        <?php if ( 'organizations' === $current_tab && 'edit' === $current_section ) : ?>

            <section 
                aria-labelledby="org-members-heading"
                class="smliser-organization-members-wrapper"
            >

                <h2 id="org-members-heading" class="screen-reader-text">
                    <?php smliser_esc_html_e( 'Organization Members' ); ?>
                </h2>

                <ul class="smliser-organization-members-list" role="list">
                    
                    <?php foreach ( $organization?->get_members() as $member ) : ?>

                        <li class="smliser-org-member" role="listitem">

                            <div class="smliser-org-member_header">
                                <img 
                                    src="<?php
										echo escUrl( $avatar_manager->url( $member->get_unique_identifier(), $member->get_type() )->url() );
                    	?>" 
                                    alt="<?php echo smliser_esc_attr__( 'Member avatar' ); ?>" 
                                    width="38" 
                                    height="38"
                                >

                                <strong class="smliser-org-member_name">
                                    <?php echo escHtml( $member->get_display_name() ); ?>
                                </strong>
                            </div>

                            <?php $role = $member->get_role(); ?>

                            <table 
                                class="smliser-org-member_meta"
                                role="presentation"
                                aria-label="<?php smliser_esc_attr_e( 'Member details' ); ?>"
                            >
                                <tr>
                                    <th scope="row"><?php smliser_esc_html_e( 'Role:' ); ?></th>
                                    <td>
                                        <?php echo escHtml( $role ? $role->get_label() : smliser__( 'Unknown' ) ); ?>
                                    </td>
                                </tr>

                                <tr>
                                    <th scope="row"><?php smliser_esc_html_e( 'Member Since:' ); ?></th>
                                    <td>
                                        <?php echo escHtml( \smliser_format_datetime( $member->get_created_at() ) ); ?>
                                    </td>
                                </tr>
                            </table>

                            <div 
                                class="smliser-org-member_actions"
                                role="group"
                                <?php /* translators: %s: member name. */ ?>
                                aria-label="<?php echo escAttr( sprintf( smliser__( 'Actions for %s' ), $member->get_display_name() ) ); ?>"
                            >
                                <button
                                    type="button"
                                    class="smliser-btn smliser-btn-secondary smliser-btn-sm edit-member"
                                    data-member-id="<?php echo intval( $member->get_id() ); ?>"
                                >
                                    <?php smliser_esc_html_e( 'Edit' ); ?>
                                </button>

                                <button
                                    type="button"
                                    class="smliser-btn smliser-btn-danger smliser-btn-sm delete-member"
                                    data-member-id="<?php echo intval( $member->get_id() ); ?>"
                                >
                                    <?php smliser_esc_html_e( 'Delete' ); ?>
                                </button>
                            </div>

                        </li>

                    <?php endforeach; ?>

                    <li role="listitem">

                        <button
                            type="button"
                            class="smliser-add-member-to-org-btn"
                            aria-label="<?php smliser_esc_attr_e( 'Add new member to organization' ); ?>"
                        >
                            <i class="ti ti-user-plus" aria-hidden="true"></i>
                            <span><?php smliser_esc_html_e( 'Add member' ); ?></span>
                        </button>

                    </li>

                </ul>

            </section>

        <?php endif; ?>

        <?php if ( ! empty( $api_key ) ) : ?>

            <section class="smliser-sa-api-key" aria-labelledby="smliser-sa-api-key-title" id="api-key">
                <div class="smliser-sa-api-key_head">
                    <h2 id="smliser-sa-api-key-title" class="smliser-access-control-role-deading">
                        <?php smliser_esc_html_e( 'API key' ); ?>
                    </h2>
                    <?php if ( $api_key['has_key'] ) : ?>
                        <span class="smliser-pill smliser-pill--success"><?php smliser_esc_html_e( 'Issued' ); ?></span>
                    <?php else : ?>
                        <span class="smliser-pill smliser-pill--warning"><?php smliser_esc_html_e( 'Revoked' ); ?></span>
                    <?php endif; ?>
                </div>

                <p class="smliser-sa-app-scope_help">
                    <?php if ( $api_key['has_key'] ) : ?>
                        <?php smliser_esc_html_e( 'Only a hash of the key is stored, so it cannot be shown again. If it was lost or leaked, generate a new one: the old key stops working at once.' ); ?>
                    <?php else : ?>
                        <?php smliser_esc_html_e( 'This account has no API key, so it cannot sign in. Generate a key to let it use the REST API again.' ); ?>
                    <?php endif; ?>
                </p>

                <dl class="smliser-sa-api-key_facts">
                    <div>
                        <dt><?php smliser_esc_html_e( 'Identifier' ); ?></dt>
                        <dd><code><?php echo escHtml( $api_key['identifier'] ); ?></code></dd>
                    </div>
                    <div>
                        <dt><?php smliser_esc_html_e( 'Last used' ); ?></dt>
                        <dd><?php echo escHtml( smliser_format_datetime( $api_key['last_used'], null, smliser__( 'Never' ) ) ); ?></dd>
                    </div>
                </dl>

                <div class="smliser-sa-api-key_actions">
                    <button type="button" class="smliser-btn smliser-btn-secondary smliser-sa-key-action" data-id="<?php echo escAttr( (string) $api_key['id'] ); ?>" data-key-action="regenerate" data-name="<?php echo escAttr( $api_key['name'] ); ?>">
                        <i class="ti ti-refresh" aria-hidden="true"></i>
                        <?php echo escHtml( $api_key['has_key'] ? smliser__( 'Regenerate key' ) : smliser__( 'Issue key' ) ); ?>
                    </button>
                    <?php if ( $api_key['has_key'] ) : ?>
                        <button type="button" class="smliser-btn smliser-btn-danger smliser-sa-key-action" data-id="<?php echo escAttr( (string) $api_key['id'] ); ?>" data-key-action="revoke" data-name="<?php echo escAttr( $api_key['name'] ); ?>">
                            <i class="ti ti-key-off" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Revoke key' ); ?>
                        </button>
                    <?php endif; ?>
                </div>
            </section>

        <?php endif; ?>

        <?php if ( 'service-accounts' === $current_tab ) : ?>

            <section class="smliser-sa-app-scope" aria-labelledby="smliser-sa-app-scope-title">
                <h2 id="smliser-sa-app-scope-title" class="smliser-access-control-role-deading">
                    <?php smliser_esc_html_e( 'Limit the API key to apps' ); ?>
                </h2>

                <?php if ( empty( $app_scope ) ) : ?>
                    <p class="smliser-sa-app-scope_help">
                        <?php smliser_esc_html_e( 'Save the service account first; then you can limit its API key to some of its owner\'s apps.' ); ?>
                    </p>
                <?php else : ?>
                    <input type="hidden" name="app_scope_submitted" value="1">

                    <p class="smliser-sa-app-scope_help">
                        <?php smliser_esc_html_e( 'With no app ticked, the key works on every app of its owner, as its role allows. With apps ticked, it works only on those and cannot create new apps.' ); ?>
                    </p>

                    <?php if ( [] === $app_scope['apps'] ) : ?>
                        <p class="smliser-sa-app-scope_help"><em><?php smliser_esc_html_e( 'The owner has no apps yet.' ); ?></em></p>
                    <?php else : ?>
                        <ul class="smliser-sa-app-scope_list" role="list">
                            <?php foreach ( $app_scope['apps'] as $scope_app ) : ?>
                                <li>
                                    <label>
                                        <input
                                            type="checkbox"
                                            name="app_ids[]"
                                            value="<?php echo intval( $scope_app['id'] ); ?>"
                                            <?php echo in_array( $scope_app['id'], $app_scope['selected'], true ) ? 'checked' : ''; ?>
                                        >
                                        <strong><?php echo escHtml( $scope_app['name'] ); ?></strong>
                                        <span class="smliser-sa-app-scope_meta"><?php echo escHtml( $scope_app['type'] . ' · ' . $scope_app['slug'] ); ?></span>
                                    </label>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php endif; ?>
            </section>

        <?php endif; ?>

        <?php if ( $render_roles ) : ?>

            <h2 
                id="smliser-roles-title"
                class="smliser-access-control-role-deading"
            >
                <?php smliser_esc_html_e( 'Manage Roles & Permissions' ); ?>
            </h2>

            <div
                id="smliser-role-builder"
                role="region"
                aria-labelledby="smliser-roles-title"
                data-roles="<?php echo escAttr( smliser_json_encode_attr( isset( $role ) ? $role : [] ) ); ?>"
                <?php if ( isset( $allowed_roles ) ) : ?>
                    data-allowed-roles="<?php echo escAttr( smliser_json_encode_attr( $allowed_roles ) ); ?>"
                <?php endif; ?>
            ></div>

        <?php endif; ?>

        <button
            type="submit"
            class="smliser-btn smliser-btn-primary smliser-save-button"
            aria-label="<?php smliser_esc_attr_e( 'Save changes' ); ?>"
        >
            <?php smliser_esc_html_e( 'Save' ); ?>
        </button>

    </form>
</div>
<?php $this->slot( 'admin.contents.accounts.access-control-form.after-content', $data ); ?>
