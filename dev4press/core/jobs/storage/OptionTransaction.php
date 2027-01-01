<?php

namespace Dev4Press\v57\Core\Jobs\Storage;

use Dev4Press\v57\Core\Jobs\JobError;
use JsonException;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use Throwable;
use wpdb;

/**
 * Executes short transactions on WordPress's current mysqli connection and options table.
 *
 * OptionStore uses this class for uncached reads, row locking, and atomic publication. Direct mysqli calls
 * avoid wpdb reconnecting or replaying a statement inside the transaction. This class also invalidates
 * WordPress option caches after a commit.
 *
 * @internal
 */
final class OptionTransaction {
	/**
	 * WordPress's active mysqli connection, kept for the lifetime of this transaction helper.
	 */
	private mysqli $connection;
	/**
	 * Quoted SQL identifier for the owning site's options table.
	 */
	private string $table;
	/**
	 * Option names to invalidate after the transaction commits.
	 *
	 * @var array<string, true>
	 */
	private array $changed = array();

	/**
	 * Capture the current site's options table and WordPress database connection.
	 *
	 * @param wpdb $db WordPress database object for the owning site.
	 *
	 * @throws JobError If the connection or table name is unsupported.
	 */
	public function __construct( private readonly wpdb $db ) {
		$connection = $db->dbh;
		if ( ! $connection instanceof mysqli || ! preg_match( '/^[a-zA-Z0-9_]+$/D', $db->options ) ) {
			throw new JobError( 'unsupported_storage', 'Jobs require a standard MySQL or MariaDB connection.' );
		}

		$this->connection = $connection;
		$this->table      = chr( 96 ) . $db->options . chr( 96 );
	}

	/**
	 * Require InnoDB and a unique full-length option_name index before accepting a new run.
	 *
	 * @throws JobError If the options table does not meet the storage requirements.
	 * @throws mysqli_sql_exception If metadata cannot be queried.
	 */
	public function verify_table(): void {
		$engine = $this->query( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $this->db->options )->fetch_row();
		$unique = $this->query( "SELECT INDEX_NAME FROM information_schema.STATISTICS
			WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND NON_UNIQUE = 0
			GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'option_name' AND COUNT(SUB_PART) = 0", $this->db->options )->fetch_row();

		if ( strcasecmp( $engine[0] ?? '', 'InnoDB' ) !== 0 || ! $unique ) {
			throw new JobError( 'unsupported_storage', 'Jobs require an InnoDB options table with a unique option name.' );
		}
	}

	/**
	 * Execute and commit a short operation, retrying deadlocks and lock timeouts after rollback.
	 *
	 * @template T
	 * @param callable(self): T $operation Database work to execute inside the transaction.
	 *
	 * @return T The result of the committed operation.
	 * @throws JobError If the commit acknowledgement is lost (commit_unknown).
	 * @throws Throwable If the operation fails or the transaction cannot start.
	 */
	public function run( callable $operation ): mixed {
		for ( $attempt = 0; ; ++ $attempt ) {
			$this->changed = array();
			$this->query( 'START TRANSACTION' );

			try {
				$result = $operation( $this );
			} catch ( Throwable $error ) {
				$this->rollback();
				if ( ! $error instanceof mysqli_sql_exception || ! in_array( $error->getCode(), array(
						1205,
						1213
					), true ) || $attempt >= 2
				) {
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

	/**
	 * Read the database clock used to compare lease and delivery times.
	 *
	 * @return int Current Unix timestamp on the database server.
	 */
	public function now(): int {
		return (int) $this->query( 'SELECT UNIX_TIMESTAMP()' )->fetch_row()[0];
	}

	/**
	 * Insert the job slot if necessary and acquire its row lock.
	 *
	 * @param string $name Slot option name.
	 * @param array<string, mixed> $initial Initial slot value for a previously unused key.
	 *
	 * @return array<string, mixed> The current locked slot.
	 */
	public function lock_slot( string $name, array $initial ): array {
		$this->query( "INSERT INTO {$this->table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
			ON DUPLICATE KEY UPDATE option_name = option_name", $name, self::encode( $initial ) );
		if ( $this->connection->affected_rows === 1 ) {
			$this->changed[ $name ] = true;
		}

		return $this->read( $name, true );
	}

	/**
	 * Read an option from the database, with an optional row lock.
	 *
	 * @param string $name Exact option name.
	 * @param bool $lock Whether to acquire a write lock for this read.
	 *
	 * @return array<string, mixed>|list<mixed>|null The decoded value, or null if the option is absent.
	 * @throws JobError If the stored value cannot be decoded as an array.
	 */
	public function read( string $name, bool $lock = false ): ?array {
		$sql = "SELECT option_value FROM {$this->table} WHERE option_name = %s" . ( $lock ? ' FOR UPDATE' : '' );
		$row = $this->query( $sql, $name )->fetch_row();
		if ( ! $row ) {
			return null;
		}

		try {
			$value = json_decode( $row[0], true, 64, JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			throw new JobError( 'corrupt_storage', 'A stored job record could not be decoded.' );
		}

		if ( ! is_array( $value ) ) {
			throw new JobError( 'corrupt_storage', 'A stored job record has an invalid format.' );
		}

		return $value;
	}

	/**
	 * Insert or update a private non-autoloaded option.
	 *
	 * @param string $name Exact option name.
	 * @param array<string, mixed>|list<mixed> $value JSON-compatible option payload.
	 */
	public function write( string $name, array $value ): void {
		$json = self::encode( $value );
		$this->query( "INSERT INTO {$this->table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
			ON DUPLICATE KEY UPDATE option_value = %s", $name, $json, $json );
		$this->changed[ $name ] = true;
	}

	/**
	 * Remove a private option and queue cache invalidation on commit.
	 *
	 * @param string $name Exact option name.
	 */
	public function delete( string $name ): void {
		$this->query( "DELETE FROM {$this->table} WHERE option_name = %s", $name );
		$this->changed[ $name ] = true;
	}

	/**
	 * Find the first option name with the given literal prefix.
	 *
	 * @param string $prefix Literal option name prefix.
	 *
	 * @return string|null Matching name, or null if none exists.
	 */
	public function first_name( string $prefix ): ?string {
		$row = $this->query( "SELECT option_name FROM {$this->table} WHERE option_name LIKE %s ORDER BY option_name LIMIT 1",
			$this->db->esc_like( $prefix ) . '%' )->fetch_row();

		return $row[0] ?? null;
	}

	/**
	 * Delete a bounded batch of options sharing a run's page prefix.
	 *
	 * @param string $prefix Literal page option name prefix.
	 * @param int $limit Maximum number of options to delete in this batch.
	 *
	 * @return int Number of options deleted.
	 */
	public function delete_pages( string $prefix, int $limit ): int {
		$rows = $this->query( "SELECT option_name FROM {$this->table} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d",
			$this->db->esc_like( $prefix ) . '%', $limit )->fetch_all();
		foreach ( $rows as [$name] ) {
			$this->delete( $name );
		}

		return count( $rows );
	}

	/**
	 * Encode option payloads as JSON while preserving numeric types.
	 *
	 * @param array<string, mixed>|list<mixed> $value Payload to encode.
	 *
	 * @return string JSON representation suitable for storage.
	 * @throws JobError If JSON encoding fails.
	 */
	public static function encode( array $value ): string {
		try {
			return json_encode( $value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 64 );
		} catch ( JsonException $error ) {
			throw new JobError( 'invalid_payload', 'Job data must be valid JSON fields.' );
		}
	}

	/**
	 * Prepare and execute SQL on the captured connection.
	 *
	 * @param string $sql SQL with wpdb placeholders when arguments are supplied.
	 * @param string|int ...$args Placeholder values.
	 *
	 * @return mysqli_result|bool The database response.
	 * @throws mysqli_sql_exception If the database reports an error.
	 */
	private function query( string $sql, string|int ...$args ): mysqli_result|bool {
		if ( $args ) {
			$sql = $this->db->remove_placeholder_escape( $this->db->prepare( $sql, ...$args ) );
		}

		$result = $this->connection->query( $sql );
		if ( $result === false ) {
			throw new mysqli_sql_exception( $this->connection->error, $this->connection->errno );
		}

		return $result;
	}

	/**
	 * Roll back pending writes when the connection is still available.
	 */
	private function rollback(): void {
		try {
			$this->query( 'ROLLBACK' );
		} catch ( mysqli_sql_exception $error ) {
			// A dropped connection has already relinquished its transaction.
		}
	}

	/**
	 * Invalidate cached values and cached misses for options touched by the transaction.
	 */
	private function invalidate(): void {
		if ( $this->changed ) {
			wp_cache_delete( 'notoptions', 'options' );
			foreach ( $this->changed as $name => $_ ) {
				wp_cache_delete( $name, 'options' );
			}
		}
	}
}
