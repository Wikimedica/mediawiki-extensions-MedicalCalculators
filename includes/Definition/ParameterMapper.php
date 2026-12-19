<?php

namespace MediaWiki\Extension\MedicalCalculators\Definition;

/**
 * Builds a calculator definition from flat template parameters.
 *
 * Authors fill in the parameters of a wrapper template (input1_label,
 * output1_formula, output1_range2_max…); this class turns them into the
 * nested structure described by docs/schema-v1.json. It only reshapes and
 * parses: checking that the result makes sense is DefinitionValidator's job.
 *
 * Parameters (N and K are 1-based indexes; gaps are allowed):
 *
 *   id, title, description, notes, method, references
 *   testN                        "a=1; b=2 => x=3; y=4"
 *
 *   inputN_name, inputN_type, inputN_label, inputN_help
 *   inputN_heading               starts a group of inputs, up to the next heading
 *   inputN_show_if               expression: the input is only shown when it is true
 *   inputN_repeat                name of a group of consecutive inputs the reader can add rows of;
 *                                in a test, the value of row K is written name#K=value
 *   inputN_bandK_max, inputN_bandK_below, inputN_bandK_points   points a number is worth, by band
 *   inputN_unit, inputN_unit_system
 *   inputN_unitK, inputN_unitK_system, inputN_unitK_factor, inputN_unitK_offset   (K >= 2)
 *   inputN_min, inputN_max, inputN_warn_min, inputN_warn_max
 *   inputN_points
 *   inputN_optionK_label, inputN_optionK_points
 *   inputN_loinc, inputN_snomed
 *
 *   tableN_name, tableN_columns ("age; l; m; s"), tableN_rows (one row per line, values separated
 *                                by semicolons): a reference table, consulted with lookup(table, column, key)
 *
 *   outputN_name, outputN_label, outputN_formula, outputN_decimals, outputN_hidden, outputN_hide_value
 *   outputN_inline               the output is displayed on the line of the output before it
 *   outputN_unit, outputN_unit_system, outputN_unit_decimals
 *   outputN_unitK, outputN_unitK_system, outputN_unitK_factor, outputN_unitK_offset, outputN_unitK_decimals
 *   outputN_rangeK_max, outputN_rangeK_below, outputN_rangeK_label, outputN_rangeK_level
 *   outputN_type                 "text": the output is the first range whose outputN_rangeK_when is true;
 *                                "date": the formula yields a day number, displayed as a date
 *   outputN_loinc, outputN_snomed
 *
 * Text parameters (title, description, notes, label, help) always end with the
 * code of the language they are written in (title_fr, input1_label_fr…); the
 * wiki's content language is required, other languages are translations.
 */
use MediaWiki\Extension\MedicalCalculators\Expression\DateMath;

class ParameterMapper {

	public const SCHEMA_VERSION = 1;

	private const CODE_SYSTEMS = [
		'loinc' => 'http://loinc.org',
		'snomed' => 'http://snomed.info/sct',
	];

	/** Language code every text parameter ends with (title_fr, input1_label_en…). */
	private const LANGUAGE_SUFFIX = '_([a-z]{2,3}(?:-[a-z0-9]+)*)';

	/** Text parameters written without their language code. */
	private const TEXT_WITHOUT_LANGUAGE =
		'/^(?:title|description|notes|method|references|input[0-9]+_(?:label|help|heading|option[0-9]+_label)|output[0-9]+_(?:label|range[0-9]+_label))$/';

	/** A number written with a leading zero, which would stand for the same item as the one without. */
	private const LEADING_ZERO = '/(?:^|_)(?:input|output|test|table|band|option|range|unit)0[0-9]/';

	/** @var array[] Errors as [ message key suffix, parameters… ]. */
	private array $errors = [];

	public function __construct( private readonly string $contentLanguage ) {
	}

	/**
	 * @param array<string|int,string> $parameters Expanded template arguments.
	 * @return array{0:array,1:array[]} The definition and the mapping errors.
	 */
	public function map( array $parameters ): array {
		$this->errors = [];
		$definition = [ 'schema' => self::SCHEMA_VERSION ];
		$items = [ 'input' => [], 'output' => [] ];
		$tables = [];
		$tests = [];

		foreach ( $parameters as $name => $value ) {
			$name = (string)$name;
			$value = trim( (string)$value );
			if ( $value === '' ) {
				// The visual editor leaves empty parameters behind.
				continue;
			}

			if ( preg_match( self::LEADING_ZERO, $name ) ) {
				// "test01" would silently replace "test1".
				$this->errors[] = [ 'param-leading-zero', $name ];
			} elseif ( preg_match( self::TEXT_WITHOUT_LANGUAGE, $name ) ) {
				$this->errors[] = [ 'param-language', $name, $name . '_' . $this->contentLanguage ];
			} elseif ( $name === 'id' ) {
				$definition['id'] = $value;
			} elseif ( preg_match( '/^(title|description|notes|method|references)' . self::LANGUAGE_SUFFIX . '$/', $name, $m ) ) {
				$definition[$m[1]][$m[2]] = $value;
			} elseif ( preg_match( '/^test([0-9]+)$/', $name, $m ) ) {
				$test = $this->parseTest( $name, $value );
				if ( $test !== null ) {
					$tests[(int)$m[1]] = $test;
				}
			} elseif ( preg_match( '/^table([0-9]+)_(name|columns|rows)$/', $name, $m ) ) {
				$tables[(int)$m[1]][$m[2]] = $m[2] === 'name' ? $value
					: ( $m[2] === 'columns' ? self::split( $value ) : $this->parseRows( $name, $value ) );
			} elseif ( preg_match( '/^(input|output)([0-9]+)_(.+)$/', $name, $m ) ) {
				$item = &$items[$m[1]][(int)$m[2]];
				$item ??= [];
				$known = $m[1] === 'input'
					? $this->mapInputField( $item, $m[3], $name, $value )
					: $this->mapOutputField( $item, $m[3], $name, $value );
				unset( $item );
				if ( !$known ) {
					$this->errors[] = [ 'unknown-param', $name ];
				}
			} else {
				$this->errors[] = [ 'unknown-param', $name ];
			}
		}

		foreach ( [ 'input' => 'inputs', 'output' => 'outputs' ] as $prefix => $key ) {
			foreach ( $items[$prefix] as $number => $item ) {
				$items[$prefix][$number] = $this->finishItem( $prefix . $number, $item );
			}
			$definition[$key] = $this->toList( $prefix, $items[$prefix] );
		}
		$definition['tests'] = $this->toList( 'test', $tests );
		if ( $tables ) {
			$definition['tables'] = $this->toList( 'table', $tables );
		}

		return [ $definition, $this->errors ];
	}

	/**
	 * @param string $text "a; b; c"
	 * @return string[]
	 */
	private static function split( string $text ): array {
		return array_map( 'trim', explode( ';', $text ) );
	}

	/**
	 * The rows of a table: one per line, values separated by semicolons.
	 *
	 * @param string $name
	 * @param string $text
	 * @return array[] Rows of numbers; empty on a syntax error.
	 */
	private function parseRows( string $name, string $text ): array {
		$rows = [];
		foreach ( preg_split( '/\R/', $text ) as $k => $line ) {
			if ( trim( $line ) === '' ) {
				continue;
			}
			$row = array_map( [ self::class, 'parseNumber' ], self::split( $line ) );
			if ( in_array( null, $row, true ) ) {
				$this->errors[] = [ 'param-table-row', $name, (string)( $k + 1 ), trim( $line ) ];
				return [];
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Parse a number the way authors write it: a decimal comma and a
	 * typographic minus sign are accepted.
	 */
	public static function parseNumber( string $value ): ?float {
		$value = str_replace( [ ',', "\u{2212}" ], [ '.', '-' ], trim( $value ) );
		if ( !preg_match( '/^[+-]?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/', $value ) ) {
			return null;
		}
		return (float)$value;
	}

	private function mapInputField( array &$input, string $field, string $name, string $value ): bool {
		if ( $this->mapCommonField( $input, $field, $name, $value ) ) {
			return true;
		}

		if ( $field === 'type' ) {
			$input['type'] = $value;
		} elseif ( $field === 'show_if' ) {
			$input['showIf'] = $value;
		} elseif ( $field === 'repeat' ) {
			$input['repeat'] = $value;
		} elseif ( preg_match( '/^band([0-9]+)_(max|below|points)$/', $field, $m ) ) {
			$input['bands'][(int)$m[1]][$m[2]] = $this->number( $name, $value );
		} elseif ( preg_match( '/^(help|heading)' . self::LANGUAGE_SUFFIX . '$/', $field, $m ) ) {
			$input[$m[1]][$m[2]] = $value;
		} elseif ( $field === 'min' || $field === 'max' || $field === 'points' ) {
			$input[$field] = $this->number( $name, $value );
		} elseif ( $field === 'warn_min' ) {
			$input['warnMin'] = $this->number( $name, $value );
		} elseif ( $field === 'warn_max' ) {
			$input['warnMax'] = $this->number( $name, $value );
		} elseif ( preg_match( '/^option([0-9]+)_points$/', $field, $m ) ) {
			$input['options'][(int)$m[1]]['points'] = $this->number( $name, $value );
		} elseif ( preg_match( '/^option([0-9]+)_label' . self::LANGUAGE_SUFFIX . '$/', $field, $m ) ) {
			$input['options'][(int)$m[1]]['label'][$m[2]] = $value;
		} else {
			return false;
		}
		return true;
	}

	private function mapOutputField( array &$output, string $field, string $name, string $value ): bool {
		if ( $this->mapCommonField( $output, $field, $name, $value ) ) {
			return true;
		}

		if ( $field === 'formula' ) {
			$output['formula'] = $value;
		} elseif ( $field === 'type' ) {
			$output['type'] = $value;
		} elseif ( preg_match( '/^range([0-9]+)_when$/', $field, $m ) ) {
			$output['ranges'][(int)$m[1]]['when'] = $value;
		} elseif ( $field === 'decimals' ) {
			$output['decimals'] = $this->integer( $name, $value );
		} elseif ( $field === 'hidden' ) {
			$output['hidden'] = $this->boolean( $name, $value );
		} elseif ( $field === 'hide_value' ) {
			$output['hideValue'] = $this->boolean( $name, $value );
		} elseif ( $field === 'inline' ) {
			$output['inline'] = $this->boolean( $name, $value );
		} elseif ( preg_match( '/^unit([0-9]*)_decimals$/', $field, $m ) ) {
			$output['units'][$m[1] === '' ? 1 : (int)$m[1]]['decimals'] = $this->integer( $name, $value );
		} elseif ( preg_match( '/^range([0-9]+)_(max|below)$/', $field, $m ) ) {
			// A bound is either a number or an expression (if(female, 460, 440)).
			$output['ranges'][(int)$m[1]][$m[2]] = self::parseNumber( $value ) ?? $value;
		} elseif ( preg_match( '/^range([0-9]+)_level$/', $field, $m ) ) {
			$output['ranges'][(int)$m[1]]['level'] = $value;
		} elseif ( preg_match( '/^range([0-9]+)_label' . self::LANGUAGE_SUFFIX . '$/', $field, $m ) ) {
			$output['ranges'][(int)$m[1]]['label'][$m[2]] = $value;
		} else {
			return false;
		}
		return true;
	}

	/** Fields shared by inputs and outputs. */
	private function mapCommonField( array &$item, string $field, string $name, string $value ): bool {
		if ( $field === 'name' ) {
			$item['name'] = $value;
		} elseif ( isset( self::CODE_SYSTEMS[$field] ) ) {
			$item['codes'][] = [ 'system' => self::CODE_SYSTEMS[$field], 'code' => $value ];
		} elseif ( preg_match( '/^label' . self::LANGUAGE_SUFFIX . '$/', $field, $m ) ) {
			$item['label'][$m[1]] = $value;
		} elseif ( preg_match( '/^unit([0-9]*)$/', $field, $m ) ) {
			$item['units'][$m[1] === '' ? 1 : (int)$m[1]]['code'] = $value;
		} elseif ( preg_match( '/^unit([0-9]*)_system$/', $field, $m ) ) {
			$item['units'][$m[1] === '' ? 1 : (int)$m[1]]['system'] = $value;
		} elseif ( preg_match( '/^unit([0-9]+)_(factor|offset)$/', $field, $m ) ) {
			$item['units'][(int)$m[1]][$m[2]] = $this->number( $name, $value );
		} else {
			return false;
		}
		return true;
	}

	/** Turn the index-keyed sub-lists of an input or output into lists. */
	private function finishItem( string $name, array $item ): array {
		foreach ( [ 'units' => 'unit', 'options' => 'option', 'ranges' => 'range', 'bands' => 'band' ] as $key => $prefix ) {
			if ( isset( $item[$key] ) ) {
				$item[$key] = $this->toList( $name . '_' . $prefix, $item[$key] );
			}
		}
		return $item;
	}

	/**
	 * Turn numbered items into a list. They must be numbered from 1 without
	 * a gap: the validator names an item by its place in the list, so that
	 * with "input1" and "input3" alone, an error in "input3" would be
	 * reported as being in "input2".
	 *
	 * @param string $prefix What the parameters of these items start with, such as "input2_option"
	 * @param array $indexed Items by their number
	 */
	private function toList( string $prefix, array $indexed ): array {
		ksort( $indexed );
		foreach ( array_keys( $indexed ) as $place => $number ) {
			if ( $number !== $place + 1 ) {
				$this->errors[] = [ 'param-gap', $prefix . ( $place + 1 ), $prefix . $number ];
				break;
			}
		}
		return array_values( $indexed );
	}

	/**
	 * @param string $name
	 * @param string $value "a=1; b=2 => x=3; y=4"
	 * @return array|null
	 */
	private function parseTest( string $name, string $value ): ?array {
		$sides = explode( '=>', $value );
		if ( count( $sides ) === 2 ) {
			$inputs = $this->parseAssignments( $sides[0] );
			$expect = $this->parseAssignments( $sides[1] );
			if ( $inputs !== null && $expect ) {
				return [ 'inputs' => $inputs, 'expect' => $expect ];
			}
		}
		$this->errors[] = [ 'param-test', $name ];
		return null;
	}

	/**
	 * @param string $text "a=1; b=2"
	 * @return array<string,float|string|array>|null Null on a syntax error.
	 */
	private function parseAssignments( string $text ): ?array {
		$values = [];
		foreach ( explode( ';', $text ) as $assignment ) {
			if ( trim( $assignment ) === '' ) {
				continue;
			}
			$parts = explode( '=', $assignment );
			$number = count( $parts ) === 2 ? self::parseNumber( $parts[1] ) : null;
			// A date (YYYY-MM-DD) is kept as written: the validator knows
			// which inputs and outputs take one.
			if ( $number === null && count( $parts ) === 2 && DateMath::parse( trim( $parts[1] ) ) !== null ) {
				$number = trim( $parts[1] );
			}
			$variable = trim( $parts[0] );
			if ( $number === null || $variable === '' ) {
				return null;
			}
			// name#2 is the value of a repeated input in its second row.
			if ( preg_match( '/^(.+)#([1-9][0-9]*)$/', $variable, $m ) ) {
				if ( isset( $values[$m[1]] ) && !is_array( $values[$m[1]] ) || isset( $values[$m[1]][(int)$m[2]] ) ) {
					return null;
				}
				$values[$m[1]][(int)$m[2]] = $number;
			} elseif ( isset( $values[$variable] ) ) {
				return null;
			} else {
				$values[$variable] = $number;
			}
		}

		foreach ( $values as $variable => $rows ) {
			if ( is_array( $rows ) ) {
				ksort( $rows );
				// Rows are numbered from 1 without a gap.
				if ( array_keys( $rows ) !== range( 1, count( $rows ) ) ) {
					return null;
				}
				$values[$variable] = array_values( $rows );
			}
		}
		return $values;
	}

	private function number( string $name, string $value ): ?float {
		$number = self::parseNumber( $value );
		if ( $number === null ) {
			$this->errors[] = [ 'param-number', $name, $value ];
		}
		return $number;
	}

	private function integer( string $name, string $value ): ?int {
		if ( !preg_match( '/^[0-9]+$/', $value ) ) {
			$this->errors[] = [ 'param-number', $name, $value ];
			return null;
		}
		return (int)$value;
	}

	private function boolean( string $name, string $value ): ?bool {
		$value = strtolower( $value );
		if ( in_array( $value, [ '1', 'yes', 'true', 'oui' ], true ) ) {
			return true;
		}
		if ( in_array( $value, [ '0', 'no', 'false', 'non' ], true ) ) {
			return false;
		}
		$this->errors[] = [ 'param-boolean', $name, $value ];
		return null;
	}
}
