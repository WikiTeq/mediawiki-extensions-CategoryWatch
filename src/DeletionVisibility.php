<?php

namespace CategoryWatch;

use MediaWiki\Logging\LogEventsList;
use MediaWiki\Logging\LogPage;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * Whether a missing page's title is still public.
 *
 * A normal deletion is in the public delete log, so the title stays.
 * A suppressed deletion is not. The check reads the primary, because a
 * replica that has not caught up would still show the title.
 *
 * @license GPL-2.0-or-later
 */
class DeletionVisibility {

	private IConnectionProvider $dbProvider;

	public function __construct( IConnectionProvider $dbProvider ) {
		$this->dbProvider = $dbProvider;
	}

	/**
	 * True when this user must not be shown the title.
	 */
	public function hidesTitle( Authority $user, Title $page ): bool {
		if ( $page->getArticleID( IDBAccessObject::READ_LATEST ) > 0 ) {
			return false;
		}
		$row = $this->dbProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( [ 'log_type', 'log_deleted' ] )
			->from( 'logging' )
			->where( [
				'log_namespace' => $page->getNamespace(),
				'log_title' => $page->getDBkey(),
				'log_type' => [ 'delete', 'suppress' ],
				'log_action' => 'delete',
			] )
			->orderBy( 'log_timestamp', SelectQueryBuilder::SORT_DESC )
			->orderBy( 'log_id', SelectQueryBuilder::SORT_DESC )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchRow();
		if ( !$row ) {
			return false;
		}
		return !LogEventsList::userCan( $row, LogPage::DELETED_ACTION, $user );
	}

}
