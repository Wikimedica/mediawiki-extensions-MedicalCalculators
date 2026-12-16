/**
 * Runs the tests embedded in the example definitions with the JavaScript
 * engine; DefinitionValidatorTest.php runs the same ones with the PHP engine.
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { Calculator } = require( '../../resources/ext.medicalCalculators/engine.js' );

const directory = path.join( __dirname, '../fixtures/definitions' );
const load = ( id ) => JSON.parse( fs.readFileSync( path.join( directory, id + '.json' ), 'utf8' ) );

fs.readdirSync( directory ).forEach( ( file ) => {
	test( 'embedded tests of ' + file, () => {
		const definition = load( path.basename( file, '.json' ) );
		assert.ok( definition.tests.length > 0 );
		assert.deepEqual( new Calculator( definition ).runTests(), [] );
	} );
} );

test( 'a wrong expectation is reported', () => {
	const definition = load( 'qtc-bazett' );
	definition.tests[ 1 ].expect.qtc = 440;
	assert.deepEqual(
		new Calculator( definition ).runTests(),
		[ { test: 2, output: 'qtc', expected: 440, actual: 447 } ]
	);
} );

test( 'ranges follow the displayed value and may depend on an input', () => {
	const calculator = new Calculator( load( 'qtc-bazett' ) );
	const range = ( qt, female ) => calculator.compute(
		calculator.getVariablesForTest( { qt: qt, hr: 60, female: female } )
	).qtc.range;

	assert.equal( range( 390, 0 ), 0 );
	assert.equal( range( 391, 0 ), 1 );
	assert.equal( range( 390.4, 0 ), 0 );
	assert.equal( range( 449, 0 ), 1 );
	assert.equal( range( 450, 0 ), 2 );
	assert.equal( range( 450, 1 ), 1 );
	assert.equal( range( 460, 1 ), 2 );
	assert.equal( range( 499, 1 ), 2 );
	assert.equal( range( 500, 1 ), 3 );
	assert.equal( range( 501, 1 ), 3 );
} );

test( 'an output only needs the inputs it uses', () => {
	const calculator = new Calculator( load( 'serum-osmolality' ) );
	const results = calculator.compute(
		calculator.getVariablesForTest( { na: 140, glucose: 5, urea: 5 } )
	);

	assert.equal( results.osm.value, 290 );
	assert.equal( results.gap.value, null );
	assert.equal( results.gap.range, null );
	assert.equal( results.gap.error, 'missing-value' );
} );

test( 'an unselected choice leaves a score without a value', () => {
	const calculator = new Calculator( load( 'glasgow-coma-scale' ) );
	const results = calculator.compute( calculator.getVariablesForTest( { eye: 4, verbal: 5 } ) );
	assert.equal( results.gcs.value, null );
} );

test( 'a number with bands is worth the points of its band', () => {
	const calculator = new Calculator( load( 'curb-65' ) );
	const resolve = ( urea ) => calculator.resolveInputs(
		calculator.getVariablesForTest( { urea: urea } )
	);

	assert.equal( resolve( 7 ).points.urea, 0 );
	assert.equal( resolve( 7.01 ).points.urea, 1 );
	assert.equal( resolve( 7.01 ).variables.urea_points, 1 );
	assert.equal( resolve( undefined ).points.urea, null );

	// The score waits for every banded number, as it does for a choice.
	const partial = calculator.compute( calculator.getVariablesForTest( { urea: 8, rr: 20 } ) );
	assert.equal( partial.score.value, null );
	assert.equal( partial.score.error, 'missing-value' );
} );

test( 'an input is shown only when its condition is true', () => {
	const calculator = new Calculator( load( 'pecarn-head' ) );
	const visible = ( inputs ) => calculator.resolveInputs( calculator.getVariablesForTest( inputs ) ).visible;

	// Nothing answered: the condition cannot be evaluated, the input stays hidden.
	assert.equal( visible( {} ).hematoma, false );
	assert.equal( visible( {} ).gcs_ams, true );
	assert.equal( visible( { age: 1 } ).hematoma, true );
	assert.equal( visible( { age: 1 } ).vomiting, false );
	assert.equal( visible( { age: 2 } ).vomiting, true );

	// What was ticked in an input that is hidden again counts for nothing.
	const resolved = calculator.resolveInputs( calculator.getVariablesForTest( { age: 2, hematoma: 1 } ) );
	assert.equal( resolved.variables.hematoma, 0 );
} );

test( 'a text output is the first range whose condition is true', () => {
	const calculator = new Calculator( load( 'pecarn-head' ) );
	const advice = ( inputs ) => calculator.compute( calculator.getVariablesForTest( inputs ) ).advice;

	assert.deepEqual( advice( { age: 2, vomiting: 1 } ), { raw: 2, value: 2, range: 1, error: null } );
	assert.equal( advice( { age: 2 } ).range, 3 );
	// Decided whatever the age.
	assert.equal( advice( { gcs_ams: 1 } ).range, 0 );
	// Not decidable without the age: no conclusion rather than the last one.
	assert.equal( advice( {} ).range, null );
	assert.equal( advice( {} ).value, null );
} );

test( 'rows of a repeated group that are left empty are ignored', () => {
	const calculator = new Calculator( load( 'bp-average' ) );
	const compute = ( sbp, dbp ) => calculator.compute( { sbp: sbp, dbp: dbp } );

	let results = compute( [ 120, null, 140 ], [ 80, null, 90 ] );
	assert.equal( results.n.value, 2 );
	assert.equal( results.sbp_mean.value, 130 );

	// A row half filled in holds everything back rather than being skipped.
	results = compute( [ 120, 140 ], [ 80, null ] );
	assert.equal( results.sbp_mean.value, 130 );
	assert.equal( results.dbp_mean.value, null );
	assert.equal( results.dbp_mean.error, 'missing-value' );

	// Nothing entered yet.
	results = compute( [ null ], [ null ] );
	assert.equal( results.n.value, null );
	assert.equal( results.n.error, 'missing-value' );
} );

