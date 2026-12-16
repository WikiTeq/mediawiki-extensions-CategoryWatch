<?php

namespace CategoryWatch\Jobs;

use CategoryWatch\MemberWatch;
use MediaWiki\JobQueue\Job;
use MediaWiki\Title\Title;
use MediaWiki\User\UserFactory;

/**
 * Bring one user's watchlist in line with one category, outside the request.
 * Watch and unwatch enqueue this same job. The run reads the preference,
 * the category watch, and the resume point before it writes.
 */
class SyncCategoryJob extends Job {

	private UserFactory $userFactory;
	private MemberWatch $memberWatch;

	public function __construct(
		Title $title,
		array $params,
		UserFactory $userFactory,
		MemberWatch $memberWatch
	) {
		parent::__construct( 'categoryWatchSyncCategory', $title, $params );
		$this->userFactory = $userFactory;
		$this->memberWatch = $memberWatch;
		$this->removeDuplicates = true;
	}

	/** @inheritDoc */
	public function run() {
		$user = $this->userFactory->newFromId( (int)$this->params['userId'] );
		$user->load();
		if ( !$user->getId() ) {
			return true;
		}
		$category = Title::makeTitle( NS_CATEGORY, $this->params['category'] );
		return $this->memberWatch->reconcileCategoryBatch( $user, $category );
	}
}
