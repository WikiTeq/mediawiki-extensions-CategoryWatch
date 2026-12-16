<?php

namespace CategoryWatch\Jobs;

use CategoryWatch\MemberWatch;
use MediaWiki\JobQueue\Job;
use MediaWiki\Title\Title;
use MediaWiki\User\UserFactory;

/**
 * Drop every categorywatch reason for one user, outside the HTTP request.
 * One run keeps going for a few seconds. The next run is the same job
 * identity, so a second preference-off does not start another walk.
 * A batch stops when the preference is on again.
 */
class DropReasonsJob extends Job {

	private UserFactory $userFactory;
	private MemberWatch $memberWatch;

	public function __construct(
		Title $title,
		array $params,
		UserFactory $userFactory,
		MemberWatch $memberWatch
	) {
		parent::__construct( 'categoryWatchDropReasons', $title, $params );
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
		$category = array_key_exists( 'category', $this->params )
			? $this->params['category']
			: null;
		return $this->memberWatch->dropReasonsBatch( $user, $category );
	}
}
