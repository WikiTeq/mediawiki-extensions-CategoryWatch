<?php

namespace CategoryWatch\Jobs;

use CategoryWatch\MemberWatch;
use MediaWiki\JobQueue\Job;
use MediaWiki\Title\Title;

/**
 * Reconcile category watches whose stored expiry has passed. One run keeps
 * going for a few seconds. The cursor is in the job parameters when that
 * time runs out, because the current job is already popped.
 */
class DropDueJob extends Job {

	private MemberWatch $memberWatch;

	public function __construct(
		Title $title,
		array $params,
		MemberWatch $memberWatch
	) {
		parent::__construct( 'categoryWatchDropDue', $title, $params );
		$this->memberWatch = $memberWatch;
		$this->removeDuplicates = true;
	}

	/** @inheritDoc */
	public function run() {
		return $this->memberWatch->dropDueExpiries(
			(string)( $this->params['afterExpiry'] ?? '' ),
			(int)( $this->params['afterUser'] ?? 0 ),
			(string)( $this->params['afterCategory'] ?? '' )
		);
	}
}
