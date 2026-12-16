<?php

namespace MediaWiki\Extension\MedicalCalculators\Tests\Unit;

use MediaWiki\Extension\MedicalCalculators\Calculator;
use MediaWiki\Extension\MedicalCalculators\Definition\DefinitionValidator;
use MediaWiki\Extension\MedicalCalculators\Definition\ParameterMapper;
use MediaWiki\Extension\MedicalCalculators\Definition\TableValidator;
use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionEvaluator;
use MediaWiki\Extension\MedicalCalculators\Renderer;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\MedicalCalculators\Definition\TableValidator
 * @covers \MediaWiki\Extension\MedicalCalculators\Definition\DefinitionValidator
 * @covers \MediaWiki\Extension\MedicalCalculators\Definition\ParameterMapper
 * @covers \MediaWiki\Extension\MedicalCalculators\Expression\ExpressionEvaluator
 */
class TableValidatorTest extends MediaWikiUnitTestCase {

	private static function load(): array {
		return json_decode(
			file_get_contents( __DIR__ . '/../../fixtures/definitions/weight-for-age-boys-who.json' ),
			true
		);
	}

	private function errors( array $definition ): array {
		return ( new DefinitionValidator( 'fr' ) )->validate( $definition )[1];
	}

	public function testTablesAreKeptAndSentToTheBrowser() {
		[ $normalised, $errors ] = ( new DefinitionValidator( 'fr' ) )->validate( self::load() );
		$this->assertSame( [], $errors );
		$this->assertSame( [ 'month', 'l', 'm', 's' ], $normalised['tables'][0]['columns'] );
		$this->assertCount( 25, $normalised['tables'][0]['rows'] );
		$this->assertSame( [ 0.0, 0.3487, 3.3464, 0.14602 ], $normalised['tables'][0]['rows'][0] );
		$this->assertSame( $normalised['tables'], Renderer::getClientDefinition( $normalised )['tables'] );

		// Between two rows the value is interpolated; outside of the table there is none.
		$calculator = new Calculator( $normalised );
		$results = $calculator->compute( [ 'age' => 6.5, 'weight' => 8.0 ] );
		$this->assertSame( 8.1155, $results['m']['value'] );
		$results = $calculator->compute( [ 'age' => 24.5, 'weight' => 12.0 ] );
		$this->assertNull( $results['m']['value'] );
		$this->assertSame( 'domain', $results['m']['error'] );
	}

	public static function provideBrokenTables(): iterable {
		$rows = [ [ 0, 1 ], [ 1, 2 ] ];
		yield 'not a list' => [ [ 'name' => 't' ], [ 'invalid', 'definition', 'tables' ] ];
		yield 'no name' => [ [ [ 'columns' => [ 'x', 'y' ], 'rows' => $rows ] ], [ 'missing', 'table1', 'name' ] ];
		yield 'bad name' => [ [ [ 'name' => 'T', 'columns' => [ 'x', 'y' ], 'rows' => $rows ] ], [ 'name', 'table1', 'T' ] ];
		yield 'one column' => [ [ [ 'name' => 't', 'columns' => [ 'x' ], 'rows' => $rows ] ], [ 'table-columns', 'table1' ] ];
		yield 'same column twice' => [
			[ [ 'name' => 't', 'columns' => [ 'x', 'x' ], 'rows' => $rows ] ],
			[ 'table-columns', 'table1' ],
		];
		yield 'one row' => [
			[ [ 'name' => 't', 'columns' => [ 'x', 'y' ], 'rows' => [ [ 0, 1 ] ] ] ],
			[ 'table-rows', 'table1' ],
		];
		yield 'short row' => [
			[ [ 'name' => 't', 'columns' => [ 'x', 'y' ], 'rows' => [ [ 0, 1 ], [ 1 ] ] ] ],
			[ 'table-row', 'table1', '2', '2' ],
		];
		yield 'not a number' => [
			[ [ 'name' => 't', 'columns' => [ 'x', 'y' ], 'rows' => [ [ 0, 1 ], [ 1, '2' ] ] ] ],
			[ 'table-row', 'table1', '2', '2' ],
		];
		yield 'key not growing' => [
			[ [ 'name' => 't', 'columns' => [ 'x', 'y' ], 'rows' => [ [ 0, 1 ], [ 2, 2 ], [ 2, 3 ] ] ] ],
			[ 'table-order', 'table1', '3', 'x' ],
		];
		yield 'same name twice' => [
			[
				[ 'name' => 't', 'columns' => [ 'x', 'y' ], 'rows' => $rows ],
				[ 'name' => 't', 'columns' => [ 'x', 'y' ], 'rows' => $rows ],
			],
			[ 'table-duplicate', 'table2', 't' ],
		];
		yield 'unknown property' => [
			[ [ 'name' => 't', 'columns' => [ 'x', 'y' ], 'rows' => $rows, 'unit' => 'kg' ] ],
			[ 'unknown-property', 'table1', 'unit' ],
		];
	}

	/**
	 * @dataProvider provideBrokenTables
	 */
	public function testBrokenTable( $tables, array $error ) {
		$this->assertContains( $error, TableValidator::validate( $tables )[1] );
	}

	public function testLookupsAreChecked() {
		$definition = self::load();
		$definition['outputs'][0]['formula'] = 'lookup(growth, l, age)';
		$this->assertContains( [ 'lookup-table', 'output1', 'growth' ], $this->errors( $definition ) );

		$definition['outputs'][0]['formula'] = 'lookup(wfa, sd, age)';
		$this->assertContains( [ 'lookup-column', 'output1', 'wfa', 'sd' ], $this->errors( $definition ) );

		$definition['outputs'][0]['formula'] = 'lookup(wfa, 2, age)';
		$this->assertContains( [ 'lookup-syntax', 'output1' ], $this->errors( $definition ) );

		// The key is an expression like another.
		$definition['outputs'][0]['formula'] = 'lookup(wfa, l, weeks)';
		$this->assertContains( [ 'unknown-variable', 'output1', 'weeks' ], $this->errors( $definition ) );

		// A table is not a variable.
		$definition['outputs'][0]['formula'] = 'wfa + 1';
		$this->assertContains( [ 'unknown-variable', 'output1', 'wfa' ], $this->errors( $definition ) );

		// A lookup nested in another expression is checked too.
		$definition['outputs'][0]['formula'] = 'if(age > 1, 2 * lookup(nope, l, age), 0)';
		$this->assertContains( [ 'lookup-table', 'output1', 'nope' ], $this->errors( $definition ) );
	}

	public function testParameters() {
		[ $definition, $errors ] = ( new ParameterMapper( 'fr' ) )->map( [
			'table1_name' => 'doses',
			'table1_columns' => 'weight; dose ;max',
			'table1_rows' => "5; 40; 80\n\n10 ; 80,5 ; 160\n20;160;320\n",
		] );
		$this->assertSame( [], $errors );
		$this->assertSame(
			[ [
				'name' => 'doses',
				'columns' => [ 'weight', 'dose', 'max' ],
				'rows' => [ [ 5.0, 40.0, 80.0 ], [ 10.0, 80.5, 160.0 ], [ 20.0, 160.0, 320.0 ] ],
			] ],
			$definition['tables']
		);

		[ , $errors ] = ( new ParameterMapper( 'fr' ) )->map( [ 'table1_rows' => "5; 40\n10; quarante" ] );
		$this->assertSame( [ [ 'param-table-row', 'table1_rows', '2', '10; quarante' ] ], $errors );

		// No table, no key.
		[ $definition ] = ( new ParameterMapper( 'fr' ) )->map( [ 'id' => 'x' ] );
		$this->assertArrayNotHasKey( 'tables', $definition );
	}

	public function testPhiAgreesWithTheErrorFunction() {
		// Reference values of the standard normal distribution function.
		$reference = [
			'-6' => 9.865876450377e-10, '-3' => 0.0013498980316301, '-1.96' => 0.02499789514822,
			'-1' => 0.15865525393146, '0' => 0.5, '0.5' => 0.69146246127401, '1.645' => 0.95001509446087,
			'2' => 0.97724986805182, '3' => 0.99865010196837,
		];
		foreach ( $reference as $z => $expected ) {
			$this->assertEqualsWithDelta( $expected, ExpressionEvaluator::phi( (float)$z ), 1e-13, "phi($z)" );
		}
	}
}
