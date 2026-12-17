/**
 * Computes the outputs of a calculator from the values of its inputs.
 *
 * Port of includes/Calculator.php: see that class for how values are
 * computed. No DOM or MediaWiki dependency, so it also runs under Node.
 */
'use strict';

const expression = require( './expression.js' );

class Calculator {
	/**
	 * @param {Object} definition Normalised definition, as embedded in the page.
	 * @throws {expression.ExpressionError} If a formula or a range bound cannot be parsed.
	 */
	constructor( definition ) {
		this.definition = definition;
		this.formulas = [];
		this.bounds = [];
		this.cases = [];

		// The reference tables lookup() consults, as the evaluator reads them.
		this.tables = {};
		( definition.tables || [] ).forEach( ( table ) => {
			const columns = {};
			table.columns.forEach( ( column, index ) => {
				columns[ column ] = index;
			} );
			this.tables[ table.name ] = { columns: columns, rows: table.rows };
		} );

		this.conditions = definition.inputs.map(
			( input ) => ( input.showIf !== undefined ? expression.parse( input.showIf ) : null )
		);

		definition.outputs.forEach( ( output, i ) => {
			this.formulas[ i ] = output.formula !== undefined ? expression.parse( output.formula ) : null;
			this.bounds[ i ] = ( output.ranges || [] ).map( ( range ) => {
				const bound = range.max !== undefined ? range.max : range.below;
				return typeof bound === 'string' ? expression.parse( bound ) : null;
			} );
			this.cases[ i ] = ( output.ranges || [] ).map(
				( range ) => ( range.when !== undefined ? expression.parse( range.when ) : null )
			);
		} );
	}

	/**
	 * Work out which inputs are shown and what each one is worth.
	 *
	 * @param {Object} inputVariables One entry per input, null when it has no value.
	 * @return {Object} { variables, visible, points }: the variables formulas
	 *   see, input name => whether it is shown, and for each number with
	 *   bands the points of its value.
	 */
	resolveInputs( inputVariables ) {
		// The date of the day is a variable like another: the caller knows it.
		const variables = { today: inputVariables.today === undefined ? null : inputVariables.today };
		// The tables travel with the variables.
		variables[ expression.TABLES ] = this.tables;
		const visible = {};
		const points = {};
		const rows = this.getFilledRows( inputVariables );

		this.definition.inputs.forEach( ( input, i ) => {
			if ( input.repeat !== undefined ) {
				variables[ input.name ] = rows[ input.name ];
				visible[ input.name ] = true;
				return;
			}
			let value = Calculator.toPoints( input, inputVariables[ input.name ] );
			if ( value === undefined ) {
				value = null;
			}

			let shown = true;
			if ( this.conditions[ i ] !== null ) {
				try {
					shown = expression.evaluate( this.conditions[ i ], variables ) !== 0;
				} catch ( e ) {
					if ( !( e instanceof expression.ExpressionError ) ) {
						throw e;
					}
					// The condition depends on something not answered yet.
					shown = false;
				}
			}
			visible[ input.name ] = shown;
			if ( !shown ) {
				value = input.type === 'boolean' ? 0 : null;
			}
			variables[ input.name ] = value;

			if ( input.bands ) {
				points[ input.name ] = value === null ? null : Calculator.findBand( input.bands, value );
				variables[ input.name + '_points' ] = points[ input.name ];
			}
		} );

		return { variables: variables, visible: visible, points: points };
	}

	/**
	 * The values of the repeated inputs, without the rows left empty: a row
	 * counts as soon as one of its inputs has a value or is ticked.
	 *
	 * @param {Object} inputVariables
	 * @return {Object} Input name => one value per row.
	 */
	getFilledRows( inputVariables ) {
		const groups = {};
		this.definition.inputs.forEach( ( input ) => {
			if ( input.repeat !== undefined ) {
				( groups[ input.repeat ] = groups[ input.repeat ] || [] ).push( input );
			}
		} );

		const rows = {};
		Object.keys( groups ).forEach( ( group ) => {
			const inputs = groups[ group ];
			const values = {};
			let count = 0;
			inputs.forEach( ( input ) => {
				values[ input.name ] = Array.isArray( inputVariables[ input.name ] ) ? inputVariables[ input.name ] : [];
				count = Math.max( count, values[ input.name ].length );
				rows[ input.name ] = [];
			} );
			const read = ( input, row ) => {
				const value = values[ input.name ][ row ];
				return value === undefined ? null : value;
			};
			for ( let row = 0; row < count; row++ ) {
				const filled = inputs.some( ( input ) => {
					const value = read( input, row );
					return input.type === 'boolean' ? Boolean( value ) : value !== null;
				} );
				if ( filled ) {
					inputs.forEach( ( input ) => {
						const value = read( input, row );
						rows[ input.name ].push(
							input.type === 'boolean' ? Number( Calculator.toPoints( input, value ) ) : value
						);
					} );
				}
			}
		} );
		return rows;
	}

	/**
	 * The value of a checkbox: true is worth the points of the checkbox,
	 * false nothing, and a checkbox left out is not ticked. Any other value
	 * is returned as it is: the browser already gives the points of a ticked
	 * checkbox.
	 *
	 * @param {Object} input
	 * @param {*} value
	 * @return {*}
	 */
	static toPoints( input, value ) {
		if ( input.type !== 'boolean' ) {
			return value;
		}
		if ( value === undefined || value === null || value === false ) {
			return 0;
		}
		return value === true ? input.points : value;
	}

	/**
	 * The points of the first band whose bound admits the value.
	 *
	 * @param {Object[]} bands
	 * @param {number} value
	 * @return {number|null}
	 */
	static findBand( bands, value ) {
		for ( const band of bands ) {
			if ( band.max !== undefined ? value <= band.max :
				( band.below !== undefined ? value < band.below : true )
			) {
				return band.points;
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
	 * unit, a date as YYYY-MM-DD or a day number. A checkbox left out is not
	 * ticked; anything else left out has no value.
	 *
	 * @param {Object} inputs Input name => value.
	 * @return {Object} Input name => number|null.
	 */
	getVariables( inputs ) {
		const variables = {};
		this.definition.inputs.forEach( ( input ) => {
			const value = inputs[ input.name ];
			if ( input.repeat !== undefined ) {
				// One value per row.
				variables[ input.name ] = ( Array.isArray( value ) ? value : [] ).map( ( row ) => {
					if ( input.type === 'boolean' ) {
						return row ? input.points : 0;
					}
					return Calculator.toNumber( row );
				} );
			} else if ( input.type === 'boolean' ) {
				variables[ input.name ] = value ? input.points : 0;
			} else {
				variables[ input.name ] = Calculator.toNumber( value );
			}
		} );
		// The date of the day, for the formulas that use it: the caller gives
		// it, and a test the day it is deemed to run on.
		variables.today = Calculator.toNumber( inputs.today );
		return variables;
	}

	/**
	 * @deprecated Since 0.5.1; use getVariables().
	 * @param {Object} inputs
	 * @return {Object}
	 */
	getVariablesForTest( inputs ) {
		return this.getVariables( inputs );
	}

	/**
	 * A value of a test as a number. The server sends dates as day numbers;
	 * a definition read as it was written has them as YYYY-MM-DD.
	 *
	 * @param {number|string|null|undefined} value
	 * @return {number|null}
	 */
	static toNumber( value ) {
		if ( value === undefined || value === null ) {
			return null;
		}
		return typeof value === 'string' ? expression.parseDate( value ) : Number( value );
	}

	/**
	 * @param {Object} inputVariables One entry per input, null when it has no
	 *   value; see getVariables() to build it from plain values. A checkbox is
	 *   worth its points when ticked and 0 otherwise; true and false are also
	 *   accepted, and a checkbox left out is not ticked.
	 * @return {Object} Output name => { raw: number|null, value: number|null, range: number|null, error: string|null }.
	 */
	compute( inputVariables ) {
		const resolved = this.resolveInputs( inputVariables );
		const variables = resolved.variables;
		const results = {};

		this.definition.outputs.forEach( ( output, i ) => {
			if ( output.type === 'text' ) {
				const found = this.findCase( i, variables );
				const number = found === null ? null : found + 1;
				variables[ output.name ] = number;
				results[ output.name ] = { raw: number, value: number, range: found, error: null };
				return;
			}

			let raw = null;
			let error = null;
			try {
				raw = this.formulas[ i ] !== null ?
					expression.evaluate( this.formulas[ i ], variables ) :
					this.sumPoints( variables, resolved.visible );
			} catch ( e ) {
				if ( !( e instanceof expression.ExpressionError ) ) {
					throw e;
				}
				error = e.code;
			}

			variables[ output.name ] = raw;
			const value = raw === null ? null : expression.round( raw, output.decimals );

			results[ output.name ] = {
				raw: raw,
				value: value,
				range: value === null ? null : this.findRange( i, value, variables ),
				error: error
			};
		} );

		return results;
	}

	/**
	 * Run the test cases embedded in the definition.
	 *
	 * @return {Object[]} One { test, output, expected, actual } per failed expectation.
	 */
	runTests() {
		const decimals = {};
		this.definition.outputs.forEach( ( output ) => {
			// The value of a text output is the number of its range.
			decimals[ output.name ] = output.type === 'text' ? 0 : output.decimals;
		} );

		const failures = [];
		this.definition.tests.forEach( ( test, i ) => {
			const results = this.compute( this.getVariables( test.inputs ) );
			Object.keys( test.expect ).forEach( ( name ) => {
				const expected = expression.round( Calculator.toNumber( test.expect[ name ] ), decimals[ name ] );
				const actual = results[ name ].value;
				if ( actual === null || actual !== expected ) {
					failures.push( { test: i + 1, output: name, expected: expected, actual: actual } );
				}
			} );
		} );
		return failures;
	}

	sumPoints( variables, visible ) {
		let sum = 0;
		this.definition.inputs.forEach( ( input ) => {
			const banded = !!input.bands;
			if ( input.repeat !== undefined || !visible[ input.name ] || ( input.type !== 'boolean' && input.type !== 'choice' && !banded ) ) {
				return;
			}
			const value = variables[ input.name + ( banded ? '_points' : '' ) ];
			if ( value === null || value === undefined ) {
				throw new expression.ExpressionError(
					'missing-value',
					'variable "' + input.name + '" has no value'
				);
			}
			sum += value;
		} );
		return sum;
	}

	/**
	 * The first range of a text output whose condition is true; null when a
	 * condition cannot be evaluated yet.
	 *
	 * @param {number} outputIndex
	 * @param {Object} variables
	 * @return {number|null}
	 */
	findCase( outputIndex, variables ) {
		const cases = this.cases[ outputIndex ];
		for ( let j = 0; j < cases.length; j++ ) {
			if ( cases[ j ] === null ) {
				return j;
			}
			try {
				if ( expression.evaluate( cases[ j ], variables ) !== 0 ) {
					return j;
				}
			} catch ( e ) {
				if ( !( e instanceof expression.ExpressionError ) ) {
					throw e;
				}
				return null;
			}
		}
		return null;
	}

	/**
	 * The first range whose bound admits the value; a range without a bound
	 * admits everything.
	 *
	 * @param {number} outputIndex
	 * @param {number} value Rounded value of the output.
	 * @param {Object} variables
	 * @return {number|null}
	 */
	findRange( outputIndex, value, variables ) {
		const ranges = this.definition.outputs[ outputIndex ].ranges || [];

		for ( let j = 0; j < ranges.length; j++ ) {
			const range = ranges[ j ];
			const inclusive = range.max !== undefined;
			if ( !inclusive && range.below === undefined ) {
				return j;
			}

			let bound = inclusive ? range.max : range.below;
			if ( this.bounds[ outputIndex ][ j ] !== null ) {
				try {
					bound = expression.evaluate( this.bounds[ outputIndex ][ j ], variables );
				} catch ( e ) {
					if ( !( e instanceof expression.ExpressionError ) ) {
						throw e;
					}
					// A bound that cannot be computed makes the whole
					// interpretation unknown rather than silently skipped.
					return null;
				}
			}

			if ( inclusive ? value <= bound : value < bound ) {
				return j;
			}
		}
		return null;
	}
}

module.exports = { Calculator };
