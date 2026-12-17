/**
 * Parser and evaluator for the calculator expression language.
 *
 * This is a port of includes/Expression/ExpressionParser.php and
 * ExpressionEvaluator.php: see those classes for the grammar and the
 * semantics. Any change must be made on both sides;
 * tests/fixtures/expressions.json exercises both implementations.
 *
 * No DOM or MediaWiki dependency: the file also runs under Node for the tests.
 */
'use strict';

/** Function name => [ minimum argument count, maximum argument count or null ]. */
const FUNCTIONS = {
	sqrt: [ 1, 1 ],
	ln: [ 1, 1 ],
	log10: [ 1, 1 ],
	exp: [ 1, 1 ],
	abs: [ 1, 1 ],
	floor: [ 1, 1 ],
	ceil: [ 1, 1 ],
	round: [ 1, 2 ],
	min: [ 1, null ],
	max: [ 1, null ],
	if: [ 3, 3 ],
	phi: [ 1, 1 ],
	lookup: [ 3, 3 ],
	date: [ 3, 3 ],
	years: [ 2, 2 ],
	months: [ 2, 2 ],
	sum: [ 1, 1 ],
	mean: [ 1, 1 ],
	count: [ 1, 1 ],
	smallest: [ 1, 1 ],
	largest: [ 1, 1 ]
};

/**
 * Functions computed over the rows of a repeated group of inputs: their
 * argument is evaluated once per row.
 */
const AGGREGATES = [ 'sum', 'mean', 'count', 'smallest', 'largest' ];

const KEYWORDS = [ 'and', 'or', 'not', 'true', 'false' ];

const MAX_DECIMALS = 10;

/** Relative amount a value is raised by before it is rounded, see round(). */
const NUDGE = 1e-12;
const NUDGE_LIMIT = 1e9;

const NUMBER_PATTERN = /(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?/y;
const NAME_PATTERN = /[A-Za-z_][A-Za-z0-9_]*/y;

class ExpressionError extends Error {
	/**
	 * @param {string} code One of: syntax, unknown-function, argument-count,
	 *   unknown-variable, missing-value, domain.
	 * @param {string} message
	 */
	constructor( code, message ) {
		super( message );
		this.name = 'ExpressionError';
		this.code = code;
	}
}

function isFunction( name ) {
	return Object.prototype.hasOwnProperty.call( FUNCTIONS, name );
}

/**
 * @param {string} expression
 * @return {Array[]} Tokens as [ type, value, offset ].
 */
function tokenize( expression ) {
	const tokens = [];
	const length = expression.length;
	let offset = 0;

	while ( offset < length ) {
		const char = expression[ offset ];

		if ( char === ' ' || char === '\t' || char === '\n' || char === '\r' ) {
			offset++;
			continue;
		}

		NUMBER_PATTERN.lastIndex = offset;
		let match = NUMBER_PATTERN.exec( expression );
		if ( match ) {
			// A number too large to be stored ("1e999") would be infinite.
			if ( !Number.isFinite( parseFloat( match[ 0 ] ) ) ) {
				throw new ExpressionError( 'syntax', 'number too large at position ' + ( offset + 1 ) );
			}
			tokens.push( [ 'num', parseFloat( match[ 0 ] ), offset ] );
			offset += match[ 0 ].length;
			continue;
		}

		NAME_PATTERN.lastIndex = offset;
		match = NAME_PATTERN.exec( expression );
		if ( match ) {
			tokens.push( [ 'name', match[ 0 ], offset ] );
			offset += match[ 0 ].length;
			continue;
		}

		const two = expression.slice( offset, offset + 2 );
		if ( two === '==' || two === '!=' || two === '<=' || two === '>=' ) {
			tokens.push( [ 'op', two, offset ] );
			offset += 2;
			continue;
		}

		if ( '+-*/^<>(),'.includes( char ) ) {
			tokens.push( [ 'op', char, offset ] );
			offset++;
			continue;
		}

		throw new ExpressionError( 'syntax', 'unexpected character at position ' + ( offset + 1 ) );
	}

	tokens.push( [ 'end', 'end of expression', length ] );
	return tokens;
}

/**
 * @param {string} expression
 * @return {Array} Syntax tree, see ExpressionParser.php.
 * @throws {ExpressionError}
 */
function parse( expression ) {
	const tokens = tokenize( expression );
	let position = 0;

	const peek = () => tokens[ position ];
	const isOperator = ( operator ) => peek()[ 0 ] === 'op' && peek()[ 1 ] === operator;
	const isKeyword = ( keyword ) => peek()[ 0 ] === 'name' && peek()[ 1 ] === keyword;
	const syntaxError = ( detail ) => new ExpressionError(
		'syntax',
		detail + ' at position ' + ( peek()[ 2 ] + 1 )
	);

	function parseOr() {
		let node = parseAnd();
		while ( isKeyword( 'or' ) ) {
			position++;
			node = [ 'bin', 'or', node, parseAnd() ];
		}
		return node;
	}

	function parseAnd() {
		let node = parseNot();
		while ( isKeyword( 'and' ) ) {
			position++;
			node = [ 'bin', 'and', node, parseNot() ];
		}
		return node;
	}

	function parseNot() {
		if ( isKeyword( 'not' ) ) {
			position++;
			return [ 'not', parseNot() ];
		}
		return parseComparison();
	}

	function parseComparison() {
		const node = parseAdditive();
		for ( const operator of [ '==', '!=', '<=', '>=', '<', '>' ] ) {
			if ( isOperator( operator ) ) {
				position++;
				// Comparisons do not chain: "a < b < c" is a syntax error.
				return [ 'bin', operator, node, parseAdditive() ];
			}
		}
		return node;
	}

	function parseAdditive() {
		let node = parseTerm();
		while ( isOperator( '+' ) || isOperator( '-' ) ) {
			const operator = peek()[ 1 ];
			position++;
			node = [ 'bin', operator, node, parseTerm() ];
		}
		return node;
	}

	function parseTerm() {
		let node = parseUnary();
		while ( isOperator( '*' ) || isOperator( '/' ) ) {
			const operator = peek()[ 1 ];
			position++;
			node = [ 'bin', operator, node, parseUnary() ];
		}
		return node;
	}

	function parseUnary() {
		if ( isOperator( '-' ) ) {
			position++;
			return [ 'neg', parseUnary() ];
		}
		if ( isOperator( '+' ) ) {
			position++;
			return parseUnary();
		}
		return parsePower();
	}

	function parsePower() {
		let node = parsePrimary();
		if ( isOperator( '^' ) ) {
			position++;
			// Right-associative, and binds tighter than a leading minus.
			node = [ 'bin', '^', node, parseUnary() ];
		}
		return node;
	}

	function parsePrimary() {
		const token = peek();

		if ( token[ 0 ] === 'num' ) {
			position++;
			return [ 'num', token[ 1 ] ];
		}

		if ( token[ 0 ] === 'name' ) {
			const name = token[ 1 ];

			if ( name === 'true' || name === 'false' ) {
				position++;
				return [ 'num', name === 'true' ? 1 : 0 ];
			}
			if ( KEYWORDS.includes( name ) ) {
				throw syntaxError( 'unexpected "' + name + '"' );
			}

			position++;
			if ( !isOperator( '(' ) ) {
				if ( isFunction( name ) ) {
					throw syntaxError( 'expected "(" after function "' + name + '"' );
				}
				return [ 'var', name ];
			}

			if ( !isFunction( name ) ) {
				throw new ExpressionError( 'unknown-function', 'unknown function "' + name + '"' );
			}
			position++;

			const args = [];
			if ( !isOperator( ')' ) ) {
				args.push( parseOr() );
				while ( isOperator( ',' ) ) {
					position++;
					args.push( parseOr() );
				}
			}
			if ( !isOperator( ')' ) ) {
				throw syntaxError( 'expected ")"' );
			}
			position++;

			const [ minimum, maximum ] = FUNCTIONS[ name ];
			if ( args.length < minimum || ( maximum !== null && args.length > maximum ) ) {
				throw new ExpressionError(
					'argument-count',
					'wrong number of arguments for function "' + name + '"'
				);
			}
			return [ 'call', name, args ];
		}

		if ( isOperator( '(' ) ) {
			position++;
			const node = parseOr();
			if ( !isOperator( ')' ) ) {
				throw syntaxError( 'expected ")"' );
			}
			position++;
			return node;
		}

		throw syntaxError( 'unexpected "' + token[ 1 ] + '"' );
	}

	const tree = parseOr();
	if ( peek()[ 0 ] !== 'end' ) {
		throw syntaxError( 'unexpected "' + peek()[ 1 ] + '"' );
	}
	return tree;
}

/**
 * Round half away from zero; same arithmetic as ExpressionEvaluator::round().
 *
 * @param {number} value
 * @param {number} [decimals=0]
 * @return {number}
 */
function round( value, decimals = 0 ) {
	const factor = Math.pow( 10, decimals );
	let scaled = Math.abs( value ) * factor;
	// Absorbs the error of a value that only approximately sits on a tie;
	// see ExpressionEvaluator::round().
	if ( scaled < NUDGE_LIMIT ) {
		scaled += scaled * NUDGE;
	}
	const rounded = Math.floor( scaled + 0.5 ) / factor;
	if ( rounded === 0 ) {
		// Avoid a negative zero.
		return 0;
	}
	return value < 0 ? -rounded : rounded;
}

function finite( value ) {
	if ( !Number.isFinite( value ) ) {
		throw new ExpressionError( 'domain', 'result is not a finite number' );
	}
	return value;
}

/**
 * @param {Array} node Syntax tree.
 * @param {Object} variables Name => number, or null for a variable that
 *   exists but has no value yet.
 * @return {number}
 * @throws {ExpressionError}
 */
function evaluate( node, variables ) {
	switch ( node[ 0 ] ) {
		case 'num':
			return node[ 1 ];

		case 'var': {
			const name = node[ 1 ];
			if ( !Object.prototype.hasOwnProperty.call( variables, name ) ) {
				throw new ExpressionError( 'unknown-variable', 'unknown variable "' + name + '"' );
			}
			if ( variables[ name ] === null || variables[ name ] === undefined ) {
				throw new ExpressionError( 'missing-value', 'variable "' + name + '" has no value' );
			}
			if ( Array.isArray( variables[ name ] ) ) {
				throw new ExpressionError(
					'syntax',
					'repeated variable "' + name + '" used outside of sum(), mean(), count(), smallest() or largest()'
				);
			}
			return Number( variables[ name ] );
		}

		case 'neg':
			return -evaluate( node[ 1 ], variables );

		case 'not':
			return evaluate( node[ 1 ], variables ) !== 0 ? 0 : 1;

		case 'bin':
			return evaluateBinary( node[ 1 ], node[ 2 ], node[ 3 ], variables );

		case 'call':
			return evaluateCall( node[ 1 ], node[ 2 ], variables );
	}

	throw new ExpressionError( 'syntax', 'invalid syntax tree' );
}

function evaluateBinary( operator, left, right, variables ) {
	if ( operator === 'and' ) {
		return evaluate( left, variables ) !== 0 && evaluate( right, variables ) !== 0 ? 1 : 0;
	}
	if ( operator === 'or' ) {
		return evaluate( left, variables ) !== 0 || evaluate( right, variables ) !== 0 ? 1 : 0;
	}

	const a = evaluate( left, variables );
	const b = evaluate( right, variables );

	switch ( operator ) {
		case '+':
			return finite( a + b );
		case '-':
			return finite( a - b );
		case '*':
			return finite( a * b );
		case '/':
			if ( b === 0 ) {
				throw new ExpressionError( 'domain', 'division by zero' );
			}
			return finite( a / b );
		case '^':
			if ( a === 0 && b < 0 ) {
				throw new ExpressionError( 'domain', 'division by zero' );
			}
			return finite( Math.pow( a, b ) );
		case '==':
			return a === b ? 1 : 0;
		case '!=':
			return a !== b ? 1 : 0;
		case '<':
			return a < b ? 1 : 0;
		case '<=':
			return a <= b ? 1 : 0;
		case '>':
			return a > b ? 1 : 0;
		case '>=':
			return a >= b ? 1 : 0;
	}

	throw new ExpressionError( 'syntax', 'invalid syntax tree' );
}

/*
 * Calendar arithmetic on day numbers; mirrors includes/Expression/DateMath.php.
 *
 * A date is a number: the count of days since 1970-01-01 in the proleptic
 * Gregorian calendar, with no time of day and no time zone.
 */

/** Day numbers further than this from 1970 are refused. */
const MAX_DAYS = 10000000;

function daysInMonth( year, month ) {
	if ( month === 2 ) {
		return ( year % 4 === 0 && ( year % 100 !== 0 || year % 400 === 0 ) ) ? 29 : 28;
	}
	return [ 4, 6, 9, 11 ].includes( month ) ? 30 : 31;
}

/**
 * @param {number} year
 * @param {number} month 1 to 12
 * @param {number} day
 * @return {number|null} Day number; null when there is no such date.
 */
function dateToDays( year, month, day ) {
	if ( year < 1 || year > 9999 || month < 1 || month > 12 || day < 1 || day > daysInMonth( year, month ) ) {
		return null;
	}
	const y = month <= 2 ? year - 1 : year;
	const era = Math.floor( y / 400 );
	const yearOfEra = y - era * 400;
	const dayOfYear = Math.floor( ( 153 * ( month + ( month > 2 ? -3 : 9 ) ) + 2 ) / 5 ) + day - 1;
	const dayOfEra = yearOfEra * 365 + Math.floor( yearOfEra / 4 ) - Math.floor( yearOfEra / 100 ) + dayOfYear;
	return era * 146097 + dayOfEra - 719468;
}

/**
 * @param {number} days Day number.
 * @return {number[]} [ year, month, day ]
 */
function daysToDate( days ) {
	const z = days + 719468;
	const era = Math.floor( z / 146097 );
	const dayOfEra = z - era * 146097;
	const yearOfEra = Math.floor( (
		dayOfEra - Math.floor( dayOfEra / 1460 ) + Math.floor( dayOfEra / 36524 ) - Math.floor( dayOfEra / 146096 )
	) / 365 );
	const dayOfYear = dayOfEra - ( 365 * yearOfEra + Math.floor( yearOfEra / 4 ) - Math.floor( yearOfEra / 100 ) );
	const mp = Math.floor( ( 5 * dayOfYear + 2 ) / 153 );
	const day = dayOfYear - Math.floor( ( 153 * mp + 2 ) / 5 ) + 1;
	const month = mp < 10 ? mp + 3 : mp - 9;
	return [ yearOfEra + era * 400 + ( month <= 2 ? 1 : 0 ), month, day ];
}

/**
 * @param {string} text Date written YYYY-MM-DD.
 * @return {number|null} Day number; null when the text is not a date.
 */
function parseDate( text ) {
	const match = /^([0-9]{4})-([0-9]{2})-([0-9]{2})$/.exec( text );
	return match ? dateToDays( Number( match[ 1 ] ), Number( match[ 2 ] ), Number( match[ 3 ] ) ) : null;
}

/**
 * Complete calendar months from one date to another: a month is complete on
 * the day that bears the same number as the starting day.
 *
 * @param {number} from Day number.
 * @param {number} to Day number.
 * @return {number} Negative when the second date is the earlier one.
 */
function monthsBetween( from, to ) {
	if ( to < from ) {
		// Not -monthsBetween(): that would give a negative zero.
		return 0 - monthsBetween( to, from );
	}
	const a = daysToDate( from );
	const b = daysToDate( to );
	return ( b[ 0 ] - a[ 0 ] ) * 12 + ( b[ 1 ] - a[ 1 ] ) - ( b[ 2 ] < a[ 2 ] ? 1 : 0 );
}

/**
 * Complete years from one date to another, the way an age is counted.
 *
 * @param {number} from Day number.
 * @param {number} to Day number.
 * @return {number}
 */
function yearsBetween( from, to ) {
	const months = monthsBetween( from, to );
	return months < 0 ? 0 - Math.floor( -months / 12 ) : Math.floor( months / 12 );
}

/**
 * Names of the variables a syntax tree refers to.
 *
 * @param {Array} node
 * @param {Set} [names]
 * @return {string[]} Unique names, in order of first appearance.
 */
function getVariables( node, names = new Set() ) {
	switch ( node[ 0 ] ) {
		case 'var':
			names.add( node[ 1 ] );
			break;
		case 'neg':
		case 'not':
			getVariables( node[ 1 ], names );
			break;
		case 'bin':
			getVariables( node[ 2 ], names );
			getVariables( node[ 3 ], names );
			break;
		case 'call':
			// A table and a column are named, not read.
			( node[ 1 ] === 'lookup' ? node[ 2 ].slice( 2 ) : node[ 2 ] )
				.forEach( ( argument ) => getVariables( argument, names ) );
			break;
	}
	return Array.from( names );
}

/**
 * Evaluate an expression once per row of a repeated group and combine the
 * results.
 *
 * @param {string} name
 * @param {Array} argument
 * @param {Object} variables
 * @return {number}
 */
function evaluateAggregate( name, argument, variables ) {
	const repeated = getVariables( argument ).filter(
		( variable ) => Object.prototype.hasOwnProperty.call( variables, variable ) &&
			Array.isArray( variables[ variable ] )
	);
	if ( !repeated.length ) {
		throw new ExpressionError( 'syntax', name + '() needs a repeated variable' );
	}

	const rows = variables[ repeated[ 0 ] ].length;
	if ( rows === 0 ) {
		throw new ExpressionError( 'missing-value', 'no row has a value' );
	}

	const values = [];
	for ( let row = 0; row < rows; row++ ) {
		const rowVariables = Object.assign( {}, variables );
		repeated.forEach( ( variable ) => {
			const value = variables[ variable ][ row ];
			rowVariables[ variable ] = value === undefined ? null : value;
		} );
		values.push( evaluate( argument, rowVariables ) );
	}

	const total = values.reduce( ( a, b ) => a + b, 0 );
	switch ( name ) {
		case 'sum':
			return finite( total );
		case 'mean':
			return finite( total / rows );
		case 'count':
			return values.filter( ( value ) => value !== 0 ).length;
		case 'smallest':
			return Math.min( ...values );
		default:
			return Math.max( ...values );
	}
}

/**
 * Key under which the tables of the definition travel with the variables:
 * not a name a variable can have.
 */
const TABLES = '#tables';

const has = ( object, key ) => Object.prototype.hasOwnProperty.call( object, key );

/**
 * lookup(table, column, key): the value of a column where the first column
 * of the table equals the key, interpolated linearly between the two rows
 * around it. There is no value outside of the table.
 *
 * @param {Array[]} args
 * @param {Object} variables
 * @return {number}
 */
function lookup( args, variables ) {
	const table = args[ 0 ];
	const column = args[ 1 ];
	if ( table[ 0 ] !== 'var' || column[ 0 ] !== 'var' ) {
		throw new ExpressionError( 'syntax', 'lookup() takes the name of a table and the name of a column' );
	}
	const tables = has( variables, TABLES ) ? variables[ TABLES ] : {};
	const data = has( tables, table[ 1 ] ) ? tables[ table[ 1 ] ] : null;
	if ( data === null || !has( data.columns, column[ 1 ] ) ) {
		throw new ExpressionError(
			'unknown-variable',
			'unknown table or column "' + table[ 1 ] + '", "' + column[ 1 ] + '"'
		);
	}
	const index = data.columns[ column[ 1 ] ];

	const x = evaluate( args[ 2 ], variables );
	const rows = data.rows;
	let low = 0;
	let high = rows.length - 1;
	if ( x < rows[ low ][ 0 ] || x > rows[ high ][ 0 ] ) {
		throw new ExpressionError( 'domain', 'value outside of the table' );
	}
	while ( high - low > 1 ) {
		const middle = Math.floor( ( low + high ) / 2 );
		if ( rows[ middle ][ 0 ] <= x ) {
			low = middle;
		} else {
			high = middle;
		}
	}
	if ( x === rows[ high ][ 0 ] ) {
		return rows[ high ][ index ];
	}
	const from = rows[ low ];
	const to = rows[ high ];
	return from[ index ] + ( to[ index ] - from[ index ] ) * ( x - from[ 0 ] ) / ( to[ 0 ] - from[ 0 ] );
}

/**
 * Cumulative distribution function of the standard normal distribution; see
 * ExpressionEvaluator::phi().
 *
 * @param {number} x
 * @return {number}
 */
function phi( x ) {
	const a = Math.abs( x );
	let tail;
	if ( a > 37 ) {
		tail = 0;
	} else {
		const exponential = Math.exp( -a * a / 2 );
		if ( a < 7.07106781186547 ) {
			let n = 3.52624965998911E-02 * a + 0.700383064443688;
			n = n * a + 6.37396220353165;
			n = n * a + 33.912866078383;
			n = n * a + 112.079291497871;
			n = n * a + 221.213596169931;
			n = n * a + 220.206867912376;
			let d = 8.83883476483184E-02 * a + 1.75566716318264;
			d = d * a + 16.064177579207;
			d = d * a + 86.7807322029461;
			d = d * a + 296.564248779674;
			d = d * a + 637.333633378831;
			d = d * a + 793.826512519948;
			d = d * a + 440.413735824752;
			tail = exponential * n / d;
		} else {
			let d = a + 0.65;
			d = a + 4 / d;
			d = a + 3 / d;
			d = a + 2 / d;
			d = a + 1 / d;
			tail = exponential / d / 2.506628274631;
		}
	}
	return x > 0 ? 1 - tail : tail;
}

function evaluateCall( name, args, variables ) {
	if ( name === 'if' ) {
		return evaluate( args[ 0 ], variables ) !== 0 ?
			evaluate( args[ 1 ], variables ) :
			evaluate( args[ 2 ], variables );
	}

	if ( AGGREGATES.includes( name ) ) {
		return evaluateAggregate( name, args[ 0 ], variables );
	}

	if ( name === 'lookup' ) {
		return lookup( args, variables );
	}

	const values = args.map( ( argument ) => evaluate( argument, variables ) );
	const x = values[ 0 ];

	switch ( name ) {
		case 'sqrt':
			if ( x < 0 ) {
				throw new ExpressionError( 'domain', 'square root of a negative number' );
			}
			return Math.sqrt( x );
		case 'ln':
		case 'log10':
			if ( x <= 0 ) {
				throw new ExpressionError( 'domain', 'logarithm of a non-positive number' );
			}
			return name === 'ln' ? Math.log( x ) : Math.log10( x );
		case 'exp':
			return finite( Math.exp( x ) );
		case 'abs':
			return Math.abs( x );
		case 'floor':
			return Math.floor( x );
		case 'ceil':
			return Math.ceil( x );
		case 'round': {
			const decimals = values.length > 1 ? values[ 1 ] : 0;
			if ( decimals < 0 || decimals > MAX_DECIMALS || Math.floor( decimals ) !== decimals ) {
				throw new ExpressionError( 'domain', 'invalid number of decimals' );
			}
			// Scaling a huge value by its decimals can overflow.
			return finite( round( x, decimals ) );
		}
		case 'phi':
			return phi( x );
		case 'date': {
			if ( values.some( ( value ) => Math.floor( value ) !== value || Math.abs( value ) > 9999 ) ) {
				throw new ExpressionError( 'domain', 'no such date' );
			}
			const days = dateToDays( values[ 0 ], values[ 1 ], values[ 2 ] );
			if ( days === null ) {
				throw new ExpressionError( 'domain', 'no such date' );
			}
			return days;
		}
		case 'years':
		case 'months': {
			if ( values.some( ( value ) => Math.abs( value ) > MAX_DAYS ) ) {
				throw new ExpressionError( 'domain', 'date out of range' );
			}
			const from = Math.floor( values[ 0 ] );
			const to = Math.floor( values[ 1 ] );
			return name === 'years' ? yearsBetween( from, to ) : monthsBetween( from, to );
		}
		case 'min':
			return Math.min( ...values );
		case 'max':
			return Math.max( ...values );
	}

	throw new ExpressionError( 'unknown-function', 'unknown function "' + name + '"' );
}

module.exports = {
	ExpressionError, AGGREGATES, TABLES, parse, evaluate, getVariables, round, dateToDays, daysToDate, parseDate
};
