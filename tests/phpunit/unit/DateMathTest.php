<?php

namespace MediaWiki\Extension\MedicalCalculators\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MediaWiki\Extension\MedicalCalculators\Expression\DateMath;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\MedicalCalculators\Expression\DateMath
 */
class DateMathTest extends MediaWikiUnitTestCase {

	public function testDayNumbersAgreeWithPhp() {
		$epoch = new DateTimeImmutable( '1970-01-01', new DateTimeZone( 'UTC' ) );
		for ( $days = -700000; $days < 800000; $days += 997 ) {
			$expected = $epoch->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' )->format( 'Y-m-d' );
			$this->assertSame( $expected, DateMath::format( $days ) );
			$this->assertSame( $days, DateMath::parse( $expected ) );
		}
	}

	public function testParse() {
		$this->assertSame( 0, DateMath::parse( '1970-01-01' ) );
		$this->assertSame( 19782, DateMath::parse( '2024-02-29' ) );
		foreach ( [ '2023-02-29', '2024-13-01', '2024-00-10', '2024-1-1', '24-01-01', '2024-01-01T00:00', '' ] as $text ) {
			$this->assertNull( DateMath::parse( $text ), $text );
		}
	}

	public function testYearsAgreeWithPhp() {
		$zone = new DateTimeZone( 'UTC' );
		foreach ( [ '2000-02-29', '1990-06-15', '2023-12-31', '2024-01-31' ] as $from ) {
			foreach ( [ '2024-02-28', '2024-02-29', '2024-03-01', '2023-06-14', '2023-06-15', '2040-12-31' ] as $to ) {
				$a = new DateTimeImmutable( $from, $zone );
				$b = new DateTimeImmutable( $to, $zone );
				if ( $b < $a ) {
					continue;
				}
				$this->assertSame(
					$a->diff( $b )->y,
					DateMath::years( DateMath::parse( $from ), DateMath::parse( $to ) ),
					"$from to $to"
				);
			}
		}
	}
}
