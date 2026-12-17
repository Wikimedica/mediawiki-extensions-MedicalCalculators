<?php

namespace MediaWiki\Extension\MedicalCalculators\Api;

use ApprovedRevs;
use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiResult;
use MediaWiki\Extension\MedicalCalculators\CalculatorLookup;
use MediaWiki\Extension\MedicalCalculators\Hooks;
use MediaWiki\Page\ParserOutputAccess;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * action=medicalcalculator: the definition of a calculator, for the tools
 * that run it outside of the wiki.
 *
 * With "id", the definition as validated when its page was saved: inputs,
 * formulas, interpretation and embedded tests. Its texts are the wikitext
 * the author wrote, without the references; the rendered page is available
 * from action=parse. Without "id", the list of the calculators of the wiki.
 *
 * When the ApprovedRevs extension manages the page, the definition served is
 * the one of the approved revision, never of a later unreviewed edit.
 */
class ApiMedicalCalculator extends ApiBase {

	private CalculatorLookup $lookup;

	public function __construct(
		ApiMain $main,
		string $action,
		IConnectionProvider $dbProvider,
		private readonly TitleFactory $titleFactory,
		private readonly RevisionLookup $revisionLookup,
		private readonly ParserOutputAccess $parserOutputAccess
	) {
		parent::__construct( $main, $action );
		$this->lookup = new CalculatorLookup( $dbProvider );
	}

	/** @inheritDoc */
	public function execute() {
		$id = $this->extractRequestParams()['id'];
		$result = $id === null ? $this->getList() : $this->getCalculator( $id );
		$this->getResult()->addValue( null, $this->getModuleName(), $result );
	}

	/**
	 * @return array[] The calculators the user may read. When the ApprovedRevs
	 *  extension manages the page, only if it has an approved revision:
	 *  otherwise the calculator cannot be served (see getRevision()).
	 */
	private function getList(): array {
		$approvals = ExtensionRegistry::getInstance()->isLoaded( 'Approved Revs' );
		$calculators = [];
		foreach ( $this->lookup->getAll() as $id => $pageId ) {
			$title = $this->titleFactory->newFromID( $pageId );
			if ( $title !== null
				&& $this->getAuthority()->probablyCan( 'read', $title )
				&& ( !$approvals
					|| ApprovedRevs::getApprovedRevID( $title )
					|| !ApprovedRevs::pageIsApprovable( $title )
				)
			) {
				$calculators[] = [ 'id' => (string)$id, 'pageid' => $pageId, 'title' => $title->getPrefixedText() ];
			}
		}
		ApiResult::setIndexedTagName( $calculators, 'calculator' );

		return [ 'calculators' => $calculators ];
	}

	private function getCalculator( string $id ): array {
		$pageId = $this->lookup->getPageId( $id );
		$title = $pageId !== null ? $this->titleFactory->newFromID( $pageId ) : null;
		if ( $title === null ) {
			$this->dieWithError( [ 'apierror-medicalcalculators-unknown', wfEscapeWikiText( $id ) ], 'unknowncalculator' );
		}
		$this->checkTitleUserPermissions( $title, 'read' );

		[ $revision, $approved ] = $this->getRevision( $title );
		$definition = $this->getDefinition( $title, $revision, $id );
		if ( $definition === null ) {
			// Indexed from the latest revision, but not (or not valid) in the one served.
			$this->dieWithError(
				[ 'apierror-medicalcalculators-notinrevision', wfEscapeWikiText( $id ) ],
				'notinrevision'
			);
		}

		// Keys of the definition include names chosen by authors (inputs and
		// outputs in tests): keep them as they are in every format.
		$this->preserveKeys( $definition );
		// The values of a test are objects even when there are none ("nothing
		// ticked gives 0"): an empty PHP array would come out as a list.
		foreach ( $definition['tests'] ?? [] as &$test ) {
			foreach ( [ 'inputs', 'expect' ] as $key ) {
				if ( is_array( $test[$key] ?? null ) ) {
					$test[$key][ApiResult::META_TYPE] = 'assoc';
				}
			}
		}
		unset( $test );

		return [
			'id' => $id,
			'pageid' => $title->getArticleID(),
			'title' => $title->getPrefixedText(),
			'revid' => $revision->getId(),
			'timestamp' => wfTimestamp( TS_ISO_8601, $revision->getTimestamp() ),
			'approved' => $approved,
			'definition' => $definition,
		];
	}

	/**
	 * @param Title $title
	 * @return array [ RevisionRecord, bool whether it is an approved revision ]
	 */
	private function getRevision( Title $title ): array {
		$revision = null;
		$approved = false;
		if ( ExtensionRegistry::getInstance()->isLoaded( 'Approved Revs' ) && ApprovedRevs::pageIsApprovable( $title ) ) {
			$revisionId = ApprovedRevs::getApprovedRevID( $title );
			if ( !$revisionId ) {
				$this->dieWithError(
					[ 'apierror-medicalcalculators-notapproved', wfEscapeWikiText( $title->getPrefixedText() ) ],
					'notapproved'
				);
			}
			$revision = $this->revisionLookup->getRevisionByTitle( $title, (int)$revisionId );
			if ( $revision === null ) {
				// The approval points to a revision that is not (or no longer)
				// one of this page: serving the latest revision instead would
				// pass an unreviewed definition off as approved.
				$this->dieWithError(
					[ 'apierror-medicalcalculators-approvedmissing', wfEscapeWikiText( $title->getPrefixedText() ) ],
					'approvedmissing'
				);
			}
			$approved = true;
		}
		$revision ??= $this->revisionLookup->getRevisionByTitle( $title );
		if ( $revision === null ) {
			$this->dieWithError( [ 'apierror-missingtitle' ], 'missingtitle' );
		}

		return [ $revision, $approved ];
	}

	/**
	 * @param Title $title
	 * @param RevisionRecord $revision
	 * @param string $id
	 * @return array|null The definition of the calculator in this revision.
	 */
	private function getDefinition( Title $title, RevisionRecord $revision, string $id ): ?array {
		// The rendering comes from the cache whenever there is one: a request
		// must not be able to force a page to be parsed again.
		$status = $this->parserOutputAccess->getParserOutput(
			$title->toPageRecord(),
			ParserOptions::newFromAnon(),
			$revision
		);
		if ( !$status->isOK() ) {
			$this->dieStatus( $status );
		}

		return $status->getValue()->getExtensionData( Hooks::DATA_DEFINITIONS )[$id] ?? null;
	}

	private function preserveKeys( array &$value ): void {
		if ( !array_is_list( $value ) ) {
			ApiResult::setPreserveKeysList( $value, array_keys( $value ) );
		}
		foreach ( $value as $key => &$item ) {
			if ( is_array( $item ) && !ApiResult::isMetadataKey( $key ) ) {
				$this->preserveKeys( $item );
			}
		}
	}

	/** @inheritDoc */
	public function getAllowedParams() {
		return [
			'id' => [
				ParamValidator::PARAM_TYPE => 'string',
			],
		];
	}

	/** @inheritDoc */
	protected function getExamplesMessages() {
		return [
			'action=medicalcalculator' => 'apihelp-medicalcalculator-example-list',
			'action=medicalcalculator&id=cha2ds2-vasc' => 'apihelp-medicalcalculator-example-id',
		];
	}
}
