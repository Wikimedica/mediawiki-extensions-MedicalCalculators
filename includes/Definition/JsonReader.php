<?php

namespace MediaWiki\Extension\MedicalCalculators\Definition;

/**
 * Reads a definition written as JSON in a <medicalcalculator> tag.
 */
class JsonReader {

	/**
	 * @param string $text
	 * @return array{0:mixed,1:?string} The decoded definition, and the syntax
	 *   error when there is one.
	 */
	public static function decode( string $text ): array {
		$definition = json_decode( self::escapeRefAttributes( $text ), true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			return [ null, json_last_error_msg() ];
		}
		return [ $definition, null ];
	}

	/**
	 * Accept <ref name="x"> written with plain quotes inside a JSON text.
	 *
	 * Tools that rewrite the references of a page (to name or combine
	 * duplicates, for instance) know nothing of JSON and write the tag as
	 * wikitext, and so do authors. A <ref> tag can only be inside a JSON
	 * string, where a quote that is not escaped would end the string in the
	 * middle of the tag: escaping it is the only reading that makes sense.
	 */
	private static function escapeRefAttributes( string $text ): string {
		return preg_replace_callback(
			'/<ref\b[^<>]*>/i',
			static fn ( array $m ) => preg_replace( '/(?<!\\\\)"/', '\\"', $m[0] ),
			$text
		);
	}
}
