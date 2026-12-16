/**
 * Runs the fixtures shared with the PHP tests against the JavaScript
 * implementation: node --test tests/node/
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const expression = require( '../../resources/ext.medicalCalculators/expression.js' );
const fixtures = require( '../fixtures/expressions.json' );

fixtures.forEach( ( fixture ) => {
	const variables = fixture.variables || {};

	test( fixture.expression + ' ' + JSON.stringify( variables ), () => {
		let result;
		try {
			result = expression.evaluate( expression.parse( fixture.expression ), variables );
		} catch ( e ) {
			assert.ok( e instanceof expression.ExpressionError, 'Unexpected exception: ' + e );
			assert.equal( e.code, fixture.error || 'no error', e.message );
			return;
		}

		assert.equal( fixture.error, undefined, 'An error was expected' );
		// Object.is would tell 0 from -0, which PHP's assertSame does not.
		assert.ok( result === fixture.result, 'Got ' + result + ' instead of ' + fixture.result );
	} );
} );
