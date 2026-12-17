<?php

namespace MediaWiki\Extension\MedicalCalculators\Expression;

/**
 * Parser for the calculator expression language.
 *
 * The language is deliberately tiny: numbers, named variables, arithmetic,
 * comparisons, boolean operators and a fixed list of functions. There is no
 * assignment, no property access and no way to reach the host language.
 *
 * Grammar, from lowest to highest precedence:
 *
 *   or         := and ( "or" and )*
 *   and        := not ( "and" not )*
 *   not        := "not" not | comparison
 *   comparison := additive ( ( "==" | "!=" | "<" | "<=" | ">" | ">=" ) additive )?
 *   additive   := term ( ( "+" | "-" ) term )*
 *   term       := unary ( ( "*" | "/" ) unary )*
 *   unary      := ( "-" | "+" ) unary | power
 *   power      := primary ( "^" unary )?
 *   primary    := NUMBER | "true" | "false" | NAME | NAME "(" arguments ")" | "(" or ")"
 *
 * The syntax tree is made of plain arrays so it can be compared across
 * implementations:
 *
 *   [ 'num', float ]
 *   [ 'var', string ]
 *   [ 'neg', node ]            [ 'not', node ]
 *   [ 'bin', operator, node, node ]
 *   [ 'call', name, node[] ]
 *
 * resources/ext.medicalCalculators/expression.js is a line-by-line port of
 * this class and of ExpressionEvaluator: any change here must be mirrored
 * there, and tests/fixtures/expressions.json exercises both.
 */
class ExpressionParser {

	/** Function name => [ minimum argument count, maximum argument count or null ]. */
	public const FUNCTIONS = [
		'sqrt' => [ 1, 1 ],
		'ln' => [ 1, 1 ],
		'log10' => [ 1, 1 ],
		'exp' => [ 1, 1 ],
		'abs' => [ 1, 1 ],
		'floor' => [ 1, 1 ],
		'ceil' => [ 1, 1 ],
		'round' => [ 1, 2 ],
		'min' => [ 1, null ],
		'max' => [ 1, null ],
		'if' => [ 3, 3 ],
		'phi' => [ 1, 1 ],
		'lookup' => [ 3, 3 ],
		'date' => [ 3, 3 ],
		'years' => [ 2, 2 ],
		'months' => [ 2, 2 ],
		'sum' => [ 1, 1 ],
		'mean' => [ 1, 1 ],
		'count' => [ 1, 1 ],
		'smallest' => [ 1, 1 ],
		'largest' => [ 1, 1 ],
	];

	/**
	 * Functions computed over the rows of a repeated group of inputs: their
	 * argument is evaluated once per row.
	 */
	public const AGGREGATES = [ 'sum', 'mean', 'count', 'smallest', 'largest' ];

	/** Words that cannot be used as variable names. */
	public const KEYWORDS = [ 'and', 'or', 'not', 'true', 'false' ];

	/**
	 * Names that are not part of the language but cannot name a variable or
	 * a group of repeated inputs either.
	 *
	 * In the browser, definitions and values are plain JavaScript objects
	 * keyed by these names, and every object inherits a "constructor"
	 * property. An input of that name left out of a test would be read as
	 * that inherited function instead of as missing: a checkbox counted as
	 * ticked, a group of rows that cannot be built. PHP has no such
	 * property, so the definition would be accepted when the page is saved
	 * and then fail its tests in every browser. It is the only inherited
	 * property a name could collide with: the others have a capital letter
	 * or start with an underscore, which names cannot.
	 */
	public const RESERVED_NAMES = [ 'constructor' ];

	/** @var array[] Tokens as [ type, value, offset ]. */
	private array $tokens = [];

	private int $position = 0;

	/**
	 * @param string $expression
	 * @return array Syntax tree.
	 * @throws ExpressionException
	 */
	public function parse( string $expression ): array {
		$this->tokens = $this->tokenize( $expression );
		$this->position = 0;

		$node = $this->parseOr();
		if ( $this->peek()[0] !== 'end' ) {
			throw $this->syntaxError( 'unexpected "' . $this->peek()[1] . '"' );
		}
		return $node;
	}

	/**
	 * lookup(table, column, key): the first two arguments are the bare names
	 * of a table of the definition and of one of its columns, not variables.
	 */
	public const LOOKUP = 'lookup';

	/**
	 * Variable every calculator has: the date of the day, as a day number
	 * (see DateMath). In a test it is given like an input.
	 */
	public const TODAY = 'today';

	/**
	 * Whether a word may be used as a variable name: lowercase ASCII letters,
	 * digits and underscores, starting with a letter, and neither a keyword,
	 * a function name nor a reserved name.
	 */
	public static function isValidVariableName( string $name ): bool {
		return preg_match( '/^[a-z][a-z0-9_]*$/', $name ) === 1
			&& $name !== self::TODAY
			&& !in_array( $name, self::KEYWORDS, true )
			&& !in_array( $name, self::RESERVED_NAMES, true )
			&& !isset( self::FUNCTIONS[$name] );
	}

	/**
	 * Names of the variables a syntax tree refers to.
	 *
	 * @param array $node
	 * @return string[] Unique names, in order of first appearance.
	 */
	public static function getVariables( array $node ): array {
		$names = [];
		self::collectVariables( $node, $names );
		return array_keys( $names );
	}

	private static function collectVariables( array $node, array &$names ): void {
		switch ( $node[0] ) {
			case 'var':
				$names[$node[1]] = true;
				break;
			case 'neg':
			case 'not':
				self::collectVariables( $node[1], $names );
				break;
			case 'bin':
				self::collectVariables( $node[2], $names );
				self::collectVariables( $node[3], $names );
				break;
			case 'call':
				// A table and a column are named, not read.
				$arguments = $node[1] === self::LOOKUP ? array_slice( $node[2], 2 ) : $node[2];
				foreach ( $arguments as $argument ) {
					self::collectVariables( $argument, $names );
				}
				break;
		}
	}

	/**
	 * @param string $expression
	 * @return array[]
	 * @throws ExpressionException
	 */
	private function tokenize( string $expression ): array {
		$tokens = [];
		$length = strlen( $expression );
		$offset = 0;

		while ( $offset < $length ) {
			$char = $expression[$offset];

			if ( $char === ' ' || $char === "\t" || $char === "\n" || $char === "\r" ) {
				$offset++;
				continue;
			}

			// Numbers use a decimal point: the comma separates function arguments.
			if ( preg_match( '/\G(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?/', $expression, $match, 0, $offset ) ) {
				// A number too large to be stored ("1e999") would be infinite.
				if ( !is_finite( (float)$match[0] ) ) {
					throw new ExpressionException(
						ExpressionException::SYNTAX,
						'number too large at position ' . ( $offset + 1 )
					);
				}
				$tokens[] = [ 'num', (float)$match[0], $offset ];
				$offset += strlen( $match[0] );
				continue;
			}

			if ( preg_match( '/\G[A-Za-z_][A-Za-z0-9_]*/', $expression, $match, 0, $offset ) ) {
				$tokens[] = [ 'name', $match[0], $offset ];
				$offset += strlen( $match[0] );
				continue;
			}

			$two = substr( $expression, $offset, 2 );
			if ( $two === '==' || $two === '!=' || $two === '<=' || $two === '>=' ) {
				$tokens[] = [ 'op', $two, $offset ];
				$offset += 2;
				continue;
			}

			if ( strpos( '+-*/^<>(),', $char ) !== false ) {
				$tokens[] = [ 'op', $char, $offset ];
				$offset++;
				continue;
			}

			throw new ExpressionException(
				ExpressionException::SYNTAX,
				'unexpected character at position ' . ( $offset + 1 )
			);
		}

		$tokens[] = [ 'end', 'end of expression', $length ];
		return $tokens;
	}

	private function peek(): array {
		return $this->tokens[$this->position];
	}

	private function isOperator( string $operator ): bool {
		$token = $this->peek();
		return $token[0] === 'op' && $token[1] === $operator;
	}

	private function isKeyword( string $keyword ): bool {
		$token = $this->peek();
		return $token[0] === 'name' && $token[1] === $keyword;
	}

	private function syntaxError( string $detail ): ExpressionException {
		return new ExpressionException(
			ExpressionException::SYNTAX,
			$detail . ' at position ' . ( $this->peek()[2] + 1 )
		);
	}

	private function parseOr(): array {
		$node = $this->parseAnd();
		while ( $this->isKeyword( 'or' ) ) {
			$this->position++;
			$node = [ 'bin', 'or', $node, $this->parseAnd() ];
		}
		return $node;
	}

	private function parseAnd(): array {
		$node = $this->parseNot();
		while ( $this->isKeyword( 'and' ) ) {
			$this->position++;
			$node = [ 'bin', 'and', $node, $this->parseNot() ];
		}
		return $node;
	}

	private function parseNot(): array {
		if ( $this->isKeyword( 'not' ) ) {
			$this->position++;
			return [ 'not', $this->parseNot() ];
		}
		return $this->parseComparison();
	}

	private function parseComparison(): array {
		$node = $this->parseAdditive();
		foreach ( [ '==', '!=', '<=', '>=', '<', '>' ] as $operator ) {
			if ( $this->isOperator( $operator ) ) {
				$this->position++;
				// Comparisons do not chain: "a < b < c" is a syntax error.
				return [ 'bin', $operator, $node, $this->parseAdditive() ];
			}
		}
		return $node;
	}

	private function parseAdditive(): array {
		$node = $this->parseTerm();
		while ( $this->isOperator( '+' ) || $this->isOperator( '-' ) ) {
			$operator = $this->peek()[1];
			$this->position++;
			$node = [ 'bin', $operator, $node, $this->parseTerm() ];
		}
		return $node;
	}

	private function parseTerm(): array {
		$node = $this->parseUnary();
		while ( $this->isOperator( '*' ) || $this->isOperator( '/' ) ) {
			$operator = $this->peek()[1];
			$this->position++;
			$node = [ 'bin', $operator, $node, $this->parseUnary() ];
		}
		return $node;
	}

	private function parseUnary(): array {
		if ( $this->isOperator( '-' ) ) {
			$this->position++;
			return [ 'neg', $this->parseUnary() ];
		}
		if ( $this->isOperator( '+' ) ) {
			$this->position++;
			return $this->parseUnary();
		}
		return $this->parsePower();
	}

	private function parsePower(): array {
		$node = $this->parsePrimary();
		if ( $this->isOperator( '^' ) ) {
			$this->position++;
			// Right-associative, and binds tighter than a leading minus:
			// -2 ^ 2 is -(2 ^ 2), 2 ^ -1 is 2 ^ (-1), 2 ^ 3 ^ 2 is 2 ^ (3 ^ 2).
			$node = [ 'bin', '^', $node, $this->parseUnary() ];
		}
		return $node;
	}

	private function parsePrimary(): array {
		$token = $this->peek();

		if ( $token[0] === 'num' ) {
			$this->position++;
			return [ 'num', $token[1] ];
		}

		if ( $token[0] === 'name' ) {
			$name = $token[1];

			if ( $name === 'true' || $name === 'false' ) {
				$this->position++;
				return [ 'num', $name === 'true' ? 1.0 : 0.0 ];
			}
			if ( in_array( $name, self::KEYWORDS, true ) ) {
				throw $this->syntaxError( 'unexpected "' . $name . '"' );
			}

			$this->position++;
			if ( !$this->isOperator( '(' ) ) {
				if ( isset( self::FUNCTIONS[$name] ) ) {
					throw $this->syntaxError( 'expected "(" after function "' . $name . '"' );
				}
				return [ 'var', $name ];
			}

			if ( !isset( self::FUNCTIONS[$name] ) ) {
				throw new ExpressionException(
					ExpressionException::UNKNOWN_FUNCTION,
					'unknown function "' . $name . '"'
				);
			}
			$this->position++;

			$arguments = [];
			if ( !$this->isOperator( ')' ) ) {
				$arguments[] = $this->parseOr();
				while ( $this->isOperator( ',' ) ) {
					$this->position++;
					$arguments[] = $this->parseOr();
				}
			}
			if ( !$this->isOperator( ')' ) ) {
				throw $this->syntaxError( 'expected ")"' );
			}
			$this->position++;

			[ $minimum, $maximum ] = self::FUNCTIONS[$name];
			$count = count( $arguments );
			if ( $count < $minimum || ( $maximum !== null && $count > $maximum ) ) {
				throw new ExpressionException(
					ExpressionException::ARGUMENT_COUNT,
					'wrong number of arguments for function "' . $name . '"'
				);
			}
			return [ 'call', $name, $arguments ];
		}

		if ( $this->isOperator( '(' ) ) {
			$this->position++;
			$node = $this->parseOr();
			if ( !$this->isOperator( ')' ) ) {
				throw $this->syntaxError( 'expected ")"' );
			}
			$this->position++;
			return $node;
		}

		throw $this->syntaxError( 'unexpected "' . $token[1] . '"' );
	}
}
