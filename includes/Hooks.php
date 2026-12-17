<?php

namespace MediaWiki\Extension\MedicalCalculators;

use MediaWiki\Config\Config;
use MediaWiki\Extension\MedicalCalculators\Definition\DefinitionValidator;
use MediaWiki\Extension\MedicalCalculators\Definition\JsonReader;
use MediaWiki\Extension\MedicalCalculators\Definition\ParameterMapper;
use MediaWiki\Hook\ParserBeforeInternalParseHook;
use MediaWiki\Hook\ParserFirstCallInitHook;
use MediaWiki\Html\Html;
use MediaWiki\Language\Language;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Parser\PPTemplateFrame_Hash;
use MediaWiki\Storage\Hook\MultiContentSaveHook;
use MediaWiki\Title\Title;
use WeakMap;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Parser entry points of the extension, and the save-time check.
 *
 * A calculator is written in wikitext in one of two ways:
 *
 * - {{#medicalcalculator:}} placed in a wrapper template, with no argument of
 *   its own: the definition is built from the parameters the template was
 *   called with (see ParameterMapper). The function may also be given those
 *   parameters directly.
 * - <medicalcalculator>{ JSON }</medicalcalculator>: the definition itself,
 *   for the rare tool flat parameters cannot express.
 */
class Hooks implements ParserFirstCallInitHook, ParserBeforeInternalParseHook, MultiContentSaveHook {

	/** ParserOutput extension data: ids of the calculators rendered so far. */
	private const DATA_IDS = 'medicalcalculators-ids';
	/** ParserOutput extension data: ids of the calculators defined in the page itself. */
	private const DATA_LOCAL_IDS = 'medicalcalculators-local-ids';
	/** ParserOutput extension data: definition of each valid calculator defined in the page, by id. */
	public const DATA_DEFINITIONS = 'medicalcalculators-definitions';
	/** ParserOutput extension data: number of calculators rendered so far. */
	private const DATA_COUNT = 'medicalcalculators-count';
	/** ParserOutput extension data: set when a calculator defined in the page is invalid. */
	private const DATA_INVALID = 'medicalcalculators-invalid';

	private CalculatorLookup $lookup;

	/** @var WeakMap<\MediaWiki\Parser\ParserOutput,string> Wikitext of the page each parse is rendering. */
	private WeakMap $sources;

	public function __construct(
		private readonly Config $config,
		private readonly Language $contentLanguage,
		private readonly IConnectionProvider $dbProvider
	) {
		$this->lookup = new CalculatorLookup( $dbProvider );
		$this->sources = new WeakMap();
	}

	/**
	 * Remember the wikitext of the page being parsed: the first text a parse
	 * is given, before the fragments its extension tags parse in turn.
	 *
	 * @inheritDoc
	 */
	public function onParserBeforeInternalParse( $parser, &$text, $stripState ) {
		$output = $parser->getOutput();
		if ( !isset( $this->sources[$output] ) ) {
			$this->sources[$output] = (string)$text;
		}
		return true;
	}

	/**
	 * Whether a calculator is written in the page being parsed, as opposed
	 * to shown there through transclusion.
	 *
	 * The frame tells a template-style transclusion apart. Functions that
	 * transclude part of a page (labeled sections, sections by heading)
	 * expand what they fetch as if it belonged to the page, so the page's
	 * own wikitext has the last word: it must declare the identifier.
	 *
	 * Known limit: the identifier is looked for as written ("id = x" or
	 * "id": "x"). One that a parser function produces, or that a comment
	 * cuts in two, is not found, and the calculator is then taken for a
	 * transclusion: it is displayed, but neither indexed, nor checked for
	 * uniqueness, nor able to block the save. This is accepted, since an
	 * invalid calculator only ever displays its errors and the API serves
	 * indexed calculators only; treating everything as local instead would
	 * report the calculators a page transcludes by section as duplicates.
	 */
	private function isDefinedInPage( Parser $parser, ?Title $origin, string $id ): bool {
		$page = $parser->getPage();
		if ( $origin !== null && $page !== null && !$origin->isSamePageAs( $page ) ) {
			return false;
		}
		$source = $this->sources[$parser->getOutput()] ?? null;
		if ( $source === null ) {
			return true;
		}
		$quoted = preg_quote( $id, '/' );
		return (bool)preg_match( '/(?:\\bid\\s*=\\s*|"id"\\s*:\\s*")' . $quoted . '(?![a-z0-9-])/', $source );
	}

	/** @inheritDoc */
	public function onParserFirstCallInit( $parser ) {
		$parser->setFunctionHook( 'medicalcalculator', [ $this, 'renderFunction' ], Parser::SFH_OBJECT_ARGS );
		$parser->setHook( 'medicalcalculator', [ $this, 'renderTag' ] );
	}

	/**
	 * {{#medicalcalculator:}}
	 *
	 * @param Parser $parser
	 * @param PPFrame $frame
	 * @param array $args
	 * @return array
	 */
	public function renderFunction( Parser $parser, PPFrame $frame, array $args ): array {
		$parameters = [];
		$position = 0;
		foreach ( $args as $arg ) {
			// Extension tags such as <ref> stay as the author wrote them:
			// see getTemplateArguments().
			$text = trim( $frame->expand( $arg, PPFrame::NO_TAGS ) );
			if ( $text === '' ) {
				continue;
			}
			$parts = explode( '=', $text, 2 );
			if ( count( $parts ) === 2 ) {
				$parameters[trim( $parts[0] )] = $parts[1];
			} else {
				$parameters[++$position] = $text;
			}
		}

		// The page the definition is written in: with arguments of its own
		// the function is self-contained, otherwise it stands for the
		// template it is in and the definition comes from that template's caller.
		$origin = $frame->getTitle();
		if ( !$parameters ) {
			$parameters = self::getTemplateArguments( $frame );
			if ( $frame instanceof PPTemplateFrame_Hash && $frame->parent ) {
				$origin = $frame->parent->getTitle();
			}
		}

		$code = $this->contentLanguage->getCode();
		[ $definition, $errors ] = ( new ParameterMapper( $code ) )->map( $parameters );

		return [
			$this->process( $parser, $frame, $definition, $errors, $origin ),
			'noparse' => true,
			'isHTML' => true,
		];
	}

	/**
	 * The arguments of the template the function stands for.
	 *
	 * Like PPFrame::getArguments(), except that extension tags are left as
	 * the author wrote them instead of being run and replaced by strip
	 * markers. A <ref> in a text is thus still a <ref> in the definition:
	 * it is rendered with the text it is in, exactly as when the definition
	 * is written in JSON, and the API serves it with the rest of the text.
	 *
	 * @param PPFrame $frame
	 * @return string[]
	 */
	private static function getTemplateArguments( PPFrame $frame ): array {
		if ( !$frame instanceof PPTemplateFrame_Hash || !$frame->parent ) {
			return $frame->getArguments();
		}
		$flags = PPFrame::STRIP_COMMENTS | PPFrame::NO_TAGS;
		$arguments = [];
		foreach ( $frame->numberedArgs as $name => $node ) {
			$arguments[$name] = $frame->parent->expand( $node, $flags );
		}
		// Named arguments are trimmed and have the last word, as in the parser.
		foreach ( $frame->namedArgs as $name => $node ) {
			$arguments[$name] = trim( $frame->parent->expand( $node, $flags ) );
		}
		return $arguments;
	}

	/**
	 * <medicalcalculator>
	 *
	 * @param string|null $text
	 * @param array $attributes
	 * @param Parser $parser
	 * @param PPFrame $frame
	 * @return string
	 */
	public function renderTag( ?string $text, array $attributes, Parser $parser, PPFrame $frame ): string {
		[ $definition, $syntaxError ] = JsonReader::decode( $text ?? '' );
		$errors = $syntaxError !== null ? [ [ 'json', $syntaxError ] ] : [];
		return $this->process( $parser, $frame, $definition, $errors, $frame->getTitle() );
	}

	/**
	 * Refuse to save a page that defines an invalid calculator.
	 *
	 * The parser output asked for here is the one the save itself uses, so
	 * the page is not parsed an additional time.
	 *
	 * @inheritDoc
	 */
	public function onMultiContentSave( $renderedRevision, $user, $summary, $flags, $status ) {
		if ( !$this->config->get( 'MedicalCalculatorsBlockInvalidSave' ) ) {
			return true;
		}
		if ( $renderedRevision->getRevisionParserOutput()->getExtensionData( self::DATA_INVALID ) ) {
			$status->fatal( 'medicalcalculators-save-blocked' );
			return false;
		}
		return true;
	}

	/**
	 * Validate a definition and render it, or the errors it has.
	 *
	 * @param Parser $parser
	 * @param PPFrame $frame
	 * @param mixed $definition
	 * @param array[] $errors Errors found before validation.
	 * @param Title|null $origin Page the definition is written in.
	 * @return string HTML
	 */
	private function process( Parser $parser, PPFrame $frame, $definition, array $errors, ?Title $origin ): string {
		$output = $parser->getOutput();
		$output->addModuleStyles( [ 'ext.medicalCalculators.styles', 'mediawiki.codex.messagebox.styles' ] );
		$output->addModules( [ 'ext.medicalCalculators' ] );

		// A calculator shown through transclusion belongs to the page it is
		// written in: that page is where it gets fixed, and where saving is refused.
		$page = $parser->getPage();
		$isLocal = $origin === null || $page === null || $origin->isSamePageAs( $page );
		if ( $isLocal && is_array( $definition ) && is_string( $definition['id'] ?? null ) ) {
			$isLocal = $this->isDefinedInPage( $parser, $origin, $definition['id'] );
		}

		// Only the pages of some namespaces define the calculators of the
		// wiki. Elsewhere (a user page, a draft) a calculator is checked and
		// displayed all the same, but it neither takes an identifier nor is
		// served by the API.
		$isIndexed = $isLocal && ( $page === null || in_array(
			$page->getNamespace(),
			$this->config->get( 'MedicalCalculatorsNamespaces' ),
			true
		) );

		$code = $this->contentLanguage->getCode();
		$normalised = null;
		if ( $definition !== null ) {
			[ $normalised, $validationErrors ] = ( new DefinitionValidator( $code ) )->validate( $definition );
			$errors = array_merge( $errors, $validationErrors );
		}

		$withAnchor = false;
		if ( !$errors ) {
			$id = $normalised['id'];
			// Only the first rendering of a calculator in a page gets the anchor.
			$withAnchor = !isset( ( $output->getExtensionData( self::DATA_IDS ) ?? [] )[$id] );
			$output->appendExtensionData( self::DATA_IDS, $id );

			if ( $isLocal ) {
				if ( isset( ( $output->getExtensionData( self::DATA_LOCAL_IDS ) ?? [] )[$id] ) ) {
					$errors[] = [ 'duplicate-id', $id ];
				}
				$output->appendExtensionData( self::DATA_LOCAL_IDS, $id );
			}

			if ( $isIndexed ) {
				// An identifier names one calculator on the whole wiki.
				$pageId = $page !== null ? Title::newFromPageReference( $page )->getArticleID() : 0;
				$otherPage = Title::newFromID( $this->lookup->getPageId( $id, $pageId ) ?? 0 );
				if ( $otherPage !== null ) {
					$errors[] = [ 'id-taken', $id, $otherPage->getPrefixedText() ];
				}
			}
		}

		if ( $isIndexed && !$errors ) {
			// What makes this page findable as the definition of the
			// calculator: a page that merely transcludes it gets neither.
			$output->setUnsortedPageProperty( CalculatorLookup::getPropertyName( $normalised['id'] ) );
			$parser->addTrackingCategory( 'medicalcalculators-tracking-category' );
			// What the API serves.
			$definitions = $output->getExtensionData( self::DATA_DEFINITIONS ) ?? [];
			$definitions[$normalised['id']] = self::withoutMarkers( $parser, $normalised );
			$output->setExtensionData( self::DATA_DEFINITIONS, $definitions );
		}

		if ( $errors ) {
			if ( $isLocal ) {
				$output->setExtensionData( self::DATA_INVALID, true );
			}
			$parser->addTrackingCategory( 'medicalcalculators-error-category' );
			return $this->renderErrors( $parser, $errors, is_array( $definition ) ? ( $definition['id'] ?? null ) : null );
		}

		$instance = ( $output->getExtensionData( self::DATA_COUNT ) ?? 0 ) + 1;
		$output->setExtensionData( self::DATA_COUNT, $instance );

		$renderer = new Renderer(
			$code,
			$this->config->get( 'MedicalCalculatorsDefaultUnitSystem' ),
			$this->config->get( 'MedicalCalculatorsBoxClass' )
		);
		return $renderer->render( $parser, $frame, $normalised, $instance, $withAnchor );
	}

	/**
	 * A definition as it can be kept beyond this parse.
	 *
	 * Extension tags such as <ref> are kept as written. A text may still
	 * hold strip markers, where a parser function such as {{#tag:}} ran in
	 * a template argument. They mean nothing outside of this parse: they
	 * are removed, and so are the texts left empty.
	 *
	 * @param Parser $parser
	 * @param array $value
	 * @return array
	 */
	private static function withoutMarkers( Parser $parser, array $value ): array {
		$stripState = $parser->getStripState();
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$item = self::withoutMarkers( $parser, $item );
				if ( !$item && $value[$key] ) {
					unset( $value[$key] );
					continue;
				}
				$value[$key] = $item;
			} elseif ( is_string( $item ) ) {
				$clean = trim( $stripState->killMarkers( $item ) );
				if ( $clean === '' && $item !== '' ) {
					unset( $value[$key] );
					continue;
				}
				$value[$key] = $clean === trim( $item ) ? $item : $clean;
			}
		}

		return $value;
	}

	/**
	 * @param Parser $parser
	 * @param array[] $errors As [ message key suffix, parameters… ].
	 * @param mixed $id Identifier of the calculator, when it could be read.
	 * @return string HTML
	 */
	private function renderErrors( Parser $parser, array $errors, $id ): string {
		$items = '';
		foreach ( $errors as $error ) {
			$key = 'medicalcalculators-error-' . array_shift( $error );
			$items .= Html::rawElement( 'li', [], $parser->msg( $key )->plaintextParams( ...$error )->escaped() );
		}

		$heading = is_string( $id ) && $id !== ''
			? $parser->msg( 'medicalcalculators-invalid-named' )->plaintextParams( $id )
			: $parser->msg( 'medicalcalculators-invalid' );

		return Html::errorBox(
			Html::rawElement( 'ul', [], $items ),
			// Not escaped() : errorBox() escapes its heading itself.
			$heading->text(),
			'ext-medcalc-errors'
		);
	}
}
