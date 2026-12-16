<?php

namespace CategoryWatch\Jobs;

use CategoryWatch\MemberWatch;
use MediaWiki\JobQueue\Job;
use MediaWiki\Title\Title;

/**
 * Rewrite categorywatch_member rows after MovePage outside the request.
 */
class TitleMovedJob extends Job {

	private MemberWatch $memberWatch;

	public function __construct(
		Title $title,
		array $params,
		MemberWatch $memberWatch
	) {
		parent::__construct( 'categoryWatchTitleMoved', $title, $params );
		$this->memberWatch = $memberWatch;
		$this->removeDuplicates = true;
	}

	/** @inheritDoc */
	public function run() {
		return $this->memberWatch->onTitleMoved(
			Title::makeTitle(
				(int)$this->params['oldNamespace'],
				$this->params['oldTitle']
			),
			Title::makeTitle(
				(int)$this->params['newNamespace'],
				$this->params['newTitle']
			),
			(string)( $this->params['afterCategory'] ?? '' ),
			(int)( $this->params['afterUser'] ?? 0 )
		);
	}
}
