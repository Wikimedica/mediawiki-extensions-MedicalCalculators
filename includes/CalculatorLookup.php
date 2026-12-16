<?php

namespace MediaWiki\Extension\MedicalCalculators;

use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;

/**
 * Finds the page that defines a calculator.
 *
 * Each calculator a page defines is recorded as a page property named after
 * its identifier (see Hooks::process()). Page properties are kept up to date
 * by MediaWiki whenever the page is saved or reparsed, so this index needs
 * no table or maintenance of its own.
 */
class CalculatorLookup {

	/** Prefix of the page property recording a calculator defined in a page. */
	public const PROPERTY_PREFIX = 'medcalc:';

	public function __construct( private readonly IConnectionProvider $dbProvider ) {
	}

	public static function getPropertyName( string $id ): string {
		return self::PROPERTY_PREFIX . $id;
	}

	/**
	 * @param string $id Identifier of a calculator.
	 * @param int $excludedPageId Page to leave out: the one being parsed.
	 * @return int|null Identifier of a page that defines the calculator.
	 */
	public function getPageId( string $id, int $excludedPageId = 0 ): ?int {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$pageId = $dbr->newSelectQueryBuilder()
			->select( 'pp_page' )
			->from( 'page_props' )
			->where( [ 'pp_propname' => self::getPropertyName( $id ) ] )
			->andWhere( $dbr->expr( 'pp_page', '!=', $excludedPageId ) )
			->orderBy( 'pp_page' )
			->caller( __METHOD__ )
			->fetchField();

		return $pageId === false ? null : (int)$pageId;
	}

	/**
	 * @return int[] Identifier of the page defining each calculator, by
	 *  calculator identifier, in alphabetical order.
	 */
	public function getAll(): array {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'pp_propname', 'pp_page' ] )
			->from( 'page_props' )
			->where( $dbr->expr(
				'pp_propname',
				IExpression::LIKE,
				new LikeValue( self::PROPERTY_PREFIX, $dbr->anyString() )
			) )
			->orderBy( [ 'pp_propname', 'pp_page' ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$pages = [];
		foreach ( $rows as $row ) {
			$pages[substr( $row->pp_propname, strlen( self::PROPERTY_PREFIX ) )] ??= (int)$row->pp_page;
		}

		return $pages;
	}
}
