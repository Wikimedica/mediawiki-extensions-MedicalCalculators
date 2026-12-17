<?php

namespace MediaWiki\Extension\MedicalCalculators\Tests\Integration;

use MediaWiki\Api\ApiUsageException;
use MediaWiki\MainConfigNames;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Title\Title;

/**
 * @covers \MediaWiki\Extension\MedicalCalculators\Api\ApiMedicalCalculator
 * @covers \MediaWiki\Extension\MedicalCalculators\CalculatorLookup
 * @covers \MediaWiki\Extension\MedicalCalculators\Hooks
 * @group Database
 * @group API
 */
class ApiMedicalCalculatorTest extends ApiTestCase {

	/**
	 * In the user namespace, which wikis that review revisions (ApprovedRevs)
	 * usually leave alone: an unreviewed page is otherwise rendered empty.
	 */
	private const PAGE = 'User:Calculator API test';

	protected function setUp(): void {
		parent::setUp();
		// The core API test base switches the wiki to English, which some
		// extensions refuse on a wiki in another language; the definitions
		// used here are in French.
		$this->overrideConfigValue( MainConfigNames::LanguageCode, 'fr' );
		// Let the pages of these tests (see PAGE) define calculators.
		$this->overrideConfigValue( 'MedicalCalculatorsNamespaces', [ NS_USER ] );
	}

	/**
	 * Save a page and let its page properties be written, as they are
	 * after the response on a real wiki.
	 */
	private function save( string $title, string $text ) {
		$status = $this->editPage( $title, $text );
		$this->runDeferredUpdates();
		$this->runJobs( [ 'minJobs' => 0 ] );
		return $status;
	}

	private function pageName(): string {
		return Title::newFromText( self::PAGE )->getPrefixedText();
	}

	private static function wikitext( string $id ): string {
		$json = file_get_contents( __DIR__ . '/../../fixtures/definitions/perc.json' );
		$json = str_replace( '"id": "perc"', '"id": "' . $id . '"', $json );
		return "Text.\n\n<medicalcalculator>$json</medicalcalculator>";
	}

	public function testDefinition() {
		$this->save( self::PAGE, self::wikitext( 'api-test' ) );

		[ $data ] = $this->doApiRequest( [ 'action' => 'medicalcalculator', 'id' => 'api-test' ] );
		$result = $data['medicalcalculator'];

		$this->assertSame( 'api-test', $result['id'] );
		$this->assertSame( $this->pageName(), $result['title'] );
		$this->assertFalse( $result['approved'] );
		$this->assertSame( 'api-test', $result['definition']['id'] );
		$this->assertCount( 8, $result['definition']['inputs'] );
		$this->assertEquals( [ 'criteria' => 0 ], $result['definition']['tests'][0]['expect'] );
	}

	/**
	 * Programs that run a copy of the engine compare its version to the one
	 * of the wiki.
	 */
	public function testVersion() {
		$this->save( self::PAGE, self::wikitext( 'api-test' ) );
		$version = json_decode( file_get_contents( __DIR__ . '/../../../extension.json' ), true )['version'];

		foreach ( [ [], [ 'id' => 'api-test' ] ] as $params ) {
			[ $data ] = $this->doApiRequest( [ 'action' => 'medicalcalculator' ] + $params );
			$this->assertSame( $version, $data['medicalcalculator']['version'] );
		}
	}

	/**
	 * The schema is the file of the extension, unchanged.
	 */
	public function testSchema() {
		[ $data ] = $this->doApiRequest( [ 'action' => 'medicalcalculator', 'schema' => '1' ] );
		$this->assertSame( file_get_contents( __DIR__ . '/../../../docs/schema-v1.json' ), $data['text'] );
		$this->assertSame( 'application/schema+json', $data['mime'] );
		$this->assertArrayNotHasKey( 'medicalcalculator', $data );
	}

	public function testUnknownSchemaVersion() {
		$this->expectException( ApiUsageException::class );
		$this->doApiRequest( [ 'action' => 'medicalcalculator', 'schema' => '2' ] );
	}

	public function testSchemaAndIdTogether() {
		$this->expectException( ApiUsageException::class );
		$this->doApiRequest( [ 'action' => 'medicalcalculator', 'schema' => '1', 'id' => 'api-test' ] );
	}

	public function testList() {
		$this->save( self::PAGE, self::wikitext( 'api-test' ) );
		// Transcluding a calculator does not define it.
		$this->save( 'User:Calculator API transclusion', '{{:' . self::PAGE . '}}' );

		[ $data ] = $this->doApiRequest( [ 'action' => 'medicalcalculator' ] );
		$this->assertSame(
			[ [ 'id' => 'api-test', 'title' => $this->pageName() ] ],
			array_map(
				static fn ( $item ) => [ 'id' => $item['id'], 'title' => $item['title'] ],
				$data['medicalcalculator']['calculators']
			)
		);
	}

	public function testSectionTransclusionDoesNotDefine() {
		if ( !in_array( 'lsth', $this->getServiceContainer()->getParser()->getFunctionHooks() ) ) {
			$this->markTestSkipped( 'Needs the LabeledSectionTransclusion extension' );
		}
		$this->save( self::PAGE, "== Calculator ==\n" . self::wikitext( 'api-test' ) );
		$status = $this->save( 'User:Calculator API section', '{{#lsth:' . self::PAGE . '|Calculator}}' );
		$this->assertStatusGood( $status );

		[ $data ] = $this->doApiRequest( [ 'action' => 'medicalcalculator' ] );
		$this->assertSame( [ $this->pageName() ], array_column( $data['medicalcalculator']['calculators'], 'title' ) );
	}

	public function testIdentifierIsUniqueOnTheWiki() {
		$this->save( self::PAGE, self::wikitext( 'api-test' ) );
		$status = $this->save( 'User:Calculator API duplicate', self::wikitext( 'api-test' ) );
		$this->assertStatusError( 'medicalcalculators-save-blocked', $status );
	}

	public function testRemovedCalculatorIsNoLongerServed() {
		$this->save( self::PAGE, self::wikitext( 'api-test' ) );
		// Kept as text: no longer a calculator.
		$this->save( self::PAGE, '<nowiki>' . self::wikitext( 'api-test' ) . '</nowiki>' );

		$this->expectException( ApiUsageException::class );
		$this->expectExceptionMessageMatches( '/api-test/' );
		$this->doApiRequest( [ 'action' => 'medicalcalculator', 'id' => 'api-test' ] );
	}
}
