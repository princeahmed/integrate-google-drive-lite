<?php

namespace IGD\Integrations\Elementor;

use IGD\Enqueue;
use IGD\FormUploads;
use IGD\Helpers;
use IGD\Shortcode;
defined( 'ABSPATH' ) || exit;
class Elementor {
    /**
     * @var null
     */
    protected static $instance = null;

    public function __construct() {
        add_action( 'elementor/editor/after_enqueue_scripts', [$this, 'editor_scripts'] );
        add_action( 'elementor/preview/enqueue_scripts', [$this, 'preview_scripts'] );
        add_action( 'elementor/frontend/before_enqueue_scripts', [$this, 'frontend_scripts'] );
        // Register default widgets
        add_action( 'elementor/elements/categories_registered', [$this, 'add_categories'] );
        add_action( 'elementor/widgets/register', [$this, 'register_widgets'] );
    }

    public function register_metforms_widgets( $widget_list ) {
        $widget_list[] = 'mf-igd-uploader';
        return $widget_list;
    }

    public function register_form_fields( $fields_manager ) {
        $fields_manager->register( new Form() );
        // Elementor caches the form widget's output ("Element Caching"). A Google Drive field's markup is made
        // for one visitor (nonce, upload context tied to the user), so forms with one are rendered on each view.
        add_filter(
            'elementor/element/is_dynamic_content',
            [Form::class, 'is_dynamic_form'],
            10,
            2
        );
    }

    /**
     * Elementor Pro form submitted: rename the files uploaded through the Google Drive field and move them
     * into an entry folder, as the field's module is set up to do.
     */
    public function elementor_form_may_create_entry_folder( $record ) {
        $fields = (array) $record->get( 'fields' );
        if ( empty( $fields ) ) {
            return;
        }
        $form_fields = (array) $record->get_form_settings( 'form_fields' );
        // Values for the %field_…% name tags, keyed by the field ID
        $values = [];
        foreach ( $fields as $field ) {
            if ( 'google_drive_upload' !== ($field['type'] ?? '') ) {
                $values[$field['id']] = $field['value'] ?? '';
            }
        }
        $entry_id = null;
        foreach ( $fields as $field ) {
            if ( 'google_drive_upload' !== ($field['type'] ?? '') || empty( $field['value'] ) ) {
                continue;
            }
            $settings_key = array_search( $field['id'], array_column( $form_fields, 'custom_id' ), true );
            if ( false === $settings_key ) {
                continue;
            }
            $module_id = (int) ($form_fields[$settings_key]['module_id'] ?? 0);
            $files = FormUploads::claim( $field['value'], $module_id );
            if ( empty( $files ) ) {
                continue;
            }
            if ( null === $entry_id ) {
                $entry_id = $this->elementor_submission_id( $record );
            }
            FormUploads::process( $files, $module_id, [
                'form_title' => $record->get_form_settings( 'form_name' ),
                'form_id'    => get_the_ID(),
                'entry_id'   => $entry_id,
                'fields'     => $values,
                'tag_prefix' => 'field_',
            ] );
        }
    }

    /** The submission Elementor saved for this form, when its "Collect submissions" action is on. */
    private function elementor_submission_id( $record ) {
        if ( !in_array( 'save-to-database', (array) $record->get_form_settings( 'submit_actions' ), true ) ) {
            return '';
        }
        global $wpdb;
        // Runs after the form's actions, so the submission is already saved
        return (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(ID) FROM {$wpdb->prefix}e_submissions WHERE element_id = %s AND post_id = %d", (string) $record->get_form_settings( 'id' ), (int) get_the_ID() ) );
    }

    /**
     * MetForm submitted: the same for its Google Drive field. Runs after MetForm has saved the entry.
     */
    public function metform_may_create_entry_folder(
        $form_id,
        $form_data,
        $form_settings,
        $attributes
    ) {
        $input_widgets = \Metform\Widgets\Manifest::instance()->get_input_widgets();
        $elementor = json_decode( (string) get_post_meta( $form_id, '_elementor_data', true ) );
        $widgets = \MetForm\Core\Entries\Map_El::data( $elementor, $input_widgets )->get_el();
        if ( empty( $widgets ) ) {
            return;
        }
        // Values for the %field_…% name tags, keyed by the field name
        $values = [];
        foreach ( $widgets as $key => $widget ) {
            if ( 'mf-igd-uploader' !== ($widget->widgetType ?? '') ) {
                $values[$key] = $form_data[$key] ?? '';
            }
        }
        $entry_id = null;
        foreach ( $widgets as $key => $widget ) {
            if ( 'mf-igd-uploader' !== ($widget->widgetType ?? '') || empty( $form_data[$key] ) ) {
                continue;
            }
            $module_id = (int) ($widget->module_id ?? 0);
            $files = FormUploads::claim( $form_data[$key], $module_id );
            if ( empty( $files ) ) {
                continue;
            }
            if ( null === $entry_id ) {
                $entry_id = $this->metform_entry_id( $form_id, $form_settings );
            }
            FormUploads::process( $files, $module_id, [
                'form_title' => $form_settings['form_title'] ?? '',
                'form_id'    => $form_id,
                'entry_id'   => $entry_id,
                'fields'     => $values,
                'tag_prefix' => 'field_',
            ] );
        }
    }

    /** The entry MetForm just saved for this form, when it stores entries. */
    private function metform_entry_id( $form_id, $form_settings ) {
        if ( empty( $form_settings['store_entries'] ) ) {
            return '';
        }
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(p.ID) FROM {$wpdb->posts} p\n                INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'metform_entries__form_id'\n                WHERE p.post_type = 'metform-entry' AND m.meta_value = %d", (int) $form_id ) );
    }

    public function editor_scripts() {
        wp_enqueue_style(
            'igd-elementor-editor',
            IGD_ASSETS . '/css/elementor-editor.css',
            [],
            IGD_VERSION
        );
        wp_style_add_data( 'igd-elementor-editor', 'rtl', 'replace' );
    }

    /**
     * Register the plugin's front-end assets for Elementor. They are enqueued only on pages that use them:
     * the widgets list them as dependencies and the shortcode enqueues them when it renders.
     */
    public function frontend_scripts() {
        if ( !wp_script_is( 'igd-frontend', 'registered' ) ) {
            Enqueue::instance()->frontend_scripts();
        }
    }

    public function preview_scripts() {
        // Check if select2 is already registered
        wp_enqueue_style(
            'igd-select2',
            IGD_ASSETS . '/vendor/select2/css/select2.min.css',
            [],
            '4.0.13'
        );
        wp_enqueue_script(
            'igd-select2',
            IGD_ASSETS . '/vendor/select2/js/select2.full.min.js',
            ['jquery'],
            '4.0.13',
            true
        );
        if ( !wp_script_is( 'igd-admin', 'registered' ) ) {
            Enqueue::instance()->admin_scripts();
        }
        wp_enqueue_script(
            'igd-elementor',
            IGD_ASSETS . '/js/elementor.js',
            [
                'jquery',
                'react',
                'react-dom',
                'wp-components'
            ],
            IGD_VERSION,
            true
        );
    }

    public function register_widgets( $widgets_manager ) {
        $widgets_manager->register( new Shortcodes() );
    }

    public function add_categories( $elements_manager ) {
        $elements_manager->add_category( 'integrate_google_drive', [
            'title' => __( 'Integrate Google Drive', 'integrate-google-drive' ),
            'icon'  => 'fa fa-plug',
        ] );
    }

    public static function builder_empty_placeholder( $type, $module_id = null ) {
        $key = str_replace( 'igd_', '', $type );
        $titles = [
            'igd_shortcodes' => __( 'Google Drive Module', 'integrate-google-drive' ),
        ];
        $title = $titles[$type] ?? __( 'Google Drive Module', 'integrate-google-drive' );
        $shortcodes = Shortcode::get_shortcodes( false );
        $description = ( 'shortcodes' == $key ? __( 'Choose a saved module to insert.', 'integrate-google-drive' ) : sprintf( __( 'Choose a saved %s module to insert.', 'integrate-google-drive' ), $title ) );
        $description2 = ( 'shortcodes' == $key ? __( 'Build a new Google Drive module from scratch.', 'integrate-google-drive' ) : sprintf( __( 'Build a new %s module from scratch.', 'integrate-google-drive' ), $title ) );
        ?>

        <div class="igd-module-placeholder">

            <div class="module-icon icon-<?php 
        echo esc_attr( $key );
        ?>">
                <img src="<?php 
        echo esc_url( IGD_ASSETS . '/images/shortcode-builder/types/' . $key . '.svg' );
        ?>">
            </div>

            <h2 class="title"><?php 
        echo esc_html( $title );
        ?></h2>

            <h3 class="subtitle"><?php 
        esc_html_e( 'Insert Existing Module', 'integrate-google-drive' );
        ?></h3>

            <p class="description"><?php 
        echo esc_html( $description );
        ?></p>

            <select class="form-control module_id" name="module_id">

                <option><?php 
        esc_html_e( 'Select Module', 'integrate-google-drive' );
        ?></option>

                <?php 
        foreach ( $shortcodes as $shortcode ) {
            ?>
                    <option
                            value="<?php 
            echo esc_attr( $shortcode['id'] );
            ?>" <?php 
            selected( $module_id, $shortcode['id'] );
            ?>
                            data-image="<?php 
            echo esc_url( IGD_ASSETS . '/images/shortcode-builder/types/' . $shortcode['type'] . '.svg' );
            ?>"
                    >
                        <?php 
            echo esc_html( $shortcode['title'] );
            ?>
                    </option>
                <?php 
        }
        ?>
            </select>

            <?php 
        if ( $module_id ) {
            ?>
                <button type="button" class="igd-btn btn-primary btn-configure"
                        onclick="setTimeout(() => { window.parent.jQuery(`[data-event='igd:editor:edit_module']`).trigger('click') }, 100)">
                    <i class="dashicons dashicons-admin-generic"></i>
                    <span><?php 
            esc_html_e( 'Configure Module', 'integrate-google-drive' );
            ?></span>
                </button>
            <?php 
        } else {
            ?>
                <div class="divider"><?php 
            esc_html_e( 'OR', 'integrate-google-drive' );
            ?></div>
                <h3 class="subtitle"><?php 
            esc_html_e( 'Create New Module', 'integrate-google-drive' );
            ?></h3>

                <p class="description"><?php 
            echo esc_html( $description2 );
            ?></p>

                <button type="button" class="igd-btn btn-primary"
                        onclick="setTimeout(() => { window.parent.elementor.channels.editor.trigger('igd:editor:add_module') }, 100)">
                    <i class="dashicons dashicons-plus"></i>
                    <span><?php 
            esc_html_e( 'Add New Module', 'integrate-google-drive' );
            ?></span>
                </button>
            <?php 
        }
        ?>

        </div>
        <?php 
    }

    /**
     * @return Elementor|null
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

}
