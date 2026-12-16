<?php

namespace CategoryWatch\Jobs;

use CategoryWatch\MemberWatch;
use MediaWiki\JobQueue\Job;
use MediaWiki\Title\Title;

/**
 * Deliver one membership notice whose author and revision were fixed when
 * the change was queued. Echo when it is installed, otherwise email.
 */
class NotifyJob extends Job {

	private MemberWatch $memberWatch;

	public function __construct(
		Title $title,
		array $params,
		MemberWatch $memberWatch
	) {
		parent::__construct( 'categoryWatchNotify', $title, $params );
		$this->memberWatch = $memberWatch;
		$this->removeDuplicates = true;
	}

	/** @inheritDoc */
	public function run() {
		return $this->memberWatch->notifyFromParams( $this->params );
	}
}
