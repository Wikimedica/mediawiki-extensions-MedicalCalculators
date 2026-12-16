<?php

namespace MediaWiki\Extension\MedicalCalculators\Definition;

use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionParser;

/**
 * Validates the reference tables of a definition and the way expressions
 * consult them with lookup(table, column, key).
 *
 * A table is a list of rows of numbers. Its first column is the key the
 * table is consulted by: it grows from one row to the next, and lookup()
 * interpolates between two rows.
 */
class TableValidator {

	public const MAX_TABLES = 20;
	public const MAX_COLUMNS = 20;
	public const MAX_ROWS = 2000;

	private const KEYS = [ 'name', 'columns', 'rows' ];

	/**
	 * @param mixed $tables The "tables" of a definition.
	 * @return array{0:array[],1:array[]} The normalised tables and the
	 *   errors, as [ message key suffix, parameters… ].
	 */
	public static function validate( $tables ): array {
		if ( !is_array( $tables ) || !array_is_list( $tables ) ) {
			return [ [], [ [ 'invalid', 'definition', 'tables' ] ] ];
		}
		if ( count( $tables ) > self::MAX_TABLES ) {
			return [ [], [ [ 'too-many', 'tables', (string)self::MAX_TABLES ] ] ];
		}

		$normalised = [];
		$errors = [];
		$names = [];
		foreach ( $tables as $i => $table ) {
			$where = 'table' . ( $i + 1 );
			if ( !is_array( $table ) ) {
				$errors[] = [ 'invalid', 'tables', (string)( $i + 1 ) ];
				continue;
			}
			foreach ( array_diff( array_keys( $table ), self::KEYS ) as $key ) {
				$errors[] = [ 'unknown-property', $where, (string)$key ];
			}

			$name = $table['name'] ?? null;
			if ( !is_string( $name ) || $name === '' ) {
				$errors[] = [ 'missing', $where, 'name' ];
				$name = '';
			} elseif ( !ExpressionParser::isValidVariableName( $name ) ) {
				$errors[] = [ 'name', $where, $name ];
			} elseif ( isset( $names[$name] ) ) {
				$errors[] = [ 'table-duplicate', $where, $name ];
			}
			$names[$name] = true;

			$columns = $table['columns'] ?? null;
			if ( !is_array( $columns ) || !array_is_list( $columns ) || count( $columns ) < 2
				|| count( $columns ) > self::MAX_COLUMNS || count( array_unique( $columns ) ) !== count( $columns )
				|| array_filter( $columns, static fn ( $column ) => !is_string( $column )
					|| !ExpressionParser::isValidVariableName( $column ) )
			) {
				$errors[] = [ 'table-columns', $where ];
				continue;
			}

			$rows = $table['rows'] ?? null;
			if ( !is_array( $rows ) || !array_is_list( $rows ) || count( $rows ) < 2 ) {
				$errors[] = [ 'table-rows', $where ];
				continue;
			}
			if ( count( $rows ) > self::MAX_ROWS ) {
				$errors[] = [ 'too-many', $where, (string)self::MAX_ROWS ];
				continue;
			}

			$normalisedRows = [];
			$previous = null;
			foreach ( $rows as $k => $row ) {
				if ( !is_array( $row ) || !array_is_list( $row ) || count( $row ) !== count( $columns )
					|| array_filter( $row, static fn ( $value ) => !( is_int( $value ) || is_float( $value ) )
						|| !is_finite( (float)$value ) )
				) {
					$errors[] = [ 'table-row', $where, (string)( $k + 1 ), (string)count( $columns ) ];
					continue 2;
				}
				$row = array_map( 'floatval', $row );
				if ( $previous !== null && $row[0] <= $previous ) {
					$errors[] = [ 'table-order', $where, (string)( $k + 1 ), $columns[0] ];
					continue 2;
				}
				$previous = $row[0];
				$normalisedRows[] = $row;
			}

			$normalised[] = [ 'name' => $name, 'columns' => $columns, 'rows' => $normalisedRows ];
		}

		return [ $normalised, $errors ];
	}

	/**
	 * Check every lookup() of an expression: its first two arguments are
	 * the bare names of a table and of one of its columns.
	 *
	 * @param string $where
	 * @param array $node Syntax tree.
	 * @param array[] $tables Normalised tables.
	 * @return array[] Errors.
	 */
	public static function checkLookups( string $where, array $node, array $tables ): array {
		$errors = [];
		switch ( $node[0] ) {
			case 'neg':
			case 'not':
				return self::checkLookups( $where, $node[1], $tables );
			case 'bin':
				return array_merge(
					self::checkLookups( $where, $node[2], $tables ),
					self::checkLookups( $where, $node[3], $tables )
				);
			case 'call':
				$arguments = $node[2];
				if ( $node[1] === ExpressionParser::LOOKUP ) {
					[ $table, $column ] = $arguments;
					$arguments = [ $arguments[2] ];
					$columns = $table[0] === 'var'
						? ( array_column( $tables, 'columns', 'name' )[$table[1]] ?? null )
						: null;
					if ( $table[0] !== 'var' || $column[0] !== 'var' ) {
						$errors[] = [ 'lookup-syntax', $where ];
					} elseif ( $columns === null ) {
						$errors[] = [ 'lookup-table', $where, $table[1] ];
					} elseif ( !in_array( $column[1], $columns, true ) ) {
						$errors[] = [ 'lookup-column', $where, $table[1], $column[1] ];
					}
				}
				foreach ( $arguments as $argument ) {
					$errors = array_merge( $errors, self::checkLookups( $where, $argument, $tables ) );
				}
		}
		return $errors;
	}

	/**
	 * The tables as the expression evaluator reads them.
	 *
	 * @param array[] $tables Normalised tables.
	 * @return array<string,array> Table name => [ 'columns' => column name => index, 'rows' => rows ]
	 */
	public static function index( array $tables ): array {
		$index = [];
		foreach ( $tables as $table ) {
			$index[$table['name']] = [ 'columns' => array_flip( $table['columns'] ), 'rows' => $table['rows'] ];
		}
		return $index;
	}
}
