<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Saved modules (the integrate_google_drive_shortcodes table): loading, listing, saving, copying and deleting them.
 */
class ModuleStore {

    /***---- Module Builder Methods ----***/
    public static function get_shortcode( $id ) {
        global $wpdb;

        $table = $wpdb->prefix . 'integrate_google_drive_shortcodes';

        $shortcode = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d", $id ), ARRAY_A );

        if ( ! empty( $shortcode ) ) {
            $config = maybe_unserialize( $shortcode['config'] );

            $shortcode['config']    = $config;
            $shortcode['locations'] = self::locations( $shortcode['locations'] ?? '' );
        }

        return $shortcode;

    }

    /**
     * Adds created_iso / updated_iso: the module times with their offset, so browsers in any
     * time zone show "x minutes ago" correctly (the columns hold the site's local time).
     */
    public static function add_iso_times( $row ) {
        foreach ( [ 'created_at' => 'created_iso', 'updated_at' => 'updated_iso' ] as $column => $key ) {
            $row[ $key ] = '';
            if ( ! empty( $row[ $column ] ) ) {
                try {
                    $row[ $key ] = ( new \DateTime( $row[ $column ], wp_timezone() ) )->format( DATE_ATOM );
                } catch ( \Exception $e ) {
                }
            }
        }

        return $row;
    }

    public static function get_shortcodes( $apply_configuration = true ) {
        global $wpdb;

        $table = $wpdb->prefix . 'integrate_google_drive_shortcodes';

        $shortcodes = $wpdb->get_results( "SELECT * FROM $table ORDER BY id DESC", ARRAY_A );

        if ( ! empty( $shortcodes ) ) {
            foreach ( $shortcodes as &$shortcode ) {
                $config = maybe_unserialize( $shortcode['config'] );

                $should_apply_configuration = 'uploader' === $config['type'] && ( ! empty( $config['uploadFolderSelection'] ) || ! empty( $config['privateFolders'] ) );

                if ( $apply_configuration && $should_apply_configuration ) {
                    $instance       = new self();
                    $instance->type = $config['type'] ?? $shortcode['type'];
                    $instance->data = $config;
                    $instance->apply_module_configuration();
                    $config = $instance->data;
                }

                // The module id is what uploads and other requests authorize against
                if ( is_array( $config ) ) {
                    $config['id'] = (int) $shortcode['id'];
                }

                $shortcode['config']    = $config;
                $shortcode['locations'] = self::locations( $shortcode['locations'] ?? '' );

                $shortcode = self::add_iso_times( $shortcode );
            }
        }

        return $shortcodes;

    }

    public static function get_shortcodes_count() {
        global $wpdb;

        $table = $wpdb->prefix . 'integrate_google_drive_shortcodes';

        return $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
    }

    public static function update_shortcode( $posted, $force_insert = false ) {

        global $wpdb;

        $table = $wpdb->prefix . 'integrate_google_drive_shortcodes';
        $id    = ! empty( $posted['id'] ) ? intval( $posted['id'] ) : 0;

        // Sanitize & prepare fields
        $status = ! empty( $posted['status'] ) ? sanitize_key( $posted['status'] ) : 'on';
        $type   = ! empty( $posted['type'] ) ? sanitize_key( $posted['type'] ) : 'embed';
        $title  = ! empty( $posted['title'] ) ? sanitize_text_field( $posted['title'] ) : ''; // fallback added after insert

        $config = ! empty( $posted['config'] ) ? maybe_serialize( $posted['config'] ) : maybe_serialize( $posted );

        $data = [
                'title'   => $title, // will update later if empty
                'status'  => $status,
                'type'    => $type,
                'user_id' => get_current_user_id(),
                'config'  => $config,
        ];

        $data_format = [ '%s', '%s', '%s', '%d', '%s' ];

        if ( ! empty( $posted['created_at'] ) ) {
            $data['created_at'] = sanitize_text_field( $posted['created_at'] );
            $data_format[]      = '%s';
        } elseif ( $force_insert || ! $id ) {
            // Same clock as updated_at (the site's time zone), not the database server's
            $data['created_at'] = current_time( 'mysql' );
            $data_format[]      = '%s';
        }

        if ( ! empty( $posted['updated_at'] ) ) {
            $data['updated_at'] = sanitize_text_field( $posted['updated_at'] );
            $data_format[]      = '%s';
        }

        // Insert or update
        if ( $force_insert || ! $id ) {
            $wpdb->insert( $table, $data, $data_format );
            $insert_id = (int) $wpdb->insert_id;

            // Store the new module's ID in its settings too (they are what the page and visitors' requests use)
            $saved_config = maybe_unserialize( $config );
            if ( $insert_id && is_array( $saved_config ) && (int) ( $saved_config['id'] ?? 0 ) !== $insert_id ) {
                $saved_config['id'] = $insert_id;
                $wpdb->update( $table, [ 'config' => maybe_serialize( $saved_config ) ], [ 'id' => $insert_id ], [ '%s' ], [ '%d' ] );
            }

            do_action( 'igd_modules_changed', $insert_id );

            return $insert_id;
        }

        // Update
        if ( empty( $data['updated_at'] ) ) {
            $data['updated_at'] = current_time( 'mysql' );
            $data_format[]      = '%s';
        }

        $wpdb->update( $table, $data, [ 'id' => $id ], $data_format, [ '%d' ] );
        do_action( 'igd_modules_changed', (int) $id );

        return $id;
    }

    /***---- Module defaults ("Set these options as Default" in the builder) ----***/

    const DEFAULTS_OPTION = 'igd_module_defaults';

    /** Builder steps that can hold defaults. */
    const DEFAULT_STEPS = [ 'sources', 'filters', 'advanced', 'notifications', 'permissions' ];

    /**
     * Settings that never become a default: what a module shows (its files, folders and sheet),
     * what identifies it, passwords and where its emails go.
     */
    const DEFAULTS_EXCLUDED = [
            'id',
            'type',
            'title',
            'status',
            'user_id',
            'config',
            'created_at',
            'updated_at',
            'locations',
            'location',
            'isModuleBuilder',
            'folders',
            'uploadFolders',
            'parentFolder',
            'templateFolder',
            'initParentFolder',
            'acfFieldKey',
            'password',
            'enablePasswordProtection',
            'notificationEmail',
            'tableTab',
            'tableTabs',
            'tableTabId',
            'tableSheetId',
            'tableRange',
            'tableColumns',
            'tableNewColumns',
            'tableTabColumns',
            'tableTabCounts',
            'tableTitle',
    ];

    /**
     * Saved defaults: [ module type => [ step => [ setting => value ] ] ].
     */
    public static function get_defaults() {
        $defaults = get_option( self::DEFAULTS_OPTION, [] );

        return self::sanitize_defaults( $defaults );
    }

    /**
     * Keeps only known module types and steps, and drops settings that must not be defaults.
     */
    public static function sanitize_defaults( $defaults ) {
        $clean = [];

        if ( ! is_array( $defaults ) ) {
            return $clean;
        }

        $types = array_keys( (array) Helpers::get_module_types() );

        foreach ( $defaults as $type => $steps ) {
            $type = sanitize_key( $type );

            if ( ! in_array( $type, $types, true ) || ! is_array( $steps ) ) {
                continue;
            }

            foreach ( $steps as $step => $values ) {
                $step = sanitize_key( $step );

                if ( ! in_array( $step, self::DEFAULT_STEPS, true ) || ! is_array( $values ) ) {
                    continue;
                }

                $values = self::sanitize_default_values( $values );

                if ( ! empty( $values ) ) {
                    $clean[ $type ][ $step ] = $values;
                }
            }
        }

        return $clean;
    }

    private static function sanitize_default_values( array $values ) {
        $clean = [];

        foreach ( $values as $key => $value ) {
            // Setting names are camelCase letters and digits
            if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z][A-Za-z0-9_]*$/', $key ) || in_array( $key, self::DEFAULTS_EXCLUDED, true ) ) {
                continue;
            }

            if ( is_array( $value ) ) {
                $value = Helpers::sanitize_array( $value );
            } elseif ( is_string( $value ) ) {
                $value = wp_kses_post( $value );
            } elseif ( ! is_bool( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
                continue;
            }

            $clean[ $key ] = $value;
        }

        return $clean;
    }

    /**
     * Replaces the saved defaults of the given steps of one module type.
     * An empty step clears its defaults.
     *
     * @param string $type  Module type.
     * @param array  $steps [ step => [ setting => value ] ]
     *
     * @return array All saved defaults.
     */
    public static function save_defaults( $type, $steps ) {
        $type     = sanitize_key( $type );
        $defaults = self::get_defaults();

        if ( ! $type || ! is_array( $steps ) || ! array_key_exists( $type, (array) Helpers::get_module_types() ) ) {
            return $defaults;
        }

        foreach ( $steps as $step => $values ) {
            $step = sanitize_key( $step );

            if ( ! in_array( $step, self::DEFAULT_STEPS, true ) ) {
                continue;
            }

            $values = is_array( $values ) ? self::sanitize_default_values( $values ) : [];

            if ( empty( $values ) ) {
                unset( $defaults[ $type ][ $step ] );
            } else {
                $defaults[ $type ][ $step ] = $values;
            }
        }

        if ( empty( $defaults[ $type ] ) ) {
            unset( $defaults[ $type ] );
        }

        self::store_defaults( $defaults );

        return $defaults;
    }

    /**
     * Clears saved defaults: one step of a module type, a whole module type, or everything.
     *
     * @return array All saved defaults.
     */
    public static function reset_defaults( $type = '', $step = '' ) {
        $type = sanitize_key( $type );
        $step = sanitize_key( $step );

        $defaults = $type ? self::get_defaults() : [];

        if ( $type && $step ) {
            unset( $defaults[ $type ][ $step ] );

            if ( empty( $defaults[ $type ] ) ) {
                unset( $defaults[ $type ] );
            }
        } elseif ( $type ) {
            unset( $defaults[ $type ] );
        }

        self::store_defaults( $defaults );

        return $defaults;
    }

    /** Replaces all saved defaults (used by import). */
    public static function store_defaults( $defaults ) {
        $defaults = self::sanitize_defaults( $defaults );

        if ( empty( $defaults ) ) {
            delete_option( self::DEFAULTS_OPTION );
        } else {
            update_option( self::DEFAULTS_OPTION, $defaults, false );
        }

        return $defaults;
    }

    /**
     * Where a module is used, always as a list.
     *
     * The column normally holds a PHP-serialized array, but rows written by older versions can hold JSON
     * ("[]") or something unreadable. Anything that is not a list becomes an empty one, so the Module
     * Builder never receives a string where it expects an array.
     */
    public static function locations( $raw ) {
        if ( is_string( $raw ) ) {
            $raw = trim( $raw );
            if ( '' === $raw ) {
                return [];
            }
            $value = maybe_unserialize( $raw );
            if ( is_string( $value ) ) {
                $value = json_decode( $value, true );
            }
        } else {
            $value = $raw;
        }

        return is_array( $value ) ? array_values( $value ) : [];
    }

    public static function duplicate_shortcode( $id ) {

        if ( empty( $id ) ) {
            return false;
        }

        $shortcode = self::get_shortcode( $id );

        if ( $shortcode ) {
            $shortcode               = (array) $shortcode;
            $shortcode['title']      = 'Copy of ' . $shortcode['title'];
            $shortcode['created_at'] = current_time( 'mysql' );
            $shortcode['updated_at'] = current_time( 'mysql' );
            $shortcode['locations']  = serialize( [] );

            $insert_id = self::update_shortcode( $shortcode, true );

            // The copy's settings carry its own ID (set on insert), not the original's
            if ( $insert_id && is_array( $shortcode['config'] ) ) {
                $shortcode['config']['id'] = (int) $insert_id;
            }

            $data = array_merge( $shortcode, [
                    'id'        => $insert_id,
                    'config'    => $shortcode['config'],
                    'locations' => [],
            ] );

            return self::add_iso_times( $data );
        }

        return false;
    }

    public static function delete_shortcode( $id = false ) {
        global $wpdb;
        $table = $wpdb->prefix . 'integrate_google_drive_shortcodes';

        if ( $id ) {
            $wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );
            do_action( 'igd_modules_changed', (int) $id );
        } else {
            $wpdb->query( "TRUNCATE TABLE $table" );
        }

    }
}
