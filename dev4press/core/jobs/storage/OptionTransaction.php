<?php

namespace Dev4Press\v57\Core\Jobs\Storage;

use Dev4Press\v57\Core\Jobs\JobError;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use wpdb;

/** A short transaction on the WordPress connection, without wpdb reconnect/replay. */
final class OptionTransaction {
	private mysqli $connection;
	private string $table;
	private array $changed = array();

	public function __construct( private readonly wpdb $db ) {
		$connection = $db->dbh;
		if ( ! $connection instanceof mysqli || ! preg_match( '/^[a-zA-Z0-9_]+$/D', $db->options ) ) {
			throw new JobError( 'unsupported_storage', 'Jobs require a standard MySQL or MariaDB connection.' );
		}

		$this->connection = $connection;
		$this->table = chr( 96 ) . $db->options . chr( 96 );
	}

	/** Require a transactional table and unique option names. */
	public function verify_table() : void {
		$engine = $this->query( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $this->db->options )->fetch_row();
		$unique = $this->query( "SELECT INDEX_NAME FROM information_schema.STATISTICS
			WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND NON_UNIQUE = 0
			GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'option_name' AND COUNT(SUB_PART) = 0", $this->db->options )->fetch_row();

		if ( strcasecmp( $engine[0] ?? '', 'InnoDB' ) !== 0 || ! $unique ) {
			throw new JobError( 'unsupported_storage', 'Jobs require an InnoDB options table with a unique option name.' );
		}
	}

	/** Retry only unsuccessful operations with a known rollback. */
	public function run( callable $operation ) : mixed {
		for ( $attempt = 0; ; ++$attempt ) {
			$this->changed = array();
			$this->query( 'START TRANSACTION' );

			try {
				$result = $operation( $this );
			} catch ( \Throwable $error ) {
				$this->rollback();
				if ( ! $error instanceof mysqli_sql_exception || ! in_array( $error->getCode(), array( 1205, 1213 ), true ) || $attempt >= 2 ) {
					throw $error;
				}

				usleep( random_int( 1000, 10000 ) );
				continue;
			}

			try {
				$this->query( 'COMMIT' );
			} catch ( mysqli_sql_exception $error ) {
				$this->rollback();
				$this->invalidate();

				// The caller reconciles with the committed revision before attempting more work.
				throw new JobError( 'commit_unknown', 'The database did not acknowledge the commit. Reload the run before retrying.' );
			}

			$this->invalidate();

			return $result;
		}
	}

	public function now() : int {
		return (int) $this->query( 'SELECT UNIX_TIMESTAMP()' )->fetch_row()[0];
	}

	public function lock_slot( string $name, array $initial ) : array {
		$this->query( "INSERT INTO {$this->table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
			ON DUPLICATE KEY UPDATE option_name = option_name", $name, self::encode( $initial ) );
		if ( $this->connection->affected_rows === 1 ) {
			$this->changed[ $name ] = true;
		}

		return $this->read( $name, true );
	}

	public function read( string $name, bool $lock = false ) : ?array {
		$sql = "SELECT option_value FROM {$this->table} WHERE option_name = %s" . ( $lock ? ' FOR UPDATE' : '' );
		$row = $this->query( $sql, $name )->fetch_row();
		if ( ! $row ) {
			return null;
		}

		try {
			$value = json_decode( $row[0], true, 64, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			throw new JobError( 'corrupt_storage', 'A stored job record could not be decoded.' );
		}

		if ( ! is_array( $value ) ) {
			throw new JobError( 'corrupt_storage', 'A stored job record has an invalid format.' );
		}

		return $value;
	}

	public function write( string $name, array $value ) : void {
		$json = self::encode( $value );
		$this->query( "INSERT INTO {$this->table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
			ON DUPLICATE KEY UPDATE option_value = %s", $name, $json, $json );
		$this->changed[ $name ] = true;
	}

	public function delete( string $name ) : void {
		$this->query( "DELETE FROM {$this->table} WHERE option_name = %s", $name );
		$this->changed[ $name ] = true;
	}

	public function first_name( string $prefix ) : ?string {
		$row = $this->query( "SELECT option_name FROM {$this->table} WHERE option_name LIKE %s ORDER BY option_name LIMIT 1",
			$this->db->esc_like( $prefix ) . '%' )->fetch_row();

		return $row[0] ?? null;
	}

	public function delete_pages( string $prefix, int $limit ) : int {
		$rows = $this->query( "SELECT option_name FROM {$this->table} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d",
			$this->db->esc_like( $prefix ) . '%', $limit )->fetch_all();
		foreach ( $rows as [ $name ] ) {
			$this->delete( $name );
		}

		return count( $rows );
	}

	public static function encode( array $value ) : string {
		try {
			return json_encode( $value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 64 );
		} catch ( \JsonException $error ) {
			throw new JobError( 'invalid_payload', 'Job data must be valid JSON fields.' );
		}
	}

	private function query( string $sql, string|int ...$args ) : mysqli_result|bool {
		if ( $args ) {
			$sql = $this->db->remove_placeholder_escape( $this->db->prepare( $sql, ...$args ) );
		}

		$result = $this->connection->query( $sql );
		if ( $result === false ) {
			throw new mysqli_sql_exception( $this->connection->error, $this->connection->errno );
		}

		return $result;
	}

	private function rollback() : void {
		try {
			$this->query( 'ROLLBACK' );
		} catch ( mysqli_sql_exception $error ) {
			// A dropped connection has already relinquished its transaction.
		}
	}

	private function invalidate() : void {
		if ( $this->changed ) {
			wp_cache_delete( 'notoptions', 'options' );
			foreach ( $this->changed as $name => $_ ) {
				wp_cache_delete( $name, 'options' );
			}
		}
	}
}
