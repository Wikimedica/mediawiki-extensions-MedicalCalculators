<?php

namespace MediaWiki\Extension\MedicalCalculators\Definition;

use MediaWiki\Extension\MedicalCalculators\Calculator;
use MediaWiki\Extension\MedicalCalculators\Expression\DateMath;
use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionException;
use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionParser;

/**
 * Validates a calculator definition against version 1 of the schema
 * (docs/schema-v1.json), fills in the defaults and runs the embedded tests.
 *
 * Validation is strict: an unknown property is an error, because a mistyped
 * property silently ignored (a range bound, a hard limit) would change what
 * a clinical tool computes.
 *
 * Errors are reported as [ message key suffix, parameters… ]; the full
 * message key is "medicalcalculators-error-" followed by the suffix. Places
 * are named the way template parameters are (input2, output1_range3) since
 * that is what authors edit.
 */
class DefinitionValidator {

	public const UNIT_SYSTEMS = [ 'si', 'us' ];
	public const INPUT_TYPES = [ 'number', 'boolean', 'choice', 'date' ];
	public const RANGE_LEVELS = [ 'neutral', 'good', 'warning', 'danger' ];
	public const MAX_DECIMALS = 10;

	/** Decimals of an output that does not say: a sum of points is a whole number. */
	private const DEFAULT_DECIMALS_SCORE = 0;
	private const DEFAULT_DECIMALS_FORMULA = 1;

	private const ID_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
	/** The identifier must fit, with its prefix, in the name of a page property (60 bytes). */
	private const ID_MAX_LENGTH = 50;

	/** A language code as MediaWiki writes them: "fr", "pt-br", "zh-hans". */
	private const LANGUAGE_PATTERN = '/^[a-z]{2,3}(?:-[a-z0-9]+)*$/';

	/**
	 * Upper bounds of a definition. Every test is run on every formula each
	 * time a page is parsed, so the work grows with their product: without
	 * bounds, one preview could keep a server process busy for minutes.
	 * The length of an expression also bounds how deep it nests, which the
	 * JavaScript engine tolerates far less than PHP.
	 */
	public const MAX_EXPRESSION_LENGTH = 1000;
	public const MAX_ITEMS = [ 'inputs' => 100, 'outputs' => 50, 'tests' => 200 ];

	private const ROOT_KEYS = [ 'schema', 'id', 'title', 'description', 'notes', 'method', 'references', 'tables', 'inputs', 'outputs', 'tests' ];
	private const INPUT_KEYS = [
		'number' => [
			'name', 'type', 'label', 'help', 'heading', 'showIf', 'repeat', 'codes', 'units', 'min', 'max', 'warnMin',
			'warnMax', 'bands',
		],
		'boolean' => [ 'name', 'type', 'label', 'help', 'heading', 'showIf', 'repeat', 'codes', 'points' ],
		'choice' => [ 'name', 'type', 'label', 'help', 'heading', 'showIf', 'repeat', 'codes', 'options' ],
		'date' => [ 'name', 'type', 'label', 'help', 'heading', 'showIf', 'repeat', 'codes' ],
	];
	public const OUTPUT_TYPES = [ 'number', 'text', 'date' ];
	private const DATE_OUTPUT_KEYS = [ 'name', 'type', 'label', 'formula', 'hidden', 'inline', 'codes' ];
	private const TEXT_OUTPUT_KEYS = [ 'name', 'type', 'label', 'hidden', 'ranges', 'codes' ];
	/** Suffix of the variable holding the points a banded number is worth. */
	public const POINTS_SUFFIX = '_points';
	private const OUTPUT_KEYS = [ 'name', 'type', 'label', 'formula', 'decimals', 'hidden', 'hideValue', 'inline', 'units', 'ranges', 'codes' ];

	/** @var array[] */
	private array $errors = [];

	/** @var array[] The reference tables of the definition, once validated. */
	private array $tables = [];

	/** @var array<string,string> Name of each repeated input => name of its group. */
	private array $repeated = [];

	/** @var array<string,string> Name of each variable an expression uses => where it is first used. */
	private array $used = [];

	/** @var string|null Group of the input validated last. */
	private ?string $lastRepeat = null;

	private ExpressionParser $parser;

	public function __construct( private readonly string $contentLanguage ) {
		$this->parser = new ExpressionParser();
	}

	/**
	 * @param mixed $definition Decoded definition.
	 * @return array{0:array|null,1:array[]} The normalised definition (null
	 *   when there are errors) and the errors.
	 */
	public function validate( $definition ): array {
		$this->errors = [];
		$this->repeated = [];
		$this->lastRepeat = null;
		$this->used = [];

		if ( !is_array( $definition ) || ( $definition && array_is_list( $definition ) ) ) {
			return [ null, [ [ 'not-object' ] ] ];
		}
		if ( ( $definition['schema'] ?? null ) !== 1 ) {
			return [ null, [ [ 'schema', self::describe( $definition['schema'] ?? null ) ] ] ];
		}
		$this->checkKeys( 'definition', $definition, self::ROOT_KEYS );

		$normalised = [ 'schema' => 1 ];

		$id = $definition['id'] ?? null;
		if ( !is_string( $id ) || $id === '' ) {
			$this->errors[] = [ 'missing', 'definition', 'id' ];
		} elseif ( !preg_match( self::ID_PATTERN, $id ) || strlen( $id ) > self::ID_MAX_LENGTH ) {
			$this->errors[] = [ 'id', $id ];
		} else {
			$normalised['id'] = $id;
		}

		$this->text( $normalised, $definition, 'definition', 'title', true );
		$this->text( $normalised, $definition, 'definition', 'description', false );
		$this->text( $normalised, $definition, 'definition', 'notes', false );
		$this->text( $normalised, $definition, 'definition', 'method', false );
		$this->text( $normalised, $definition, 'definition', 'references', false );

		// Reference tables come first: any expression may consult them.
		$this->tables = [];
		if ( isset( $definition['tables'] ) ) {
			[ $this->tables, $tableErrors ] = TableValidator::validate( $definition['tables'] );
			$this->errors = array_merge( $this->errors, $tableErrors );
			$normalised['tables'] = $this->tables;
		}

		// Name => type for inputs, name => 'output' for outputs.
		$names = [];

		$normalised['inputs'] = [];
		foreach ( $this->items( $definition, 'inputs' ) as $i => $input ) {
			$normalised['inputs'][] = $this->input( 'input' . ( $i + 1 ), $input, $names );
		}

		$normalised['outputs'] = [];
		foreach ( $this->items( $definition, 'outputs' ) as $i => $output ) {
			$normalised['outputs'][] = $this->output( 'output' . ( $i + 1 ), $output, $names );
		}
		if ( $normalised['outputs'] && !array_filter( $normalised['outputs'], static fn ( $o ) => !$o['hidden'] ) ) {
			$this->errors[] = [ 'no-visible-output' ];
		}

		// The variable of a checkbox is its points when it is ticked and 0
		// otherwise. One worth 0 points is thus 0 either way: a formula or a
		// condition that reads it would never see it ticked.
		foreach ( $normalised['inputs'] as $i => $input ) {
			if ( $input['type'] === 'boolean' && isset( $input['points'] ) && $input['points'] == 0 && isset( $this->used[$input['name']] ) ) {
				$this->errors[] = [ 'zero-points-used', 'input' . ( $i + 1 ), $input['name'], $this->used[$input['name']] ];
			}
		}

		$normalised['tests'] = [];
		foreach ( $this->items( $definition, 'tests' ) as $i => $test ) {
			$normalised['tests'][] = $this->test( $i + 1, $test, $normalised );
		}

		if ( !$this->errors ) {
			$this->runTests( $normalised );
		}

		return $this->errors ? [ null, $this->errors ] : [ $normalised, [] ];
	}

	/**
	 * A required, non-empty list of objects.
	 *
	 * @return array[]
	 */
	private function items( array $definition, string $key ): array {
		$list = $definition[$key] ?? null;
		if ( !is_array( $list ) || !$list || !array_is_list( $list ) ) {
			$this->errors[] = [ 'empty-list', $key ];
			return [];
		}
		if ( count( $list ) > self::MAX_ITEMS[$key] ) {
			$this->errors[] = [ 'too-many', $key, (string)self::MAX_ITEMS[$key] ];
			return [];
		}
		foreach ( $list as $i => $item ) {
			if ( !is_array( $item ) ) {
				$this->errors[] = [ 'invalid', $key, (string)( $i + 1 ) ];
				return [];
			}
		}
		return $list;
	}

	private function input( string $where, array $input, array &$names ): array {
		$type = $input['type'] ?? 'number';
		if ( !in_array( $type, self::INPUT_TYPES, true ) ) {
			$this->errors[] = [ 'invalid', $where, 'type' ];
			$type = 'number';
		}
		$this->checkKeys( $where, $input, self::INPUT_KEYS[$type] );

		// The condition of an input may only use the inputs that precede it.
		$scope = $names;
		$normalised = [ 'name' => $this->name( $where, $input, $names, $type ), 'type' => $type ];
		$this->text( $normalised, $input, $where, 'label', true );
		$this->text( $normalised, $input, $where, 'help', false );
		$this->text( $normalised, $input, $where, 'heading', false );
		$this->codes( $normalised, $input, $where );

		$this->repeat( $normalised, $input, $where );

		if ( isset( $input['showIf'] ) ) {
			if ( !is_string( $input['showIf'] ) ) {
				$this->errors[] = [ 'invalid', $where, 'showIf' ];
			} elseif ( $this->expression( $where, $input['showIf'], $scope ) ) {
				$normalised['showIf'] = $input['showIf'];
			}
		}

		if ( $type === 'number' ) {
			$this->units( $normalised, $input, $where, false );
			foreach ( [ 'min', 'max', 'warnMin', 'warnMax' ] as $key ) {
				$this->number( $normalised, $input, $where, $key );
			}
			foreach ( [ [ 'min', 'max' ], [ 'warnMin', 'warnMax' ], [ 'min', 'warnMax' ], [ 'warnMin', 'max' ] ] as [ $low, $high ] ) {
				if ( isset( $normalised[$low], $normalised[$high] ) && $normalised[$low] >= $normalised[$high] ) {
					$this->errors[] = [ 'min-max', $where ];
					break;
				}
			}
			if ( isset( $input['bands'] ) ) {
				$this->bands( $normalised, $input['bands'], $where, $names );
			}
		} elseif ( $type === 'boolean' ) {
			$this->number( $normalised, $input, $where, 'points' );
			$normalised['points'] ??= 1.0;
		} elseif ( $type === 'choice' ) {
			$options = $input['options'] ?? null;
			if ( !is_array( $options ) || !array_is_list( $options ) || count( $options ) < 2 ) {
				$this->errors[] = [ 'options', $where ];
				$options = [];
			}
			$normalised['options'] = [];
			foreach ( $options as $k => $option ) {
				$optionWhere = $where . '_option' . ( $k + 1 );
				if ( !is_array( $option ) ) {
					$this->errors[] = [ 'invalid', $where, 'options' ];
					continue;
				}
				$this->checkKeys( $optionWhere, $option, [ 'label', 'points' ] );
				$normalisedOption = [];
				$this->text( $normalisedOption, $option, $optionWhere, 'label', true );
				$this->number( $normalisedOption, $option, $optionWhere, 'points', true );
				$normalised['options'][] = $normalisedOption;
			}
		}

		return $normalised;
	}

	/**
	 * A repeated input belongs to a group of consecutive inputs the reader
	 * can add rows of (one row per drug, per lesion…). Its value is a list,
	 * which formulas reach through sum(), mean(), count(), smallest() and
	 * largest().
	 */
	private function repeat( array &$normalised, array $input, string $where ): void {
		$group = $input['repeat'] ?? null;
		$previous = $this->lastRepeat;
		$this->lastRepeat = null;
		if ( $group === null ) {
			return;
		}
		if ( !is_string( $group ) || !ExpressionParser::isValidVariableName( $group ) ) {
			$this->errors[] = [ 'invalid', $where, 'repeat' ];
			return;
		}
		// A row is laid out and filled in as a whole: nothing in it is
		// conditional, and points by band have no row to be shown in.
		foreach ( [ 'showIf', 'bands' ] as $key ) {
			if ( isset( $input[$key] ) ) {
				$this->errors[] = [ 'repeat-unsupported', $where, $key ];
			}
		}
		if ( $group !== $previous && in_array( $group, $this->repeated, true ) ) {
			$this->errors[] = [ 'repeat-split', $where, $group ];
		}

		$normalised['repeat'] = $group;
		$this->lastRepeat = $group;
		if ( $normalised['name'] !== '' ) {
			$this->repeated[$normalised['name']] = $group;
		}
	}

	/**
	 * The points a number is worth, by band: what a score does with a
	 * measured value. They are added to the score like the points of a
	 * choice, and formulas can use them as the variable <name>_points.
	 */
	private function bands( array &$normalised, $bands, string $where, array &$names ): void {
		if ( !is_array( $bands ) || !$bands || !array_is_list( $bands ) ) {
			$this->errors[] = [ 'invalid', $where, 'bands' ];
			return;
		}

		$normalised['bands'] = [];
		foreach ( $bands as $k => $band ) {
			$bandWhere = $where . '_band' . ( $k + 1 );
			if ( !is_array( $band ) ) {
				$this->errors[] = [ 'invalid', $where, 'bands' ];
				continue;
			}
			$this->checkKeys( $bandWhere, $band, [ 'max', 'below', 'points' ] );

			$normalisedBand = [];
			if ( isset( $band['max'] ) && isset( $band['below'] ) ) {
				$this->errors[] = [ 'range-bounds', $bandWhere ];
			} elseif ( !isset( $band['max'] ) && !isset( $band['below'] ) ) {
				if ( $k !== count( $bands ) - 1 ) {
					$this->errors[] = [ 'range-unbounded', $bandWhere ];
				}
			} else {
				$this->number( $normalisedBand, $band, $bandWhere, isset( $band['max'] ) ? 'max' : 'below' );
			}
			$this->number( $normalisedBand, $band, $bandWhere, 'points', true );
			$normalised['bands'][] = $normalisedBand;
		}
		$this->thresholds( $where . '_band', $bands );

		$pointsName = $normalised['name'] . self::POINTS_SUFFIX;
		if ( $normalised['name'] !== '' ) {
			if ( isset( $names[$pointsName] ) ) {
				$this->errors[] = [ 'duplicate-name', $where, $pointsName ];
			} else {
				$names[$pointsName] = 'points';
			}
		}
	}

	/**
	 * An output whose result is a text chosen by conditions: the first range
	 * whose "when" expression is true. Its value, for tests and for the
	 * outputs that follow, is the number of that range.
	 */
	private function textOutput( string $where, array $output, array &$names ): array {
		$this->checkKeys( $where, $output, self::TEXT_OUTPUT_KEYS );

		$scope = $names;
		$normalised = [ 'name' => $this->name( $where, $output, $names, 'output' ), 'type' => 'text' ];
		$this->text( $normalised, $output, $where, 'label', true );
		$this->codes( $normalised, $output, $where );
		$normalised['decimals'] = 0;
		if ( isset( $output['hidden'] ) && !is_bool( $output['hidden'] ) ) {
			$this->errors[] = [ 'invalid', $where, 'hidden' ];
		}
		$normalised['hidden'] = ( $output['hidden'] ?? false ) === true;
		$normalised['hideValue'] = true;

		$ranges = $output['ranges'] ?? null;
		if ( !is_array( $ranges ) || !$ranges || !array_is_list( $ranges ) ) {
			$this->errors[] = [ 'missing', $where, 'ranges' ];
			$ranges = [];
		}
		$normalised['ranges'] = [];
		foreach ( $ranges as $k => $range ) {
			$rangeWhere = $where . '_range' . ( $k + 1 );
			if ( !is_array( $range ) ) {
				$this->errors[] = [ 'invalid', $where, 'ranges' ];
				continue;
			}
			$this->checkKeys( $rangeWhere, $range, [ 'when', 'label', 'level' ] );

			$normalisedRange = [];
			if ( isset( $range['when'] ) ) {
				if ( !is_string( $range['when'] ) ) {
					$this->errors[] = [ 'invalid', $rangeWhere, 'when' ];
				} elseif ( $this->expression( $rangeWhere, $range['when'], $scope ) ) {
					$normalisedRange['when'] = $range['when'];
				}
			} elseif ( $k !== count( $ranges ) - 1 ) {
				// Only the last range may be the "otherwise" case.
				$this->errors[] = [ 'missing', $rangeWhere, 'when' ];
			}
			$this->text( $normalisedRange, $range, $rangeWhere, 'label', true );
			$this->level( $normalisedRange, $range, $rangeWhere );
			$normalised['ranges'][] = $normalisedRange;
		}

		return $normalised;
	}

	/**
	 * An output displayed as a date: its formula yields a day number, such
	 * as a date entered plus a number of days.
	 */
	private function dateOutput( string $where, array $output, array &$names ): array {
		$this->checkKeys( $where, $output, self::DATE_OUTPUT_KEYS );

		$scope = $names;
		$normalised = [ 'name' => $this->name( $where, $output, $names, 'output' ), 'type' => 'date' ];
		$this->text( $normalised, $output, $where, 'label', true );
		$this->codes( $normalised, $output, $where );

		if ( !isset( $output['formula'] ) ) {
			$this->errors[] = [ 'missing', $where, 'formula' ];
		} elseif ( !is_string( $output['formula'] ) ) {
			$this->errors[] = [ 'invalid', $where, 'formula' ];
		} elseif ( $this->expression( $where, $output['formula'], $scope ) ) {
			$normalised['formula'] = $output['formula'];
		}

		// A date is a whole number of days.
		$normalised['decimals'] = 0;
		if ( isset( $output['hidden'] ) && !is_bool( $output['hidden'] ) ) {
			$this->errors[] = [ 'invalid', $where, 'hidden' ];
		}
		$normalised['hidden'] = ( $output['hidden'] ?? false ) === true;
		$normalised['hideValue'] = false;
		$this->inline( $normalised, $output, $where );

		return $normalised;
	}

	/**
	 * An inline output is displayed on the line of the output before it:
	 * "15 weeks" "and 3 days".
	 */
	private function inline( array &$normalised, array $output, string $where ): void {
		if ( isset( $output['inline'] ) && !is_bool( $output['inline'] ) ) {
			$this->errors[] = [ 'invalid', $where, 'inline' ];
		} elseif ( $output['inline'] ?? false ) {
			$normalised['inline'] = true;
		}
	}

	private function level( array &$normalised, array $range, string $where ): void {
		if ( isset( $range['level'] ) ) {
			if ( in_array( $range['level'], self::RANGE_LEVELS, true ) ) {
				$normalised['level'] = $range['level'];
			} else {
				$this->errors[] = [ 'invalid', $where, 'level' ];
			}
		}
	}

	private function output( string $where, array $output, array &$names ): array {
		$type = $output['type'] ?? 'number';
		if ( !in_array( $type, self::OUTPUT_TYPES, true ) ) {
			$this->errors[] = [ 'invalid', $where, 'type' ];
			$type = 'number';
		}
		if ( $type === 'text' ) {
			return $this->textOutput( $where, $output, $names );
		}
		if ( $type === 'date' ) {
			return $this->dateOutput( $where, $output, $names );
		}
		$this->checkKeys( $where, $output, self::OUTPUT_KEYS );

		// A formula may only use the inputs and the outputs that precede it.
		$scope = $names;
		$normalised = [ 'name' => $this->name( $where, $output, $names, 'output' ), 'type' => 'number' ];
		$this->text( $normalised, $output, $where, 'label', true );
		$this->codes( $normalised, $output, $where );

		if ( isset( $output['formula'] ) ) {
			if ( !is_string( $output['formula'] ) ) {
				$this->errors[] = [ 'invalid', $where, 'formula' ];
			} elseif ( $this->expression( $where, $output['formula'], $scope ) ) {
				$normalised['formula'] = $output['formula'];
			}
		} elseif ( !array_diff( array_diff_key( $scope, $this->repeated ), [ 'number', 'date', 'output' ] ) ) {
			// Repeated inputs are not part of the automatic sum either.
			$this->errors[] = [ 'no-points', $where ];
		}

		$default = isset( $output['formula'] ) ? self::DEFAULT_DECIMALS_FORMULA : self::DEFAULT_DECIMALS_SCORE;
		$normalised['decimals'] = $this->decimals( $where, $output ) ?? $default;

		if ( isset( $output['hidden'] ) && !is_bool( $output['hidden'] ) ) {
			$this->errors[] = [ 'invalid', $where, 'hidden' ];
		}
		$normalised['hidden'] = ( $output['hidden'] ?? false ) === true;

		// A decision rule is read from its interpretation: its number (0 or
		// 1, say) means nothing to the reader. Without ranges there would be
		// nothing left to show.
		if ( isset( $output['hideValue'] ) && !is_bool( $output['hideValue'] ) ) {
			$this->errors[] = [ 'invalid', $where, 'hideValue' ];
		} elseif ( ( $output['hideValue'] ?? false ) && !( $output['ranges'] ?? [] ) ) {
			$this->errors[] = [ 'missing', $where, 'ranges' ];
		}
		$normalised['hideValue'] = ( $output['hideValue'] ?? false ) === true;
		$this->inline( $normalised, $output, $where );

		$this->units( $normalised, $output, $where, true );

		if ( isset( $output['ranges'] ) ) {
			$ranges = $output['ranges'];
			if ( !is_array( $ranges ) || !array_is_list( $ranges ) ) {
				$this->errors[] = [ 'invalid', $where, 'ranges' ];
				$ranges = [];
			}
			// A bound may also refer to the output it interprets.
			$boundScope = $names;
			$normalised['ranges'] = [];
			foreach ( $ranges as $k => $range ) {
				$rangeWhere = $where . '_range' . ( $k + 1 );
				if ( !is_array( $range ) ) {
					$this->errors[] = [ 'invalid', $where, 'ranges' ];
					continue;
				}
				$normalised['ranges'][] = $this->range( $rangeWhere, $range, $boundScope, $k === count( $ranges ) - 1 );
			}
			$this->thresholds( $where . '_range', $ranges );
		}

		return $normalised;
	}

	/**
	 * Check that a list of ranges (or of bands) leaves no value out and
	 * hides none of its items. The first item whose bound holds is the one
	 * that applies, so:
	 * - the last one must have no bound, or a value past it would get no
	 *   interpretation at all, silently;
	 * - bounds must increase, or an item placed after a larger bound could
	 *   never apply.
	 * Only bounds written as numbers can be compared, and only with the
	 * item right before: what an expression is worth is not known here.
	 *
	 * @param string $prefix Place of the items, without their number
	 * @param array $items The items as written in the definition
	 */
	private function thresholds( string $prefix, array $items ): void {
		$previous = null;
		foreach ( $items as $k => $item ) {
			$key = is_array( $item ) ? ( isset( $item['max'] ) ? 'max' : ( isset( $item['below'] ) ? 'below' : null ) ) : null;
			$where = $prefix . ( $k + 1 );
			if ( $key !== null && $k === count( $items ) - 1 ) {
				$this->errors[] = [ 'range-open-end', $where ];
			}
			if ( $key === null || !self::isNumber( $item[$key] ) || isset( $item['max'], $item['below'] ) ) {
				$previous = null;
				continue;
			}
			$bound = (float)$item[$key];
			if ( $previous !== null ) {
				[ $previousKey, $previousBound ] = $previous;
				// "below 5" then "max 5" still leaves the value 5 to the second.
				$empty = $bound < $previousBound
					|| ( $bound == $previousBound && !( $previousKey === 'below' && $key === 'max' ) );
				if ( $empty ) {
					$this->errors[] = [ 'range-order', $where, self::describe( $item[$key] ), self::describe( $items[$k - 1][$previousKey] ) ];
				}
			}
			$previous = [ $key, $bound ];
		}
	}

	private function range( string $where, array $range, array $scope, bool $isLast ): array {
		$this->checkKeys( $where, $range, [ 'max', 'below', 'label', 'level' ] );

		$normalised = [];
		if ( isset( $range['max'] ) && isset( $range['below'] ) ) {
			$this->errors[] = [ 'range-bounds', $where ];
		} elseif ( !isset( $range['max'] ) && !isset( $range['below'] ) ) {
			if ( !$isLast ) {
				$this->errors[] = [ 'range-unbounded', $where ];
			}
		} else {
			$key = isset( $range['max'] ) ? 'max' : 'below';
			$bound = $range[$key];
			if ( is_string( $bound ) ) {
				if ( $this->expression( $where, $bound, $scope ) ) {
					$normalised[$key] = $bound;
				}
			} elseif ( self::isNumber( $bound ) ) {
				$normalised[$key] = (float)$bound;
			} else {
				$this->errors[] = [ 'invalid', $where, $key ];
			}
		}

		$this->text( $normalised, $range, $where, 'label', true );
		$this->level( $normalised, $range, $where );
		return $normalised;
	}

	private function test( int $number, array $test, array $definition ): array {
		$this->checkKeys( 'test' . $number, $test, [ 'inputs', 'expect' ] );

		$inputs = [];
		foreach ( $definition['inputs'] as $input ) {
			$inputs[$input['name'] ?? ''] = $input;
		}
		$outputs = [];
		foreach ( $definition['outputs'] as $output ) {
			$outputs[$output['name'] ?? ''] = $output;
		}

		$normalised = [ 'inputs' => [], 'expect' => [] ];

		$values = $test['inputs'] ?? [];
		if ( !is_array( $values ) ) {
			$this->errors[] = [ 'invalid', 'test' . $number, 'inputs' ];
			$values = [];
		}
		foreach ( $values as $name => $value ) {
			// The day the test is deemed to run on, given like a date input.
			$input = $name === ExpressionParser::TODAY
				? [ 'name' => $name, 'type' => 'date' ]
				: ( $inputs[$name] ?? null );
			if ( $input === null ) {
				$this->errors[] = [ 'test-input', (string)$number, (string)$name ];
				continue;
			}
			// One value per row of a repeated input.
			$rows = !isset( $input['repeat'] ) ? [ $value ]
				: ( is_array( $value ) && $value && array_is_list( $value ) ? $value : [ null ] );
			foreach ( $rows as $k => $row ) {
				$rows[$k] = $this->testValue( $input['type'], $row );
				if ( $rows[$k] === null || !$this->isAcceptedTestValue( $input, $rows[$k] ) ) {
					$this->errors[] = [ 'test-value', (string)$number, (string)$name ];
					continue 2;
				}
			}
			$normalised['inputs'][$name] = isset( $input['repeat'] ) ? $rows : $rows[0];
		}

		$expect = $test['expect'] ?? null;
		if ( !is_array( $expect ) || !$expect ) {
			$this->errors[] = [ 'missing', 'test' . $number, 'expect' ];
			$expect = [];
		}
		foreach ( $expect as $name => $value ) {
			$output = $outputs[$name] ?? null;
			if ( $output === null ) {
				$this->errors[] = [ 'test-output', (string)$number, (string)$name ];
				continue;
			}
			$type = $output['type'] ?? 'number';
			$value = $this->testValue( $type, $value );
			if ( $value === null || (
				// A text output is expected by the number of its range.
				$type === 'text'
				&& ( $value != (int)$value || $value < 1 || $value > count( $output['ranges'] ?? [] ) )
			) ) {
				$this->errors[] = [ 'test-value', (string)$number, (string)$name ];
			} else {
				$normalised['expect'][$name] = $value;
			}
		}

		return $normalised;
	}

	/**
	 * A value of a test: a date is written YYYY-MM-DD and becomes its day
	 * number, anything else is a number.
	 *
	 * @param string $type Type of the input or output.
	 * @param mixed $value
	 * @return float|null Null when the value is not of that type.
	 */
	private function testValue( string $type, $value ): ?float {
		if ( $type === 'date' ) {
			$days = is_string( $value ) ? DateMath::parse( $value ) : null;
			return $days === null ? null : (float)$days;
		}
		return self::isNumber( $value ) ? (float)$value : null;
	}

	/**
	 * A test may only use values a reader could enter: within the hard
	 * limits of a number, 0 or 1 for a boolean, the points of an existing
	 * option for a choice.
	 */
	private function isAcceptedTestValue( array $input, float $value ): bool {
		switch ( $input['type'] ) {
			case 'boolean':
				return $value == 0 || $value == 1;
			case 'choice':
				return in_array( $value, array_column( $input['options'], 'points' ) );
			default:
				return ( !isset( $input['min'] ) || $value >= $input['min'] )
					&& ( !isset( $input['max'] ) || $value <= $input['max'] );
		}
	}

	private function runTests( array $definition ): void {
		try {
			$failures = ( new Calculator( $definition ) )->runTests();
		} catch ( ExpressionException $e ) {
			// Cannot happen: every expression has been parsed above.
			$this->errors[] = [ 'expression', 'definition', '', $e->getMessage() ];
			return;
		}

		$dates = [];
		foreach ( $definition['outputs'] as $output ) {
			$dates[$output['name']] = $output['type'] === 'date';
		}
		foreach ( $failures as $failure ) {
			$describe = static fn ( $value ) => $dates[$failure['output']]
				? DateMath::format( $value )
				: self::describe( $value );
			$this->errors[] = $failure['actual'] === null
				? [ 'test-no-result', (string)$failure['test'], $failure['output'], $describe( $failure['expected'] ) ]
				: [
					'test-failed',
					(string)$failure['test'],
					$failure['output'],
					$describe( $failure['expected'] ),
					$describe( $failure['actual'] ),
				];
		}
	}

	/** Validate a variable name and register it. */
	private function name( string $where, array $item, array &$names, string $kind ): string {
		$name = $item['name'] ?? null;
		if ( !is_string( $name ) || $name === '' ) {
			$this->errors[] = [ 'missing', $where, 'name' ];
			return '';
		}
		if ( !ExpressionParser::isValidVariableName( $name ) ) {
			$this->errors[] = [ 'name', $where, $name ];
		} elseif ( isset( $names[$name] ) ) {
			$this->errors[] = [ 'duplicate-name', $where, $name ];
		} else {
			$names[$name] = $kind;
		}
		return $name;
	}

	/**
	 * Parse an expression and check that it only uses known variables.
	 *
	 * @param string $where
	 * @param string $expression
	 * @param array<string,string> $scope Known variable names as keys.
	 * @return bool Whether the expression is valid.
	 */
	private function expression( string $where, string $expression, array $scope ): bool {
		if ( strlen( $expression ) > self::MAX_EXPRESSION_LENGTH ) {
			$this->errors[] = [ 'expression-too-long', $where, (string)self::MAX_EXPRESSION_LENGTH ];
			return false;
		}
		// The comma separates the arguments of a function and the decimal
		// separator is the point. "round(x * 0,5)", written with a French
		// decimal comma, would otherwise be accepted and mean "x * 0 rounded
		// to 5 decimals". Two arguments take a space: "max(0, 5)". The digits
		// that end a name ("max(sbp2,1)") or a decimal number are left alone.
		if ( preg_match( '/(?<![a-z0-9_.])\d+,\d+/', $expression, $match ) ) {
			$this->errors[] = [ 'decimal-comma', $where, $expression, $match[0] ];
			return false;
		}
		try {
			$tree = $this->parser->parse( $expression );
		} catch ( ExpressionException $e ) {
			$this->errors[] = [ 'expression', $where, $expression, $e->getMessage() ];
			return false;
		}

		$valid = true;
		foreach ( ExpressionParser::getVariables( $tree ) as $variable ) {
			if ( !isset( $scope[$variable] ) && $variable !== ExpressionParser::TODAY ) {
				$this->errors[] = [ 'unknown-variable', $where, $variable ];
				$valid = false;
			}
			$this->used[$variable] ??= $where;
		}
		$lookupErrors = TableValidator::checkLookups( $where, $tree, $this->tables );
		$this->errors = array_merge( $this->errors, $lookupErrors );
		return $valid && !$lookupErrors && $this->aggregates( $where, $tree, false );
	}

	/**
	 * Check how an expression uses the repeated inputs: only inside an
	 * aggregate function, which takes the rows of one group and cannot
	 * contain another aggregate.
	 */
	private function aggregates( string $where, array $node, bool $inside ): bool {
		switch ( $node[0] ) {
			case 'var':
				if ( !$inside && isset( $this->repeated[$node[1]] ) ) {
					$this->errors[] = [ 'repeat-outside', $where, $node[1] ];
					return false;
				}
				return true;
			case 'neg':
			case 'not':
				return $this->aggregates( $where, $node[1], $inside );
			case 'bin':
				return $this->aggregates( $where, $node[2], $inside ) && $this->aggregates( $where, $node[3], $inside );
			case 'call':
				if ( in_array( $node[1], ExpressionParser::AGGREGATES, true ) ) {
					$groups = [];
					foreach ( ExpressionParser::getVariables( $node[2][0] ) as $variable ) {
						if ( isset( $this->repeated[$variable] ) ) {
							$groups[$this->repeated[$variable]] = true;
						}
					}
					if ( $inside || count( $groups ) !== 1 ) {
						$this->errors[] = [ 'aggregate', $where, $node[1] ];
						return false;
					}
					$inside = true;
				}
				// The table and the column of a lookup are names, not variables.
				$arguments = $node[1] === ExpressionParser::LOOKUP ? array_slice( $node[2], 2 ) : $node[2];
				foreach ( $arguments as $argument ) {
					if ( !$this->aggregates( $where, $argument, $inside ) ) {
						return false;
					}
				}
				return true;
		}
		return true;
	}

	/**
	 * A text is a map of language code => non-empty string, with at least the
	 * wiki's content language.
	 */
	private function text( array &$normalised, array $item, string $where, string $key, bool $required ): void {
		$text = $item[$key] ?? null;
		if ( $text === null ) {
			if ( $required ) {
				$this->errors[] = [ 'missing', $where, $key ];
			}
			return;
		}

		$valid = is_array( $text ) && $text;
		foreach ( $valid ? $text : [] as $language => $string ) {
			if ( !is_string( $language ) || !preg_match( self::LANGUAGE_PATTERN, $language )
				|| !is_string( $string ) || trim( $string ) === ''
			) {
				$valid = false;
			}
		}
		if ( !$valid ) {
			$this->errors[] = [ 'invalid', $where, $key ];
		} elseif ( !isset( $text[$this->contentLanguage] ) ) {
			$this->errors[] = [ 'text-language', $where, $key, $this->contentLanguage ];
		} else {
			$normalised[$key] = $text;
		}
	}

	private function number( array &$normalised, array $item, string $where, string $key, bool $required = false ): void {
		if ( !isset( $item[$key] ) ) {
			if ( $required ) {
				$this->errors[] = [ 'missing', $where, $key ];
			}
			return;
		}
		if ( !self::isNumber( $item[$key] ) ) {
			$this->errors[] = [ 'invalid', $where, $key ];
			return;
		}
		$normalised[$key] = (float)$item[$key];
	}

	private function decimals( string $where, array $item ): ?int {
		if ( !isset( $item['decimals'] ) ) {
			return null;
		}
		$decimals = $item['decimals'];
		if ( !is_int( $decimals ) || $decimals < 0 || $decimals > self::MAX_DECIMALS ) {
			$this->errors[] = [ 'invalid', $where, 'decimals' ];
			return null;
		}
		return $decimals;
	}

	/**
	 * Units of an input or output. The first one is the canonical unit, the
	 * one formulas work in; the others convert to it with
	 * canonical = displayed × factor + offset.
	 */
	private function units( array &$normalised, array $item, string $where, bool $isOutput ): void {
		if ( !isset( $item['units'] ) ) {
			return;
		}
		$units = $item['units'];
		if ( !is_array( $units ) || !$units || !array_is_list( $units ) ) {
			$this->errors[] = [ 'invalid', $where, 'units' ];
			return;
		}

		$allowed = [ 'code', 'system', 'factor', 'offset' ];
		if ( $isOutput ) {
			$allowed[] = 'decimals';
		}

		$normalised['units'] = [];
		$codes = [];
		foreach ( $units as $k => $unit ) {
			$unitWhere = $where . '_unit' . ( $k === 0 ? '' : $k + 1 );
			if ( !is_array( $unit ) ) {
				$this->errors[] = [ 'invalid', $where, 'units' ];
				continue;
			}
			$this->checkKeys( $unitWhere, $unit, $allowed );

			$normalisedUnit = [];
			$code = $unit['code'] ?? null;
			if ( !is_string( $code ) || trim( $code ) === '' ) {
				$this->errors[] = [ 'missing', $unitWhere, 'code' ];
			} elseif ( isset( $codes[$code] ) ) {
				$this->errors[] = [ 'invalid', $unitWhere, 'code' ];
			} else {
				$codes[$code] = true;
				$normalisedUnit['code'] = $code;
			}

			if ( isset( $unit['system'] ) ) {
				if ( in_array( $unit['system'], self::UNIT_SYSTEMS, true ) ) {
					$normalisedUnit['system'] = $unit['system'];
				} else {
					$this->errors[] = [ 'invalid', $unitWhere, 'system' ];
				}
			}

			$this->number( $normalisedUnit, $unit, $unitWhere, 'factor' );
			$this->number( $normalisedUnit, $unit, $unitWhere, 'offset' );
			$normalisedUnit['factor'] ??= 1.0;
			$normalisedUnit['offset'] ??= 0.0;
			if ( $normalisedUnit['factor'] == 0 ) {
				$this->errors[] = [ 'invalid', $unitWhere, 'factor' ];
			}
			if ( $k === 0 && ( $normalisedUnit['factor'] != 1 || $normalisedUnit['offset'] != 0 ) ) {
				$this->errors[] = [ 'unit-canonical', $where ];
			}

			if ( $isOutput ) {
				$decimals = $this->decimals( $unitWhere, $unit );
				if ( $decimals !== null ) {
					$normalisedUnit['decimals'] = $decimals;
				}
			}

			$normalised['units'][] = $normalisedUnit;
		}
	}

	/** Terminology codes (LOINC, SNOMED CT…), kept for FHIR consumers. */
	private function codes( array &$normalised, array $item, string $where ): void {
		if ( !isset( $item['codes'] ) ) {
			return;
		}
		$codes = $item['codes'];
		$valid = is_array( $codes ) && $codes && array_is_list( $codes );
		foreach ( $valid ? $codes : [] as $code ) {
			if ( !is_array( $code )
				|| count( $code ) !== 2
				|| !is_string( $code['system'] ?? null ) || $code['system'] === ''
				|| !is_string( $code['code'] ?? null ) || $code['code'] === ''
			) {
				$valid = false;
			}
		}
		if ( $valid ) {
			$normalised['codes'] = $codes;
		} else {
			$this->errors[] = [ 'invalid', $where, 'codes' ];
		}
	}

	private function checkKeys( string $where, array $item, array $allowed ): void {
		foreach ( array_keys( $item ) as $key ) {
			// A null value is the same as an absent property.
			if ( $item[$key] !== null && !in_array( $key, $allowed, true ) ) {
				$this->errors[] = [ 'unknown-property', $where, (string)$key ];
			}
		}
	}

	private static function isNumber( $value ): bool {
		return ( is_int( $value ) || is_float( $value ) ) && is_finite( (float)$value );
	}

	private static function describe( $value ): string {
		if ( is_float( $value ) || is_int( $value ) ) {
			// 447 rather than 447.0, and 93.3 whatever the precision PHP is configured with.
			return rtrim( rtrim( number_format( (float)$value, 10, '.', '' ), '0' ), '.' );
		}
		return is_scalar( $value ) ? (string)$value : gettype( $value );
	}
}
