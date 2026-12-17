<?php

namespace MediaWiki\Extension\MedicalCalculators\Tests\Unit;

use MediaWiki\Extension\MedicalCalculators\Calculator;
use MediaWiki\Extension\MedicalCalculators\Definition\DefinitionValidator;
use MediaWiki\Extension\MedicalCalculators\Renderer;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\MedicalCalculators\Definition\DefinitionValidator
 * @covers \MediaWiki\Extension\MedicalCalculators\Calculator
 */
class DefinitionValidatorTest extends MediaWikiUnitTestCase {

	private const FIXTURES = __DIR__ . '/../../fixtures/definitions';

	private static function load( string $id ): array {
		return json_decode( file_get_contents( self::FIXTURES . "/$id.json" ), true );
	}

	private function validate( $definition ): array {
		return ( new DefinitionValidator( 'fr' ) )->validate( $definition );
	}

	/** Error codes of a definition, without their parameters. */
	private function errorCodes( $definition ): array {
		return array_column( $this->validate( $definition )[1], 0 );
	}

	public static function provideFixtures(): iterable {
		foreach ( glob( self::FIXTURES . '/*.json' ) as $file ) {
			yield basename( $file, '.json' ) => [ basename( $file, '.json' ) ];
		}
	}

	/**
	 * The example definitions are valid and their embedded tests pass.
	 *
	 * @dataProvider provideFixtures
	 */
	public function testFixtureIsValid( string $id ) {
		[ $normalised, $errors ] = $this->validate( self::load( $id ) );
		$this->assertSame( [], $errors );
		$this->assertSame( $id, $normalised['id'] );
	}

	/**
	 * The definition sent to the browser is JSON the JavaScript engine can
	 * read: empty maps must not turn into lists.
	 *
	 * @dataProvider provideFixtures
	 */
	public function testClientDefinition( string $id ) {
		[ $normalised ] = $this->validate( self::load( $id ) );
		$client = json_decode( json_encode( Renderer::getClientDefinition( $normalised ) ) );

		foreach ( $client->tests as $test ) {
			$this->assertIsObject( $test->inputs );
		}
		foreach ( $client->outputs as $output ) {
			$this->assertObjectNotHasProperty( 'label', $output );
			foreach ( $output->ranges ?? [] as $range ) {
				$this->assertIsObject( $range );
			}
		}
	}

	public function testDefaults() {
		[ $normalised ] = $this->validate( [
			'schema' => 1,
			'id' => 'demo',
			'title' => [ 'fr' => 'Démo' ],
			'inputs' => [
				[ 'name' => 'a', 'label' => [ 'fr' => 'A' ], 'units' => [ [ 'code' => 'kg' ] ] ],
				[ 'name' => 'b', 'type' => 'boolean', 'label' => [ 'fr' => 'B' ] ],
			],
			'outputs' => [
				[ 'name' => 'score', 'label' => [ 'fr' => 'Score' ] ],
				[ 'name' => 'double', 'label' => [ 'fr' => 'Double' ], 'formula' => 'a * 2' ],
			],
			'tests' => [ [ 'inputs' => [ 'a' => 1.26, 'b' => 1 ], 'expect' => [ 'score' => 1, 'double' => 2.5 ] ] ],
		] );

		$this->assertSame( 'number', $normalised['inputs'][0]['type'] );
		$this->assertSame( [ 'code' => 'kg', 'factor' => 1.0, 'offset' => 0.0 ], $normalised['inputs'][0]['units'][0] );
		$this->assertSame( 1.0, $normalised['inputs'][1]['points'] );
		$this->assertSame( 0, $normalised['outputs'][0]['decimals'], 'A sum of points is a whole number' );
		$this->assertSame( 1, $normalised['outputs'][1]['decimals'] );
		$this->assertFalse( $normalised['outputs'][0]['hidden'] );
	}

	public static function provideInvalid(): iterable {
		$set = static function ( array $path, $value ): callable {
			return static function ( array &$definition ) use ( $path, $value ) {
				$target = &$definition;
				foreach ( $path as $key ) {
					$target = &$target[$key];
				}
				$target = $value;
			};
		};

		yield 'schema version' => [ $set( [ 'schema' ], 2 ), 'schema' ];
		yield 'unknown root property' => [ $set( [ 'formula' ], 'qt' ), 'unknown-property' ];
		yield 'uppercase id' => [ $set( [ 'id' ], 'QTc' ), 'id' ];
		yield 'missing title' => [ $set( [ 'title' ], null ), 'missing' ];
		yield 'title without the wiki language' => [ $set( [ 'title' ], [ 'en' => 'Corrected QT' ] ), 'text-language' ];
		yield 'no inputs' => [ $set( [ 'inputs' ], [] ), 'empty-list' ];
		yield 'no tests' => [ $set( [ 'tests' ], [] ), 'empty-list' ];
		yield 'reserved input name' => [ $set( [ 'inputs', 0, 'name' ], 'sqrt' ), 'name' ];
		yield 'duplicate name' => [ $set( [ 'inputs', 1, 'name' ], 'qt' ), 'duplicate-name' ];
		yield 'output named like an input' => [ $set( [ 'outputs', 0, 'name' ], 'qt' ), 'duplicate-name' ];
		yield 'unknown input type' => [ $set( [ 'inputs', 0, 'type' ], 'text' ), 'invalid' ];
		yield 'points on a number' => [ $set( [ 'inputs', 0, 'points' ], 2 ), 'unknown-property' ];
		yield 'mistyped limit' => [ $set( [ 'inputs', 0, 'maximum' ], 500 ), 'unknown-property' ];
		yield 'min above max' => [ $set( [ 'inputs', 0, 'min' ], 2000 ), 'min-max' ];
		yield 'unknown unit system' => [ $set( [ 'inputs', 0, 'units', 0, 'system' ], 'imperial' ), 'invalid' ];
		yield 'factor on the canonical unit' => [ $set( [ 'inputs', 0, 'units', 0, 'factor' ], 1000 ), 'unit-canonical' ];
		yield 'zero factor' => [ $set( [ 'inputs', 0, 'units', 1 ], [ 'code' => 's', 'factor' => 0 ] ), 'invalid' ];
		yield 'syntax error in a formula' => [ $set( [ 'outputs', 0, 'formula' ], 'qt / sqrt(60 / hr' ), 'expression' ];
		yield 'unknown variable in a formula' => [ $set( [ 'outputs', 0, 'formula' ], 'qt / rr' ), 'unknown-variable' ];
		yield 'formula using its own output' => [ $set( [ 'outputs', 0, 'formula' ], 'qtc + 1' ), 'unknown-variable' ];
		yield 'too many decimals' => [ $set( [ 'outputs', 0, 'decimals' ], 11 ), 'invalid' ];
		yield 'range with two bounds' => [ $set( [ 'outputs', 0, 'ranges', 0, 'below' ], 300 ), 'range-bounds' ];
		yield 'unbounded range before the last' => [ $set( [ 'outputs', 0, 'ranges', 0, 'max' ], null ), 'range-unbounded' ];
		yield 'unknown variable in a bound' => [ $set( [ 'outputs', 0, 'ranges', 1, 'below' ], 'if(male, 450, 460)' ), 'unknown-variable' ];
		yield 'unknown range level' => [ $set( [ 'outputs', 0, 'ranges', 0, 'level' ], 'red' ), 'invalid' ];
		yield 'hidden only output' => [ $set( [ 'outputs', 0, 'hidden' ], true ), 'no-visible-output' ];
		yield 'test on an unknown input' => [ $set( [ 'tests', 0, 'inputs', 'rr' ], 1 ), 'test-input' ];
		yield 'test on an unknown output' => [ $set( [ 'tests', 0, 'expect', 'qt2' ], 1 ), 'test-output' ];
		yield 'test value outside the limits' => [ $set( [ 'tests', 0, 'inputs', 'qt' ], 5000 ), 'test-value' ];
		yield 'boolean test value' => [ $set( [ 'tests', 0, 'inputs', 'female' ], 2 ), 'test-value' ];
		yield 'wrong expectation' => [ $set( [ 'tests', 1, 'expect', 'qtc' ], 440 ), 'test-failed' ];
		yield 'test without all the inputs' => [ $set( [ 'tests', 0, 'inputs' ], [ 'qt' => 400 ] ), 'test-no-result' ];
	}

	/**
	 * @dataProvider provideInvalid
	 */
	public function testInvalid( callable $break, string $expectedError ) {
		$definition = self::load( 'qtc-bazett' );
		$break( $definition );

		[ $normalised, $errors ] = $this->validate( $definition );
		$this->assertNull( $normalised );
		$this->assertContains( $expectedError, array_column( $errors, 0 ) );
	}

	public function testFailedTestReportsReadableNumbers() {
		$definition = self::load( 'wells-pe' );
		$definition['tests'][1]['expect']['wells'] = 4;
		[ , $errors ] = $this->validate( $definition );
		$this->assertSame( [ [ 'test-failed', '2', 'wells', '4', '4.5' ] ], $errors );
	}

	public function testNotAnObject() {
		$this->assertSame( [ 'not-object' ], $this->errorCodes( 'qtc' ) );
		$this->assertSame( [ 'not-object' ], $this->errorCodes( [ 1, 2 ] ) );
	}

	public function testScoreNeedsPoints() {
		$definition = self::load( 'qtc-bazett' );
		unset( $definition['outputs'][0]['formula'], $definition['inputs'][2] );
		unset( $definition['outputs'][0]['ranges'], $definition['tests'][2]['inputs']['female'] );
		$this->assertContains( 'no-points', $this->errorCodes( $definition ) );
	}

	public function testChoiceTestValueMustBeAnOption() {
		$definition = self::load( 'glasgow-coma-scale' );
		$definition['tests'][0]['inputs']['eye'] = 5;
		$this->assertContains( 'test-value', $this->errorCodes( $definition ) );
	}

	/**
	 * The interpretation follows the displayed (rounded) value, and a bound
	 * may depend on another input.
	 */
	public function testRanges() {
		[ $normalised ] = $this->validate( self::load( 'qtc-bazett' ) );
		$calculator = new Calculator( $normalised );
		$range = static function ( float $qt, int $female ) use ( $calculator ) {
			$variables = $calculator->getVariables( [ 'qt' => $qt, 'hr' => 60, 'female' => $female ] );
			return $calculator->compute( $variables )['qtc']['range'];
		};

		$this->assertSame( 0, $range( 390, 0 ), '"max" includes its bound' );
		$this->assertSame( 1, $range( 391, 0 ), 'Above 390 is no longer short' );
		$this->assertSame( 0, $range( 390.4, 0 ), 'Displayed as 390, so interpreted as 390' );
		$this->assertSame( 1, $range( 449, 0 ), 'Normal for a man' );
		$this->assertSame( 2, $range( 450, 0 ), '"below" excludes its bound: prolonged for a man' );
		$this->assertSame( 1, $range( 450, 1 ), 'Normal for a woman' );
		$this->assertSame( 2, $range( 460, 1 ), 'Prolonged for a woman' );
		$this->assertSame( 2, $range( 499, 1 ) );
		$this->assertSame( 3, $range( 500, 1 ) );
		$this->assertSame( 3, $range( 501, 1 ) );
	}

	public function testMissingValue() {
		[ $normalised ] = $this->validate( self::load( 'serum-osmolality' ) );
		$calculator = new Calculator( $normalised );
		$results = $calculator->compute(
			$calculator->getVariables( [ 'na' => 140, 'glucose' => 5, 'urea' => 5 ] )
		);

		$this->assertSame( 290.0, $results['osm']['value'], 'An output only needs the inputs it uses' );
		$this->assertNull( $results['gap']['value'] );
		$this->assertNull( $results['gap']['range'] );
		$this->assertSame( 'missing-value', $results['gap']['error'] );
	}

	/**
	 * A checkbox may be given as true or false, and a checkbox left out is
	 * not ticked: programs outside the wiki need not know its points.
	 */
	public function testCheckboxGivenAsBoolean() {
		[ $normalised ] = $this->validate( self::load( 'wells-pe' ) );
		$calculator = new Calculator( $normalised );
		$wells = static fn ( array $inputs ) => $calculator->compute( $inputs )['wells']['value'];

		// Signs of DVT are worth 3 points, a heart rate above 100 1.5.
		$this->assertSame( 4.5, $wells( [ 'dvt' => true, 'hr' => true ] ) );
		$this->assertSame( 4.5, $wells( [ 'dvt' => 3.0, 'hr' => 1.5 ] ) );
		$this->assertSame( 0.0, $wells( [ 'dvt' => false, 'hr' => false ] ) );
		$this->assertSame( 3.0, $wells( [ 'dvt' => true ] ), 'A checkbox left out is not ticked' );
		$this->assertSame( 4.5, $wells( $calculator->getVariables( [ 'dvt' => true, 'hr' => 1 ] ) ) );
		$this->assertSame(
			$calculator->getVariables( [ 'dvt' => 1 ] ),
			$calculator->getVariablesForTest( [ 'dvt' => 1 ] ),
			'The old name still works'
		);
	}

	public function testBands() {
		$definition = self::load( 'curb-65' );
		[ $normalised, $errors ] = $this->validate( $definition );
		$this->assertSame( [], $errors );
		$this->assertSame( [ [ 'max' => 7.0, 'points' => 0.0 ], [ 'points' => 1.0 ] ], $normalised['inputs'][1]['bands'] );

		// Only the last band may be open-ended.
		$broken = $definition;
		$broken['inputs'][1]['bands'] = [ [ 'points' => 0 ], [ 'max' => 7, 'points' => 1 ] ];
		$this->assertContains( [ 'range-unbounded', 'input2_band1' ], $this->validate( $broken )[1] );

		$broken = $definition;
		unset( $broken['inputs'][1]['bands'][0]['points'] );
		$this->assertContains( [ 'missing', 'input2_band1', 'points' ], $this->validate( $broken )[1] );

		// The points of a banded number are a variable of their own.
		$broken = $definition;
		$broken['outputs'][0]['name'] = 'urea_points';
		$this->assertContains( [ 'duplicate-name', 'output1', 'urea_points' ], $this->validate( $broken )[1] );

		// The same score written as a formula.
		$formula = $definition;
		$formula['outputs'][0]['formula'] = 'confusion + urea_points + rr_points + low_bp + age_points';
		$this->assertSame( [], $this->validate( $formula )[1] );
	}

	public function testShowIf() {
		$definition = self::load( 'pecarn-head' );
		$this->assertSame( [], $this->validate( $definition )[1] );

		// A condition may only use the inputs that precede it.
		$broken = $definition;
		$broken['inputs'][1]['showIf'] = 'vomiting';
		$this->assertContains( [ 'unknown-variable', 'input2', 'vomiting' ], $this->validate( $broken )[1] );

		$broken = $definition;
		$broken['inputs'][3]['showIf'] = 'age ==';
		$this->assertSame( 'expression', $this->validate( $broken )[1][0][0] );
	}

	public function testTextOutput() {
		$definition = self::load( 'pecarn-head' );
		[ $normalised, $errors ] = $this->validate( $definition );
		$this->assertSame( [], $errors );
		$this->assertSame( 'text', $normalised['outputs'][0]['type'] );
		$this->assertTrue( $normalised['outputs'][0]['hideValue'] );

		// Every range but the last needs its condition.
		$broken = $definition;
		unset( $broken['outputs'][0]['ranges'][1]['when'] );
		$this->assertContains( [ 'missing', 'output1_range2', 'when' ], $this->validate( $broken )[1] );

		// A text output has no formula, and a number output no conditions.
		$broken = $definition;
		$broken['outputs'][0]['formula'] = '1';
		$this->assertContains( [ 'unknown-property', 'output1', 'formula' ], $this->validate( $broken )[1] );

		$broken = self::load( 'curb-65' );
		$broken['outputs'][0]['ranges'][0]['when'] = 'confusion';
		$this->assertContains( [ 'unknown-property', 'output1_range1', 'when' ], $this->validate( $broken )[1] );

		// A test expects a text output by the number of its range.
		$broken = $definition;
		$broken['tests'][0]['expect']['advice'] = 5;
		$this->assertContains( [ 'test-value', '1', 'advice' ], $this->validate( $broken )[1] );

		$broken = $definition;
		$broken['tests'][0]['expect']['advice'] = 4;
		$this->assertContains( [ 'test-failed', '1', 'advice', '4', '3' ], $this->validate( $broken )[1] );
	}

	public function testRepeatedInputs() {
		$definition = self::load( 'bp-average' );
		[ $normalised, $errors ] = $this->validate( $definition );
		$this->assertSame( [], $errors );
		$this->assertSame( 'readings', $normalised['inputs'][0]['repeat'] );
		$this->assertSame( [ 150.0, 140.0, 136.0 ], $normalised['tests'][1]['inputs']['sbp'] );

		// A repeated input only has a value inside an aggregate.
		$broken = $definition;
		$broken['outputs'][1]['formula'] = 'sbp + 1';
		$this->assertContains( [ 'repeat-outside', 'output2', 'sbp' ], $this->validate( $broken )[1] );

		// An aggregate takes the rows of a repeated group, and is not nested.
		$broken = $definition;
		$broken['outputs'][1]['formula'] = 'mean(n)';
		$this->assertContains( [ 'aggregate', 'output2', 'mean' ], $this->validate( $broken )[1] );
		$broken['outputs'][1]['formula'] = 'sum(mean(sbp))';
		$this->assertContains( [ 'aggregate', 'output2', 'mean' ], $this->validate( $broken )[1] );

		// The inputs of a group follow one another.
		$broken = $definition;
		array_splice( $broken['inputs'], 1, 0, [ [ 'name' => 'age', 'label' => [ 'fr' => 'Âge' ] ] ] );
		$this->assertContains( [ 'repeat-split', 'input3', 'readings' ], $this->validate( $broken )[1] );

		$broken = $definition;
		$broken['inputs'][1]['showIf'] = 'sbp > 0';
		$this->assertContains( [ 'repeat-unsupported', 'input2', 'showIf' ], $this->validate( $broken )[1] );

		// In a test a repeated input takes one value per row.
		$broken = $definition;
		$broken['tests'][0]['inputs']['sbp'] = 120;
		$this->assertContains( [ 'test-value', '1', 'sbp' ], $this->validate( $broken )[1] );
		$broken['tests'][0]['inputs']['sbp'] = [ 120, 900 ];
		$this->assertContains( [ 'test-value', '1', 'sbp' ], $this->validate( $broken )[1] );

		// Repeated inputs are not added up by an output without a formula.
		$broken = $definition;
		$broken['inputs'][0]['type'] = 'boolean';
		unset( $broken['inputs'][0]['units'], $broken['inputs'][0]['min'], $broken['inputs'][0]['max'] );
		unset( $broken['outputs'][1]['formula'] );
		$this->assertContains( [ 'no-points', 'output2' ], $this->validate( $broken )[1] );
	}

	public function testRowsLeftEmptyAreIgnored() {
		[ $normalised ] = $this->validate( self::load( 'bp-average' ) );
		$calculator = new Calculator( $normalised );
		$compute = static fn ( array $sbp, array $dbp ) => $calculator->compute( [ 'sbp' => $sbp, 'dbp' => $dbp ] );

		$results = $compute( [ 120.0, null, 140.0 ], [ 80.0, null, 90.0 ] );
		$this->assertSame( 2.0, $results['n']['value'] );
		$this->assertSame( 130.0, $results['sbp_mean']['value'] );

		// A row half filled in holds everything back rather than being skipped.
		$results = $compute( [ 120.0, 140.0 ], [ 80.0, null ] );
		$this->assertSame( 130.0, $results['sbp_mean']['value'] );
		$this->assertNull( $results['dbp_mean']['value'] );
		$this->assertSame( 'missing-value', $results['dbp_mean']['error'] );

		// Nothing entered yet.
		$results = $compute( [ null ], [ null ] );
		$this->assertNull( $results['n']['value'] );
		$this->assertSame( 'missing-value', $results['n']['error'] );
	}

	public function testSizeLimits() {
		$definition = self::load( 'qtc-bazett' );

		$broken = $definition;
		$broken['tests'] = array_fill( 0, DefinitionValidator::MAX_ITEMS['tests'] + 1, $definition['tests'][0] );
		$this->assertContains( [ 'too-many', 'tests', '200' ], $this->validate( $broken )[1] );

		$broken = $definition;
		$broken['outputs'][0]['formula'] = 'qt' . str_repeat( ' + 1', 250 );
		$this->assertContains( [ 'expression-too-long', 'output1', '1000' ], $this->validate( $broken )[1] );

		$broken['outputs'][0]['formula'] = 'qt' . str_repeat( ' + 1', 200 );
		$this->assertNotContains( 'expression-too-long', $this->errorCodes( $broken ) );
	}

	public function testDates() {
		$definition = self::load( 'pregnancy-dating' );
		[ $normalised, $errors ] = $this->validate( $definition );
		$this->assertSame( [], $errors );
		// Dates of a test become day numbers.
		$this->assertSame( [ 'lmp' => 19723.0, 'today' => 19828.0 ], $normalised['tests'][0]['inputs'] );
		$this->assertSame( 20003.0, $normalised['tests'][0]['expect']['edd'] );
		$this->assertSame( 'date', $normalised['outputs'][0]['type'] );

		// A failed expectation is reported as a date.
		$broken = $definition;
		$broken['tests'][0]['expect']['edd'] = '2024-10-08';
		$this->assertContains(
			[ 'test-failed', '1', 'edd', '2024-10-08', '2024-10-07' ],
			$this->validate( $broken )[1]
		);

		// Without the day it runs on, a test that needs it has no result.
		$broken = $definition;
		unset( $broken['tests'][1]['inputs']['today'] );
		$this->assertContains( [ 'test-no-result', '2', 'weeks', '15' ], $this->validate( $broken )[1] );

		// A date is written YYYY-MM-DD and exists; a number is not a date, nor a date a number.
		foreach ( [ '2024-02-30', '01/01/2024', 19723 ] as $value ) {
			$broken = $definition;
			$broken['tests'][0]['inputs']['lmp'] = $value;
			$this->assertContains( [ 'test-value', '1', 'lmp' ], $this->validate( $broken )[1] );
		}
		$broken = $definition;
		$broken['tests'][0]['expect']['weeks'] = '2024-01-01';
		$this->assertContains( [ 'test-value', '1', 'weeks' ], $this->validate( $broken )[1] );

		// today belongs to the engine.
		$broken = $definition;
		$broken['inputs'][0]['name'] = 'today';
		$this->assertContains( [ 'name', 'input1', 'today' ], $this->validate( $broken )[1] );

		// A date output needs a formula, and a date input adds nothing to a score.
		$broken = $definition;
		unset( $broken['outputs'][0]['formula'] );
		$this->assertContains( [ 'missing', 'output1', 'formula' ], $this->validate( $broken )[1] );
		$broken = $definition;
		unset( $broken['outputs'][1]['formula'] );
		$this->assertContains( [ 'no-points', 'output2' ], $this->validate( $broken )[1] );
	}

	public function testInlineOutput() {
		$definition = self::load( 'pregnancy-dating' );
		[ $normalised, $errors ] = $this->validate( $definition );
		$this->assertSame( [], $errors );
		$this->assertTrue( $normalised['outputs'][2]['inline'] );
		$this->assertArrayNotHasKey( 'inline', $normalised['outputs'][1] );

		$definition['outputs'][2]['inline'] = 'yes';
		$this->assertContains( [ 'invalid', 'output3', 'inline' ], $this->validate( $definition )[1] );
	}

	public function testNameInheritedByJavaScriptObjectsIsReserved() {
		$broken = self::load( 'qtc-bazett' );
		$broken['inputs'][0]['name'] = 'constructor';
		$this->assertContains( [ 'name', 'input1', 'constructor' ], $this->validate( $broken )[1] );

		$broken = self::load( 'bp-average' );
		$broken['inputs'][0]['repeat'] = 'constructor';
		$broken['inputs'][1]['repeat'] = 'constructor';
		$this->assertContains( [ 'invalid', 'input1', 'repeat' ], $this->validate( $broken )[1] );
	}

	public function testCheckboxWorthNothingCannotBeReadByAnExpression() {
		// "female" is read by the bound of a range.
		$broken = self::load( 'qtc-bazett' );
		$broken['inputs'][2]['points'] = 0;
		$this->assertContains(
			[ 'zero-points-used', 'input3', 'female', 'output1_range2' ],
			$this->validate( $broken )[1]
		);

		// A criterion worth nothing in a score that no expression reads is fine.
		$fine = self::load( 'wells-pe' );
		$fine['inputs'][0]['points'] = 0;
		$this->assertNotContains( 'zero-points-used', $this->errorCodes( $fine ) );
	}

	public function testRangesCoverEveryValueInOrder() {
		$definition = self::load( 'qtc-bazett' );

		// Without the last, unbounded range a value past 500 has no interpretation.
		$broken = $definition;
		array_pop( $broken['outputs'][0]['ranges'] );
		$this->assertContains( [ 'range-open-end', 'output1_range3' ], $this->validate( $broken )[1] );

		// A range after a larger bound never applies.
		$broken = $definition;
		$broken['outputs'][0]['ranges'][1] = [ 'below' => 380, 'label' => [ 'fr' => 'x' ] ];
		$this->assertContains( [ 'range-order', 'output1_range2', '380', '390' ], $this->validate( $broken )[1] );

		// "max 390" then "below 390" is empty, "below 390" then "max 390" is not.
		$broken['outputs'][0]['ranges'][1]['below'] = 390;
		$this->assertContains( 'range-order', $this->errorCodes( $broken ) );
		$broken['outputs'][0]['ranges'][0] = [ 'below' => 390, 'label' => [ 'fr' => 'x' ] ];
		$broken['outputs'][0]['ranges'][1] = [ 'max' => 390, 'label' => [ 'fr' => 'x' ] ];
		$this->assertNotContains( 'range-order', $this->errorCodes( $broken ) );
	}

	public function testDecimalCommaIsRefused() {
		$definition = self::load( 'qtc-bazett' );

		// Would be read as "qt * 0 rounded to 5 decimals".
		$broken = $definition;
		$broken['outputs'][0]['formula'] = 'round(qt * 0,5)';
		$this->assertContains(
			[ 'decimal-comma', 'output1', 'round(qt * 0,5)', '0,5' ],
			$this->validate( $broken )[1]
		);

		$fine = $definition;
		// A name that ends with a digit, a decimal number, a space after the comma.
		foreach ( [ 'round(qt / sqrt(60 / hr),1)', 'max(qt, 0.5,1)', 'max(0, 5 * qt)' ] as $formula ) {
			$fine['outputs'][0]['formula'] = $formula;
			$this->assertNotContains( 'decimal-comma', $this->errorCodes( $fine ), $formula );
		}
	}

	public function testLanguageCodeWithHyphen() {
		$json = str_replace( '"fr":', '"pt-br":', file_get_contents( self::FIXTURES . '/qtc-bazett.json' ) );
		$this->assertSame( [], ( new DefinitionValidator( 'pt-br' ) )->validate( json_decode( $json, true ) )[1] );
	}
}
