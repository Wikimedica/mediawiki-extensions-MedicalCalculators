<?php

namespace MediaWiki\Extension\MedicalCalculators\Tests\Unit;

use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionEvaluator;
use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionException;
use MediaWiki\Extension\MedicalCalculators\Expression\ExpressionParser;
use MediaWikiUnitTestCase;

/**
 * Runs tests/fixtures/expressions.json, which tests/node/expression.test.js
 * runs against the JavaScript implementation.
 *
 * @covers \MediaWiki\Extension\MedicalCalculators\Expression\ExpressionParser
 * @covers \MediaWiki\Extension\MedicalCalculators\Expression\ExpressionEvaluator
 */
class ExpressionTest extends MediaWikiUnitTestCase {

	public static function provideFixtures(): iterable {
		$fixtures = json_decode( file_get_contents( __DIR__ . '/../../fixtures/expressions.json' ), true );
		foreach ( $fixtures as $fixture ) {
			yield $fixture['expression'] . ' ' . json_encode( $fixture['variables'] ?? [] ) => [ $fixture ];
		}
	}

	/**
	 * @dataProvider provideFixtures
	 */
	public function testFixture( array $fixture ) {
		$parser = new ExpressionParser();
		$evaluator = new ExpressionEvaluator();

		try {
			$result = $evaluator->evaluate( $parser->parse( $fixture['expression'] ), $fixture['variables'] ?? [] );
		} catch ( ExpressionException $e ) {
			$this->assertSame( $fixture['error'] ?? 'no error', $e->getErrorCode(), $e->getMessage() );
			return;
		}

		$this->assertArrayNotHasKey( 'error', $fixture, 'An error was expected' );
		$this->assertSame( (float)$fixture['result'], $result );
	}

	public function testGetVariables() {
		$tree = ( new ExpressionParser() )->parse( 'if(b > 1, a + sqrt(c), -a) and not d' );
		$this->assertSame( [ 'b', 'a', 'c', 'd' ], ExpressionParser::getVariables( $tree ) );
	}

	public static function provideVariableNames(): array {
		return [
			[ 'qt', true ],
			[ 'heart_rate2', true ],
			[ 'Qt', false ],
			[ '2qt', false ],
			[ '_qt', false ],
			[ 'âge', false ],
			[ 'if', false ],
			[ 'sqrt', false ],
			[ 'and', false ],
			[ 'true', false ],
			[ '', false ],
		];
	}

	/**
	 * @dataProvider provideVariableNames
	 */
	public function testIsValidVariableName( string $name, bool $expected ) {
		$this->assertSame( $expected, ExpressionParser::isValidVariableName( $name ) );
	}
}
