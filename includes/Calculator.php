<?php

namespace MediaWiki\Extension\MedicalCalculators;

use MediaWiki\Extension\MedicalCalculators\Definition\TableValidator;
use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionEvaluator;
use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionException;
use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionParser;

/**
 * Computes the outputs of a calculator from the values of its inputs.
 *
 * Works on a definition already normalised by DefinitionValidator. On the
 * wiki the computation happens in the browser; this class exists so that the
 * tests embedded in a definition can be run when a page is saved, and it is
 * the reference that resources/ext.medicalCalculators/engine.js mirrors.
 *
 * How a value is computed:
 * - each input is a variable: the entered value in the canonical unit for a
 *   number, the points of the selected option for a choice, and the points
 *   (or 0) for a boolean;
 * - a number with bands also gives the variable <name>_points, the points of
 *   the band its value falls in;
 * - a repeated input is a list, one value per row the reader filled in; a
 *   formula reaches it through sum(), mean(), count(), smallest(), largest();
 * - an input whose showIf condition is not true is not shown and counts for
 *   nothing: 0 for a boolean, no value otherwise;
 * - outputs are computed in order, and each one becomes a variable for the
 *   outputs that follow, with its unrounded value;
 * - an output without a formula is the sum of the points of the inputs shown:
 *   booleans, choices and numbers with bands;
 * - a text output is the first of its ranges whose condition is true, and
 *   its value is the number of that range;
 * - the displayed value is rounded to the output's number of decimals, and it
 *   is that rounded value which is compared against the ranges, so the
 *   interpretation always agrees with the number on screen.
 */
class Calculator {

	private ExpressionEvaluator $evaluator;

	/** @var array<int,array|null> Syntax tree of each output's formula. */
	private array $formulas = [];

	/** @var array<int,array<int,array|null>> Syntax tree of each range bound that is an expression. */
	private array $bounds = [];

	/** @var array<int,array|null> Syntax tree of each input's showIf condition. */
	private array $conditions = [];

	/** @var array<int,array<int,array|null>> Syntax tree of each range condition of the text outputs. */
	private array $cases = [];

	/** @var array<string,array> Reference tables, as the evaluator reads them. */
	private array $tables;

	/**
	 * @param array $definition Normalised definition.
	 * @throws ExpressionException If a formula or a range bound cannot be parsed.
	 */
	public function __construct( private readonly array $definition ) {
		$parser = new ExpressionParser();
		$this->evaluator = new ExpressionEvaluator();
		$this->tables = TableValidator::index( $definition['tables'] ?? [] );

		foreach ( $definition['inputs'] as $i => $input ) {
			$this->conditions[$i] = isset( $input['showIf'] ) ? $parser->parse( $input['showIf'] ) : null;
		}

		foreach ( $definition['outputs'] as $i => $output ) {
			$this->formulas[$i] = isset( $output['formula'] ) ? $parser->parse( $output['formula'] ) : null;
			$this->bounds[$i] = [];
			$this->cases[$i] = [];
			foreach ( $output['ranges'] ?? [] as $j => $range ) {
				$bound = $range['max'] ?? $range['below'] ?? null;
				$this->bounds[$i][$j] = is_string( $bound ) ? $parser->parse( $bound ) : null;
				$this->cases[$i][$j] = isset( $range['when'] ) ? $parser->parse( $range['when'] ) : null;
			}
		}
	}

	/**
	 * Work out which inputs are shown and what each one is worth.
	 *
	 * @param array<string,float|null> $variables One entry per input; null
	 *   when the input has no value.
	 * @return array{variables:array<string,float|null>,visible:array<string,bool>,points:array<string,float|null>}
	 *   - variables: the variables formulas see
	 *   - visible: input name => whether the input is shown
	 *   - points: name of each number with bands => the points of its value
	 */
	public function resolveInputs( array $variables ): array {
		// The date of the day is a variable like another: the caller knows it.
		$resolved = [
			ExpressionParser::TODAY => $variables[ExpressionParser::TODAY] ?? null,
			// The reference tables lookup() consults travel with the variables.
			ExpressionEvaluator::TABLES => $this->tables,
		];
		$visible = [];
		$points = [];
		$rows = $this->getFilledRows( $variables );

		foreach ( $this->definition['inputs'] as $i => $input ) {
			$name = $input['name'];
			if ( isset( $input['repeat'] ) ) {
				$resolved[$name] = $rows[$name];
				$visible[$name] = true;
				continue;
			}
			$value = self::toPoints( $input, $variables[$name] ?? null );

			$shown = true;
			if ( $this->conditions[$i] !== null ) {
				try {
					$shown = $this->evaluator->evaluate( $this->conditions[$i], $resolved ) != 0;
				} catch ( ExpressionException ) {
					// The condition depends on something not answered yet.
					$shown = false;
				}
			}
			$visible[$name] = $shown;
			if ( !$shown ) {
				$value = $input['type'] === 'boolean' ? 0.0 : null;
			}
			$resolved[$name] = $value;

			if ( isset( $input['bands'] ) ) {
				$points[$name] = $value === null ? null : self::findBand( $input['bands'], $value );
				$resolved[$name . '_points'] = $points[$name];
			}
		}

		return [ 'variables' => $resolved, 'visible' => $visible, 'points' => $points ];
	}

	/**
	 * The values of the repeated inputs, without the rows left empty: a row
	 * counts as soon as one of its inputs has a value or is ticked.
	 *
	 * @param array $variables
	 * @return array<string,array<int,float|null>> Input name => one value per row.
	 */
	private function getFilledRows( array $variables ): array {
		$groups = [];
		foreach ( $this->definition['inputs'] as $input ) {
			if ( isset( $input['repeat'] ) ) {
				$groups[$input['repeat']][] = $input;
			}
		}

		$rows = [];
		foreach ( $groups as $inputs ) {
			$values = [];
			$count = 0;
			foreach ( $inputs as $input ) {
				$values[$input['name']] = is_array( $variables[$input['name']] ?? null )
					? array_values( $variables[$input['name']] ) : [];
				$count = max( $count, count( $values[$input['name']] ) );
				$rows[$input['name']] = [];
			}
			for ( $row = 0; $row < $count; $row++ ) {
				$filled = false;
				foreach ( $inputs as $input ) {
					$value = $values[$input['name']][$row] ?? null;
					$filled = $filled || ( $input['type'] === 'boolean' ? (bool)$value : $value !== null );
				}
				if ( $filled ) {
					foreach ( $inputs as $input ) {
						$value = $values[$input['name']][$row] ?? null;
						$rows[$input['name']][] = $input['type'] === 'boolean'
							? (float)self::toPoints( $input, $value ) : $value;
					}
				}
			}
		}
		return $rows;
	}

	/**
	 * The value of a checkbox: true is worth the points of the checkbox,
	 * false nothing, and a checkbox left out is not ticked. Any other value
	 * is returned as it is: the browser already gives the points of a ticked
	 * checkbox.
	 *
	 * @param array $input
	 * @param mixed $value
	 * @return mixed
	 */
	private static function toPoints( array $input, $value ) {
		if ( $input['type'] !== 'boolean' ) {
			return $value;
		}
		if ( $value === null || $value === false ) {
			return 0.0;
		}
		return $value === true ? (float)$input['points'] : $value;
	}

	/**
	 * The points of the first band whose bound admits the value.
	 */
	private static function findBand( array $bands, float $value ): ?float {
		foreach ( $bands as $band ) {
			if ( array_key_exists( 'max', $band ) ? $value <= $band['max']
				: ( array_key_exists( 'below', $band ) ? $value < $band['below'] : true )
			) {
				return (float)$band['points'];
			}
		}
		return null;
	}

	/**
	 * Turn plain input values into the variables compute() takes.
	 *
	 * This is how a program outside the wiki gives values, and how the
	 * embedded tests do: a checkbox as true or 1 (ticked) and false or 0, a
	 * choice as the points of the selected option, a number in its canonical
	 * unit. A checkbox left out is not ticked; anything else left out has no
	 * value.
	 *
	 * @param array<string,mixed> $inputs
	 * @return array<string,float|null>
	 */
	public function getVariables( array $inputs ): array {
		$variables = [];
		foreach ( $this->definition['inputs'] as $input ) {
			$value = $inputs[$input['name']] ?? null;
			if ( isset( $input['repeat'] ) ) {
				// One value per row.
				$variables[$input['name']] = array_map(
					static fn ( $row ) => $input['type'] === 'boolean'
						? ( $row ? (float)$input['points'] : 0.0 )
						: ( $row === null ? null : (float)$row ),
					is_array( $value ) ? $value : []
				);
			} elseif ( $input['type'] === 'boolean' ) {
				$variables[$input['name']] = $value ? (float)$input['points'] : 0.0;
			} else {
				$variables[$input['name']] = $value === null ? null : (float)$value;
			}
		}
		// The date of the day, for the formulas that use it: the caller gives
		// it, and a test the day it is deemed to run on.
		$variables[ExpressionParser::TODAY] = $inputs[ExpressionParser::TODAY] ?? null;
		return $variables;
	}

	/**
	 * @deprecated since 0.5.1; use getVariables().
	 * @param array<string,mixed> $inputs
	 * @return array<string,float|null>
	 */
	public function getVariablesForTest( array $inputs ): array {
		return $this->getVariables( $inputs );
	}

	/**
	 * @param array<string,float|bool|null> $variables One entry per input; null
	 *   when the input has no value. See getVariables() to build it from plain
	 *   values. A checkbox is worth its points when ticked and 0 otherwise;
	 *   true and false are also accepted, and a checkbox left out is not ticked.
	 * @return array<string,array> For each output name:
	 *   - raw: float|null, unrounded value, null when it cannot be computed
	 *   - value: float|null, value rounded to the output's decimals
	 *   - range: int|null, index of the matching range
	 *   - error: string|null, ExpressionException code when value is null
	 */
	public function compute( array $variables ): array {
		$results = [];
		[ 'variables' => $variables, 'visible' => $visible ] = $this->resolveInputs( $variables );

		foreach ( $this->definition['outputs'] as $i => $output ) {
			if ( ( $output['type'] ?? 'number' ) === 'text' ) {
				$case = $this->findCase( $i, $variables );
				$raw = $case === null ? null : (float)( $case + 1 );
				$variables[$output['name']] = $raw;
				$results[$output['name']] = [ 'raw' => $raw, 'value' => $raw, 'range' => $case, 'error' => null ];
				continue;
			}

			$raw = null;
			$error = null;
			try {
				$raw = $this->formulas[$i] !== null
					? $this->evaluator->evaluate( $this->formulas[$i], $variables )
					: $this->sumPoints( $variables, $visible );
			} catch ( ExpressionException $e ) {
				$error = $e->getErrorCode();
			}

			$variables[$output['name']] = $raw;
			$value = $raw === null ? null : ExpressionEvaluator::round( $raw, $output['decimals'] );

			$results[$output['name']] = [
				'raw' => $raw,
				'value' => $value,
				'range' => $value === null ? null : $this->findRange( $i, $value, $variables ),
				'error' => $error,
			];
		}

		return $results;
	}

	/**
	 * Run the test cases embedded in the definition.
	 *
	 * @return array[] One entry per failed expectation:
	 *   [ 'test' => int (1-based), 'output' => string, 'expected' => float, 'actual' => float|null ]
	 */
	public function runTests(): array {
		$decimals = [];
		foreach ( $this->definition['outputs'] as $output ) {
			$decimals[$output['name']] = ( $output['type'] ?? 'number' ) === 'text' ? 0 : $output['decimals'];
		}

		$failures = [];
		foreach ( $this->definition['tests'] as $i => $test ) {
			$results = $this->compute( $this->getVariables( $test['inputs'] ) );
			foreach ( $test['expect'] as $name => $expected ) {
				$expected = ExpressionEvaluator::round( (float)$expected, $decimals[$name] );
				$actual = $results[$name]['value'];
				if ( $actual === null || $actual != $expected ) {
					$failures[] = [
						'test' => $i + 1,
						'output' => $name,
						'expected' => $expected,
						'actual' => $actual,
					];
				}
			}
		}
		return $failures;
	}

	/**
	 * @param array<string,float|null> $variables
	 * @param array<string,bool> $visible
	 * @return float
	 * @throws ExpressionException
	 */
	private function sumPoints( array $variables, array $visible ): float {
		$sum = 0.0;
		foreach ( $this->definition['inputs'] as $input ) {
			$banded = isset( $input['bands'] );
			if ( isset( $input['repeat'] ) || !$visible[$input['name']] || ( !in_array( $input['type'], [ 'boolean', 'choice' ], true ) && !$banded ) ) {
				continue;
			}
			$value = $variables[$input['name'] . ( $banded ? '_points' : '' )] ?? null;
			if ( $value === null ) {
				throw new ExpressionException(
					ExpressionException::MISSING_VALUE,
					'variable "' . $input['name'] . '" has no value'
				);
			}
			$sum += $value;
		}
		return $sum;
	}

	/**
	 * The first range of a text output whose condition is true; a range
	 * without a condition is the "otherwise" case.
	 *
	 * A condition that cannot be evaluated (it needs an answer that is not
	 * there yet) leaves the result unknown: going on to the next range could
	 * show a conclusion the missing answer would have ruled out.
	 */
	private function findCase( int $outputIndex, array $variables ): ?int {
		foreach ( $this->cases[$outputIndex] as $j => $condition ) {
			if ( $condition === null ) {
				return $j;
			}
			try {
				if ( $this->evaluator->evaluate( $condition, $variables ) != 0 ) {
					return $j;
				}
			} catch ( ExpressionException ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * The first range whose bound admits the value; a range without a bound
	 * admits everything.
	 */
	private function findRange( int $outputIndex, float $value, array $variables ): ?int {
		$ranges = $this->definition['outputs'][$outputIndex]['ranges'] ?? [];

		foreach ( $ranges as $j => $range ) {
			$inclusive = array_key_exists( 'max', $range );
			if ( !$inclusive && !array_key_exists( 'below', $range ) ) {
				return $j;
			}

			$bound = $inclusive ? $range['max'] : $range['below'];
			if ( $this->bounds[$outputIndex][$j] !== null ) {
				try {
					$bound = $this->evaluator->evaluate( $this->bounds[$outputIndex][$j], $variables );
				} catch ( ExpressionException ) {
					// A bound that cannot be computed makes the whole
					// interpretation unknown rather than silently skipped.
					return null;
				}
			}

			if ( $inclusive ? $value <= $bound : $value < $bound ) {
				return $j;
			}
		}
		return null;
	}
}
