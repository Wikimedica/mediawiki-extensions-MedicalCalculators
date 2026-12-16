<?php

namespace MediaWiki\Extension\MedicalCalculators\Expression;

/**
 * Calendar arithmetic on day numbers.
 *
 * A date is a number: the count of days since 1970-01-01 in the proleptic
 * Gregorian calendar. No time of day, no time zone: the difference between
 * two dates is a number of days, and a date plus a number of days is a date.
 *
 * Mirrored by the date functions of expression.js; both are plain integer
 * arithmetic so that PHP and JavaScript agree on every input.
 */
class DateMath {

	/** Day numbers further than this from 1970 are refused (about 27000 years). */
	public const MAX_DAYS = 10000000;

	/**
	 * @param int $year
	 * @param int $month 1 to 12
	 * @param int $day
	 * @return int|null Day number; null when there is no such date.
	 */
	public static function toDays( int $year, int $month, int $day ): ?int {
		if ( $year < 1 || $year > 9999 || $month < 1 || $month > 12 || $day < 1
			|| $day > self::daysInMonth( $year, $month )
		) {
			return null;
		}
		$y = $month <= 2 ? $year - 1 : $year;
		$era = (int)floor( $y / 400 );
		$yearOfEra = $y - $era * 400;
		$dayOfYear = (int)floor( ( 153 * ( $month + ( $month > 2 ? -3 : 9 ) ) + 2 ) / 5 ) + $day - 1;
		$dayOfEra = $yearOfEra * 365 + (int)floor( $yearOfEra / 4 ) - (int)floor( $yearOfEra / 100 ) + $dayOfYear;
		return $era * 146097 + $dayOfEra - 719468;
	}

	/**
	 * @param int $days Day number.
	 * @return int[] [ year, month, day ]
	 */
	public static function fromDays( int $days ): array {
		$z = $days + 719468;
		$era = (int)floor( $z / 146097 );
		$dayOfEra = $z - $era * 146097;
		$yearOfEra = (int)floor( (
			$dayOfEra - (int)floor( $dayOfEra / 1460 ) + (int)floor( $dayOfEra / 36524 )
			- (int)floor( $dayOfEra / 146096 )
		) / 365 );
		$dayOfYear = $dayOfEra - ( 365 * $yearOfEra + (int)floor( $yearOfEra / 4 ) - (int)floor( $yearOfEra / 100 ) );
		$mp = (int)floor( ( 5 * $dayOfYear + 2 ) / 153 );
		$day = $dayOfYear - (int)floor( ( 153 * $mp + 2 ) / 5 ) + 1;
		$month = $mp < 10 ? $mp + 3 : $mp - 9;
		$year = $yearOfEra + $era * 400 + ( $month <= 2 ? 1 : 0 );
		return [ $year, $month, $day ];
	}

	private static function daysInMonth( int $year, int $month ): int {
		if ( $month === 2 ) {
			return ( $year % 4 === 0 && ( $year % 100 !== 0 || $year % 400 === 0 ) ) ? 29 : 28;
		}
		return in_array( $month, [ 4, 6, 9, 11 ], true ) ? 30 : 31;
	}

	/**
	 * @param string $text Date written YYYY-MM-DD.
	 * @return int|null Day number; null when the text is not a date.
	 */
	public static function parse( string $text ): ?int {
		if ( !preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $text, $m ) ) {
			return null;
		}
		return self::toDays( (int)$m[1], (int)$m[2], (int)$m[3] );
	}

	/**
	 * @param float|int $days Day number.
	 * @return string YYYY-MM-DD
	 */
	public static function format( $days ): string {
		return vsprintf( '%04d-%02d-%02d', self::fromDays( (int)floor( $days ) ) );
	}

	/**
	 * Complete calendar months from one date to another: a month is complete
	 * on the day that bears the same number as the starting day. Negative
	 * when the second date is the earlier one.
	 */
	public static function months( int $from, int $to ): int {
		if ( $to < $from ) {
			return -self::months( $to, $from );
		}
		[ $y1, $m1, $d1 ] = self::fromDays( $from );
		[ $y2, $m2, $d2 ] = self::fromDays( $to );
		return ( $y2 - $y1 ) * 12 + ( $m2 - $m1 ) - ( $d2 < $d1 ? 1 : 0 );
	}

	/**
	 * Complete years from one date to another, the way an age is counted.
	 */
	public static function years( int $from, int $to ): int {
		$months = self::months( $from, $to );
		return $months < 0 ? -intdiv( -$months, 12 ) : intdiv( $months, 12 );
	}
}
