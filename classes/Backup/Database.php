<?php

namespace IGD\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Database export and import in small steps.
 *
 * Export: every base table with the site's prefix, one statement per line, in gzip-compressed SQL files of
 * about 16 MB of SQL each. Table names are written with a placeholder prefix so a backup can be imported
 * under any prefix. Rows are read by primary key where there is one (fast and stable on big tables) and
 * binary columns are written as hex, so nothing is mangled by character sets.
 *
 * Import: into new tables under a temporary prefix, never over the live ones. The swap happens later in
 * one RENAME TABLE statement (see Runner), so the site is never half-restored.
 */
class Database {

	const PLACEHOLDER = '{{IGDPFX}}';
	const FILE_LIMIT  = 16777216; // bytes of SQL per file before compressing

	/** @return \mysqli */
	public static function dbh() {
		global $wpdb;

		return $wpdb->dbh;
	}

	public static function query( $sql ) {
		$dbh = self::dbh();
		$res = mysqli_query( $dbh, $sql );
		if ( false === $res ) {
			throw new DbError( mysqli_error( $dbh ), mysqli_errno( $dbh ) );
		}

		return $res;
	}

	public static function rows( $sql ) {
		$res  = self::query( $sql );
		$rows = [];
		if ( $res instanceof \mysqli_result ) {
			while ( $r = mysqli_fetch_assoc( $res ) ) {
				$rows[] = $r;
			}
			mysqli_free_result( $res );
		}

		return $rows;
	}

	/** A LIKE pattern for names starting with $prefix, escaped for a quoted SQL string. */
	public static function like( $prefix ) {
		return mysqli_real_escape_string( self::dbh(), addcslashes( $prefix, '%_\\' ) ) . '%';
	}

	public static function prefix() {
		global $wpdb;

		return $wpdb->base_prefix;
	}

	/** The site's own tables (with its prefix), real tables only. */
	public static function tables( $prefix = null ) {
		global $wpdb;
		$prefix = null === $prefix ? self::prefix() : $prefix;
		$like   = self::like( $prefix );
		$rows   = self::rows( "SHOW FULL TABLES LIKE '$like'" );
		$names  = [];
		foreach ( $rows as $r ) {
			$r = array_values( $r );
			if ( 'BASE TABLE' === ( $r[1] ?? 'BASE TABLE' ) ) {
				$names[] = $r[0];
			}
		}

		return $names;
	}

	/** Size of the site's tables in bytes (an estimate, from table status). */
	public static function size() {
		global $wpdb;
		$total = 0;
		foreach ( self::rows( "SHOW TABLE STATUS LIKE '" . self::like( self::prefix() ) . "'" ) as $r ) {
			$total += (int) $r['Data_length'] + (int) $r['Index_length'];
		}

		return $total;
	}

	/* ------------------------------------------------------------------
	 * Export
	 * ------------------------------------------------------------------ */

	public static function export_start( $dir ) {
		$prefix = self::prefix();
		$tables = [];

		foreach ( self::tables() as $name ) {
			$cols = self::rows( 'SHOW COLUMNS FROM `' . $name . '`' );
			// Generated columns are computed by MySQL and can't be inserted into
			$cols = array_values( array_filter( $cols, function ( $c ) {
				return false === stripos( (string) $c['Extra'], 'GENERATED' );
			} ) );
			$pk   = array_values( array_filter( $cols, function ( $c ) {
				return 'PRI' === $c['Key'];
			} ) );
			$int_pk = 1 === count( $pk ) && preg_match( '/int/i', $pk[0]['Type'] ) ? $pk[0]['Field'] : '';

			$tables[] = [
				'name'   => $name,
				'out'    => self::PLACEHOLDER . substr( $name, strlen( $prefix ) ),
				'cols'   => array_column( $cols, 'Field' ),
				'binary' => array_values( array_column( array_filter( $cols, function ( $c ) {
					return preg_match( '/binary|blob|bit\(|^bit$|geometry|point|linestring|polygon/i', $c['Type'] );
				} ), 'Field' ) ),
				'pk'     => $int_pk,
			];
		}

		$packet = (int) ( self::rows( 'SELECT @@max_allowed_packet AS p' )[0]['p'] ?? 4194304 );

		return [
			'dir'       => $dir,
			'tables'    => $tables,
			't'         => 0,       // table index
			'stage'     => 'create',
			'last'      => null,    // last primary key written
			'offset'    => 0,       // rows written (tables without an integer key)
			'file'      => 0,       // current SQL file number
			'files'     => [],      // finished .sql.gz files
			'rows'      => 0,
			'batch'     => 1000,
			'stmt'      => max( 65536, min( 1048576, (int) ( $packet / 2 ) ) ),
		];
	}

	protected static function sql_path( $s ) {
		return sprintf( '%s/db-%04d.sql', $s['dir'], $s['file'] );
	}

	protected static function write( &$s, $sql ) {
		file_put_contents( self::sql_path( $s ), $sql, FILE_APPEND );
		clearstatcache( true, self::sql_path( $s ) );
		if ( filesize( self::sql_path( $s ) ) >= self::FILE_LIMIT ) {
			self::close_file( $s );
		}
	}

	protected static function close_file( &$s ) {
		$path = self::sql_path( $s );
		if ( file_exists( $path ) && filesize( $path ) > 0 ) {
			$gz = $path . '.gz';
			$in = fopen( $path, 'rb' );
			$out = gzopen( $gz, 'wb6' );
			while ( ! feof( $in ) ) {
				gzwrite( $out, fread( $in, 1048576 ) );
			}
			fclose( $in );
			gzclose( $out );
			@unlink( $path );
			$s['files'][] = basename( $gz );
		}
		$s['file'] ++;
	}

	/**
	 * @return array state; 'done' => true when every table is written
	 */
	public static function export_step( $s, $until ) {
		$dbh = self::dbh();

		while ( microtime( true ) < $until ) {
			if ( $s['t'] >= count( $s['tables'] ) ) {
				self::close_file( $s );
				$s['done'] = true;

				return $s;
			}

			$t = $s['tables'][ $s['t'] ];

			if ( 'create' === $s['stage'] ) {
				$create = self::rows( 'SHOW CREATE TABLE `' . $t['name'] . '`' );
				$create = $create[0]['Create Table'] ?? '';
				if ( ! $create ) {
					// The table vanished since the export started
					$s['t'] ++;
					continue;
				}
				$create = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE `' . $t['out'] . '`', $create );
				// Foreign keys point at the site's own tables: give them the placeholder prefix too
				$create = str_replace( 'REFERENCES `' . self::prefix(), 'REFERENCES `' . self::PLACEHOLDER, $create );
				$create = str_replace( [ "\r\n", "\n" ], ' ', $create );
				self::write( $s, 'DROP TABLE IF EXISTS `' . $t['out'] . "`;\n" . $create . ";\n" );
				$s['stage']  = 'rows';
				$s['last']   = null;
				$s['offset'] = 0;
				continue;
			}

			$select = [];
			foreach ( $t['cols'] as $c ) {
				$select[] = in_array( $c, $t['binary'], true ) ? 'HEX(`' . $c . '`)' : '`' . $c . '`';
			}
			$sql = 'SELECT ' . implode( ',', $select ) . ' FROM `' . $t['name'] . '`';
			if ( $t['pk'] ) {
				if ( null !== $s['last'] ) {
					$sql .= ' WHERE `' . $t['pk'] . '` > ' . ( is_numeric( $s['last'] ) ? $s['last'] : "'" . mysqli_real_escape_string( $dbh, $s['last'] ) . "'" );
				}
				$sql .= ' ORDER BY `' . $t['pk'] . '` LIMIT ' . (int) $s['batch'];
			} else {
				$sql .= ' LIMIT ' . (int) $s['offset'] . ', ' . (int) $s['batch'];
			}

			$asked = (int) $s['batch'];
			$res   = mysqli_query( $dbh, $sql, MYSQLI_USE_RESULT );
			if ( false === $res ) {
				throw new \Exception( sprintf( __( 'Reading table %1$s failed: %2$s', 'integrate-google-drive' ), $t['name'], mysqli_error( $dbh ) ) );
			}

			$head  = 'INSERT INTO `' . $t['out'] . '` (`' . implode( '`,`', $t['cols'] ) . '`) VALUES ';
			$buf   = '';
			$out   = '';
			$count = 0;
			$bytes = 0;
			$pk_i  = $t['pk'] ? array_search( $t['pk'], $t['cols'], true ) : false;

			while ( $row = mysqli_fetch_row( $res ) ) {
				$vals = [];
				foreach ( $row as $i => $v ) {
					if ( null === $v ) {
						$vals[] = 'NULL';
					} elseif ( in_array( $t['cols'][ $i ], $t['binary'], true ) ) {
						$vals[] = '' === $v ? "''" : '0x' . $v;
					} else {
						$vals[] = "'" . mysqli_real_escape_string( $dbh, $v ) . "'";
					}
				}
				$tuple = '(' . implode( ',', $vals ) . ')';

				if ( '' !== $buf && strlen( $buf ) + strlen( $tuple ) > $s['stmt'] ) {
					$out .= $head . $buf . ";\n";
					$buf  = '';
				}
				$buf .= ( '' === $buf ? '' : ',' ) . $tuple;

				if ( false !== $pk_i ) {
					$s['last'] = $row[ $pk_i ];
				}
				$count ++;
				$bytes += strlen( $tuple );

				if ( strlen( $out ) > 4194304 ) {
					self::write( $s, $out );
					$out = '';
				}
			}
			mysqli_free_result( $res );

			if ( '' !== $buf ) {
				$out .= $head . $buf . ";\n";
			}
			if ( '' !== $out ) {
				self::write( $s, $out );
			}

			$s['rows']   += $count;
			$s['offset'] += $count;

			// Keep each read near 8 MB, whatever the row size
			if ( $count ) {
				$avg        = max( 1, $bytes / $count );
				$s['batch'] = max( 20, min( 10000, (int) ( 8388608 / $avg ) ) );
			}

			if ( $count < $asked ) {
				$s['t'] ++;
				$s['stage'] = 'create';
			}
		}

		return $s;
	}

	/* ------------------------------------------------------------------
	 * Import
	 * ------------------------------------------------------------------ */

	public static function session() {
		global $wpdb;
		$charset = $wpdb->charset ?: 'utf8mb4';
		@mysqli_query( self::dbh(), "SET NAMES $charset" );
		@mysqli_query( self::dbh(), 'SET FOREIGN_KEY_CHECKS = 0' );
		@mysqli_query( self::dbh(), "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		@mysqli_query( self::dbh(), 'SET SESSION wait_timeout = 600' );
	}

	/**
	 * Run statements from one decompressed SQL file, from byte $pos on.
	 *
	 * @return array ['pos' => int, 'eof' => bool, 'tables' => [names created], 'errors' => [..]]
	 */
	public static function import_step( $file, $pos, $prefix, $until, $source_prefix = '' ) {
		$fh = fopen( $file, 'rb' );
		fseek( $fh, $pos );
		$created = [];
		$errors  = [];
		$eof     = false;

		self::session();

		while ( microtime( true ) < $until ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				$eof = true;
				break;
			}
			$pos  += strlen( $line );
			$stmt = rtrim( $line, "\r\n" );
			if ( '' === $stmt || 0 === strpos( $stmt, '--' ) ) {
				continue;
			}

			$stmt = self::retarget( $stmt, $prefix, $source_prefix );

			if ( preg_match( '/^CREATE TABLE `([^`]+)`/', $stmt, $m ) ) {
				$created[] = $m[1];
			}

			try {
				self::query( $stmt );
			} catch ( DbError $e ) {
				$fixed = self::compat( $stmt, $e );
				if ( $fixed === $stmt ) {
					if ( 0 === strpos( $stmt, 'CREATE TABLE' ) ) {
						throw new \Exception( sprintf( __( 'Could not create a table: %s', 'integrate-google-drive' ), $e->getMessage() ) );
					}
					$errors[] = $e->getMessage();
					continue;
				}
				try {
					self::query( $fixed );
				} catch ( DbError $e2 ) {
					if ( 0 === strpos( $stmt, 'CREATE TABLE' ) ) {
						throw new \Exception( sprintf( __( 'Could not create a table: %s', 'integrate-google-drive' ), $e2->getMessage() ) );
					}
					$errors[] = $e2->getMessage();
				}
			}
		}

		fclose( $fh );

		return [ 'pos' => $pos, 'eof' => $eof, 'tables' => $created, 'errors' => $errors ];
	}

	/** Point a statement at the temporary prefix. */
	public static function retarget( $stmt, $prefix, $source_prefix = '' ) {
		$stmt = preg_replace( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `' . preg_quote( self::PLACEHOLDER, '/' ) . '/', '$1 `' . $prefix, $stmt, 1 );

		if ( 0 === strpos( $stmt, 'CREATE TABLE' ) ) {
			$stmt = str_replace( 'REFERENCES `' . self::PLACEHOLDER, 'REFERENCES `' . $prefix, $stmt );
			if ( $source_prefix ) {
				// Backups made before foreign keys were rewritten name the source tables directly
				$stmt = str_replace( 'REFERENCES `' . $source_prefix, 'REFERENCES `' . $prefix, $stmt );
			}
			// Constraint names are unique per database: the live tables already use these
			$stmt = preg_replace_callback( '/CONSTRAINT `([^`]+)`/', function ( $m ) use ( $prefix ) {
				$base = preg_replace( '/^igd[a-z0-9]*_/', '', $m[1] );

				return 'CONSTRAINT `' . substr( $prefix . $base, 0, 64 ) . '`';
			}, $stmt );
		}

		return $stmt;
	}

	/** Make a statement from a newer server acceptable to an older one (collations, charsets, row formats). */
	protected static function compat( $stmt, DbError $e ) {
		if ( 0 !== strpos( $stmt, 'CREATE TABLE' ) ) {
			return $stmt;
		}
		$fixed = preg_replace( '/utf8mb4_0900_[a-z_]+|utf8mb4_[a-z]+_0900_[a-z_]+|utf8mb4_uca1400_[a-z_]+/i', 'utf8mb4_unicode_520_ci', $stmt );
		if ( in_array( $e->getCode(), [ 1273, 1115 ], true ) && $fixed === $stmt ) {
			$fixed = str_replace( [ 'utf8mb4_unicode_520_ci', 'utf8mb4' ], [ 'utf8_general_ci', 'utf8' ], $stmt );
		}
		$fixed = preg_replace( '/\s*ROW_FORMAT=\w+/i', '', $fixed );
		$fixed = preg_replace( '/\s*PAGE_CHECKSUM=\d|\s*TRANSACTIONAL=\d/i', '', $fixed );

		return $fixed;
	}

	public static function drop_tables( $prefix ) {
		if ( strlen( $prefix ) < 4 || 0 !== strpos( $prefix, 'igd' ) ) {
			return; // only ever our own temporary or rollback prefixes
		}
		self::session();
		foreach ( self::tables( $prefix ) as $t ) {
			@mysqli_query( self::dbh(), 'DROP TABLE IF EXISTS `' . $t . '`' );
		}
	}
}

class DbError extends \Exception {
	public function __construct( $message, $code ) {
		parent::__construct( $message, (int) $code );
	}
}
