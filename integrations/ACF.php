<?php

namespace IGD\Integrations;

defined( 'ABSPATH' ) || exit;

class ACF extends \acf_field {

    private static ?self $instance = null;

    private const FIELD_TYPE = 'integrate_google_drive_field';

    public function __construct() {

        $this->name     = self::FIELD_TYPE;
        $this->label    = __( 'Google Drive Files', 'integrate-google-drive' );
        $this->category = __( 'Integrate Google Drive', 'integrate-google-drive' );

        parent::__construct();

        // Show field on Dokan vendor product edit page
        add_action(
                'dokan_product_edit_after_product_tags',
                [ $this, 'acf_dokan_show_on_edit_page' ],
                99,
                2
        );
    }

    /* -------------------------------------------------------------------------
     * Dokan integration
     * ------------------------------------------------------------------------- */

    public function acf_dokan_show_on_edit_page( $post, int $post_id ): void {

        foreach ( $this->get_product_acf_fields() as $field ) {

            if (
                    $field['type'] !== self::FIELD_TYPE ||
                    empty( $field['vendor_edit'] )
            ) {
                continue;
            }

            $this->render_dokan_field( $field, $post_id );
        }
    }

    private function render_dokan_field( array $field, int $post_id ): void {

        $value = get_post_meta( $post_id, $field['name'], true );
        $value = $this->decode_json( $value );
        ?>
        <div class="dokan-form-group">
            <div class="acf-label">
                <label for="<?php echo esc_attr( $field['name'] ); ?>" class="form-label">
                    <?php echo esc_html( $field['label'] ); ?>
                </label>
            </div>

            <div class="acf-input">
                <?php
                acf_render_field(
                        [
                                'type'     => $field['type'],
                                'name'     => $field['name'],
                                'value'    => $value,
                                'required' => ! empty( $field['required'] ),
                        ]
                );
                ?>
            </div>
        </div>
        <?php
    }

    private function get_product_acf_fields(): array {

        $fields = [];

        foreach ( acf_get_raw_field_groups() as $group ) {
            if ( ! $this->is_product_field_group( $group ) ) {
                continue;
            }

            $group_fields = acf_get_raw_fields( $group['ID'] );
            if ( $group_fields ) {
                $fields = array_merge( $fields, $group_fields );
            }
        }

        return $fields;
    }

    private function is_product_field_group( array $group ): bool {

        foreach ( $group['location'] as $locations ) {
            foreach ( $locations as $rule ) {
                if (
                        $rule['param'] === 'post_type' &&
                        $rule['operator'] === '==' &&
                        $rule['value'] === 'product'
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /* -------------------------------------------------------------------------
     * ACF field rendering
     * ------------------------------------------------------------------------- */

    public function render_field( array $field ): void {

        wp_enqueue_script(
                'igd-acf',
                IGD_ASSETS . '/js/acf.js',
                [ 'igd-admin' ],
                IGD_VERSION,
                true
        );

        $files = $this->decode_json( $field['value'] );

        ?>
        <div class="igd-acf-field">

            <?php
            acf_hidden_input(
                    [
                            'name'  => $field['name'],
                            'value' => wp_json_encode( $files ),
                    ]
            );
            ?>

            <table class="igd-items-table wp-list-table widefat striped">
                <thead>
                <tr>
                    <th style="width:18px;"></th>
                    <th><?php esc_html_e( 'Name', 'integrate-google-drive' ); ?></th>
                    <th><?php esc_html_e( 'File ID', 'integrate-google-drive' ); ?></th>
                    <th style="width:220px;"><?php esc_html_e( 'Actions', 'integrate-google-drive' ); ?></th>
                </tr>
                </thead>

                <tbody>
                <?php if ( ! empty( $files ) ) : ?>
                    <?php foreach ( $files as $file ) : ?>
                        <tr>
                            <td>
                                <img
                                        class="file-icon"
                                        src="<?php echo esc_url( $file['icon_link'] ?? '' ); ?>"
                                        alt=""
                                />
                            </td>
                            <td class="file-name">
                                <?php echo esc_html( $file['name'] ?? '' ); ?>
                            </td>
                            <td class="file-id">
                                <?php echo esc_html( $file['id'] ?? '' ); ?>
                            </td>
                            <td class="file-actions">
                                <?php if ( ! empty( $file['view_link'] ) ) : ?>
                                    <a
                                            href="<?php echo esc_url( $file['view_link'] ); ?>"
                                            target="_blank"
                                            class="button file-view">
                                        <?php esc_html_e( 'View', 'integrate-google-drive' ); ?>
                                    </a>
                                <?php endif; ?>

                                <?php if ( ! empty( $file['download_link'] ) ) : ?>
                                    <a
                                            href="<?php echo esc_url( $file['download_link'] ); ?>"
                                            class="button file-download">
                                        <?php esc_html_e( 'Download', 'integrate-google-drive' ); ?>
                                    </a>
                                <?php endif; ?>

                                <a
                                        href="#"
                                        class="button button-link-delete file-remove"
                                        data-id="<?php echo esc_attr( $file['id'] ?? '' ); ?>">
                                    <?php esc_html_e( 'Remove', 'integrate-google-drive' ); ?>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else : ?>
                    <tr class="empty-row">
                        <td></td>
                        <td colspan="3">
                            <?php esc_html_e( 'No Files Added', 'integrate-google-drive' ); ?>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>

            <button type="button" class="button button-secondary igd-acf-button">
                <img src="<?php echo esc_url( IGD_ASSETS . '/images/drive.png' ); ?>" width="20" alt=""/>
                <span><?php esc_html_e( 'Add File', 'integrate-google-drive' ); ?></span>
            </button>
        </div>
        <?php
    }

    /* -------------------------------------------------------------------------
     * Value handling
     * ------------------------------------------------------------------------- */

    public function load_value( $value, $post_id, $field ): array {
        return $this->decode_json( $value );
    }

    public function update_value( $value, $post_id, $field ) {

        $entries = $this->decode_json( wp_unslash( $value ) );

        return empty( $entries ) ? '' : wp_json_encode( $entries );
    }

    private function decode_json( $value ): array {

        if ( empty( $value ) ) {
            return [];
        }

        if ( is_array( $value ) ) {
            return $value;
        }

        $decoded = json_decode( (string) $value, true );

        return is_array( $decoded ) ? $decoded : [];
    }

    /* -------------------------------------------------------------------------
     * Singleton
     * ------------------------------------------------------------------------- */

    public static function instance(): self {

        if ( null === self::$instance ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __clone() {
    }
}
