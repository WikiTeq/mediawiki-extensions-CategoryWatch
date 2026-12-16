<?php

namespace CategoryWatch\Jobs;

use CategoryWatch\MemberWatch;
use MediaWiki\JobQueue\Job;
use MediaWiki\Title\Title;

/**
 * After a category watch expires, drop the derived watches it left behind.
 * One run keeps going for a few seconds. The cursor is in the job parameters
 * when that time runs out, because the current job is already popped.
 */
class DropExpiredJob extends Job {

	private MemberWatch $memberWatch;

	public function __construct(
		Title $title,
		array $params,
		MemberWatch $memberWatch
	) {
		parent::__construct( 'categoryWatchDropExpired', $title, $params );
		$this->memberWatch = $memberWatch;
		$this->removeDuplicates = true;
	}

	/** @inheritDoc */
	public function run() {
		$category = (string)$this->params['category'];
		$afterUser = (int)( $this->params['afterUser'] ?? 0 );
		// A watch with an expiry carries the user. The release time is not part
		// of the deduplication key, so the expiry itself is. On wake, re-read it.
		if ( isset( $this->params['userId'] ) ) {
			return $this->memberWatch->dropExpiredCategoryIfDue(
				$category,
				(int)$this->params['userId'],
				$afterUser
			);
		}
		return $this->memberWatch->dropExpiredCategoryBatch( $category, $afterUser );
	}
}
