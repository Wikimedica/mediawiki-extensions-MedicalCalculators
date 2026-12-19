<?php

namespace MediaWiki\Extension\MedicalCalculators\Tests\Unit;

use MediaWiki\Extension\MedicalCalculators\Definition\DefinitionValidator;
use MediaWiki\Extension\MedicalCalculators\Definition\ParameterMapper;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\MedicalCalculators\Definition\ParameterMapper
 */
class ParameterMapperTest extends MediaWikiUnitTestCase {

	private function map( array $parameters ): array {
		return ( new ParameterMapper( 'fr' ) )->map( $parameters );
	}

	public function testFormula() {
		[ $definition, $errors ] = $this->map( [
			'id' => 'qtc-bazett',
			'title_fr' => 'QT corrigé',
			'title_en' => 'Corrected QT',
			'notes_fr' => "* Une note\n* Une autre",
			'method_fr' => 'QTc = QT / √(RR)',
			'references_fr' => '<ref>Bazett, 1920.</ref>',
			'input1_name' => 'qt',
			'input1_label_fr' => 'Intervalle QT',
			'input1_unit' => 'ms',
			'input1_unit2' => 's',
			'input1_unit2_factor' => '1000',
			'input1_min' => '100',
			'input1_warn_max' => '700',
			'input1_loinc' => '8634-8',
			'input2_name' => 'hr',
			'input2_label_fr' => 'Fréquence cardiaque',
			'input2_help_fr' => '',
			'input2_heading_fr' => 'Signes vitaux',
			'input3_name' => 'female',
			'input3_type' => 'boolean',
			'input3_label_fr' => 'Sexe féminin',
			'output1_name' => 'qtc',
			'output1_label_fr' => 'QT corrigé',
			'output1_formula' => 'qt / sqrt(60 / hr)',
			'output1_decimals' => '0',
			'output1_unit' => 'ms',
			'output1_range1_below' => '350',
			'output1_range1_label_fr' => 'QT court',
			'output1_range1_level' => 'warning',
			'output1_range2_max' => 'if(female, 460, 440)',
			'output1_range2_label_fr' => 'Normal',
			'output1_range2_label_en' => 'Normal',
			'output1_range3_label_fr' => 'QT prolongé',
			'test1' => 'qt=400; hr=75 => qtc=447',
			'test2' => 'qt = 360 ; hr = 120; female = 1 => qtc = 509',
		] );

		$this->assertSame( [], $errors );
		$this->assertSame( [
			'schema' => 1,
			'id' => 'qtc-bazett',
			'title' => [ 'fr' => 'QT corrigé', 'en' => 'Corrected QT' ],
			'notes' => [ 'fr' => "* Une note\n* Une autre" ],
			'method' => [ 'fr' => 'QTc = QT / √(RR)' ],
			'references' => [ 'fr' => '<ref>Bazett, 1920.</ref>' ],
			'inputs' => [
				[
					'name' => 'qt',
					'label' => [ 'fr' => 'Intervalle QT' ],
					'units' => [ [ 'code' => 'ms' ], [ 'code' => 's', 'factor' => 1000.0 ] ],
					'min' => 100.0,
					'warnMax' => 700.0,
					'codes' => [ [ 'system' => 'http://loinc.org', 'code' => '8634-8' ] ],
				],
				[ 'name' => 'hr', 'label' => [ 'fr' => 'Fréquence cardiaque' ], 'heading' => [ 'fr' => 'Signes vitaux' ] ],
				[ 'name' => 'female', 'type' => 'boolean', 'label' => [ 'fr' => 'Sexe féminin' ] ],
			],
			'outputs' => [
				[
					'name' => 'qtc',
					'label' => [ 'fr' => 'QT corrigé' ],
					'formula' => 'qt / sqrt(60 / hr)',
					'decimals' => 0,
					'units' => [ [ 'code' => 'ms' ] ],
					'ranges' => [
						[ 'below' => 350.0, 'label' => [ 'fr' => 'QT court' ], 'level' => 'warning' ],
						[ 'max' => 'if(female, 460, 440)', 'label' => [ 'fr' => 'Normal', 'en' => 'Normal' ] ],
						[ 'label' => [ 'fr' => 'QT prolongé' ] ],
					],
				],
			],
			'tests' => [
				[ 'inputs' => [ 'qt' => 400.0, 'hr' => 75.0 ], 'expect' => [ 'qtc' => 447.0 ] ],
				[ 'inputs' => [ 'qt' => 360.0, 'hr' => 120.0, 'female' => 1.0 ], 'expect' => [ 'qtc' => 509.0 ] ],
			],
		], $definition );

		// What the mapper builds is what the validator accepts.
		$this->assertSame( [], ( new DefinitionValidator( 'fr' ) )->validate( $definition )[1] );
	}

	public function testScoreAndChoice() {
		[ $definition, $errors ] = $this->map( [
			'id' => 'demo',
			'title_fr' => 'Démo',
			// Indexes need not be in order.
			'input2_name' => 'eye',
			'input2_type' => 'choice',
			'input2_label_fr' => 'Yeux',
			'input2_option2_label_fr' => 'À la douleur',
			'input2_option2_points' => '2',
			'input2_option1_label_fr' => 'Aucune',
			'input2_option1_points' => '1',
			'input1_name' => 'hr',
			'input1_type' => 'boolean',
			'input1_label_fr' => 'Fréquence > 100',
			'input1_points' => '1,5',
			'input1_snomed' => '3424008',
			'output1_name' => 'score',
			'output1_label_fr' => 'Score',
			'output1_hidden' => 'non',
			'output1_unit1' => 'x',
			'output1_unit1_decimals' => '2',
			'test1' => 'eye=2; hr=1 => score=3,5',
		] );

		$this->assertSame( [], $errors );
		$this->assertSame( [ 'hr', 'eye' ], array_column( $definition['inputs'], 'name' ) );
		$this->assertSame( 1.5, $definition['inputs'][0]['points'] );
		$this->assertSame( 'http://snomed.info/sct', $definition['inputs'][0]['codes'][0]['system'] );
		$this->assertSame(
			[
				[ 'label' => [ 'fr' => 'Aucune' ], 'points' => 1.0 ],
				[ 'label' => [ 'fr' => 'À la douleur' ], 'points' => 2.0 ],
			],
			$definition['inputs'][1]['options']
		);
		$this->assertFalse( $definition['outputs'][0]['hidden'] );
		$this->assertSame( [ [ 'code' => 'x', 'decimals' => 2 ] ], $definition['outputs'][0]['units'] );
		$this->assertSame( [ 'score' => 3.5 ], $definition['tests'][0]['expect'] );
	}

	public static function provideErrors(): array {
		return [
			'unknown parameter' => [ [ 'formula' => 'a' ], [ 'unknown-param', 'formula' ] ],
			'positional parameter' => [ [ 1 => 'qtc' ], [ 'unknown-param', '1' ] ],
			'unknown input field' => [ [ 'input1_maximum' => '5' ], [ 'unknown-param', 'input1_maximum' ] ],
			'input field on an output' => [ [ 'output1_min' => '5' ], [ 'unknown-param', 'output1_min' ] ],
			'factor on the canonical unit' => [ [ 'input1_unit_factor' => '2' ], [ 'unknown-param', 'input1_unit_factor' ] ],
			'not a number' => [ [ 'input1_min' => 'dix' ], [ 'param-number', 'input1_min', 'dix' ] ],
			'fractional decimals' => [ [ 'output1_decimals' => '1.5' ], [ 'param-number', 'output1_decimals', '1.5' ] ],
			'not a boolean' => [ [ 'output1_hidden' => 'peut-être' ], [ 'param-boolean', 'output1_hidden', 'peut-être' ] ],
			'test without expectation' => [ [ 'test1' => 'a=1' ], [ 'param-test', 'test1' ] ],
			'test with an empty expectation' => [ [ 'test1' => 'a=1 =>' ], [ 'param-test', 'test1' ] ],
			'test with a non-numeric value' => [ [ 'test1' => 'a=x => b=1' ], [ 'param-test', 'test1' ] ],
			'test with a repeated variable' => [ [ 'test1' => 'a=1; a=2 => b=1' ], [ 'param-test', 'test1' ] ],
		];
	}

	/**
	 * @dataProvider provideErrors
	 */
	public function testErrors( array $parameters, array $expectedError ) {
		$this->assertSame( [ $expectedError ], $this->map( $parameters )[1] );
	}

	public static function provideNumbers(): array {
		return [
			[ '12', 12.0 ],
			[ ' 0.5 ', 0.5 ],
			[ '0,5', 0.5 ],
			[ '-3', -3.0 ],
			[ "\u{2212}3", -3.0 ],
			[ '1e3', 1000.0 ],
			[ '1 000', null ],
			[ '1/3', null ],
			[ '', null ],
			[ 'NaN', null ],
		];
	}

	/**
	 * @dataProvider provideNumbers
	 */
	public function testParseNumber( string $text, ?float $expected ) {
		$this->assertSame( $expected, ParameterMapper::parseNumber( $text ) );
	}

	public function testTextWithoutLanguage() {
		[ $definition, $errors ] = $this->map( [
			'title' => 'Démo',
			'input1_label' => 'Âge',
			'input1_option2_label' => 'Oui',
			'output1_range3_label' => 'Élevé',
			'title_en' => 'Demo',
		] );

		$this->assertSame( [
			[ 'param-language', 'title', 'title_fr' ],
			[ 'param-language', 'input1_label', 'input1_label_fr' ],
			[ 'param-language', 'input1_option2_label', 'input1_option2_label_fr' ],
			[ 'param-language', 'output1_range3_label', 'output1_range3_label_fr' ],
		], $errors );
		$this->assertSame( [ 'en' => 'Demo' ], $definition['title'] );
	}

	public function testRepeatedInputs() {
		[ $definition, $errors ] = ( new ParameterMapper( 'fr' ) )->map( [
			'input1_name' => 'dose',
			'input1_repeat' => 'drugs',
			'test1' => 'dose#1=30; dose#2=20; weight=70 => total=50',
		] );
		$this->assertSame( [], $errors );
		$this->assertSame( 'drugs', $definition['inputs'][0]['repeat'] );
		$this->assertSame( [ 'dose' => [ 30.0, 20.0 ], 'weight' => 70.0 ], $definition['tests'][0]['inputs'] );

		// Rows are numbered from 1 without a gap, each once.
		foreach ( [ 'dose#2=20 => total=20', 'dose#1=1; dose#1=2 => total=3', 'dose=1; dose#1=2 => total=3' ] as $test ) {
			[ , $errors ] = ( new ParameterMapper( 'fr' ) )->map( [ 'test1' => $test ] );
			$this->assertSame( [ [ 'param-test', 'test1' ] ], $errors, $test );
		}
	}

	public function testDatesInTests() {
		[ $definition, $errors ] = ( new ParameterMapper( 'fr' ) )->map( [
			'input1_name' => 'lmp',
			'input1_type' => 'date',
			'output1_name' => 'edd',
			'output1_type' => 'date',
			'test1' => 'lmp=2024-01-01; today=2024-04-15 => edd=2024-10-07; weeks=15',
		] );
		$this->assertSame( [], $errors );
		$this->assertSame( [ 'lmp' => '2024-01-01', 'today' => '2024-04-15' ], $definition['tests'][0]['inputs'] );
		$this->assertSame( [ 'edd' => '2024-10-07', 'weeks' => 15.0 ], $definition['tests'][0]['expect'] );

		[ , $errors ] = ( new ParameterMapper( 'fr' ) )->map( [ 'test1' => 'lmp=2024-02-30 => weeks=1' ] );
		$this->assertSame( [ [ 'param-test', 'test1' ] ], $errors );
	}

	public function testNumberingHasNoGapNorLeadingZero() {
		$map = static fn ( array $parameters ) => ( new ParameterMapper( 'fr' ) )->map( $parameters )[1];

		$this->assertSame(
			[ [ 'param-gap', 'input2', 'input3' ] ],
			$map( [ 'input1_name' => 'a', 'input3_name' => 'b' ] )
		);
		$this->assertSame(
			[ [ 'param-gap', 'output1_range2', 'output1_range3' ] ],
			$map( [ 'output1_range1_max' => '1', 'output1_range3_max' => '2' ] )
		);
		$this->assertSame( [ [ 'param-gap', 'test1', 'test2' ] ], $map( [ 'test2' => 'a=1 => b=1' ] ) );
		// "unit" is the first unit.
		$this->assertSame( [], $map( [ 'input1_unit' => 'kg', 'input1_unit2' => 'lb' ] ) );

		$this->assertSame(
			[ [ 'param-leading-zero', 'test01' ] ],
			$map( [ 'test1' => 'a=1 => b=1', 'test01' => 'a=2 => b=2' ] )
		);
		$this->assertSame(
			[ [ 'param-leading-zero', 'input1_option02_points' ] ],
			$map( [ 'input1_option1_points' => '1', 'input1_option02_points' => '2' ] )
		);
		$this->assertSame( [], $map( [ 'input10_name' => 'a' ] + array_fill_keys(
			array_map( static fn ( $i ) => "input{$i}_name", range( 1, 9 ) ), 'x'
		) ) );
	}

	public function testLanguageCodeWithHyphen() {
		[ $definition, $errors ] = ( new ParameterMapper( 'pt-br' ) )->map( [
			'title_pt-br' => 'T',
			'input1_label_pt-br' => 'A',
			'input1_option1_label_zh-hans' => 'B',
			'output1_range1_label_pt-br' => 'C',
		] );
		$this->assertSame( [], $errors );
		$this->assertSame( [ 'pt-br' => 'T' ], $definition['title'] );
		$this->assertSame( [ 'pt-br' => 'A' ], $definition['inputs'][0]['label'] );
		$this->assertSame( [ 'zh-hans' => 'B' ], $definition['inputs'][0]['options'][0]['label'] );
		$this->assertSame( [ 'pt-br' => 'C' ], $definition['outputs'][0]['ranges'][0]['label'] );
	}
}
