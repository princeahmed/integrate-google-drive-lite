<?php

namespace IGD\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Replace the old address and path with the new ones in imported tables, safely for serialized data:
 * serialized strings are walked token by token and every string length is rewritten, so widgets, theme
 * options and page builder data keep working. Nothing is unserialized, so no class code ever runs.
 */
class Replacer {

	/** Search → replace pairs for moving from $from to $to (both ['home','siteurl','path']). */
	public static function pairs( $from, $to ) {
		$pairs = [];
		$add   = function ( $a, $b ) use ( &$pairs ) {
			$a = (string) $a;
			$b = (string) $b;
			if ( '' !== $a && $a !== $b && ! isset( $pairs[ $a ] ) ) {
				$pairs[ $a ] = $b;
			}
		};

		foreach ( [ 'home', 'siteurl' ] as $k ) {
			$old = untrailingslashit( $from[ $k ] ?? '' );
			$new = untrailingslashit( $to[ $k ] ?? '' );
			if ( ! $old || ! $new || $old === $new ) {
				continue;
			}
			$add( $old, $new );
			// The same address on the other scheme and without one (//example.com)
			$o = preg_replace( '#^https?:#i', '', $old );
			$n = preg_replace( '#^https?:#i', '', $new );
			$add( 'http:' . $o, $new );
			$add( 'https:' . $o, $new );
			$add( $o, $n );
			// JSON-escaped (block editor attributes, page builders)
			$add( str_replace( '/', '\\/', $old ), str_replace( '/', '\\/', $new ) );
			$add( str_replace( '/', '\\/', $o ), str_replace( '/', '\\/', $n ) );
			// URL-encoded
			$add( rawurlencode( $old ), rawurlencode( $new ) );
		}

		$old_path = untrailingslashit( wp_normalize_path( $from['path'] ?? '' ) );
		$new_path = untrailingslashit( wp_normalize_path( $to['path'] ?? '' ) );
		if ( strlen( $old_path ) > 3 && $old_path !== $new_path ) {
			$add( $old_path, $new_path );
			$add( str_replace( '/', '\\/', $old_path ), str_replace( '/', '\\/', $new_path ) );
		}

		// Longest first, so a longer match is never cut by a shorter one
		uksort( $pairs, function ( $a, $b ) {
			return strlen( $b ) <=> strlen( $a );
		} );

		return $pairs;
	}

	public static function start( $tables, $pairs ) {
		return [ 'tables' => array_values( $tables ), 't' => 0, 'last' => null, 'offset' => 0, 'pairs' => $pairs, 'changed' => 0, 'info' => null ];
	}

	public static function step( $s, $until ) {
		if ( empty( $s['pairs'] ) ) {
			$s['done'] = true;

			return $s;
		}

		$dbh = Database::dbh();
		Database::session();

		while ( microtime( true ) < $until ) {
			if ( $s['t'] >= count( $s['tables'] ) ) {
				$s['done'] = true;

				return $s;
			}

			$table = $s['tables'][ $s['t'] ];

			if ( ! $s['info'] ) {
				$cols = Database::rows( 'SHOW COLUMNS FROM `' . $table . '`' );
				$text = array_column( array_filter( $cols, function ( $c ) {
					return preg_match( '/char|text|json|enum|set/i', $c['Type'] ) && ! preg_match( '/^(enum|set)/i', $c['Type'] );
				} ), 'Field' );
				$pk   = array_column( array_filter( $cols, function ( $c ) {
					return 'PRI' === $c['Key'];
				} ), 'Field' );
				$s['info'] = [ 'text' => array_values( $text ), 'pk' => array_values( $pk ) ];
			}

			$info = $s['info'];

			if ( ! $info['text'] ) {
				self::next( $s );
				continue;
			}

			// Only rows that contain something to replace
			$likes = [];
			foreach ( $info['text'] as $c ) {
				foreach ( array_keys( $s['pairs'] ) as $search ) {
					$likes[] = '`' . $c . "` LIKE '%" . mysqli_real_escape_string( $dbh, addcslashes( $search, '%_\\' ) ) . "%'";
				}
			}
			$where = '(' . implode( ' OR ', $likes ) . ')';

			if ( ! $info['pk'] ) {
				// No key to write rows back by: plain SQL REPLACE on values that are not serialized
				foreach ( $info['text'] as $c ) {
					foreach ( $s['pairs'] as $a => $b ) {
						@mysqli_query( $dbh, sprintf(
							"UPDATE `%s` SET `%s` = REPLACE(`%s`, '%s', '%s') WHERE `%s` NOT REGEXP '^[aOs]:[0-9]+:'",
							$table, $c, $c, mysqli_real_escape_string( $dbh, $a ), mysqli_real_escape_string( $dbh, $b ), $c
						) );
					}
				}
				self::next( $s );
				continue;
			}

			$single = 1 === count( $info['pk'] );
			$sql    = 'SELECT `' . implode( '`,`', array_unique( array_merge( $info['pk'], $info['text'] ) ) ) . '` FROM `' . $table . '` WHERE ' . $where;
			if ( $single && null !== $s['last'] ) {
				$sql .= ' AND `' . $info['pk'][0] . "` > '" . mysqli_real_escape_string( $dbh, $s['last'] ) . "'";
			}
			$sql .= ' ORDER BY `' . implode( '`,`', $info['pk'] ) . '` LIMIT ' . ( $single ? '' : (int) $s['offset'] . ', ' ) . '200';

			$rows = Database::rows( $sql );

			foreach ( $rows as $row ) {
				$set = [];
				foreach ( $info['text'] as $c ) {
					if ( null === $row[ $c ] ) {
						continue;
					}
					$new = self::replace( $row[ $c ], $s['pairs'] );
					if ( $new !== $row[ $c ] ) {
						$set[] = '`' . $c . "` = '" . mysqli_real_escape_string( $dbh, $new ) . "'";
					}
				}
				if ( $set ) {
					$w = [];
					foreach ( $info['pk'] as $k ) {
						$w[] = '`' . $k . "` = '" . mysqli_real_escape_string( $dbh, $row[ $k ] ) . "'";
					}
					@mysqli_query( $dbh, 'UPDATE `' . $table . '` SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $w ) );
					$s['changed'] ++;
				}
				if ( $single ) {
					$s['last'] = $row[ $info['pk'][0] ];
				}
			}

			$s['offset'] += count( $rows );

			if ( count( $rows ) < 200 ) {
				self::next( $s );
			}
		}

		return $s;
	}

	protected static function next( &$s ) {
		$s['t'] ++;
		$s['last']   = null;
		$s['offset'] = 0;
		$s['info']   = null;
	}

	/* ------------------------------------------------------------------
	 * Values
	 * ------------------------------------------------------------------ */

	public static function replace( $value, $pairs ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}

		if ( self::looks_serialized( $value ) ) {
			$pos = 0;
			$out = self::walk( $value, $pos, $pairs, 0 );
			if ( null !== $out && $pos === strlen( $value ) ) {
				return $out;
			}
		}

		return strtr( $value, $pairs );
	}

	protected static function looks_serialized( $v ) {
		return (bool) preg_match( '/^(a:\d+:\{|O:\d+:"|s:\d+:"|i:-?\d+;|b:[01];|d:|N;|C:\d+:"|E:\d+:")/', $v );
	}

	/**
	 * Rewrite one serialized value starting at $pos.
	 *
	 * @return string|null the rewritten value, or null when $s is not valid serialized data
	 */
	protected static function walk( $s, &$pos, $pairs, $depth ) {
		if ( $depth > 64 || ! isset( $s[ $pos ] ) ) {
			return null;
		}

		$type = $s[ $pos ];

		switch ( $type ) {
			case 'N':
				if ( 'N;' !== substr( $s, $pos, 2 ) ) {
					return null;
				}
				$pos += 2;

				return 'N;';

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$end = strpos( $s, ';', $pos );
				if ( false === $end ) {
					return null;
				}
				$tok = substr( $s, $pos, $end - $pos + 1 );
				$pos = $end + 1;

				return $tok;

			case 's':
			case 'E':
				if ( ! preg_match( '/\G[sE]:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$len   = (int) $m[1];
				$start = $pos + strlen( $m[0] );
				if ( '";' !== substr( $s, $start + $len, 2 ) ) {
					return null;
				}
				$str = substr( $s, $start, $len );
				$pos = $start + $len + 2;
				if ( 'E' === $type ) {
					return 'E:' . $len . ':"' . $str . '";';
				}
				$str = self::replace( $str, $pairs ); // strings may hold serialized data themselves

				return 's:' . strlen( $str ) . ':"' . $str . '";';

			case 'a':
				if ( ! preg_match( '/\Ga:(\d+):\{/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$n    = (int) $m[1];
				$pos += strlen( $m[0] );
				$out  = $m[0];
				for ( $i = 0; $i < $n * 2; $i ++ ) {
					$v = self::walk( $s, $pos, $pairs, $depth + 1 );
					if ( null === $v ) {
						return null;
					}
					$out .= $v;
				}
				if ( '}' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				$pos ++;

				return $out . '}';

			case 'O':
				if ( ! preg_match( '/\GO:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$clen  = (int) $m[1];
				$start = $pos + strlen( $m[0] );
				$class = substr( $s, $start, $clen );
				$pos   = $start + $clen;
				if ( ! preg_match( '/\G":(\d+):\{/', $s, $m2, 0, $pos ) ) {
					return null;
				}
				$n    = (int) $m2[1];
				$pos += strlen( $m2[0] );
				$out  = 'O:' . $clen . ':"' . $class . '":' . $n . ':{';
				for ( $i = 0; $i < $n * 2; $i ++ ) {
					$v = self::walk( $s, $pos, $pairs, $depth + 1 );
					if ( null === $v ) {
						return null;
					}
					$out .= $v;
				}
				if ( '}' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				$pos ++;

				return $out . '}';

			case 'C':
				// Custom-serialized objects: their data format is the class's own, so keep it as it is
				if ( ! preg_match( '/\GC:(\d+):"/', $s, $m, 0, $pos ) ) {
					return null;
				}
				$clen  = (int) $m[1];
				$start = $pos + strlen( $m[0] );
				$pos   = $start + $clen;
				if ( ! preg_match( '/\G":(\d+):\{/', $s, $m2, 0, $pos ) ) {
					return null;
				}
				$dlen = (int) $m2[1];
				$pos += strlen( $m2[0] ) + $dlen;
				if ( '}' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				$pos ++;

				return substr( $s, $start - strlen( $m[0] ), $pos - ( $start - strlen( $m[0] ) ) );
		}

		return null;
	}
}
