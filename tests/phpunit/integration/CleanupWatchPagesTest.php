<?php

namespace CategoryWatch\Tests\Integration;

use CategoryWatch\Maintenance\CleanupWatchPages;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Maintenance\MaintenanceFatalError;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

/**
 * @covers \CategoryWatch\Maintenance\CleanupWatchPages
 * @group Database
 */
class CleanupWatchPagesTest extends MaintenanceBaseTestCase {

	protected function getMaintenanceClass() {
		return CleanupWatchPages::class;
	}

	protected function runDeferredUpdates() {
		DeferredUpdates::doUpdates();
	}

	public function testReportListsUsersWhoLostTheRight(): void {
		$stuck = $this->getMutableTestUser()->getUser();
		$kept = $this->getMutableTestUser()->getUser();
		$stuckPage = $this->copyOneCategoryPage( $stuck );
		$this->copyOneCategoryPage( $kept );
		$this->getServiceContainer()->getUserGroupManager()->removeUserFromGroup( $stuck, 'sysop' );

		$this->maintenance->loadWithArgv( [] );
		$this->maintenance->execute();
		$output = $this->getActualOutput();
		$this->assertStringContainsString(
			$stuck->getName() . "\tright=no\tpreference=on\tpages=yes\n",
			$output
		);
		$this->assertStringNotContainsString( $kept->getName(), $output );
		$this->assertTrue( $this->isWatched( $stuck, $stuckPage ) );
	}

	public function testExecuteClearsTheNamedUserWhoLostTheRight(): void {
		$user = $this->getMutableTestUser()->getUser();
		$page = $this->copyOneCategoryPage( $user );
		$this->getServiceContainer()->getUserGroupManager()->removeUserFromGroup( $user, 'sysop' );

		$this->maintenance->loadWithArgv( [ '--user=' . $user->getName(), '--execute' ] );
		$this->maintenance->execute();

		$this->assertFalse( $this->isWatched( $user, $page ) );
		$this->assertFalse(
			$this->getServiceContainer()->getUserOptionsLookup()
				->getBoolOption( $user, 'categorywatch-page-watch' )
		);
		$this->expectOutputRegex( '/Cleared ' . preg_quote( $user->getName(), '/' ) . '/' );
	}

	public function testExecuteRefusesAUserWhoStillHasTheRight(): void {
		$user = $this->getMutableTestUser()->getUser();
		$page = $this->copyOneCategoryPage( $user );

		$this->maintenance->loadWithArgv( [ '--user=' . $user->getName(), '--execute' ] );
		try {
			$this->maintenance->execute();
			$this->fail( 'The script cleared a user who still has the right.' );
		} catch ( MaintenanceFatalError ) {
			$this->assertTrue( $this->isWatched( $user, $page ) );
		}
	}

	public function testIncludeWithRightClearsThatUser(): void {
		$user = $this->getMutableTestUser()->getUser();
		$page = $this->copyOneCategoryPage( $user );

		$this->maintenance->loadWithArgv( [
			'--user=' . $user->getName(),
			'--execute',
			'--include-with-right',
		] );
		$this->maintenance->execute();

		$this->assertFalse( $this->isWatched( $user, $page ) );
		$this->assertFalse(
			$this->getServiceContainer()->getUserOptionsLookup()
				->getBoolOption( $user, 'categorywatch-page-watch' )
		);
	}

	public function testAllExecuteLeavesUsersWhoStillHaveTheRight(): void {
		$stuck = $this->getMutableTestUser()->getUser();
		$kept = $this->getMutableTestUser()->getUser();
		$stuckPage = $this->copyOneCategoryPage( $stuck );
		$keptPage = $this->copyOneCategoryPage( $kept );
		$this->getServiceContainer()->getUserGroupManager()->removeUserFromGroup( $stuck, 'sysop' );

		$this->maintenance->loadWithArgv( [ '--all', '--execute' ] );
		$this->maintenance->execute();

		$this->assertFalse( $this->isWatched( $stuck, $stuckPage ) );
		$this->assertTrue( $this->isWatched( $kept, $keptPage ) );
	}

	public function testExecuteWithoutATargetChangesNothing(): void {
		$this->expectCallToFatalError();
		$this->maintenance->loadWithArgv( [ '--execute' ] );
		$this->maintenance->execute();
	}

	private function copyOneCategoryPage( User $user ): Title {
		$services = $this->getServiceContainer();
		$services->getUserGroupManager()->addUserToGroup( $user, 'sysop' );
		$options = $services->getUserOptionsManager();
		$options->setOption( $user, 'categorywatch-page-watch', 1 );
		$options->saveOptions( $user );
		$categoryName = 'CleanupWatchPages ' . $user->getId();
		$category = $this->getExistingTestPage( 'Category:' . $categoryName );
		$page = $this->getNonexistingTestPage( 'CleanupWatchPages member ' . $user->getId() );
		$this->editPage( $page, '[[Category:' . $categoryName . ']]' );
		$this->runDeferredUpdates();
		$status = $services->getWatchlistManager()->addWatch( $user, $category->getTitle() );
		$this->assertStatusOK( $status );
		$this->runJobs( [ 'minJobs' => 0 ] );
		$this->assertTrue( $services->getWatchedItemStore()->isWatched( $user, $page->getTitle() ) );
		return $page->getTitle();
	}

	private function isWatched( User $user, Title $title ): bool {
		return $this->getServiceContainer()->getWatchedItemStore()->isWatched( $user, $title );
	}
}
