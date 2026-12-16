<?php

namespace CategoryWatch\Jobs;

use CategoryWatch\MemberWatch;
use MediaWiki\JobQueue\Job;
use MediaWiki\Title\Title;

/**
 * Bring watch reasons for one page and one category in line with categorylinks.
 * Add and remove share this job. The resume point lives in
 * categorywatch_member_sync, so a later membership change replaces the cursor.
 */
class MemberChangeJob extends Job {

	private MemberWatch $memberWatch;

	public function __construct(
		Title $title,
		array $params,
		MemberWatch $memberWatch
	) {
		parent::__construct( 'categoryWatchMemberChange', $title, $params );
		$this->memberWatch = $memberWatch;
		$this->removeDuplicates = true;
	}

	/** @inheritDoc */
	public function run() {
		return $this->memberWatch->applyMembershipBatch(
			Title::makeTitle(
				(int)$this->params['pageNamespace'],
				$this->params['pageTitle']
			),
			$this->params['category']
		);
	}
}
