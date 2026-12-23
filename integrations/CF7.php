<?php

namespace IGD\Integrations;

use IGD\Shortcode;
use IGD\FormUploads;

defined( 'ABSPATH' ) || exit;

class CF7 {
    /**
     * @var null
     */
    protected static $instance = null;

    public function __construct() {

        add_action( 'wpcf7_admin_init', [ $this, 'add_tag_generator' ], 99 );
        add_action( 'wpcf7_init', [ $this, 'add_data_handler' ] );

        // Validate the field
        add_filter( 'wpcf7_validate_google_drive', [ $this, 'validate_field' ], 10, 2 );
        add_filter( 'wpcf7_validate_google_drive*', [ $this, 'validate_field' ], 10, 2 );

        // Create entry folder
        add_action( 'wpcf7_before_send_mail', [ $this, 'may_create_entry_folder' ] );

    }

    public function may_create_entry_folder( $contact_form ) {
        $submission = \WPCF7_Submission::get_instance();

        if ( ! $submission ) {
            return;
        }

        $posted_data = $submission->get_posted_data();

        foreach ( $posted_data as $key => $value ) {
            if ( 0 !== strpos( $key, 'google_drive-' ) || empty( $value ) ) {
                continue;
            }

            $tag       = $contact_form->scan_form_tags( [ 'name' => $key ] )[0] ?? null;
            $option    = $tag['options'][0] ?? '';
            $module_id = (int) str_replace( 'module_id:', '', $option );

            $files = FormUploads::claim( $value, $module_id );

            if ( empty( $files ) ) {
                continue;
            }

            FormUploads::process( $files, $module_id, [
                    'form_title'  => $contact_form->title(),
                    'form_id'     => $contact_form->id(),
                    'fields'      => $posted_data,
                    'tag_prefix'  => 'field_',
                    'folder_name' => 'Form Entry - %form_title%',
            ] );
        }
    }

    public function validate_field( $result, $tag ) {

        // Get the submitted form data
        $submission = \WPCF7_Submission::get_instance();

        // Check if the submission exists
        if ( $submission ) {
            // Get the value of your custom field
            $value = $submission->get_posted_data( $tag->name );

            // Perform validation (for example, checking if it's required and empty)
            $is_required = ( '*' == substr( $tag->type, - 1 ) );
            if ( $is_required && empty( $value ) ) {
                // Set an error for the field if it doesn't meet the requirements
                $result->invalidate( $tag, __( 'This field is required.', 'integrate-google-drive' ) );
            }

            // Minimum number of files
            $option    = $tag->options[0] ?? '';
            $module_id = (int) str_replace( 'module_id:', '', $option );
            $error     = FormUploads::min_files_error( $module_id, count( FormUploads::ids_from_value( $value ) ) );

            if ( $error ) {
                $result->invalidate( $tag, $error );
            }
        }

        // Return the result object after validation
        return $result;
    }

    /**
     * Add shortcode handler to CF7.
     */
    public function add_data_handler() {
        if ( function_exists( 'wpcf7_add_form_tag' ) ) {
            wpcf7_add_form_tag( [ 'google_drive', 'google_drive*' ], [ $this, 'data_handler' ], true );
        }
    }

    public function data_handler( $tag ) {
        $tag = new \WPCF7_FormTag( $tag );

        if ( empty( $tag->name ) ) {
            return '';
        }

        // Validate our fields
        $validation_error = wpcf7_get_validation_error( $tag->name );

        $class = wpcf7_form_controls_class( $tag->type, 'upload-file-list igd-hidden' );

        if ( $validation_error ) {
            $class .= ' wpcf7-not-valid';
        }

        // Data

        $default_data = [
                'type'           => 'uploader',
                'isFormUploader' => 'cf7',
                'isRequired'     => $tag->is_required(),
        ];

        $module_id = $tag->get_option( 'module_id', '', true );

        $module_data = Shortcode::instance()->get_shortcode_data( $module_id );

        $data = wp_parse_args( $module_data, $default_data );

        $atts = [
                'name'          => $tag->name,
                'class'         => $class,
                'tabindex'      => $tag->get_option( 'tabindex', 'signed_int', true ),
                'aria-invalid'  => $validation_error ? 'true' : 'false',
                'aria-required' => $tag->is_required() ? 'true' : 'false',
        ];

        $atts = wpcf7_format_atts( $atts );

        $return = '<div class="wpcf7-form-control-wrap" data-name="' . esc_attr( $tag->name ) . '">';
        $return .= Shortcode::instance()->render_shortcode( [], $data );
        $return .= "<input " . $atts . " />";
        $return .= $validation_error;
        $return .= '</div>';

        return $return;
    }

    public function add_tag_generator() {
        if ( class_exists( 'WPCF7_TagGenerator' ) ) {
            $tag_generator = \WPCF7_TagGenerator::get_instance();

            $tag_generator->add(
                    'google_drive',
                    __( 'Google Drive Upload', 'integrate-google-drive' ),
                    [
                            $this,
                            version_compare( WPCF7_VERSION, '6.0', '>=' ) ? 'tag_generator_body_v6' : 'tag_generator_body',
                    ],
                    [
                            'version' => '2',
                    ]
            );
        }
    }

    public function tag_generator_body_v6( $contact_form, $options = '' ) {
        $tgg = new \WPCF7_TagGeneratorGenerator( $options['content'] );

        $description = esc_html__( 'Generate a form-tag for this upload field.', 'integrate-google-drive' );

        ?>
        <header class="description-box">
            <h3><?php echo esc_html__( 'Google Drive Upload', 'integrate-google-drive' ); ?></h3>

            <p>
                <?php

                $description = wp_kses(
                        $description,
                        array(
                                'a'      => array( 'href' => true ),
                                'strong' => array(),
                        ),
                        array( 'http', 'https' )
                );

                echo esc_html( $description );

                ?>
            </p>
        </header>

        <div class="control-box">
            <?php

            $tgg->print( 'field_type', array(
                    'with_required'  => true,
                    'select_options' => array(
                            'google_drive' => esc_html__( 'Google Drive Upload', 'integrate-google-drive' ),
                    ),
            ) );

            $tgg->print( 'field_name' );


            ?>

            <fieldset>
                <legend><?php echo esc_html__( 'Select Module', 'integrate-google-drive' ); ?></legend>

                <?php echo $this->get_select_field( $options['content'] . '-data' ); ?>

                <p class="description"><?php esc_html_e( 'Select an existing module or create a new one.', 'integrate-google-drive' ); ?></p>

                <button id="igd-form-uploader-config-cf7" type="button"
                        class="igd-form-uploader-trigger igd-form-uploader-trigger-cf7 igd-btn btn-primary">
                    <i class="dashicons dashicons-admin-generic"></i>
                    <span><?php esc_html_e( 'Configure', 'integrate-google-drive' ); ?></span>
                </button>

            </fieldset>

            <?php
            ?>
        </div>

        <footer class="insert-box">
            <?php
            $tgg->print( 'insert_box_content' );

            $tgg->print( 'mail_tag_tip' );
            ?>
        </footer>


        <?php

    }

    public function tag_generator_body( $contact_form, $args = '' ) {
        $args = wp_parse_args( $args, [] );
        $type = 'google_drive';

        $description = esc_html__( 'Generate a form-tag for this upload field.', 'integrate-google-drive' );
        ?>
        <div class="control-box">
            <fieldset>
                <legend><?php echo esc_html( $description ); ?></legend>
                <table class="form-table">
                    <tbody>
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Field type', 'integrate-google-drive' ); ?></th>
                        <td>
                            <fieldset>
                                <legend
                                        class="screen-reader-text"><?php echo esc_html__( 'Field type', 'integrate-google-drive' ); ?></legend>
                                <label>
                                    <input type="checkbox"
                                           name="required"/> <?php echo esc_html__( 'Required field', 'integrate-google-drive' ); ?>
                                </label>
                            </fieldset>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="<?php echo esc_attr( $args['content'] . '-name' ); ?>">
                                <?php echo esc_html__( 'Name', 'integrate-google-drive' ); ?>
                            </label>
                        </th>
                        <td>
                            <input type="text" name="name" class="tg-name oneline"
                                   id="<?php echo esc_attr( $args['content'] . '-name' ); ?>"/>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="<?php echo esc_attr( $args['content'] . '-data' ); ?>">
                                <?php echo esc_html__( 'Module ID', 'integrate-google-drive' ); ?>
                            </label>
                        </th>
                        <td>

                            <?php echo $this->get_select_field( $args['content'] . '-data' ); ?>

                            <button id="igd-form-uploader-config-cf7" type="button"
                                    class="igd-form-uploader-trigger igd-form-uploader-trigger-cf7 igd-btn btn-primary">
                                <i class="dashicons dashicons-admin-generic"></i>
                                <span><?php esc_html_e( 'Configure', 'integrate-google-drive' ); ?></span>
                            </button>
                        </td>
                    </tr>

                    </tbody>
                </table>
            </fieldset>
        </div>

        <div class="insert-box">
            <input type="text" name="<?php echo esc_attr( $type ); ?>" class="tag code" readonly="readonly"
                   onfocus="this.select()"/>

            <div class="submitbox">
                <input type="button" class="button button-primary insert-tag"
                       value="<?php echo esc_attr__( 'Insert Tag', 'integrate-google-drive' ); ?>"/>
            </div>

            <br class="clear"/>

            <p class="description mail-tag">
                <label for="<?php echo esc_attr( $args['content'] . '-mailtag' ); ?>">
                    <?php printf( 'To list the uploads in your email, insert the mail-tag (%s) in the Mail tab.', '<strong><span class="mail-tag"></span></strong>' ); ?>
                    <input type="text" class="mail-tag code igd-hidden" readonly="readonly"
                           id="<?php echo esc_attr( $args['content'] . '-mailtag' ); ?>"/>
                </label>
            </p>
        </div>
        <?php
    }

    public function get_select_field( $id ) {
        $options = FormUploads::module_options_html();

        return sprintf(
                '<select data-tag-part="option" data-tag-option="module_id:" name="module_id" class="option oneline" id="%s">%s</select>',
                esc_attr( $id ),
                $options
        );

    }

    /**
     * @return CF7|null
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

}

CF7::instance();