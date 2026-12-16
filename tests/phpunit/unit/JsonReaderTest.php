<?php

namespace MediaWiki\Extension\MedicalCalculators\Tests\Unit;

use MediaWiki\Extension\MedicalCalculators\Definition\JsonReader;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\MedicalCalculators\Definition\JsonReader
 */
class JsonReaderTest extends MediaWikiUnitTestCase {

	public function testPlainJson() {
		$this->assertSame( [ [ 'id' => 'a', 'n' => 1.5 ], null ], JsonReader::decode( '{ "id": "a", "n": 1.5 }' ) );
	}

	public function testSyntaxError() {
		[ $definition, $error ] = JsonReader::decode( '{ "id": }' );
		$this->assertNull( $definition );
		$this->assertNotNull( $error );
	}

	public function testRefWithPlainQuotes() {
		[ $definition, $error ] = JsonReader::decode(
			'{ "references": { "fr": "<ref name="bazett1920" /><ref name="a b" group="note">Texte "cité"</ref>" } }'
		);
		// Only the tags are repaired: a plain quote elsewhere is still an error.
		$this->assertNotNull( $error );

		[ $definition, $error ] = JsonReader::decode(
			'{ "references": { "fr": "<ref name="bazett1920" /><ref name="a b" group="note">Texte</ref>" } }'
		);
		$this->assertNull( $error );
		$this->assertSame(
			'<ref name="bazett1920" /><ref name="a b" group="note">Texte</ref>',
			$definition['references']['fr']
		);
	}

	public function testEscapedRefIsUnchanged() {
		[ $definition, $error ] = JsonReader::decode( '{ "fr": "<ref name=\"x\" />" }' );
		$this->assertNull( $error );
		$this->assertSame( '<ref name="x" />', $definition['fr'] );
	}
}
