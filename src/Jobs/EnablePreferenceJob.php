<?php

namespace CategoryWatch\Jobs;

use CategoryWatch\MemberWatch;
use MediaWiki\JobQueue\Job;
use MediaWiki\Title\Title;
use MediaWiki\User\UserFactory;

/**
 * Queue a category reconcile for one batch of categories the user already
 * watches. SaveUserOptions must not walk the whole watchlist itself.
 */
class EnablePreferenceJob extends Job {

	private UserFactory $userFactory;
	private MemberWatch $memberWatch;

	public function __construct(
		Title $title,
		array $params,
		UserFactory $userFactory,
		MemberWatch $memberWatch
	) {
		parent::__construct( 'categoryWatchEnablePreference', $title, $params );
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
		$afterTitle = (string)( $this->params['afterTitle'] ?? '' );
		return $this->memberWatch->enablePreferenceBatch( $user, $afterTitle );
	}
}
