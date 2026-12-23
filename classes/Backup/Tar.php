<?php

namespace IGD\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * A small tar (POSIX ustar + GNU long names and large sizes) writer and reader that can stop in the middle
 * of any file and carry on in the next request. Tar needs no central directory, so parts can be appended
 * to across requests, and any part opens with standard tools (tar, 7-Zip, macOS Archive Utility).
 */
class Tar {

	const BLOCK = 512;

	/* ------------------------------------------------------------------
	 * Writing
	 * ------------------------------------------------------------------ */

	/**
	 * Write (part of) a file entry.
	 *
	 * @param string $archive  tar file to append to
	 * @param string $source   file on disk
	 * @param string $name     path inside the archive
	 * @param array  $entry    ['size' => header size, 'done' => bytes written] – carry this between calls; empty to start
	 * @param int    $max      most bytes of data to write now
	 *
	 * @return array the entry state; 'complete' => true once the file is fully written
	 */
	public static function write_file( $archive, $source, $name, $entry, $max ) {
		$out = fopen( $archive, 'ab' );
		if ( ! $out ) {
			throw new \Exception( sprintf( __( 'Could not write %s. Check that the server has free disk space.', 'integrate-google-drive' ), basename( $archive ) ) );
		}

		if ( empty( $entry ) ) {
			clearstatcache( true, $source );
			$size  = (int) @filesize( $source );
			$entry = [ 'size' => $size, 'done' => 0, 'mtime' => (int) @filemtime( $source ) ];
			self::write_header( $out, $name, $size, '0', $entry['mtime'], @fileperms( $source ) & 0777 ?: 0644 );
		}

		$left = $entry['size'] - $entry['done'];

		if ( $left > 0 ) {
			$in = @fopen( $source, 'rb' );
			if ( $in ) {
				fseek( $in, $entry['done'] );
			}
			$now = min( $left, $max );
			while ( $now > 0 ) {
				$buf = $in ? fread( $in, min( 1048576, $now ) ) : '';
				if ( '' === $buf || false === $buf ) {
					// The file shrank or vanished since we started: pad with zeros so the archive stays valid
					$buf = str_repeat( "\0", min( 1048576, $now ) );
				}
				$w = fwrite( $out, $buf );
				if ( ! $w ) {
					throw new \Exception( __( 'Could not write the backup archive. The server may be out of disk space.', 'integrate-google-drive' ) );
				}
				$entry['done'] += $w;
				$now           -= $w;
			}
			if ( $in ) {
				fclose( $in );
			}
		}

		if ( $entry['done'] >= $entry['size'] ) {
			$pad = ( self::BLOCK - ( $entry['size'] % self::BLOCK ) ) % self::BLOCK;
			if ( $pad ) {
				fwrite( $out, str_repeat( "\0", $pad ) );
			}
			$entry['complete'] = true;
		}

		fclose( $out );

		return $entry;
	}

	/** A small file from a string (SQL parts, manifest copies). */
	public static function write_string( $archive, $name, $content ) {
		$out = fopen( $archive, 'ab' );
		self::write_header( $out, $name, strlen( $content ), '0', time(), 0644 );
		fwrite( $out, $content );
		$pad = ( self::BLOCK - ( strlen( $content ) % self::BLOCK ) ) % self::BLOCK;
		if ( $pad ) {
			fwrite( $out, str_repeat( "\0", $pad ) );
		}
		fclose( $out );
	}

	public static function finish( $archive ) {
		$out = fopen( $archive, 'ab' );
		fwrite( $out, str_repeat( "\0", self::BLOCK * 2 ) );
		fclose( $out );
	}

	protected static function write_header( $out, $name, $size, $type, $mtime, $mode ) {
		$name = ltrim( str_replace( '\\', '/', $name ), '/' );

		if ( strlen( $name ) > 100 ) {
			// GNU long name: a ././@LongLink entry carrying the full name, then the real header
			$long = $name . "\0";
			fwrite( $out, self::header( '././@LongLink', strlen( $long ), 'L', 0, 0644 ) );
			fwrite( $out, $long . str_repeat( "\0", ( self::BLOCK - ( strlen( $long ) % self::BLOCK ) ) % self::BLOCK ) );
			$name = substr( $name, 0, 100 );
		}

		fwrite( $out, self::header( $name, $size, $type, $mtime, $mode ) );
	}

	protected static function header( $name, $size, $type, $mtime, $mode ) {
		$h = str_pad( $name, 100, "\0" );
		$h .= sprintf( '%07o', $mode & 07777 ) . "\0";
		$h .= sprintf( '%07o', 0 ) . "\0";
		$h .= sprintf( '%07o', 0 ) . "\0";
		$h .= self::size_field( $size );
		$h .= sprintf( '%011o', max( 0, (int) $mtime ) ) . "\0";
		$h .= '        '; // checksum placeholder
		$h .= $type;
		$h .= str_repeat( "\0", 100 ); // link name
		$h .= "ustar\0" . '00';
		$h .= str_pad( 'root', 32, "\0" ) . str_pad( 'root', 32, "\0" );
		$h .= str_repeat( "\0", 8 ) . str_repeat( "\0", 8 ); // dev
		$h .= str_repeat( "\0", 155 ); // prefix
		$h  = str_pad( $h, self::BLOCK, "\0" );

		$sum = 0;
		for ( $i = 0; $i < self::BLOCK; $i ++ ) {
			$sum += ord( $h[ $i ] );
		}

		return substr_replace( $h, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}

	/** Octal for sizes under 8 GB; GNU base-256 above. */
	protected static function size_field( $size ) {
		if ( $size < 8589934592 ) {
			return sprintf( '%011o', $size ) . "\0";
		}
		$bytes = '';
		for ( $i = 0; $i < 11; $i ++ ) {
			$bytes = chr( $size & 0xFF ) . $bytes;
			$size  = intdiv( $size, 256 );
		}

		return "\x80" . $bytes;
	}

	protected static function parse_size( $field ) {
		if ( ord( $field[0] ) & 0x80 ) {
			$size = 0;
			for ( $i = 1; $i < 12; $i ++ ) {
				$size = $size * 256 + ord( $field[ $i ] );
			}

			return $size;
		}

		return (int) octdec( trim( $field, "\0 " ) );
	}

	/* ------------------------------------------------------------------
	 * Reading
	 * ------------------------------------------------------------------ */

	/**
	 * Extract entries for a while.
	 *
	 * @param string   $archive
	 * @param array    $state    ['pos' => byte offset, 'entry' => current entry or null] – carry between calls
	 * @param callable $target   fn( $name ) => absolute path to write to, or '' to skip the entry
	 * @param float    $until    microtime(true) deadline
	 * @param callable $done     optional fn( $path, $name ), called when a file has been written in full
	 *
	 * @return array state; 'eof' => true when the archive is fully read
	 */
	public static function extract( $archive, $state, $target, $until, $done = null ) {
		$in = fopen( $archive, 'rb' );
		if ( ! $in ) {
			throw new \Exception( sprintf( __( 'Could not open %s', 'integrate-google-drive' ), basename( $archive ) ) );
		}

		$state = array_merge( [ 'pos' => 0, 'entry' => null, 'files' => 0 ], $state );
		fseek( $in, $state['pos'] );
		$long = null;

		while ( microtime( true ) < $until ) {

			// Carry on with the file in progress
			if ( $state['entry'] ) {
				$e    = &$state['entry'];
				$left = $e['size'] - $e['done'];

				$out = '' !== $e['path'] ? fopen( $e['path'], $e['done'] ? 'ab' : 'wb' ) : null;
				if ( '' !== $e['path'] && ! $out ) {
					throw new \Exception( sprintf( __( 'Could not write %s. Check the folder permissions.', 'integrate-google-drive' ), $e['name'] ) );
				}
				fseek( $in, $state['pos'] );

				while ( $left > 0 && microtime( true ) < $until ) {
					$buf = fread( $in, min( 1048576, $left ) );
					if ( '' === $buf || false === $buf ) {
						throw new \Exception( __( 'The archive ended early. It may be incomplete.', 'integrate-google-drive' ) );
					}
					if ( $out ) {
						fwrite( $out, $buf );
					}
					$len          = strlen( $buf );
					$left        -= $len;
					$e['done']   += $len;
					$state['pos'] += $len;
				}
				if ( $out ) {
					fclose( $out );
				}

				if ( $left > 0 ) {
					unset( $e );
					break; // out of time, mid-file
				}

				if ( '' !== $e['path'] && $done ) {
					call_user_func( $done, $e['path'], $e['name'] );
				}
				if ( '' !== $e['path'] && $e['mtime'] ) {
					@touch( $e['path'], $e['mtime'] );
				}
				$state['pos'] += ( self::BLOCK - ( $e['size'] % self::BLOCK ) ) % self::BLOCK;
				$state['files'] ++;
				unset( $e );
				$state['entry'] = null;
				fseek( $in, $state['pos'] );
			}

			$h = fread( $in, self::BLOCK );
			if ( strlen( $h ) < self::BLOCK || "\0" === $h[0] && trim( $h, "\0" ) === '' ) {
				$state['eof'] = true;
				break;
			}

			$state['pos'] += self::BLOCK;
			$size = self::parse_size( substr( $h, 124, 12 ) );
			$type = $h[156];
			$name = rtrim( substr( $h, 0, 100 ), "\0" );
			$pre  = rtrim( substr( $h, 345, 155 ), "\0" );
			if ( 'ustar' === substr( $h, 257, 5 ) && '' !== $pre && 'ustar  ' !== substr( $h, 257, 7 ) ) {
				$name = $pre . '/' . $name;
			}

			$padded = $size + ( self::BLOCK - ( $size % self::BLOCK ) ) % self::BLOCK;

			if ( 'L' === $type ) {
				$long           = rtrim( fread( $in, $padded ), "\0" );
				$state['pos']  += $padded;
				$state['long'] = $long;
				continue;
			}

			if ( ! empty( $state['long'] ) ) {
				$name          = $state['long'];
				$state['long'] = null;
			}

			if ( '5' === $type ) {
				$path = call_user_func( $target, rtrim( $name, '/' ) . '/' );
				if ( $path ) {
					wp_mkdir_p( $path );
				}
				$state['pos'] += $padded;
				fseek( $in, $state['pos'] );
				continue;
			}

			if ( '0' !== $type && "\0" !== $type ) {
				// Links and other special entries are not used by our backups
				$state['pos'] += $padded;
				fseek( $in, $state['pos'] );
				continue;
			}

			$path = (string) call_user_func( $target, $name );
			if ( '' !== $path ) {
				wp_mkdir_p( dirname( $path ) );
				if ( is_link( $path ) ) {
					@unlink( $path );
				}
			}

			$state['entry'] = [
				'name'  => $name,
				'path'  => $path,
				'size'  => $size,
				'done'  => 0,
				'mtime' => (int) octdec( trim( substr( $h, 136, 12 ), "\0 " ) ),
			];
		}

		fclose( $in );

		return $state;
	}

	/** Archive path inside a folder, refusing anything that would land outside it. */
	public static function safe_join( $root, $name ) {
		$name = str_replace( '\\', '/', $name );
		if ( '' === $name || '/' === $name[0] || preg_match( '#(^|/)\.\.(/|$)#', $name ) || preg_match( '#^[a-z]:#i', $name ) ) {
			return '';
		}

		return trailingslashit( $root ) . $name;
	}
}
