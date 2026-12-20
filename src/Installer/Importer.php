<?php
/**
 * SQL importer.
 *
 * @package Backupino
 */

declare( strict_types = 1 );

namespace Backupino\Installer;

defined( 'BACKUPINO_INSTALLER' ) || defined( 'ABSPATH' ) || exit;

/**
 * Executes the dump statement by statement, in time boxed slices.
 */
final class Importer {

	/**
	 * Connection.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * Splitter.
	 *
	 * @var SqlSplitter
	 */
	private $splitter;

	/**
	 * Source table prefix.
	 *
	 * @var string
	 */
	private $source_prefix = '';

	/**
	 * Target table prefix.
	 *
	 * @var string
	 */
	private $target_prefix = '';

	/**
	 * Total file size.
	 *
	 * @var int
	 */
	private $size;

	/**
	 * Constructor.
	 *
	 * @param Connection  $connection    Database connection.
	 * @param SqlSplitter $splitter      Statement splitter.
	 * @param string      $source_prefix Source table prefix.
	 * @param string      $target_prefix Target table prefix.
	 */
	public function __construct( Connection $connection, SqlSplitter $splitter, string $source_prefix = '', string $target_prefix = '' ) {
		$this->connection    = $connection;
		$this->splitter      = $splitter;
		$this->source_prefix = $source_prefix;
		$this->target_prefix = $target_prefix;
		$this->size          = $splitter->size();
	}

	/**
	 * Total dump size in bytes.
	 *
	 * @return int
	 */
	public function size(): int {
		return $this->size;
	}

	/**
	 * Execute a slice of the dump.
	 *
	 * @param int   $offset     Byte offset (by reference).
	 * @param int   $max_bytes  Maximum bytes to consume.
	 * @param float $seconds    Time budget.
	 * @return array{executed: int, done: bool, error: string}
	 */
	public function step( int &$offset, int $max_bytes = 262144, float $seconds = 8.0 ): array {
		$started  = microtime( true );
		$executed = 0;
		$done     = false;

		while ( ( microtime( true ) - $started ) < $seconds ) {
			$batch = $this->splitter->read( $offset, $max_bytes );

			if ( array() === $batch['statements'] ) {
				$done = $batch['done'];

				if ( $batch['offset'] === $offset ) {
					break;
				}

				$offset = $batch['offset'];
				continue;
			}

			foreach ( $batch['statements'] as $statement ) {
				if ( '' !== $this->source_prefix && '' !== $this->target_prefix && 0 !== strcasecmp( $this->source_prefix, $this->target_prefix ) ) {
					$statement = $this->rewrite_prefix( $statement );
				}

				if ( ! $this->connection->query( $statement ) ) {
					$err = $this->connection->error();

					// Heal legacy dumps containing empty 0x binary literals (produced by older versions on empty BLOB/BINARY values).
					if ( false !== stripos( $err, '0x' ) ) {
						$fixed_sql = self::fix_empty_hex_literals( $statement );
						if ( $fixed_sql !== $statement ) {
							$statement = $fixed_sql;
							if ( $this->connection->query( $statement ) ) {
								++$executed;
								continue;
							}
							$err = $this->connection->error();
						}
					}

					if ( false !== stripos( $err, 'max_allowed_packet' ) || false !== stripos( $err, 'packet bigger' ) ) {
						$sub_statements = self::split_insert_statement( $statement );
						if ( count( $sub_statements ) > 1 ) {
							$all_sub_ok = true;
							foreach ( $sub_statements as $sub_sql ) {
								if ( ! $this->connection->query( $sub_sql ) ) {
									$all_sub_ok = false;
									return array(
										'executed' => $executed,
										'done'     => false,
										'offset'   => $offset,
										'error'    => self::describe( $sub_sql, $this->connection->error() ),
									);
								}
								++$executed;
							}
							if ( $all_sub_ok ) {
								continue;
							}
						}
					}

					// Handle Windows/NTFS, orphaned tablespaces, or foreign key constraint collisions (errno 121) on CREATE TABLE.
					if ( ( false !== stripos( $err, 'already exists' ) || false !== stripos( $err, 'tablespace' ) || false !== stripos( $err, 'errno: 121' ) || false !== stripos( $err, 'duplicate key' ) || false !== stripos( $err, 'errno: 168' ) )
						&& preg_match( '/^\s*CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+[`"]?([^`"\s]+)[`"]?/i', $statement, $tbl_match ) ) {
						$tbl_name  = $tbl_match[1];
						$escaped   = '`' . str_replace( '`', '``', $tbl_name ) . '`';
						$retried   = false;
						$clean_sql = (string) preg_replace( '/CONSTRAINT\s+[`"]?[^`"\s]+[`"]?\s+FOREIGN\s+KEY/i', 'FOREIGN KEY', $statement );

						for ( $attempt = 1; $attempt <= 3; ++$attempt ) {
							usleep( 150000 * $attempt );
							@$this->connection->query( "DROP TABLE IF EXISTS {$escaped}" );
							usleep( 50000 );
							if ( $this->connection->query( $clean_sql ) ) {
								$retried = true;
								break;
							}
						}
						if ( $retried ) {
							++$executed;
							continue;
						}

						if ( false !== stripos( $tbl_name, 'backupino_jobs' ) ) {
							// Transient Backupino jobs table can be safely skipped; auto-created by plugin on load.
							++$executed;
							continue;
						}
					}

					// Handle duplicate key on INSERT (resumed or cancelled import recovery).
					if ( false !== stripos( $err, 'duplicate entry' ) && preg_match( '/^\s*INSERT\s+INTO\s+/i', $statement ) ) {
						$ignore_sql = (string) preg_replace( '/^\s*INSERT\s+INTO\s+/i', 'INSERT IGNORE INTO ', $statement );
						if ( $this->connection->query( $ignore_sql ) ) {
							++$executed;
							continue;
						}
					}

					return array(
						'executed' => $executed,
						'done'     => false,
						'offset'   => $offset,
						'error'    => self::describe( $statement, $this->connection->error() ),
					);
				}

				++$executed;
			}

			$offset = $batch['offset'];

			if ( $batch['done'] ) {
				$done = true;
				break;
			}
		}

		return array(
			'executed' => $executed,
			'done'     => $done,
			'offset'   => $offset,
			'error'    => '',
		);
	}

	/**
	 * Build a helpful error message.
	 *
	 * @param string $statement Failing statement.
	 * @param string $error     Driver error.
	 * @return string
	 */
	private static function describe( string $statement, string $error ): string {
		$preview = (string) preg_replace( '/\s+/', ' ', $statement );
		$hint    = '';

		if ( false !== stripos( $error, 'tablespace' ) && false !== stripos( $error, 'discard the tablespace' ) ) {
			$hint = ' [Hint: An orphaned InnoDB .ibd file exists on disk in the MySQL data directory. Create a fresh empty database or delete the leftover database folder before importing.]';
		}

		return $error . $hint . ' :: ' . substr( $preview, 0, 200 );
	}

	/**
	 * Replace bare `0x` literals outside quoted strings with empty string literals `''`.
	 *
	 * @param string $sql Raw SQL statement.
	 * @return string
	 */
	public static function fix_empty_hex_literals( string $sql ): string {
		if ( false === strpos( $sql, '0x' ) ) {
			return $sql;
		}

		$len         = strlen( $sql );
		$out         = '';
		$in_quote    = false;
		$quote_char  = '';
		$escaped     = false;

		for ( $i = 0; $i < $len; ++$i ) {
			$c = $sql[ $i ];

			if ( $in_quote ) {
				$out .= $c;
				if ( $escaped ) {
					$escaped = false;
				} elseif ( '\\' === $c && '`' !== $quote_char ) {
					$escaped = true;
				} elseif ( $c === $quote_char ) {
					$in_quote = false;
				}
				continue;
			}

			if ( '\'' === $c || '"' === $c || '`' === $c ) {
				$in_quote   = true;
				$quote_char = $c;
				$out       .= $c;
				continue;
			}

			if ( '0' === $c && $i + 1 < $len && ( 'x' === $sql[ $i + 1 ] || 'X' === $sql[ $i + 1 ] ) ) {
				$prev = $i > 0 ? $sql[ $i - 1 ] : '';
				$next = $i + 2 < $len ? $sql[ $i + 2 ] : '';
				$prev_ok = '' === $prev || 1 === preg_match( '/[\s,(]/', $prev );
				$next_ok = '' === $next || 1 === preg_match( '/[\s,);]/', $next );
				if ( $prev_ok && $next_ok ) {
					$out .= "''";
					++$i;
					continue;
				}
			}

			$out .= $c;
		}

		return $out;
	}

	/**
	 * Split a multi-row INSERT into smaller statements if it exceeds packet size.
	 *
	 * @param string $sql Statement.
	 * @return string[]
	 */
	public static function split_insert_statement( string $sql ): array {
		if ( ! preg_match( '/^(\s*INSERT\s+INTO\s+.*?\s+VALUES\s*)(.*)$/is', $sql, $m ) ) {
			return array( $sql );
		}

		$prefix     = $m[1];
		$values_str = trim( $m[2] );
		if ( ';' === substr( $values_str, -1 ) ) {
			$values_str = substr( $values_str, 0, -1 );
		}

		$tuples      = array();
		$len         = strlen( $values_str );
		$in_string   = false;
		$string_char = '';
		$escaped     = false;
		$depth       = 0;
		$start       = -1;

		for ( $i = 0; $i < $len; $i++ ) {
			$c = $values_str[ $i ];

			if ( $in_string ) {
				if ( $escaped ) {
					$escaped = false;
				} elseif ( '\\' === $c ) {
					$escaped = true;
				} elseif ( $c === $string_char ) {
					$in_string = false;
				}
				continue;
			}

			if ( "'" === $c || '"' === $c ) {
				$in_string   = true;
				$string_char = $c;
				continue;
			}

			if ( '(' === $c ) {
				if ( 0 === $depth ) {
					$start = $i;
				}
				++$depth;
			} elseif ( ')' === $c ) {
				--$depth;
				if ( 0 === $depth && -1 !== $start ) {
					$tuples[] = substr( $values_str, $start, $i - $start + 1 );
					$start    = -1;
				}
			}
		}

		if ( count( $tuples ) <= 1 ) {
			return array( $sql );
		}

		$statements = array();
		$chunk      = array();
		$chunk_size = 0;

		foreach ( $tuples as $t ) {
			$t_len = strlen( $t );
			if ( array() !== $chunk && ( ( $chunk_size + $t_len ) > 65536 || count( $chunk ) >= 10 ) ) {
				$statements[] = $prefix . implode( ',', $chunk ) . ';';
				$chunk        = array();
				$chunk_size   = 0;
			}
			$chunk[]     = $t;
			$chunk_size += $t_len;
		}

		if ( array() !== $chunk ) {
			$statements[] = $prefix . implode( ',', $chunk ) . ';';
		}

		return $statements;
	}

	/**
	 * Rewrite table prefix in SQL statement.
	 *
	 * @param string $statement SQL statement.
	 * @return string
	 */
	public function rewrite_prefix( string $statement ): string {
		if ( '' === $this->source_prefix || '' === $this->target_prefix || 0 === strcasecmp( $this->source_prefix, $this->target_prefix ) ) {
			return $statement;
		}

		$pattern = '/`' . preg_quote( $this->source_prefix, '/' ) . '([a-zA-Z0-9_]+)`/i';

		return (string) preg_replace( $pattern, '`' . addcslashes( $this->target_prefix, '\\$' ) . '$1`', $statement );
	}
}
