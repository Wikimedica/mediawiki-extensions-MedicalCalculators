<?php

namespace MediaWiki\Extension\MedicalCalculators\Expression;

use RuntimeException;

/**
 * An expression could not be parsed or evaluated.
 *
 * The code is a stable machine-readable identifier shared with the JavaScript
 * implementation (see resources/ext.medicalCalculators/expression.js), so both
 * evaluators can be tested against the same fixtures.
 */
class ExpressionException extends RuntimeException {

	/** Parse errors. */
	public const SYNTAX = 'syntax';
	public const UNKNOWN_FUNCTION = 'unknown-function';
	public const ARGUMENT_COUNT = 'argument-count';

	/** Evaluation errors. */
	public const UNKNOWN_VARIABLE = 'unknown-variable';
	public const MISSING_VALUE = 'missing-value';
	public const DOMAIN = 'domain';

	public function __construct(
		private readonly string $errorCode,
		string $message
	) {
		parent::__construct( $message );
	}

	public function getErrorCode(): string {
		return $this->errorCode;
	}
}
