<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Class Install
 *
 * Handles plugin installation, activation, deactivation, and database setup.
 * Manages table creation, default settings, and scheduled cron events.
 *
 * @package IGD
 */
class Install {

	/**
	 * Plugin activation logic.
	 *
	 * Performs initial setup, creates tables, adds default settings,
	 * and handles updates if needed.
	 *
	 * @since 1.0.0
	 */
	public static function activate() {
		self::load_dependencies();

		$updater = Update::instance();

		if ( $updater->needs_update() ) {
			self::safe_update( $updater );
		} else {
			self::create_default_data();
			self::add_default_settings();
			self::create_tables();
			update_option( 'igd_db_version', self::DB_VERSION, true );
			self::create_thumbnails_folder();
			self::flush_rewrite_rules();
		}

		//add redirect to welcome page on first activation
		update_option( 'igd_do_activation_redirect', true );

	}

	/**
	 * Flush rewrite rules and register tags.
	 *
	 * Registers custom rewrite tags and rules for modules and tables,
	 * then flushes the rewrite rules to activate them.
	 */
	public static function flush_rewrite_rules() {
		self::register_rewrite_tags();
		self::add_rewrite_rules();
		flush_rewrite_rules();
	}

	/**
	 * Register custom rewrite tags.
	 */
	private static function register_rewrite_tags() {
		add_rewrite_tag( '%igd-modules%', '([0-9]+)' );
		add_rewrite_tag( '%igd-tables%', '([0-9]+)' );
	}

	/**
	 * Add custom rewrite rules for modules and tables.
	 */
	private static function add_rewrite_rules() {
		add_rewrite_rule(
			'^igd-modules/([0-9]+)/?$',
			'index.php?igd-modules=$matches[1]',
			'top'
		);

		add_rewrite_rule(
			'^igd-tables/([0-9]+)/?$',
			'index.php?igd-tables=$matches[1]',
			'top'
		);
	}

	/**
	 * Create thumbnails cache folder if it doesn't exist.
	 *
	 * Creates the directory structure needed for storing cached thumbnails.
	 */
	private static function create_thumbnails_folder() {
		if ( file_exists( Helpers::get_cache_dir() ) ) {
			return; // Directory already exists
		}

		if ( ! wp_mkdir_p( Helpers::get_cache_dir() ) ) {
			error_log( 'IGD: Failed to create cache directory at ' . Helpers::get_cache_dir() );
		}
	}

	/**
	 * Load required dependencies for the plugin activation and update process.
	 */
	private static function load_dependencies() {
		// IGD\Update is autoloaded from classes/Update.php
		class_exists( 'IGD\Update' );
	}

	/**
	 * Safely perform updates, with error handling and logging.
	 *
	 * @param Update $updater Instance of the Update class
	 */
	private static function safe_update( $updater ) {
		try {
			$updater->perform_updates();
		} catch ( \Exception $e ) {
			error_log( '[IGD Update Error] ' . $e->getMessage() );
		}
	}

	/**
	 * Add default settings during plugin activation.
	 *
	 * Configures default integrations and settings for fresh installations.
	 */
	public static function add_default_settings() {
		// Only add settings if this is a fresh install
		if ( get_option( 'igd_version' ) ) {
			return;
		}

		Settings::update( [
			'integrations'   => self::get_default_integrations(),

			// New sites keep a year of activity; existing sites keep whatever they chose
			'statsRetention' => 365,
		] );
	}

	/**
	 * Get list of default integrations based on plugin license.
	 *
	 * @return array List of integrations to enable by default.
	 */
	private static function get_default_integrations() {
		$integrations = [
			'classic-editor',
			'gutenberg-editor',
			'elementor',
		];


		return $integrations;
	}

	/**
	 * Deactivate the plugin and clean up scheduled events.
	 */
	public static function deactivate() {
		self::remove_scheduled_events();
	}

	/**
	 * Remove scheduled cron events during deactivation.
	 *
	 * Clears all registered cron events to prevent them from running
	 * after the plugin is deactivated.
	 */
	private static function remove_scheduled_events() {
		$hooks = [
			'igd_sync_interval',
			'igd_restore_sharing_interval',
			'igd_daily_report',
			'igd_weekly_report',
			'igd_monthly_report',
			'igd_statistics_daily_report',
			'igd_statistics_weekly_report',
			'igd_statistics_monthly_report',
			'igd_insights_cleanup',
			'igd_uf_daily_check',
			'igd_uf_notify',
			'igd_lost_authorization_notice',
			'igd_backup_cron',
			'igd_backup_run',
			'igd_backup_scheduled',
		];

		foreach ( $hooks as $hook ) {
			// Every occurrence, whatever its arguments
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				wp_unschedule_hook( $hook );
			} else {
				self::unschedule_event( $hook );
			}
		}
	}

	/**
	 * Unschedule a single cron event.
	 *
	 * @param string $hook The cron hook name.
	 */
	private static function unschedule_event( $hook ) {
		$timestamp = wp_next_scheduled( $hook );

		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, $hook );
		}
	}

	/** Bump when a table definition below changes; maybe_upgrade_db() then applies it once. */
	const DB_VERSION = 3;

	/**
	 * Bring the tables up to the current definition after an update (once per DB_VERSION).
	 */
	public static function maybe_upgrade_db() {
		if ( (int) get_option( 'igd_db_version', 0 ) >= self::DB_VERSION ) {
			return;
		}

		// One request at a time
		if ( get_transient( 'igd_db_upgrading' ) ) {
			return;
		}
		set_transient( 'igd_db_upgrading', 1, 5 * MINUTE_IN_SECONDS );

		self::create_tables();

		update_option( 'igd_db_version', self::DB_VERSION, true );
		delete_transient( 'igd_db_upgrading' );
	}

	/**
	 * Create the tables, or bring existing ones up to these definitions.
	 *
	 * dbDelta() compares each definition with the live table and adds missing columns and indexes
	 * (it needs plain CREATE TABLE, one column per line, and two spaces after PRIMARY KEY).
	 */
	public static function create_tables() {
		global $wpdb;

		$wpdb->hide_errors();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		$tables = [

			// Cached Drive files: listings filter on account + parent folder
			"CREATE TABLE {$wpdb->prefix}integrate_google_drive_files (
id varchar(60) NOT NULL,
name text NULL,
size bigint(20) NULL,
parent_id varchar(191) NULL,
account_id varchar(100) NOT NULL,
type varchar(255) NOT NULL,
extension varchar(10) NOT NULL,
data longtext NULL,
is_computers tinyint(1) DEFAULT 0,
is_shared_with_me tinyint(1) DEFAULT 0,
is_starred tinyint(1) DEFAULT 0,
is_shared_drive tinyint(1) DEFAULT 0,
created text NULL,
updated text NULL,
PRIMARY KEY  (id),
KEY igd_account_parent (account_id,parent_id)
) $charset_collate;",

			// Modules
			"CREATE TABLE {$wpdb->prefix}integrate_google_drive_shortcodes (
id bigint(20) NOT NULL AUTO_INCREMENT,
title varchar(255) NULL,
status varchar(6) NULL DEFAULT 'on',
type varchar(255) NULL,
user_id bigint(20) NULL,
config longtext NULL,
locations longtext NULL,
created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
updated_at timestamp NULL,
PRIMARY KEY  (id)
) $charset_collate;",

			// Activity (Insights)
			"CREATE TABLE {$wpdb->prefix}integrate_google_drive_logs (
id int(11) NOT NULL AUTO_INCREMENT,
shortcode_id int(10) unsigned DEFAULT NULL,
type varchar(255) NULL,
user_id int(11) NULL,
file_id text NOT NULL,
file_type text NULL,
file_name text NULL,
page text NULL,
account_id text NOT NULL,
visitor varchar(40) NULL DEFAULT NULL,
meta varchar(191) NULL DEFAULT NULL,
created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
PRIMARY KEY  (id),
KEY igd_created (created_at),
KEY igd_type_created (type(32),created_at),
KEY igd_file (file_id(64)),
KEY igd_user (user_id)
) $charset_collate;",

			// Client Reviews: picks sent by clients
			"CREATE TABLE {$wpdb->prefix}integrate_google_drive_selections (
id int(10) unsigned NOT NULL AUTO_INCREMENT,
shortcode_id int(10) unsigned DEFAULT NULL,
user_id int(10) unsigned DEFAULT NULL,
email varchar(255) NOT NULL,
status tinyint(1) NOT NULL DEFAULT 0,
files text DEFAULT NULL,
message mediumtext DEFAULT NULL,
page text NULL,
note text NULL,
history mediumtext NULL,
created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY  (id),
KEY igd_shortcode (shortcode_id),
KEY igd_user (user_id),
KEY igd_email (email(64))
) $charset_collate;",

		];

		foreach ( $tables as $table ) {
			dbDelta( $table );
		}
	}

	/**
	 * Create default data for the plugin (version, installation time, etc.).
	 */
	private static function create_default_data() {
		self::initialize_version_options();
		self::initialize_installation_options();
	}

	/**
	 * Initialize plugin version options.
	 *
	 * Sets up version and database version on first installation.
	 */
	private static function initialize_version_options() {
		update_option( 'igd_version', IGD_VERSION );
	}

	/**
	 * Initialize installation-related options.
	 *
	 * Sets up installation time and setup wizard flag.
	 */
	private static function initialize_installation_options() {
		if ( ! get_option( 'igd_install_time' ) ) {
			update_option( 'igd_install_time', current_time( 'mysql' ) );
		}

		if ( get_option( 'igd_show_setup', false ) === false ) {
			update_option( 'igd_show_setup', 1 );
		}

		// Set transient for rating notice
		set_transient( 'igd_rating_notice_interval', 'off', 10 * DAY_IN_SECONDS );
	}

}
