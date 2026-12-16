<?php

namespace MediaWiki\Extension\MedicalCalculators\Expression;

/**
 * Evaluates a syntax tree produced by ExpressionParser.
 *
 * Every value is a float. Comparisons and boolean operators yield 1 or 0, and
 * any non-zero value is true. "and", "or" and "if" only evaluate the operands
 * they need.
 *
 * The value of a repeated input is a list, one value per row. Such a variable
 * is only meaningful inside sum(), mean(), count(), smallest() or largest(),
 * which evaluate their argument once per row.
 *
 * Anything that has no finite real result (division by zero, square root of
 * a negative number, overflow…) raises a DOMAIN error instead of yielding
 * NaN or infinity, so a calculator never displays a meaningless number.
 *
 * Mirrored by resources/ext.medicalCalculators/expression.js.
 */
class ExpressionEvaluator {

	/** Maximum number of decimals round() accepts. */
	public const MAX_DECIMALS = 10;

	/** Relative amount a value is raised by before it is rounded, see round(). */
	private const NUDGE = 1e-12;
	private const NUDGE_LIMIT = 1e9;

	/**
	 * @param array $node Syntax tree.
	 * @param array<string,float|int|null|array> $variables A null value is a
	 *   variable that exists but has not been given a value yet; a list is
	 *   the value of a repeated input in each row.
	 * @return float
	 * @throws ExpressionException
	 */
	public function evaluate( array $node, array $variables ): float {
		switch ( $node[0] ) {
			case 'num':
				return $node[1];

			case 'var':
				$name = $node[1];
				if ( !array_key_exists( $name, $variables ) ) {
					throw new ExpressionException(
						ExpressionException::UNKNOWN_VARIABLE,
						'unknown variable "' . $name . '"'
					);
				}
				if ( $variables[$name] === null ) {
					throw new ExpressionException(
						ExpressionException::MISSING_VALUE,
						'variable "' . $name . '" has no value'
					);
				}
				if ( is_array( $variables[$name] ) ) {
					throw new ExpressionException(
						ExpressionException::SYNTAX,
						'repeated variable "' . $name . '" used outside of sum(), mean(), count(), smallest() or largest()'
					);
				}
				return (float)$variables[$name];

			case 'neg':
				return -$this->evaluate( $node[1], $variables );

			case 'not':
				return $this->evaluate( $node[1], $variables ) != 0 ? 0.0 : 1.0;

			case 'bin':
				return $this->evaluateBinary( $node[1], $node[2], $node[3], $variables );

			case 'call':
				return $this->evaluateCall( $node[1], $node[2], $variables );
		}

		throw new ExpressionException( ExpressionException::SYNTAX, 'invalid syntax tree' );
	}

	/**
	 * Round half away from zero, the way results are taught to be rounded.
	 *
	 * Implemented by hand rather than with round() so that PHP and JavaScript
	 * agree on every input.
	 *
	 * A value that sits on a tie only reaches it approximately: 1.005 is
	 * stored as 1.00499999999999989, and ln(), exp() and ^ differ in their
	 * last bit between PHP and browsers, so that exp(ln(6.5)) is just below
	 * 6.5 in one and just above in the other. The value is therefore nudged
	 * up by one part in 10^12 before rounding, which is far more than those
	 * errors and far less than anything a calculator displays. Past 10^9
	 * the nudge would no longer be negligible, and is left out.
	 */
	public static function round( float $value, int $decimals = 0 ): float {
		$factor = 10.0 ** $decimals;
		$scaled = abs( $value ) * $factor;
		if ( $scaled < self::NUDGE_LIMIT ) {
			$scaled += $scaled * self::NUDGE;
		}
		$rounded = floor( $scaled + 0.5 ) / $factor;
		if ( $rounded == 0 ) {
			// Avoid a negative zero.
			return 0.0;
		}
		return $value < 0 ? -$rounded : $rounded;
	}

	private function evaluateBinary( string $operator, array $left, array $right, array $variables ): float {
		if ( $operator === 'and' ) {
			return $this->evaluate( $left, $variables ) != 0
				&& $this->evaluate( $right, $variables ) != 0 ? 1.0 : 0.0;
		}
		if ( $operator === 'or' ) {
			return $this->evaluate( $left, $variables ) != 0
				|| $this->evaluate( $right, $variables ) != 0 ? 1.0 : 0.0;
		}

		$a = $this->evaluate( $left, $variables );
		$b = $this->evaluate( $right, $variables );

		switch ( $operator ) {
			case '+':
				return $this->finite( $a + $b );
			case '-':
				return $this->finite( $a - $b );
			case '*':
				return $this->finite( $a * $b );
			case '/':
				if ( $b == 0 ) {
					throw new ExpressionException( ExpressionException::DOMAIN, 'division by zero' );
				}
				return $this->finite( $a / $b );
			case '^':
				if ( $a == 0 && $b < 0 ) {
					throw new ExpressionException( ExpressionException::DOMAIN, 'division by zero' );
				}
				return $this->finite( $a ** $b );
			case '==':
				return $a == $b ? 1.0 : 0.0;
			case '!=':
				return $a != $b ? 1.0 : 0.0;
			case '<':
				return $a < $b ? 1.0 : 0.0;
			case '<=':
				return $a <= $b ? 1.0 : 0.0;
			case '>':
				return $a > $b ? 1.0 : 0.0;
			case '>=':
				return $a >= $b ? 1.0 : 0.0;
		}

		throw new ExpressionException( ExpressionException::SYNTAX, 'invalid syntax tree' );
	}

	private function evaluateCall( string $name, array $arguments, array $variables ): float {
		if ( $name === 'if' ) {
			return $this->evaluate( $arguments[0], $variables ) != 0
				? $this->evaluate( $arguments[1], $variables )
				: $this->evaluate( $arguments[2], $variables );
		}

		if ( in_array( $name, ExpressionParser::AGGREGATES, true ) ) {
			return $this->evaluateAggregate( $name, $arguments[0], $variables );
		}

		$values = [];
		foreach ( $arguments as $argument ) {
			$values[] = $this->evaluate( $argument, $variables );
		}
		$x = $values[0];

		switch ( $name ) {
			case 'sqrt':
				if ( $x < 0 ) {
					throw new ExpressionException( ExpressionException::DOMAIN, 'square root of a negative number' );
				}
				return sqrt( $x );
			case 'ln':
			case 'log10':
				if ( $x <= 0 ) {
					throw new ExpressionException( ExpressionException::DOMAIN, 'logarithm of a non-positive number' );
				}
				return $name === 'ln' ? log( $x ) : log10( $x );
			case 'exp':
				return $this->finite( exp( $x ) );
			case 'abs':
				return abs( $x );
			case 'floor':
				return floor( $x );
			case 'ceil':
				return ceil( $x );
			case 'round':
				$decimals = $values[1] ?? 0.0;
				if ( $decimals < 0 || $decimals > self::MAX_DECIMALS || floor( $decimals ) != $decimals ) {
					throw new ExpressionException( ExpressionException::DOMAIN, 'invalid number of decimals' );
				}
				return self::round( $x, (int)$decimals );
			case 'date':
				foreach ( $values as $value ) {
					if ( floor( $value ) != $value || abs( $value ) > 9999 ) {
						throw new ExpressionException( ExpressionException::DOMAIN, 'no such date' );
					}
				}
				$days = DateMath::toDays( (int)$values[0], (int)$values[1], (int)$values[2] );
				if ( $days === null ) {
					throw new ExpressionException( ExpressionException::DOMAIN, 'no such date' );
				}
				return (float)$days;
			case 'years':
			case 'months':
				foreach ( $values as $value ) {
					if ( abs( $value ) > DateMath::MAX_DAYS ) {
						throw new ExpressionException( ExpressionException::DOMAIN, 'date out of range' );
					}
				}
				$from = (int)floor( $values[0] );
				$to = (int)floor( $values[1] );
				return (float)( $name === 'years' ? DateMath::years( $from, $to ) : DateMath::months( $from, $to ) );
			case 'min':
				return min( $values );
			case 'max':
				return max( $values );
		}

		throw new ExpressionException( ExpressionException::UNKNOWN_FUNCTION, 'unknown function "' . $name . '"' );
	}

	/**
	 * Evaluate an expression once per row of a repeated group and combine
	 * the results.
	 */
	private function evaluateAggregate( string $name, array $argument, array $variables ): float {
		$repeated = [];
		foreach ( ExpressionParser::getVariables( $argument ) as $variable ) {
			if ( is_array( $variables[$variable] ?? null ) ) {
				$repeated[] = $variable;
			}
		}
		if ( !$repeated ) {
			throw new ExpressionException(
				ExpressionException::SYNTAX,
				$name . '() needs a repeated variable'
			);
		}

		$rows = count( $variables[$repeated[0]] );
		if ( $rows === 0 ) {
			throw new ExpressionException( ExpressionException::MISSING_VALUE, 'no row has a value' );
		}

		$values = [];
		for ( $row = 0; $row < $rows; $row++ ) {
			$rowVariables = $variables;
			foreach ( $repeated as $variable ) {
				$rowVariables[$variable] = $variables[$variable][$row] ?? null;
			}
			$values[] = $this->evaluate( $argument, $rowVariables );
		}

		switch ( $name ) {
			case 'sum':
				return $this->finite( array_sum( $values ) );
			case 'mean':
				return $this->finite( array_sum( $values ) / $rows );
			case 'count':
				return (float)count( array_filter( $values, static fn ( $value ) => $value != 0 ) );
			case 'smallest':
				return min( $values );
			default:
				return max( $values );
		}
	}

	private function finite( float $value ): float {
		if ( !is_finite( $value ) ) {
			throw new ExpressionException( ExpressionException::DOMAIN, 'result is not a finite number' );
		}
		return $value;
	}
}
