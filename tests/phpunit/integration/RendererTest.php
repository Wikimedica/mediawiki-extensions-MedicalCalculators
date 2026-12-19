<?php

namespace MediaWiki\Extension\MedicalCalculators\Tests\Integration;

use MediaWiki\MainConfigNames;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\MedicalCalculators\Renderer
 * @covers \MediaWiki\Extension\MedicalCalculators\Hooks
 * @group Database
 */
class RendererTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( MainConfigNames::LanguageCode, 'fr' );
		$this->overrideConfigValue( 'MedicalCalculatorsNamespaces', [ NS_USER ] );
	}

	private function render( callable $edit ): string {
		$definition = json_decode(
			file_get_contents( __DIR__ . '/../../fixtures/definitions/qtc-bazett.json' ),
			true
		);
		$edit( $definition );
		$json = json_encode( $definition, JSON_UNESCAPED_UNICODE );
		$parser = $this->getServiceContainer()->getParserFactory()->create();
		return $parser->parse(
			"<medicalcalculator>$json</medicalcalculator>",
			Title::newFromText( 'User:Renderer test' ),
			ParserOptions::newFromAnon()
		)->getRawText();
	}

	public function testNotesAndMethodInTabs() {
		$html = $this->render( static function () {
		} );

		$this->assertStringContainsString( 'class="cdx-tabs ext-medcalc-tabs"', $html );
		$this->assertMatchesRegularExpression(
			'/role="tab"[^>]*aria-selected="true"[^>]*>Notes<.*role="tab"[^>]*aria-selected="false"[^>]*>Méthode</s',
			$html
		);
		$this->assertStringContainsString( 'QTc = QT / √(RR)', $html );
		// Without the script, every panel is shown.
		$this->assertStringNotContainsString( 'aria-hidden', $html );
	}

	public function testMethodAloneHasItsTab() {
		$html = $this->render( static function ( &$definition ) {
			unset( $definition['notes'] );
		} );

		$this->assertSame( 1, substr_count( $html, 'role="tab"' ) );
		$this->assertStringContainsString( '>Méthode</button>', $html );
	}

	public function testNotesAloneWithoutTabs() {
		$html = $this->render( static function ( &$definition ) {
			unset( $definition['method'] );
		} );

		$this->assertStringNotContainsString( 'ext-medcalc-tabs', $html );
		$this->assertStringContainsString( 'class="ext-medcalc-notes"', $html );
	}
}
