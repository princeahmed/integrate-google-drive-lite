<?php

namespace IGD\Integrations;

use IGD\App;
use IGD\Enqueue;
use IGD\Helpers;
use IGD\Shortcode;
use IGD\Uploader;

defined( 'ABSPATH' ) || exit;

class FormidableForms {

    protected string $field_type = 'integrate-google-drive';
    protected string $default_value = '';

    public function __construct() {
        $this->register_hooks();
    }

    /* ---------------------------------------------------------
     * Hooks
     * --------------------------------------------------------- */

    private function register_hooks(): void {

        add_filter( 'frm_available_fields', [ $this, 'add_field' ] );
        add_filter( 'frm_before_field_created', [ $this, 'add_field_defaults' ] );

        add_action( 'frm_field_options_form_top', [ $this, 'field_options_form' ], 5, 3 );
        add_filter( 'frm_update_field_options', [ $this, 'update_field_options' ], 10, 3 );

        add_action( 'frm_display_added_fields', [ $this, 'admin_field' ] );
        add_action( 'frm_enqueue_builder_scripts', [ $this, 'enqueue_scripts' ] );

        add_action( 'frm_form_fields', [ $this, 'frontend_field' ], 10, 3 );
        add_action( 'frm_entries_footer_scripts', [ $this, 'enqueue_for_ajax' ], 20, 2 );

        add_filter( "frm_validate_{$this->field_type}_field_entry", [ $this, 'validation' ], 9, 4 );
        add_filter( 'frm_before_save_entry', [ $this, 'save_value' ] );

        add_filter( 'frm_display_value', [ $this, 'render_value' ], 15, 3 );
        add_filter( 'frm_graph_value', [ $this, 'graph_value' ], 10, 2 );
        add_filter( 'frm_csv_value', [ $this, 'csv_value' ], 10, 2 );

        add_action( 'frm_after_create_entry', [ $this, 'may_create_entry_folder' ], 10, 2 );

        add_filter( 'frm_check_denylist', '__return_false' );
    }

    /* ---------------------------------------------------------
     * Helpers
     * --------------------------------------------------------- */

    private function normalize_files_value( $value ): array {

        if ( empty( $value ) ) {
            return [];
        }

        if ( is_array( $value ) ) {
            return $value;
        }

        if ( is_string( $value ) ) {
            $value   = trim( str_ireplace( $this->field_type . '-', '', $value ) );
            $decoded = json_decode( $value, true );

            return is_array( $decoded ) ? $decoded : [];
        }

        return [];
    }

    /* ---------------------------------------------------------
     * Field registration
     * --------------------------------------------------------- */

    public function add_field( $fields ) {
        $fields[ $this->field_type ] = [
                'name' => __( 'Google Drive', 'integrate-google-drive' ),
                'icon' => 'frm_icon_font frm_upload_icon',
        ];

        return $fields;
    }

    public function add_field_defaults( $field_data ) {

        if ( $field_data['type'] !== $this->field_type ) {
            return $field_data;
        }

        $field_data['name']  = __( 'Attach your documents', 'integrate-google-drive' );
        $field_data['blank'] = __( 'No file selected', 'integrate-google-drive' );

        $field_data['field_options']['module_id'] = $this->default_value;

        return $field_data;
    }

    /* ---------------------------------------------------------
     * Builder UI
     * --------------------------------------------------------- */

    public function field_options_form( $field ) {

        if ( $field['type'] !== $this->field_type ) {
            return;
        }

        $field['module_id'] = $field['module_id'] ?? $this->default_value;

        $shortcodes = array_filter(
                Shortcode::get_shortcodes(),
                fn( $s ) => in_array( $s['type'], [ 'browser', 'uploader' ], true )
        );
        ?>
        <div class="igd-configure-field">
            <label class="frm_help"><?php esc_html_e( 'Select Module', 'integrate-google-drive' ); ?></label>

            <select class="frm_long_input igd-uploader-data"
                    name="field_options[module_id_<?php echo esc_attr( $field['id'] ); ?>]">
                <option value=""><?php esc_html_e( 'Select Module', 'integrate-google-drive' ); ?></option>
                <?php foreach ( $shortcodes as $shortcode ) : ?>
                    <option value="<?php echo esc_attr( $shortcode['id'] ); ?>"
                            <?php selected( $field['module_id'], $shortcode['id'] ); ?>>
                        <?php echo esc_html( $shortcode['title'] ); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="button" class="igd-form-uploader-trigger igd-btn btn-primary">
                <?php esc_html_e( 'Configure', 'integrate-google-drive' ); ?>
            </button>
        </div>
        <?php
    }

    public function update_field_options( $field_options, $field, $values ) {

        if ( $field->type !== $this->field_type ) {
            return $field_options;
        }

        $key = 'module_id_' . $field->id;

        if ( isset( $values['field_options'][ $key ] ) ) {
            $field_options['module_id'] = sanitize_text_field( $values['field_options'][ $key ] );
        } else {
            $field_options['module_id'] = '';
        }

        return $field_options;
    }


    public function admin_field( $field ) {

        if ( $field['type'] !== $this->field_type ) {
            return;
        }

        $data = wp_parse_args(
                Shortcode::get_shortcode_data( $field['module_id'] ),
                [
                        'type'           => 'uploader',
                        'isFormUploader' => 'formidableforms',
                        'isRequired'     => false,
                ] );

        echo '<div class="frm_html_field_placeholder">';
        echo Shortcode::instance()->render_shortcode( [], $data );
        echo '</div>';
    }

    /* ---------------------------------------------------------
     * Frontend
     * --------------------------------------------------------- */

    public function frontend_field( $field, $field_name, $atts ) {

        if ( $field['type'] !== $this->field_type ) {
            return;
        }

        $prefill = $_REQUEST['item_meta'][ $field['id'] ] ?? '';
        $files   = $this->normalize_files_value( $prefill );

        $data = wp_parse_args(
                Shortcode::get_shortcode_data( $field['module_id'] ),
                [
                        'type'           => 'uploader',
                        'isFormUploader' => 'formidableforms',
                        'isRequired'     => false,
                        'uploadedFiles'  => $files,
                ]
        );

        if ( $this->is_multi_step_form( $field ) ) {
            $data['uploadImmediately'] = true;
        }

        echo Shortcode::instance()->render_shortcode( [], $data );

        printf(
                '<input type="hidden" name="%s" value="%s">',
                esc_attr( $field_name ),
                esc_attr( wp_json_encode( $files ) )
        );
    }

    private function is_multi_step_form( $field ): bool {

        if ( ! class_exists( 'FrmProPageField' ) ) {
            return false;
        }

        $form = \FrmForm::getOne( $field['form_id'] );

        return ! empty( \FrmProPageField::get_form_pages( $form ) );
    }

    /* ---------------------------------------------------------
     * Validation & saving
     * --------------------------------------------------------- */

    public function validation( $errors, $posted_field, $posted_value, $args ) {

        $files = $this->normalize_files_value( $posted_value );

        if ( empty( $files ) && ! empty( $posted_field->required ) ) {
            $errors[ 'field' . $posted_field->id ] = $posted_field->field_options['blank'];
        }

        $shortcode = Shortcode::get_shortcode_data( $posted_field->field_options['module_id'] );
        $min       = absint( $shortcode['minFiles'] ?? 0 );

        if ( $min && count( $files ) < $min ) {
            $errors[ 'field' . $posted_field->id ] = sprintf(
                    __( 'Please upload at least %d file(s).', 'integrate-google-drive' ),
                    $min
            );
        }

        return $errors;
    }

    public function save_value( $values ) {

        foreach ( (array) $values['item_meta'] as $field_id => $value ) {

            $field = \FrmField::getOne( $field_id );
            if ( ! $field || $field->type !== $this->field_type ) {
                continue;
            }

            $files = $this->normalize_files_value( $value );

            $values['item_meta'][ $field_id ] = empty( $files )
                    ? ''
                    : $this->field_type . '-' . wp_json_encode( $files );
        }

        return $values;
    }

    /* ---------------------------------------------------------
     * Entry folder handling (FULLY PRESERVED)
     * --------------------------------------------------------- */

    public function may_create_entry_folder( $entry_id, $form_id ) {

        $form   = \FrmForm::getOne( $form_id );
        $entry  = \FrmEntry::getOne( $entry_id, true );
        $fields = \FrmField::get_all_for_form( $form_id );

        foreach ( $fields as $field ) {

            if ( $field->type !== $this->field_type ) {
                continue;
            }

            $files = $this->normalize_files_value( $entry->metas[ $field->id ] ?? '' );
            if ( empty( $files ) ) {
                continue;
            }

            $shortcode_data = Shortcode::get_shortcode_data( $field->field_options['module_id'], true );

            $tag_data = [
                    'form' => [
                            'form_title' => $form->name,
                            'form_id'    => $form_id,
                            'entry_id'   => $entry_id,
                    ],
            ];

            // Rename files
            $template = $shortcode_data['uploadFileName'] ?? '%file_name%%file_extension%';

            if ( Helpers::contains_tags( 'field_id', $template ) ) {

                $extra_tags = $this->handle_form_field_tags( $template, $fields, $entry );
                $rename     = [];

                foreach ( $files as $file ) {
                    $tag_data['name'] = $file['name'];
                    $rename[]         = [
                            'id'   => $file['id'],
                            'name' => Helpers::replace_template_tags( $tag_data, $extra_tags ),
                    ];
                }

                if ( $rename ) {
                    App::instance()->rename_files( $rename );
                }
            }

            if ( empty( $shortcode_data['createEntryFolders'] ) && empty( $shortcode_data['createPrivateFolder'] ) ) {
                continue;
            }

            $folder_template = $shortcode_data['entryFolderNameTemplate'] ?? 'Entry (%entry_id%) - %form_title%';
            $extra_tags      = $this->handle_form_field_tags( $folder_template, $fields, $entry );

            $tag_data['name'] = $folder_template;
            $folder_name      = Helpers::replace_template_tags( $tag_data, $extra_tags );

            Uploader::instance()->create_entry_folder_and_move( $files, $folder_name, $shortcode_data );
        }
    }

    private function handle_form_field_tags( $template, $fields, $entry ): array {

        preg_match_all( '/%field_id_([^%]+)%/', $template, $matches );
        $ids = $matches[1] ?? [];

        $tags = [];

        foreach ( $fields as $field ) {
            if ( in_array( $field->id, $ids, true ) ) {
                $value                                   = $entry->metas[ $field->id ] ?? '';
                $tags[ '%field_id_' . $field->id . '%' ] = is_array( $value )
                        ? implode( ', ', $value )
                        : $value;
            }
        }

        return $tags;
    }

    /* ---------------------------------------------------------
     * Display
     * --------------------------------------------------------- */

    public function render_value( $value, $field ) {

        if ( $field->type !== $this->field_type ) {
            return $value;
        }

        return apply_filters(
                'igd_render_form_field_data',
                $this->normalize_files_value( $value ),
                false,
                $this
        );
    }

    public function graph_value( $value, $field ) {
        $files = $this->normalize_files_value( $value );

        return empty( $files ) ? $value : 'Uploads: ' . count( $files );
    }

    public function csv_value( $value ) {

        $files = $this->normalize_files_value( $value );
        if ( empty( $files ) ) {
            return $value;
        }

        return implode(
                "\n",
                array_map( fn( $f ) => urldecode( $f['link'] ?? '' ), $files )
        );
    }

    /* ---------------------------------------------------------
     * Assets
     * --------------------------------------------------------- */

    public function enqueue_for_ajax( $fields, $form ) {

        if ( empty( $form ) || '1' !== $form->options['ajax_load'] ) {
            return;
        }

        if ( ! \FrmField::get_all_types_in_form( $form->id, $this->field_type ) ) {
            return;
        }

        Enqueue::instance()->frontend_scripts();
    }

    public function enqueue_scripts() {
        if ( ! wp_script_is( 'igd-admin', 'registered' ) ) {
            Enqueue::instance()->admin_scripts( '', false );
        }
    }
}
