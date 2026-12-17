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

		if ( $name === ExpressionParser::LOOKUP ) {
			return $this->lookup( $arguments, $variables );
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
				// Scaling a huge value by its decimals can overflow.
				return $this->finite( self::round( $x, (int)$decimals ) );
			case 'phi':
				return self::phi( $x );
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
	 * Key under which the tables of the definition travel with the
	 * variables: not a name a variable can have. See TableValidator::index().
	 */
	public const TABLES = '#tables';

	/**
	 * lookup(table, column, key): the value of a column where the first
	 * column of the table equals the key, interpolated linearly between the
	 * two rows around it. There is no value outside of the table.
	 */
	private function lookup( array $arguments, array $variables ): float {
		[ $table, $column, $key ] = $arguments;
		if ( $table[0] !== 'var' || $column[0] !== 'var' ) {
			throw new ExpressionException(
				ExpressionException::SYNTAX,
				'lookup() takes the name of a table and the name of a column'
			);
		}
		$data = $variables[self::TABLES][$table[1]] ?? null;
		$index = $data['columns'][$column[1]] ?? null;
		if ( $data === null || $index === null ) {
			throw new ExpressionException(
				ExpressionException::UNKNOWN_VARIABLE,
				'unknown table or column "' . $table[1] . '", "' . $column[1] . '"'
			);
		}

		$x = $this->evaluate( $key, $variables );
		$rows = $data['rows'];
		$low = 0;
		$high = count( $rows ) - 1;
		if ( $x < $rows[$low][0] || $x > $rows[$high][0] ) {
			throw new ExpressionException( ExpressionException::DOMAIN, 'value outside of the table' );
		}
		while ( $high - $low > 1 ) {
			$middle = intdiv( $low + $high, 2 );
			if ( $rows[$middle][0] <= $x ) {
				$low = $middle;
			} else {
				$high = $middle;
			}
		}
		if ( $x == $rows[$high][0] ) {
			return (float)$rows[$high][$index];
		}
		$from = $rows[$low];
		$to = $rows[$high];
		return $from[$index] + ( $to[$index] - $from[$index] ) * ( $x - $from[0] ) / ( $to[0] - $from[0] );
	}

	/**
	 * Cumulative distribution function of the standard normal distribution:
	 * the share of a normal population below a z-score.
	 *
	 * Algorithm of Graeme West, "Better approximations to cumulative normal
	 * functions" (2005), after Hart (1968): accurate to about 1e-15, and
	 * made of the same operations in PHP and in JavaScript.
	 */
	public static function phi( float $x ): float {
		$a = abs( $x );
		if ( $a > 37 ) {
			$tail = 0.0;
		} else {
			$exponential = exp( -$a * $a / 2 );
			if ( $a < 7.07106781186547 ) {
				$n = 3.52624965998911E-02 * $a + 0.700383064443688;
				$n = $n * $a + 6.37396220353165;
				$n = $n * $a + 33.912866078383;
				$n = $n * $a + 112.079291497871;
				$n = $n * $a + 221.213596169931;
				$n = $n * $a + 220.206867912376;
				$d = 8.83883476483184E-02 * $a + 1.75566716318264;
				$d = $d * $a + 16.064177579207;
				$d = $d * $a + 86.7807322029461;
				$d = $d * $a + 296.564248779674;
				$d = $d * $a + 637.333633378831;
				$d = $d * $a + 793.826512519948;
				$d = $d * $a + 440.413735824752;
				$tail = $exponential * $n / $d;
			} else {
				$d = $a + 0.65;
				$d = $a + 4 / $d;
				$d = $a + 3 / $d;
				$d = $a + 2 / $d;
				$d = $a + 1 / $d;
				$tail = $exponential / $d / 2.506628274631;
			}
		}
		return $x > 0 ? 1 - $tail : $tail;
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
