<?php

namespace CategoryWatch\Tests\Integration;

use CategoryWatch\Hook;
use CategoryWatch\MembershipMailer;
use CategoryWatch\MemberWatch;
use MediaWiki\Category\Category;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Notifications\Formatters\EchoEventPresentationModel;
use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\Mail\IEmailer;
use MediaWiki\Mail\MailAddress;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\WikiPage;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\RevisionDelete\RevisionDeleter;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\Watchlist\WatchedItemStoreInterface;
use MediaWikiIntegrationTestCase;
use StatusValue;

/**
 * @covers \CategoryWatch\Hook
 * @group Database
 */
class HookTest extends MediaWikiIntegrationTestCase {
	use TempUserTestTrait;
	use EchoSchemaTrait;

	public function testNotificationTypesAreRegistered() {
		$notifications = [];
		$categories = [];
		$icons = [];
		$this->hooks()->onBeforeCreateEchoEvent( $notifications, $categories, $icons );

		foreach ( [ 'categorywatch-add', 'categorywatch-remove' ] as $type ) {
			$this->assertSame( 'categorywatch', $notifications[$type]['category'] );
			$this->assertSame(
				'CategoryWatch\\EchoEventPresentationModel',
				$notifications[$type]['presentation-model']
			);
			$this->assertSame(
				[ 'CategoryWatch\\Hook::userLocater' ],
				$notifications[$type]['user-locators']
			);
			$this->assertSame(
				[ 'CategoryWatch\\Hook::userFilter' ],
				$notifications[$type]['user-filters']
			);
		}
		$this->assertSame( 'CategoryWatch/assets/catwatch.svg', $icons['categorywatch']['path'] );
		$this->assertSame( 2, $categories['categorywatch']['priority'] );
	}

	public function testPreferenceIsOnTheWatchlistTab() {
		$preferences = [];
		$this->hooks()->onGetPreferences( $this->getTestSysop()->getUser(), $preferences );

		$this->assertSame( 'toggle', $preferences['categorywatch-page-watch']['type'] );
		$this->assertSame(
			'categorywatch-page-watch-pref',
			$preferences['categorywatch-page-watch']['label-message']
		);
		$this->assertSame(
			'watchlist/advancedwatchlist',
			$preferences['categorywatch-page-watch']['section']
		);
		$this->assertSame(
			0,
			$this->getServiceContainer()->getUserOptionsLookup()
				->getDefaultOption( 'categorywatch-page-watch' )
		);
	}

	public function testWatchPagesStayOffWithoutTheRight(): void {
		$user = $this->getMutableTestUser()->getUser();
		$options = $this->getServiceContainer()->getUserOptionsManager();
		$options->setOption( $user, 'categorywatch-page-watch', 1 );
		$options->saveOptions( $user );
		$preferences = [];
		$this->hooks()->onGetPreferences( $user, $preferences );
		$this->assertArrayNotHasKey( 'categorywatch-page-watch', $preferences );

		$category = $this->getExistingTestPage( 'Category:CategoryWatch right off' );
		$this->watchTitle( $user, $category->getTitle() );
		$page = $this->getNonexistingTestPage( 'CategoryWatch right off member' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	/**
	 * @dataProvider provideMembershipChangeType
	 */
	public function testMembershipChangesShareOneBundle( string $type ) {
		$category = $this->getExistingTestPage( 'Category:CategoryWatch bundle' );
		$bundle = '';
		$this->hooks()->onEchoGetBundleRules(
			$this->newEvent( $type, $category->getTitle() ),
			$bundle
		);

		$this->assertSame(
			'categorywatch-' . NS_CATEGORY . '-' . $category->getTitle()->getDBkey(),
			$bundle
		);
	}

	public function testDifferentCategoriesDoNotShareABundle(): void {
		$one = $this->getExistingTestPage( 'Category:CategoryWatch bundle one' );
		$two = $this->getExistingTestPage( 'Category:CategoryWatch bundle two' );
		$add = '';
		$remove = '';
		$other = '';
		$this->hooks()->onEchoGetBundleRules(
			$this->newEvent( 'categorywatch-add', $one->getTitle() ),
			$add
		);
		$this->hooks()->onEchoGetBundleRules(
			$this->newEvent( 'categorywatch-remove', $one->getTitle() ),
			$remove
		);
		$this->hooks()->onEchoGetBundleRules(
			$this->newEvent( 'categorywatch-add', $two->getTitle() ),
			$other
		);

		$this->assertSame( $add, $remove );
		$this->assertNotSame( $add, $other );
	}

	public function testBundleWithoutATitleStaysGeneric(): void {
		$bundle = '';
		$this->hooks()->onEchoGetBundleRules( $this->newEvent( 'categorywatch-add', null ), $bundle );

		$this->assertSame( 'categorywatch', $bundle );
	}

	public function testOtherEventsAreNotBundledHere() {
		$bundle = 'leave-me';
		$this->hooks()->onEchoGetBundleRules( $this->newEvent( 'welcome', null ), $bundle );

		$this->assertSame( 'leave-me', $bundle );
	}

	public function testUserLocaterReturnsCategoryWatchers() {
		$watcher = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch locate' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$watcher,
			$category->getTitle()
		);
		$users = iterator_to_array(
			Hook::userLocater( $this->newEvent( 'categorywatch-add', $category->getTitle() ) ),
			false
		);
		$ids = array_map( static fn ( User $user ) => $user->getId(), $users );

		$this->assertContains( $watcher->getId(), $ids );
	}

	public function testUserFilterDropsTheActor() {
		$actor = $this->getTestSysop()->getUser();
		$filtered = Hook::userFilter( $this->newEvent( 'categorywatch-add', null, $actor->getId() ) );

		$this->assertCount( 1, $filtered );
		$this->assertSame( $actor->getId(), $filtered[0]->getId() );
	}

	public function testUserFilterOmitsAMissingActor() {
		$filtered = Hook::userFilter( $this->newEvent( 'categorywatch-add', null ) );

		$this->assertSame( [], $filtered );
	}

	public function testMissingCategoryPageNamesTheMemberPage(): void {
		$watcher = $this->getMutableTestUser()->getUser();
		$author = $this->getTestSysop()->getUser();
		$category = Title::makeTitle( NS_CATEGORY, 'CategoryWatch notify missing page' );
		$this->assertSame( 0, $category->getArticleID() );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch( $watcher, $category );
		$page = $this->getNonexistingTestPage( 'CategoryWatch notify missing member' );
		$this->editPage( $page, 'member', '', NS_MAIN, $author );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$extra = $this->latestExtra( 'categorywatch-add' );
		$this->assertSame( $page->getId(), $extra['pageid'] );
		$this->assertSame( $page->getTitle()->getDBkey(), $extra['member_title'] );
		$this->assertSame( $category->getDBkey(), $extra['page_title'] );

		$html = $this->notificationHeader( 'categorywatch-add' );
		$this->assertStringContainsString( 'CategoryWatch notify missing member', $html );
		$this->assertStringContainsString( 'Category:CategoryWatch notify missing page', $html );
	}

	public function testEmailBatchContinuesAfterTheLastWatcher(): void {
		$this->overrideConfigValue( MainConfigNames::EmailAuthentication, true );
		$first = $this->confirmedMailUser( 'batch-first@example.test' );
		$second = $this->confirmedMailUser( 'batch-second@example.test' );
		$this->assertLessThan( $second->getId(), $first->getId() );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch mail batch' );
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$store->addWatch( $first, $category->getTitle() );
		$store->addWatch( $second, $category->getTitle() );
		$emailer = $this->recordingEmailer();
		$mailer = new MembershipMailer(
			$emailer,
			$this->getServiceContainer()->getUserOptionsLookup(),
			$this->getServiceContainer()->getUserFactory(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->get( 'CategoryWatchDeletionVisibility' ),
			true,
			true,
			'wiki@example.test'
		);
		$watch = $this->memberWatch();
		( new \ReflectionProperty( MemberWatch::class, 'membershipMailer' ) )
			->setValue( $watch, $mailer );
		$page = Title::makeTitle( NS_MAIN, 'CategoryWatch mail batch member' );
		$params = [
			'type' => 'categorywatch-add',
			'category' => $category->getTitle()->getDBkey(),
			'pageNamespace' => NS_MAIN,
			'pageTitle' => $page->getDBkey(),
		];
		$method = new \ReflectionMethod( MemberWatch::class, 'emailWatchersFromParams' );
		$method->invoke( $watch, $params, $category->getTitle(), $page, null, 1 );

		$this->assertCount( 1, $emailer->sent );
		$this->assertSame( 'batch-first@example.test', $emailer->sent[0]['to'] );

		DeferredUpdates::doUpdates();
		$after = null;
		foreach (
			$this->getServiceContainer()->getJobQueueGroup()
				->get( 'categoryWatchNotify' )->getAllQueuedJobs() as $job
		) {
			$jobParams = $job->getParams();
			if ( ( $jobParams['category'] ?? '' ) === $category->getTitle()->getDBkey() ) {
				$after = $jobParams['afterUser'] ?? null;
			}
		}
		$this->assertSame( $first->getId(), $after );

		$method->invoke(
			$watch,
			$params + [ 'afterUser' => $first->getId() ],
			$category->getTitle(),
			$page,
			null,
			1
		);
		$this->assertCount( 2, $emailer->sent );
		$this->assertSame( 'batch-second@example.test', $emailer->sent[1]['to'] );
	}

	public function testAddedPageNotifiesCategoryWatchers() {
		$watcher = $this->getMutableTestUser()->getUser();
		$author = $this->getTestSysop()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch notify add' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$watcher,
			$category->getTitle()
		);
		$page = $this->getNonexistingTestPage( 'CategoryWatch notify add member' );
		$this->editPage( $page, 'member', '', NS_MAIN, $author );
		$before = $this->countEvents( 'categorywatch-add' );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertSame( $before + 1, $this->countEvents( 'categorywatch-add' ) );
		$extra = $this->latestExtra( 'categorywatch-add' );
		$this->assertSame( $page->getId(), $extra['pageid'] );
		$this->assertSame( $page->getLatest(), $extra['revid'] );
		$this->assertSame( $author->getId(), $this->latestAgentId( 'categorywatch-add' ) );
	}

	public function testIpEditorIsReportedAsAgent() {
		$this->disableAutoCreateTempUser();
		$watcher = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch notify ip' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$watcher,
			$category->getTitle()
		);
		$ip = '192.0.2.77';
		$author = $this->getServiceContainer()->getUserFactory()->newAnonymous( $ip );
		$page = $this->getNonexistingTestPage( 'CategoryWatch notify ip member' );
		$this->editPage( $page, 'member', '', NS_MAIN, $author );
		$before = $this->countEvents( 'categorywatch-add' );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertSame( $before + 1, $this->countEvents( 'categorywatch-add' ) );
		$row = $this->latestEvent( 'categorywatch-add' );
		$this->assertNull( $row->event_agent_id );
		$this->assertSame( $ip, $row->event_agent_ip );
	}

	public function testRemovedPageNotifiesCategoryWatchers() {
		$watcher = $this->getMutableTestUser()->getUser();
		$author = $this->getTestSysop()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch notify remove' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$watcher,
			$category->getTitle()
		);
		$page = $this->getNonexistingTestPage( 'CategoryWatch notify remove member' );
		$this->editPage( $page, 'member', '', NS_MAIN, $author );
		$before = $this->countEvents( 'categorywatch-remove' );

		$this->removedFromCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertSame( $before + 1, $this->countEvents( 'categorywatch-remove' ) );
		$extra = $this->latestExtra( 'categorywatch-remove' );
		$this->assertSame( $page->getId(), $extra['pageid'] );
		$this->assertSame( $author->getId(), $this->latestAgentId( 'categorywatch-remove' ) );
	}

	public function testUnwatchedCategoryDoesNotNotify() {
		$category = $this->getExistingTestPage( 'Category:CategoryWatch quiet' );
		$page = $this->getExistingTestPage( 'CategoryWatch quiet member' );
		$beforeAdd = $this->countEvents( 'categorywatch-add' );
		$beforeRemove = $this->countEvents( 'categorywatch-remove' );
		$jobs = $this->getServiceContainer()->getJobQueueGroup()->get( 'categoryWatchMemberChange' );
		$beforeJobs = $jobs->getSize();

		$this->addedToCategory( $category, $page );
		$this->removedFromCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertSame( $beforeAdd, $this->countEvents( 'categorywatch-add' ) );
		$this->assertSame( $beforeRemove, $this->countEvents( 'categorywatch-remove' ) );
		$this->assertSame( $beforeJobs, $jobs->getSize() );
	}

	public function testTitleMoveWithoutReasonsDoesNotQueueJob() {
		$old = Title::newFromText( 'CategoryWatch move skip old' );
		$new = Title::newFromText( 'CategoryWatch move skip new' );
		$jobs = $this->getServiceContainer()->getJobQueueGroup()->get( 'categoryWatchTitleMoved' );
		$before = $jobs->getSize();

		$this->memberWatch()->queueTitleMoved( $old, $new );

		$this->assertSame( $before, $jobs->getSize() );
	}

	public function testOwnedWatchHandoffKeepsPageWhenAnotherCategoryRemains() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$catA = $this->getExistingTestPage( 'Category:CategoryWatch handoff a' );
		$catB = $this->getExistingTestPage( 'Category:CategoryWatch handoff b' );
		$this->watchTitle( $user, $catA->getTitle() );
		$this->watchTitle( $user, $catB->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch handoff member' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $catA, $page );
		$this->addedToCategory( $catB, $page );
		$this->runCategoryWatchJobs();

		$this->removedFromCategory( $catA, $page );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame(
			1,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $user->getId(),
					'cmw_namespace' => $page->getTitle()->getNamespace(),
					'cmw_title' => $page->getTitle()->getDBkey(),
					'cmw_category' => $catB->getTitle()->getDBkey(),
					'cmw_owned' => 1,
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
	}

	public function testOwnedCategoryPageDoesNotWatchItsMembers(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$parent = $this->getExistingTestPage( 'Category:CategoryWatch owned parent' );
		$this->watchTitle( $user, $parent->getTitle() );
		$this->runCategoryWatchJobs();
		$child = $this->getExistingTestPage( 'Category:CategoryWatch owned child' );
		$this->editPage( $child, 'child' );
		$this->addedToCategory( $parent, $child );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $child->getTitle() ) );
		$this->assertSame( 1, $this->ownedReasonCount( $user, $child->getTitle(), $parent->getTitle() ) );

		$page = $this->getNonexistingTestPage( 'CategoryWatch owned child member' );
		$this->editPage( $page, 'member' );
		$before = $this->countEvents( 'categorywatch-add' );
		$this->addedToCategory( $child, $page );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( 0, $this->reasonCount( $user, $page->getTitle(), $child->getTitle() ) );
		$this->assertSame( $before, $this->countEvents( 'categorywatch-add' ) );
	}

	public function testExplicitWatchOfAChildCategoryStillWatchesMembers(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$parent = $this->getExistingTestPage( 'Category:CategoryWatch explicit parent' );
		$child = $this->getExistingTestPage( 'Category:CategoryWatch explicit child' );
		$this->watchTitle( $user, $child->getTitle() );
		$this->watchTitle( $user, $parent->getTitle() );
		$this->runCategoryWatchJobs();
		$this->editPage( $child, 'child' );
		$this->addedToCategory( $parent, $child );
		$this->runCategoryWatchJobs();
		$this->assertSame( 0, $this->ownedReasonCount( $user, $child->getTitle(), $parent->getTitle() ) );

		$page = $this->getNonexistingTestPage( 'CategoryWatch explicit child member' );
		$this->editPage( $page, 'member' );
		$before = $this->countEvents( 'categorywatch-add' );
		$this->addedToCategory( $child, $page );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( $before + 1, $this->countEvents( 'categorywatch-add' ) );
	}

	public function testEnablingPreferenceSkipsAnOwnedCategory(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$parent = $this->getExistingTestPage( 'Category:CategoryWatch enable parent' );
		$this->watchTitle( $user, $parent->getTitle() );
		$this->runCategoryWatchJobs();
		$child = $this->getExistingTestPage( 'Category:CategoryWatch enable child' );
		$this->editPage( $child, 'child' );
		$this->addedToCategory( $parent, $child );
		$this->runCategoryWatchJobs();
		$this->assertSame( 1, $this->ownedReasonCount( $user, $child->getTitle(), $parent->getTitle() ) );

		$this->memberWatch()->enablePreferenceBatch( $user, '' );

		$this->assertFalse(
			$this->getDb()->newSelectQueryBuilder()
				->select( 'cmr_user' )
				->from( 'categorywatch_reconcile' )
				->where( [
					'cmr_user' => $user->getId(),
					'cmr_category' => $child->getTitle()->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchField()
		);
		$this->assertTrue( $this->isWatchedBy( $user, $child->getTitle() ) );
	}

	public function testExpiredOwnedPageWatchIsPutBack(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch page expiry' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch page expiry member' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( 1, $this->ownedReasonCount( $user, $page->getTitle(), $category->getTitle() ) );

		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$user,
			$page->getTitle(),
			'20000101000000'
		);
		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( 1, $this->reasonCount( $user, $page->getTitle(), $category->getTitle() ) );
	}

	public function testMembershipJobWaitsForTheCursorCommit(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch commit cursor' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch commit cursor member' );
		$this->editPage( $page, 'member' );
		$jobs = $this->getServiceContainer()->getJobQueueGroup()->get( 'categoryWatchMemberChange' );
		$before = $jobs->getSize();
		$dbw = $this->getDb();
		$dbw->startAtomic( __METHOD__ );
		$this->addedToCategory( $category, $page );
		$this->assertSame( $before, $jobs->getSize() );
		$dbw->endAtomic( __METHOD__ );
		$this->assertSame( $before + 1, $jobs->getSize() );
	}

	public function testRenamingACategoryKeepsTheReasonKey() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$oldCat = $this->getExistingTestPage( 'Category:CategoryWatch rename old' );
		$this->watchTitle( $user, $oldCat->getTitle() );
		$this->runCategoryWatchJobs();
		$member = $this->getNonexistingTestPage( 'CategoryWatch rename member' );
		$this->editPage( $member, 'member' );
		$this->addedToCategory( $oldCat, $member );
		$this->runCategoryWatchJobs();

		$newTitle = Title::newFromText( 'Category:CategoryWatch rename new' );
		$move = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( $oldCat->getTitle(), $newTitle );
		$status = $move->move( $this->getTestSysop()->getUser(), 'rename category', false );
		$this->assertStatusOK( $status );
		$this->runCategoryWatchJobs();

		$this->assertSame(
			1,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $user->getId(),
					'cmw_namespace' => $member->getTitle()->getNamespace(),
					'cmw_title' => $member->getTitle()->getDBkey(),
					'cmw_category' => $oldCat->getTitle()->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
		$this->assertSame(
			0,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $user->getId(),
					'cmw_category' => $newTitle->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
	}

	public function testMissingRevisionIsNotReportedAsAgent() {
		$watcher = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch no revision' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$watcher,
			$category->getTitle()
		);
		$page = $this->getNonexistingTestPage( 'CategoryWatch never saved' );
		$before = $this->countEvents( 'categorywatch-add' );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertSame( $before + 1, $this->countEvents( 'categorywatch-add' ) );
		$row = $this->latestEvent( 'categorywatch-add' );
		$this->assertNull( $row->event_agent_id );
		$this->assertNull( $row->event_agent_ip );
	}

	public function testRemovedPageWithoutRevisionIsNotReportedAsAgent() {
		$watcher = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch no revision remove' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$watcher,
			$category->getTitle()
		);
		$page = $this->getNonexistingTestPage( 'CategoryWatch never saved remove' );
		$before = $this->countEvents( 'categorywatch-remove' );

		$this->removedFromCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertSame( $before + 1, $this->countEvents( 'categorywatch-remove' ) );
		$row = $this->latestEvent( 'categorywatch-remove' );
		$this->assertNull( $row->event_agent_id );
		$this->assertNull( $row->event_agent_ip );
	}

	/**
	 * WikiPage::getUser() uses the public audience. A hidden author is id 0,
	 * not the -1 of a page with no revision. The notification is still stored.
	 * The request address is not an agent.
	 */
	public function testSuppressedAuthorIsNotReportedAsAgent() {
		$watcher = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch hidden author' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$watcher,
			$category->getTitle()
		);
		$page = $this->pageWithAuthorHiddenFromPublic( 'CategoryWatch hidden author member' );
		$before = $this->countEvents( 'categorywatch-add' );
		// A web request has an address. Id 0 takes that address as its name.
		RequestContext::getMain()->getRequest()->setIP( '203.0.113.5' );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertSame( $before + 1, $this->countEvents( 'categorywatch-add' ) );
		$row = $this->latestEvent( 'categorywatch-add' );
		$this->assertNull( $row->event_agent_id );
		$this->assertNull( $row->event_agent_ip );
	}

	/**
	 * Same public-audience id 0 on the remove hook, which builds the agent
	 * through User::newFromId().
	 */
	public function testRemovedPageWithSuppressedAuthorIsNotReportedAsAgent() {
		$watcher = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch hidden author remove' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$watcher,
			$category->getTitle()
		);
		$page = $this->pageWithAuthorHiddenFromPublic( 'CategoryWatch hidden author remove member' );
		$before = $this->countEvents( 'categorywatch-remove' );
		RequestContext::getMain()->getRequest()->setIP( '203.0.113.5' );

		$this->removedFromCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertSame( $before + 1, $this->countEvents( 'categorywatch-remove' ) );
		$row = $this->latestEvent( 'categorywatch-remove' );
		$this->assertNull( $row->event_agent_id );
		$this->assertNull( $row->event_agent_ip );
	}

	/**
	 * With the preference on, a page added to a watched category is watched
	 * for as long as it stays in that category.
	 */
	public function testWatcherContinuationDoesNotSkipTheBoundaryUser() {
		$category = $this->getExistingTestPage( 'Category:CategoryWatch continue watchers' );
		$watchers = [];
		for ( $i = 0; $i < 101; $i++ ) {
			$user = $this->getMutableTestUser()->getUser();
			$this->enableCategoryPageWatch( $user );
			$this->watchTitle( $user, $category->getTitle() );
			$watchers[] = $user;
		}
		$page = $this->getNonexistingTestPage( 'CategoryWatch continue member' );
		$this->editPage( $page, 'member' );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		foreach ( $watchers as $user ) {
			$this->assertTrue(
				$this->isWatchedBy( $user, $page->getTitle() ),
				'user ' . $user->getId() . ' must keep a derived watch after continuation'
			);
		}
	}

	public function testAddingAPageToAWatchedCategoryWatchesThatPage() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );

		$category = $this->getExistingTestPage( 'Category:CategoryWatch watched first' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$user,
			$category->getTitle()
		);
		$page = $this->getNonexistingTestPage( 'CategoryWatch added later' );
		$this->editPage( $page, 'member' );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	public function testWatchingACategoryWatchesItsCurrentPages() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch current members' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch current member' );
		$this->editPage( $member, '[[Category:CategoryWatch current members]]' );
		$this->runDeferredUpdates();

		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $member->getTitle() ) );
	}

	public function testRemovingAPageDropsTheDerivedWatchAndNotifies() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch drop derived' );
		$this->watchTitle( $user, $category->getTitle() );
		$page = $this->getNonexistingTestPage( 'CategoryWatch drop derived member' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$before = $this->countEvents( 'categorywatch-remove' );

		$this->removedFromCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( $before + 1, $this->countEvents( 'categorywatch-remove' ) );
	}

	public function testPageTheUserAlreadyWatchesStaysWatched() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch keep explicit' );
		$page = $this->getExistingTestPage( 'CategoryWatch keep explicit member' );
		$this->watchTitle( $user, $page->getTitle() );
		$this->watchTitle( $user, $category->getTitle() );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->removedFromCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	public function testPrimaryWatchSurvivesAStoreMiss(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$live = $this->getMutableTestUser()->getUser();
		$expired = $this->getMutableTestUser()->getUser();
		$page = $this->getExistingTestPage( 'CategoryWatch primary watch member' );
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$store->addWatch( $live, $page->getTitle() );
		$store->addWatch( $expired, $page->getTitle(), '20000101000000' );

		$watch = $this->memberWatch();
		$keys = ( new \ReflectionMethod( MemberWatch::class, 'liveWatchKeys' ) )->invoke(
			$watch,
			[ $live->getId(), $expired->getId() ],
			[ $page->getTitle() ]
		);
		$sig = $page->getTitle()->getNamespace() . "\0" . $page->getTitle()->getDBkey();
		$this->assertArrayHasKey( $sig, $keys[$live->getId()] );
		$this->assertSame( [], $keys[$expired->getId()] );

		$lying = $this->createMock( WatchedItemStoreInterface::class );
		$lying->method( 'loadWatchedItemsBatch' )->willReturn( [] );
		$lying->method( 'addWatchBatchForUser' )->willReturn( true );
		( new \ReflectionProperty( MemberWatch::class, 'store' ) )->setValue( $watch, $lying );

		$collect = new \ReflectionMethod( MemberWatch::class, 'collectEnsure' );
		$liveRows = [];
		$collect->invokeArgs( $watch, [
			$live, [ $page->getTitle() ], 'CategoryWatch primary watch', null, &$liveRows,
		] );
		$this->assertSame( 0, $liveRows[0]['cmw_owned'] );

		$expiredRows = [];
		$collect->invokeArgs( $watch, [
			$expired, [ $page->getTitle() ], 'CategoryWatch primary watch', null, &$expiredRows,
		] );
		$this->assertSame( 1, $expiredRows[0]['cmw_owned'] );
	}

	public function testTogglingACategoryBeforeTheJobRunsKeepsTheLastAction() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch toggle coalesce' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch toggle coalesce member' );
		$this->editPage( $member, '[[Category:CategoryWatch toggle coalesce]]' );
		$this->runDeferredUpdates();

		$this->watchTitle( $user, $category->getTitle() );
		$this->unwatchTitle( $user, $category->getTitle() );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runDeferredUpdates();

		$group = $this->getServiceContainer()->getJobQueueGroup();
		$this->assertSame( 1, $group->get( 'categoryWatchSyncCategory' )->getSize() );
		$this->assertSame( 0, $group->get( 'categoryWatchDropReasons' )->getSize() );

		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $member->getTitle() ) );
	}

	public function testUnwatchingBeforeTheJobRunsDoesNotCopyMembers() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch toggle off' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch toggle off member' );
		$this->editPage( $member, '[[Category:CategoryWatch toggle off]]' );
		$this->runDeferredUpdates();

		$this->watchTitle( $user, $category->getTitle() );
		$this->unwatchTitle( $user, $category->getTitle() );
		$this->runDeferredUpdates();

		$group = $this->getServiceContainer()->getJobQueueGroup();
		$this->assertSame( 1, $group->get( 'categoryWatchSyncCategory' )->getSize() );
		$this->assertSame( 0, $group->get( 'categoryWatchDropReasons' )->getSize() );

		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $member->getTitle() ) );
	}

	public function testUnwatchingTheCategoryDropsDerivedWatches() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch unwatch category' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch unwatch category member' );
		$this->editPage( $member, '[[Category:CategoryWatch unwatch category]]' );
		$this->runDeferredUpdates();
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();

		$this->unwatchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $member->getTitle() ) );
	}

	public function testWatchingCategoryTalkWatchesItsCurrentPages(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch talk watch' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch talk watch member' );
		$this->editPage( $member, '[[Category:CategoryWatch talk watch]]' );
		$this->runDeferredUpdates();

		$this->watchTitle( $user, $category->getTitle()->getTalkPage() );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $member->getTitle() ) );
	}

	public function testUnwatchingCategoryTalkDropsDerivedWatches(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch talk unwatch' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch talk unwatch member' );
		$this->editPage( $member, '[[Category:CategoryWatch talk unwatch]]' );
		$this->runDeferredUpdates();
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();

		$this->unwatchTitle( $user, $category->getTitle()->getTalkPage() );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $member->getTitle() ) );
		$this->assertSame( 0, $this->reasonCount( $user, $member->getTitle(), $category->getTitle() ) );
	}

	public function testCategoryTalkExpiryDropsPages(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch talk expiry' );
		$talk = $category->getTitle()->getTalkPage();
		$this->watchTitle( $user, $talk );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch talk expiry member' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );

		$status = $this->getServiceContainer()->getWatchlistManager()->addWatch(
			$user,
			$talk,
			'20000101000000'
		);
		$this->assertStatusOK( $status );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( 0, $this->reasonCount( $user, $page->getTitle(), $category->getTitle() ) );
	}

	public function testUnwatchingAMemberIsKept() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch unwatch member' );
		$page = $this->getNonexistingTestPage( 'CategoryWatch unwatch member page' );
		$this->editPage( $page, 'member' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$status = $this->getServiceContainer()->getWatchlistManager()->removeWatch(
			$user,
			$page->getTitle()
		);

		$this->assertStatusError( 'categorywatch-unwatch-kept', $status );
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	public function testAPageTheUserCannotReadIsNotCopied(): void {
		$blocked = $this->getMutableTestUser()->getUser();
		$allowed = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $blocked );
		$this->enableCategoryPageWatch( $allowed );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch unread member' );
		$page = $this->getNonexistingTestPage( 'CategoryWatch unread member page' );
		$this->editPage( $page, 'member' );
		$this->denyRead( $blocked, $page->getTitle() );
		$this->watchTitle( $blocked, $category->getTitle() );
		$this->watchTitle( $allowed, $category->getTitle() );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $blocked, $page->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $blocked, $page->getTitle()->getTalkPage() ) );
		$this->assertSame( 0, $this->reasonCount( $blocked, $page->getTitle(), $category->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $allowed, $page->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $allowed, $page->getTitle()->getTalkPage() ) );
	}

	public function testAnUnreadableTalkPageIsNotCopied(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch unread talk' );
		$page = $this->getNonexistingTestPage( 'CategoryWatch unread talk page' );
		$this->editPage( $page, 'member' );
		$this->denyRead( $user, $page->getTitle()->getTalkPage() );
		$this->watchTitle( $user, $category->getTitle() );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle()->getTalkPage() ) );
	}

	public function testUnwatchingAnUnreadableMemberSucceeds(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch unread unwatch' );
		$page = $this->getNonexistingTestPage( 'CategoryWatch unread unwatch page' );
		$this->editPage( $page, 'member' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );

		$this->denyRead( $user, $page->getTitle() );
		$status = $this->getServiceContainer()->getWatchlistManager()->removeWatch(
			$user,
			$page->getTitle()
		);

		$this->assertStatusOK( $status );
		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	public function testUnwatchingAnExplicitMemberHandsItToTheExtension(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch unwatch explicit' );
		$page = $this->getExistingTestPage( 'CategoryWatch unwatch explicit member' );
		$this->watchTitle( $user, $page->getTitle() );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$this->assertSame( 0, $this->ownedReasonCount( $user, $page->getTitle(), $category->getTitle() ) );

		$status = $this->getServiceContainer()->getWatchlistManager()->removeWatch(
			$user,
			$page->getTitle()
		);

		$this->assertStatusError( 'categorywatch-unwatch-kept', $status );
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle()->getTalkPage() ) );
		$this->assertSame( 1, $this->ownedReasonCount( $user, $page->getTitle(), $category->getTitle() ) );
		$flags = $this->getDb()->newSelectQueryBuilder()
			->select( 'cmw_assoc_owned' )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_user' => $user->getId(),
				'cmw_namespace' => $page->getTitle()->getNamespace(),
				'cmw_title' => $page->getTitle()->getDBkey(),
				'cmw_category' => $category->getTitle()->getDBkey(),
			] )
			->caller( __METHOD__ )
			->fetchField();
		$this->assertSame( '1', (string)$flags );

		$this->unwatchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle()->getTalkPage() ) );
	}

	public function testEditWatchlistRemovalIsRestoredAndOwned() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch editlist restore' );
		$page = $this->getExistingTestPage( 'CategoryWatch editlist restore member' );
		$this->watchTitle( $user, $page->getTitle() );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$store->removeWatch( $user, $page->getTitle() );
		$store->removeWatch( $user, $page->getTitle()->getTalkPage() );
		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );

		$this->hooks()->onUnwatchArticleComplete( $user, $page );

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle()->getTalkPage() ) );
		$this->assertSame(
			1,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $user->getId(),
					'cmw_namespace' => $page->getTitle()->getNamespace(),
					'cmw_title' => $page->getTitle()->getDBkey(),
					'cmw_category' => $category->getTitle()->getDBkey(),
					'cmw_owned' => 1,
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
	}

	public function testPreferenceOffDoesNotWatchAddedPages() {
		$user = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch pref off' );
		$this->watchTitle( $user, $category->getTitle() );
		$page = $this->getNonexistingTestPage( 'CategoryWatch pref off member' );
		$this->editPage( $page, 'member' );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	public function testTurningThePreferenceOffDropsDerivedWatches() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch pref off later' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch pref off later member' );
		$this->editPage( $member, '[[Category:CategoryWatch pref off later]]' );
		$this->runDeferredUpdates();
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();

		$this->disableCategoryPageWatch( $user );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $member->getTitle() ) );
	}

	public function testSyncBatchDoesNotRestoreAfterPreferenceOff() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch sync after pref off' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch sync after pref off member' );
		$this->editPage( $member, '[[Category:CategoryWatch sync after pref off]]' );
		$this->runDeferredUpdates();
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$this->disableCategoryPageWatch( $user );
		$this->runCategoryWatchJobs();

		$this->memberWatch()->syncCategoryBatch( $user, $category->getTitle() );

		$this->assertFalse( $this->isWatchedBy( $user, $member->getTitle() ) );
	}

	public function testSyncBatchDoesNotRestoreAfterCategoryUnwatched() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch sync after unwatch' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch sync after unwatch member' );
		$this->editPage( $member, '[[Category:CategoryWatch sync after unwatch]]' );
		$this->runDeferredUpdates();
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$this->unwatchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();

		$this->memberWatch()->syncCategoryBatch( $user, $category->getTitle() );

		$this->assertFalse( $this->isWatchedBy( $user, $member->getTitle() ) );
	}

	public function testTurningThePreferenceOnWatchesCurrentMembers() {
		$user = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch pref on later' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch pref on later member' );
		$this->editPage( $member, '[[Category:CategoryWatch pref on later]]' );
		$this->runDeferredUpdates();
		$this->watchTitle( $user, $category->getTitle() );
		$this->assertFalse( $this->isWatchedBy( $user, $member->getTitle() ) );

		$this->enableCategoryPageWatch( $user );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $member->getTitle() ) );
	}

	public function testExplicitWatchSurvivesTurningThePreferenceOff() {
		$user = $this->getMutableTestUser()->getUser();
		$page = $this->getExistingTestPage( 'CategoryWatch explicit survives' );
		$this->watchTitle( $user, $page->getTitle() );
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch explicit survives' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->disableCategoryPageWatch( $user );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	public function testExpiredPageWatchIsRevivedWithoutExpiry() {
		$this->overrideConfigValue( \MediaWiki\MainConfigNames::WatchlistExpiry, true );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch revive expired' );
		$page = $this->getExistingTestPage( 'CategoryWatch revive expired member' );
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$store->addWatch( $user, $page->getTitle(), '20000101000000' );
		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		$item = $store->getWatchedItem( $user, $page->getTitle() );
		$this->assertNotFalse( $item );
		$this->assertNull( $item->getExpiry() );
	}

	public function testMoveJobKeepsBothReasonsWhileBothPagesStayInTheCategory() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch move collide' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$old = $this->getNonexistingTestPage( 'CategoryWatch move collide old' );
		$new = $this->getNonexistingTestPage( 'CategoryWatch move collide new' );
		$this->editPage( $old, 'old' );
		$this->editPage( $new, 'new' );
		$cat = Category::newFromTitle( $category->getTitle() );
		$this->addedToCategory( $cat, $old );
		$this->addedToCategory( $cat, $new );
		$this->runCategoryWatchJobs();

		$this->memberWatch()->queueTitleMoved( $old->getTitle(), $new->getTitle() );
		$this->runCategoryWatchJobs();

		$this->assertSame(
			1,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $user->getId(),
					'cmw_namespace' => $old->getTitle()->getNamespace(),
					'cmw_title' => $old->getTitle()->getDBkey(),
					'cmw_category' => $category->getTitle()->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
		$this->assertSame(
			1,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $user->getId(),
					'cmw_namespace' => $new->getTitle()->getNamespace(),
					'cmw_title' => $new->getTitle()->getDBkey(),
					'cmw_category' => $category->getTitle()->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
	}

	public function testMovingOntoExistingTitleKeepsOtherUsersReasons() {
		$mover = $this->getMutableTestUser()->getUser();
		$other = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $mover );
		$this->enableCategoryPageWatch( $other );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch move keep other' );
		$otherCat = $this->getExistingTestPage( 'Category:CategoryWatch move keep other cat' );
		$this->watchTitle( $mover, $category->getTitle() );
		$this->watchTitle( $other, $otherCat->getTitle() );
		$this->runCategoryWatchJobs();
		$old = $this->getNonexistingTestPage( 'CategoryWatch move keep other old' );
		$new = $this->getNonexistingTestPage( 'CategoryWatch move keep other new' );
		$this->editPage( $old, 'old' );
		$this->editPage( $new, 'new' );
		$this->addedToCategory( $category, $old );
		$this->addedToCategory( $otherCat, $new );
		$this->runCategoryWatchJobs();

		$this->memberWatch()->queueTitleMoved( $old->getTitle(), $new->getTitle() );
		$this->runCategoryWatchJobs();

		$this->assertSame(
			1,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $other->getId(),
					'cmw_namespace' => $new->getTitle()->getNamespace(),
					'cmw_title' => $new->getTitle()->getDBkey(),
					'cmw_category' => $otherCat->getTitle()->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
		$this->assertSame(
			1,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $mover->getId(),
					'cmw_namespace' => $old->getTitle()->getNamespace(),
					'cmw_title' => $old->getTitle()->getDBkey(),
					'cmw_category' => $category->getTitle()->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
		$this->assertSame(
			0,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $mover->getId(),
					'cmw_namespace' => $new->getTitle()->getNamespace(),
					'cmw_title' => $new->getTitle()->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
	}

	public function testDefaultOnPreferenceWatchesWithoutUserPropertiesRow() {
		$defaults = $this->getServiceContainer()->getMainConfig()->get( MainConfigNames::DefaultUserOptions );
		$defaults['categorywatch-page-watch'] = 1;
		$this->overrideConfigValue( MainConfigNames::DefaultUserOptions, $defaults );
		$user = $this->getMutableTestUser()->getUser();
		$this->getServiceContainer()->getUserGroupManager()->addUserToGroup( $user, 'sysop' );
		$this->assertFalse(
			(bool)$this->getDb()->newSelectQueryBuilder()
				->select( 'up_user' )
				->from( 'user_properties' )
				->where( [
					'up_user' => $user->getId(),
					'up_property' => 'categorywatch-page-watch',
				] )
				->caller( __METHOD__ )
				->fetchField()
		);
		$category = $this->getExistingTestPage( 'Category:CategoryWatch default on' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch default on member' );
		$this->editPage( $page, 'member' );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	public function testMovingAPageKeepsTheDerivedWatchOnTheNewTitle() {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch move member' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch move before' );
		$prefixed = $category->getTitle()->getPrefixedText();
		$this->editPage( $page, "member\n[[$prefixed]]" );
		$this->runCategoryWatchJobs();

		$newTitle = Title::newFromText( 'CategoryWatch move after' );
		$move = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( $page->getTitle(), $newTitle );
		$status = $move->move( $this->getTestSysop()->getUser(), 'test move', false );
		$this->assertStatusOK( $status );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $user, $newTitle ) );
		$this->assertSame( 0, $this->reasonCount( $user, $page->getTitle(), $category->getTitle() ) );
		$this->assertSame( 1, $this->reasonCount( $user, $newTitle, $category->getTitle() ) );
	}

	public function testMovingOnlyTheTalkPageFollowsTheNewSubject(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch move talk' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$subject = $this->getNonexistingTestPage( 'CategoryWatch move talk subject' );
		$this->editPage( $subject, 'subject' );
		$talk = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle(
			$subject->getTitle()->getTalkPage()
		);
		$prefixed = $category->getTitle()->getPrefixedText();
		$this->editPage( $talk, "talk\n[[$prefixed]]" );
		$this->runCategoryWatchJobs();

		$newTalk = Title::newFromText( 'Talk:CategoryWatch move talk after' );
		$move = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( $talk->getTitle(), $newTalk );
		$status = $move->move( $this->getTestSysop()->getUser(), 'move talk', false );
		$this->assertStatusOK( $status );
		$this->runCategoryWatchJobs();

		$newSubject = $newTalk->getSubjectPage();
		$this->assertFalse( $this->isWatchedBy( $user, $subject->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $user, $talk->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $user, $newSubject ) );
		$this->assertTrue( $this->isWatchedBy( $user, $newTalk ) );
		$this->assertSame( 0, $this->reasonCount( $user, $subject->getTitle(), $category->getTitle() ) );
		$this->assertSame( 1, $this->reasonCount( $user, $newSubject, $category->getTitle() ) );
	}

	public function testMovingTalkWhenBothPagesAreMembersKeepsBothReasons(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch move both' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$subject = $this->getNonexistingTestPage( 'CategoryWatch move both subject' );
		$prefixed = $category->getTitle()->getPrefixedText();
		$this->editPage( $subject, "subject\n[[$prefixed]]" );
		$talk = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle(
			$subject->getTitle()->getTalkPage()
		);
		$this->editPage( $talk, "talk\n[[$prefixed]]" );
		$this->runCategoryWatchJobs();

		$newTalk = Title::newFromText( 'Talk:CategoryWatch move both after' );
		$move = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( $talk->getTitle(), $newTalk );
		$status = $move->move( $this->getTestSysop()->getUser(), 'move talk', false );
		$this->assertStatusOK( $status );
		$this->runCategoryWatchJobs();

		$newSubject = $newTalk->getSubjectPage();
		$this->assertTrue( $this->isWatchedBy( $user, $subject->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $user, $newSubject ) );
		$this->assertTrue( $this->isWatchedBy( $user, $newTalk ) );
		$this->assertSame( 1, $this->reasonCount( $user, $subject->getTitle(), $category->getTitle() ) );
		$this->assertSame( 1, $this->reasonCount( $user, $newSubject, $category->getTitle() ) );
		$owned = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'cmw_owned', 'cmw_assoc_owned' ] )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_user' => $user->getId(),
				'cmw_namespace' => $newSubject->getNamespace(),
				'cmw_title' => $newSubject->getDBkey(),
				'cmw_category' => $category->getTitle()->getDBkey(),
			] )
			->caller( __METHOD__ )
			->fetchRow();
		$this->assertSame( '1', (string)$owned->cmw_owned );
		$this->assertSame( '1', (string)$owned->cmw_assoc_owned );

		$movedTalk = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $newTalk );
		$this->removedFromCategory( $category, $movedTalk );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $subject->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $user, $newSubject ) );
		$this->assertFalse( $this->isWatchedBy( $user, $newTalk ) );
	}

	public function testMovingSubjectWithoutTalkKeepsTheReasonOnTheTalk(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch move subject keep talk' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$subject = $this->getNonexistingTestPage( 'CategoryWatch move subject keep' );
		$this->editPage( $subject, 'subject' );
		$talk = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle(
			$subject->getTitle()->getTalkPage()
		);
		$this->editPage( $talk, 'talk' );
		$this->addedToCategory( $category, $talk );
		$this->runCategoryWatchJobs();

		$newSubject = Title::newFromText( 'CategoryWatch move subject after' );
		$move = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( $subject->getTitle(), $newSubject );
		$status = $move->move( $this->getTestSysop()->getUser(), 'move subject', false );
		$this->assertStatusOK( $status );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $subject->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $user, $talk->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $user, $newSubject ) );
		$this->assertFalse( $this->isWatchedBy( $user, $newSubject->getTalkPage() ) );
		$this->assertSame( 1, $this->reasonCount( $user, $subject->getTitle(), $category->getTitle() ) );
		$this->assertSame( 0, $this->reasonCount( $user, $newSubject, $category->getTitle() ) );
	}

	public function testCategoryWatcherWithoutThePreferenceDoesNotWriteMemberSync(): void {
		$watcher = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch echo only' );
		$this->watchTitle( $watcher, $category->getTitle() );
		$page = $this->getNonexistingTestPage( 'CategoryWatch echo only member' );
		$this->editPage( $page, 'member' );

		$this->addedToCategory( $category, $page );

		$this->assertSame(
			0,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cms_namespace' )
				->from( 'categorywatch_member_sync' )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
		$this->runCategoryWatchJobs();
		$this->assertFalse( $this->isWatchedBy( $watcher, $page->getTitle() ) );
	}

	public function testExpiredCategoryWatchDoesNotWatchAddedPages() {
		$this->overrideConfigValue( \MediaWiki\MainConfigNames::WatchlistExpiry, true );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expired' );
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$store->addWatch( $user, $category->getTitle(), '20000101000000' );
		$page = $this->getNonexistingTestPage( 'CategoryWatch expired member' );
		$this->editPage( $page, 'member' );

		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	public function testExpiredCategoryWatchDropsPagesOnTheNextChange(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$this->overrideConfigValue( MainConfigNames::WatchlistPurgeRate, 1 );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expiry cleanup' );
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$store->addWatch( $user, $category->getTitle(), 'infinity' );
		$kept = $this->getNonexistingTestPage( 'CategoryWatch expiry cleanup kept' );
		$this->editPage( $kept, 'kept' );
		$this->addedToCategory( $category, $kept );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $kept->getTitle() ) );

		$this->recordFutureCategoryExpiry( $user, $category->getTitle() );
		$this->backdateStoredExpiry( $user, $category->getTitle(), false );
		$other = $this->getNonexistingTestPage( 'CategoryWatch expiry cleanup other' );
		$this->editPage( $other, 'other' );
		$this->clearWatchedItemCache();
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $kept->getTitle() ) );
		$this->assertSame( 0, $this->reasonCount( $user, $kept->getTitle(), $category->getTitle() ) );

		$later = $this->getNonexistingTestPage( 'CategoryWatch expiry cleanup later' );
		$this->editPage( $later, 'later' );
		$this->addedToCategory( $category, $later );
		$this->runCategoryWatchJobs();
		$this->assertFalse( $this->isWatchedBy( $user, $later->getTitle() ) );
	}

	public function testPurgedCategoryWatchDropsPagesOnTheNextChange(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$this->overrideConfigValue( MainConfigNames::WatchlistPurgeRate, 1 );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expiry purged' );
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$store->addWatch( $user, $category->getTitle(), 'infinity' );
		$kept = $this->getNonexistingTestPage( 'CategoryWatch expiry purged kept' );
		$this->editPage( $kept, 'kept' );
		$this->addedToCategory( $category, $kept );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $kept->getTitle() ) );

		$this->recordFutureCategoryExpiry( $user, $category->getTitle() );
		$this->backdateStoredExpiry( $user, $category->getTitle(), true );
		$this->assertFalse( $this->isWatchedBy( $user, $category->getTitle() ) );
		$other = $this->getNonexistingTestPage( 'CategoryWatch expiry purged other' );
		$this->editPage( $other, 'other' );
		$this->clearWatchedItemCache();
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $kept->getTitle() ) );
		$this->assertSame( 0, $this->reasonCount( $user, $kept->getTitle(), $category->getTitle() ) );

		$later = $this->getNonexistingTestPage( 'CategoryWatch expiry purged later' );
		$this->editPage( $later, 'later' );
		$this->addedToCategory( $category, $later );
		$this->runCategoryWatchJobs();
		$this->assertFalse( $this->isWatchedBy( $user, $later->getTitle() ) );
	}

	public function testCategoryExpiryDropsPagesWithoutAnotherEdit(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expiry timer' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch expiry timer member' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );

		$status = $this->getServiceContainer()->getWatchlistManager()->addWatch(
			$user,
			$category->getTitle(),
			'20000101000000'
		);
		$this->assertStatusOK( $status );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( 0, $this->reasonCount( $user, $page->getTitle(), $category->getTitle() ) );
	}

	public function testRelativeCategoryExpiryDropsPagesWithoutAnotherEdit(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expiry relative' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch expiry relative member' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );

		$status = $this->getServiceContainer()->getWatchlistManager()->addWatch(
			$user,
			$category->getTitle(),
			'1 week ago'
		);
		$this->assertStatusOK( $status );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( 0, $this->reasonCount( $user, $page->getTitle(), $category->getTitle() ) );
	}

	public function testSavingAnotherPageDropsAnAlreadyExpiredCategoryWatch(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$this->overrideConfigValue( MainConfigNames::WatchlistPurgeRate, 1 );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expiry on save' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch expiry on save member' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );

		$this->recordFutureCategoryExpiry( $user, $category->getTitle() );
		$this->backdateStoredExpiry( $user, $category->getTitle(), true );

		$other = $this->getNonexistingTestPage( 'CategoryWatch expiry on save other' );
		$this->editPage( $other, 'other page' );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( 0, $this->reasonCount( $user, $page->getTitle(), $category->getTitle() ) );
	}

	public function testSavingAnotherPageDropsExpiredCategoriesCoreAlreadyPurged(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$this->overrideConfigValue( MainConfigNames::WatchlistPurgeRate, 1 );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$batch = ( new \ReflectionClass( MemberWatch::class ) )->getConstant( 'BATCH_SIZE' );
		// One batch of due expiry rows is not the whole set. A category with
		// no stored expiry is not part of that read.
		$expired = [];
		for ( $i = 0; $i < $batch + 2; $i++ ) {
			$n = sprintf( '%03d', $i );
			$category = $this->getExistingTestPage( "Category:CategoryWatch sweep $n" );
			$page = $this->getNonexistingTestPage( "CategoryWatch sweep member $n" );
			$this->editPage( $page, 'member' );
			$this->setCategoryMembership( $page, $category->getTitle(), true );
			$expired[] = [ $category, $page ];
		}
		$keptCategory = $this->getExistingTestPage( 'Category:CategoryWatch sweep kept' );
		$keptPage = $this->getNonexistingTestPage( 'CategoryWatch sweep kept member' );
		$this->editPage( $keptPage, 'kept' );
		$this->setCategoryMembership( $keptPage, $keptCategory->getTitle(), true );

		foreach ( $expired as [ $category ] ) {
			$this->watchTitle( $user, $category->getTitle() );
		}
		$this->watchTitle( $user, $keptCategory->getTitle() );
		$this->runCategoryWatchJobs();
		foreach ( $expired as [ $category, $page ] ) {
			$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		}
		$this->assertTrue( $this->isWatchedBy( $user, $keptPage->getTitle() ) );

		foreach ( $expired as [ $category ] ) {
			$this->recordFutureCategoryExpiry( $user, $category->getTitle() );
			$this->backdateStoredExpiry( $user, $category->getTitle(), false );
		}
		$store = $this->getServiceContainer()->getWatchedItemStore();
		do {
			$store->removeExpired( 100 );
		} while ( $store->countExpired() > 0 );
		$this->clearWatchedItemCache();

		$other = $this->getNonexistingTestPage( 'CategoryWatch sweep other' );
		$this->editPage( $other, 'other page' );
		$this->runCategoryWatchJobs();

		foreach ( $expired as [ $category, $page ] ) {
			$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
			$this->assertSame( 0, $this->reasonCount( $user, $page->getTitle(), $category->getTitle() ) );
		}
		$this->assertTrue( $this->isWatchedBy( $user, $keptPage->getTitle() ) );
		$this->assertSame( 1, $this->reasonCount( $user, $keptPage->getTitle(), $keptCategory->getTitle() ) );
	}

	public function testAbortedInfinityWatchKeepsTheStoredExpiry(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$user = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expiry aborted' );
		$manager = $this->getServiceContainer()->getWatchlistManager();
		$status = $manager->addWatch( $user, $category->getTitle(), '20300101000000' );
		$this->assertStatusOK( $status );
		$this->assertNotFalse( $this->storedCategoryExpiry( $user, $category->getTitle() ) );

		$this->setTemporaryHook( 'WatchArticle', static function () {
			return false;
		}, false );
		$status = $manager->addWatch( $user, $category->getTitle(), 'infinity' );

		$this->assertStatusNotOK( $status );
		$this->assertNotFalse( $this->storedCategoryExpiry( $user, $category->getTitle() ) );
		$item = $this->getServiceContainer()->getWatchedItemStore()
			->getWatchedItem( $user, $category->getTitle() );
		$this->assertNotNull( $item );
		$this->assertNotNull( $item->getExpiry() );
	}

	public function testInfinityWatchClearsTheStoredExpiry(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$user = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expiry cleared' );
		$manager = $this->getServiceContainer()->getWatchlistManager();
		$status = $manager->addWatch( $user, $category->getTitle(), '20300101000000' );
		$this->assertStatusOK( $status );
		$this->assertNotFalse( $this->storedCategoryExpiry( $user, $category->getTitle() ) );

		$status = $manager->addWatch( $user, $category->getTitle(), 'infinity' );
		$this->assertStatusOK( $status );
		$this->assertFalse( $this->storedCategoryExpiry( $user, $category->getTitle() ) );
	}

	public function testFutureCategoryExpiryKeepsPages(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expiry later' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch expiry later member' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$status = $this->getServiceContainer()->getWatchlistManager()->addWatch(
			$user,
			$category->getTitle(),
			'20300101000000'
		);
		$this->assertStatusOK( $status );
		$this->memberWatch()->dropExpiredCategoryIfDue(
			$category->getTitle()->getDBkey(),
			$user->getId(),
			0
		);
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertSame( 1, $this->reasonCount( $user, $page->getTitle(), $category->getTitle() ) );
	}

	public function testExpiredUserIsClearedWhileSomeoneElseStillWatches(): void {
		$this->overrideConfigValue( MainConfigNames::WatchlistExpiry, true );
		$expired = $this->getMutableTestUser()->getUser();
		$other = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $expired );
		$this->enableCategoryPageWatch( $other );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch expiry other watcher' );
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$store->addWatch( $expired, $category->getTitle(), 'infinity' );
		$store->addWatch( $other, $category->getTitle(), 'infinity' );
		$page = $this->getNonexistingTestPage( 'CategoryWatch expiry other page' );
		$this->editPage( $page, 'member' );
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$this->assertTrue( $this->isWatchedBy( $expired, $page->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $other, $page->getTitle() ) );

		$status = $this->getServiceContainer()->getWatchlistManager()->addWatch(
			$expired,
			$category->getTitle(),
			'20000101000000'
		);
		$this->assertStatusOK( $status );
		$later = $this->getNonexistingTestPage( 'CategoryWatch expiry other later' );
		$this->editPage( $later, 'later' );
		$this->addedToCategory( $category, $later );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $expired, $page->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $expired, $later->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $other, $page->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $other, $later->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $other, $category->getTitle() ) );
	}

	public static function provideMembershipChangeType(): array {
		return [
			'page added' => [ 'categorywatch-add' ],
			'page removed' => [ 'categorywatch-remove' ],
		];
	}

	private function newEvent( string $type, ?Title $title, int $agentId = 0 ): Event {
		$event = Event::newFromRow( (object)[
			'event_id' => 1,
			'event_type' => $type,
			'event_variant' => '',
			'event_agent_id' => $agentId,
			'event_agent_ip' => '',
			'event_page_id' => $title ? $title->getArticleID() : 0,
			'event_deleted' => 0,
			'event_extra' => $title ? serialize( [
				'page_namespace' => $title->getNamespace(),
				'page_title' => $title->getDBkey(),
			] ) : '',
		] );
		$this->assertInstanceOf( Event::class, $event );
		return $event;
	}

	private function pageWithAuthorHiddenFromPublic( string $title ): WikiPage {
		$author = $this->getMutableTestUser()->getUser();
		$page = $this->getNonexistingTestPage( $title );
		$this->editPage( $page, 'member', '', NS_MAIN, $author );

		$context = RequestContext::getMain();
		$context->setUser( $this->getTestSysop()->getUser() );
		$status = RevisionDeleter::createList(
			'revision',
			$context,
			$page->getTitle(),
			[ $page->getLatest() ]
		)->setVisibility( [
			'value' => [ RevisionRecord::DELETED_USER => 1 ],
			'comment' => 'hide author',
		] );
		$this->assertStatusOK( $status );
		$this->runDeferredUpdates();

		$fresh = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $page->getTitle() );
		$this->assertSame( 0, $fresh->getUser() );
		return $fresh;
	}

	public function testSameSortkeyDoesNotSkipMembers(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch same sortkey' );
		$members = [];
		for ( $i = 0; $i < 101; $i++ ) {
			$page = $this->getNonexistingTestPage( "CategoryWatch same sortkey $i" );
			$this->editPage(
				$page,
				'[[Category:CategoryWatch same sortkey]]'
			);
			$members[] = $page->getTitle();
		}
		$this->runDeferredUpdates();
		$dbw = $this->getDb();
		$targetId = $dbw->newSelectQueryBuilder()
			->select( 'lt_id' )
			->from( 'linktarget' )
			->where( [
				'lt_namespace' => NS_CATEGORY,
				'lt_title' => $category->getTitle()->getDBkey(),
			] )
			->caller( __METHOD__ )
			->fetchField();
		$this->assertNotFalse( $targetId );
		$dbw->newUpdateQueryBuilder()
			->update( 'categorylinks' )
			->set( [ 'cl_sortkey' => 'same-key' ] )
			->where( [ 'cl_target_id' => $targetId ] )
			->caller( __METHOD__ )
			->execute();
		$this->assertSame( 101, $dbw->affectedRows() );

		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();

		foreach ( $members as $title ) {
			$this->assertTrue(
				$this->isWatchedBy( $user, $title ),
				$title->getPrefixedText() . ' was skipped'
			);
		}
	}

	public function testDerivedWatchIncludesTalkAndDropsItWithTheReason(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch talk pair' );
		$member = $this->getNonexistingTestPage( 'CategoryWatch talk pair member' );
		$this->editPage( $member, '[[Category:CategoryWatch talk pair]]' );
		$this->runDeferredUpdates();

		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $member->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $user, $member->getTitle()->getTalkPage() ) );

		$this->disableCategoryPageWatch( $user );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $member->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $user, $member->getTitle()->getTalkPage() ) );
	}

	public function testPreexistingTalkSurvivesDroppingTheDerivedWatch(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch keep talk' );
		$page = $this->getExistingTestPage( 'CategoryWatch keep talk member' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$user,
			$page->getTitle()->getTalkPage()
		);
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();

		$this->disableCategoryPageWatch( $user );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $user, $page->getTitle()->getTalkPage() ) );
	}

	public function testRestoredTalkIsRemovedWithTheReason(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch restore talk' );
		$page = $this->getExistingTestPage( 'CategoryWatch restore talk member' );
		$this->watchTitle( $user, $page->getTitle() );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$this->addedToCategory( $category, $page );
		$this->runCategoryWatchJobs();
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$store->removeWatch( $user, $page->getTitle() );
		$store->removeWatch( $user, $page->getTitle()->getTalkPage() );

		$this->hooks()->onUnwatchArticleComplete( $user, $page );
		$this->disableCategoryPageWatch( $user );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle()->getTalkPage() ) );
	}

	public function testRemovalBeforeTheJobFollowsCategoryLinks(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch order' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$page = $this->getNonexistingTestPage( 'CategoryWatch order member' );
		$prefixed = $category->getTitle()->getPrefixedText();
		$this->editPage( $page, "[[$prefixed]]" );
		$this->editPage( $page, 'left the category' );
		$this->runCategoryWatchJobs();

		$this->assertFalse( $this->isWatchedBy( $user, $page->getTitle() ) );
	}

	public function testNotificationKeepsTheAuthorFromTheHook(): void {
		$watcher = $this->getMutableTestUser()->getUser();
		$author = $this->getTestSysop()->getUser();
		$later = $this->getMutableTestUser()->getUser();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch author snapshot' );
		$this->getServiceContainer()->getWatchedItemStore()->addWatch(
			$watcher,
			$category->getTitle()
		);
		$page = $this->getNonexistingTestPage( 'CategoryWatch author snapshot member' );
		$prefixed = $category->getTitle()->getPrefixedText();
		$this->editPage( $page, "[[$prefixed]]", '', NS_MAIN, $author );
		$this->editPage( $page, "[[$prefixed]] later", '', NS_MAIN, $later );
		$this->runCategoryWatchJobs();

		$this->assertSame( $author->getId(), $this->latestAgentId( 'categorywatch-add' ) );
	}

	public function testTalkPageInCategoryUsesOneSubjectRow(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->enableCategoryPageWatch( $user );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch talk in category' );
		$this->watchTitle( $user, $category->getTitle() );
		$this->runCategoryWatchJobs();
		$subject = $this->getNonexistingTestPage( 'CategoryWatch talk subject' );
		$this->editPage( $subject, 'subject' );
		$talk = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle(
			$subject->getTitle()->getTalkPage()
		);
		$this->editPage( $talk, 'talk' );
		$this->addedToCategory( $category, $talk );
		$this->runCategoryWatchJobs();

		$this->assertTrue( $this->isWatchedBy( $user, $subject->getTitle() ) );
		$this->assertTrue( $this->isWatchedBy( $user, $talk->getTitle() ) );
		$this->assertSame(
			1,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'cmw_user' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $user->getId(),
					'cmw_namespace' => NS_MAIN,
					'cmw_title' => $subject->getTitle()->getDBkey(),
					'cmw_category' => $category->getTitle()->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchRowCount()
		);
		$status = $this->getServiceContainer()->getWatchlistManager()->removeWatch(
			$user,
			$talk->getTitle()
		);
		$this->assertStatusError( 'categorywatch-unwatch-kept', $status );

		$this->removedFromCategory( $category, $talk );
		$this->runCategoryWatchJobs();
		$this->assertFalse( $this->isWatchedBy( $user, $subject->getTitle() ) );
		$this->assertFalse( $this->isWatchedBy( $user, $talk->getTitle() ) );
	}

	private function hooks(): Hook {
		return new Hook(
			$this->getServiceContainer()->getUserOptionsLookup(),
			$this->memberWatch()
		);
	}

	private function confirmedMailUser( string $email ): User {
		$user = $this->getMutableTestUser()->getUser();
		$user->setEmail( $email );
		$user->setEmailAuthenticationTimestamp( '20200101000000' );
		$user->saveSettings();
		$options = $this->getServiceContainer()->getUserOptionsManager();
		$options->setOption( $user, 'enotifwatchlistpages', '1' );
		$options->saveOptions( $user );
		return $user;
	}

	private function recordingEmailer(): IEmailer {
		return new class implements IEmailer {
			/** @var list<array{to:string}> */
			public array $sent = [];

			/** @inheritDoc */
			public function send(
				$to,
				MailAddress $from,
				string $subject,
				string $bodyText,
				?string $bodyHtml = null,
				array $options = []
			): StatusValue {
				$address = $to instanceof MailAddress ? $to->address : $to[0]->address;
				$this->sent[] = [ 'to' => $address ];
				return StatusValue::newGood();
			}
		};
	}

	private function memberWatch(): MemberWatch {
		return $this->getServiceContainer()->get( 'CategoryWatchMemberWatch' );
	}

	/**
	 * @param WikiPage|Title|Category $category
	 * @param WikiPage $page
	 */
	private function addedToCategory( $category, WikiPage $page ): void {
		$title = $this->categoryTitle( $category );
		$this->setCategoryMembership( $page, $title, true );
		$this->hooks()->onCategoryAfterPageAdded( Category::newFromTitle( $title ), $page );
	}

	/**
	 * @param WikiPage|Title|Category $category
	 * @param WikiPage $page
	 */
	private function removedFromCategory( $category, WikiPage $page ): void {
		$title = $this->categoryTitle( $category );
		$this->setCategoryMembership( $page, $title, false );
		$this->hooks()->onCategoryAfterPageRemoved(
			Category::newFromTitle( $title ),
			$page,
			$page->getId()
		);
	}

	/**
	 * @param WikiPage|Title|Category $category
	 */
	private function categoryTitle( $category ): Title {
		if ( $category instanceof Title ) {
			return $category;
		}
		return $category->getTitle();
	}

	private function setCategoryMembership( WikiPage $page, Title $category, bool $linked ): void {
		if ( !$page->getId() ) {
			return;
		}
		$db = $this->getDb();
		$targetId = $this->getServiceContainer()->getLinkTargetLookup()
			->acquireLinkTargetId( $category, $db );
		if ( !$linked ) {
			$db->newDeleteQueryBuilder()
				->deleteFrom( 'categorylinks' )
				->where( [
					'cl_from' => $page->getId(),
					'cl_target_id' => $targetId,
				] )
				->caller( __METHOD__ )
				->execute();
			return;
		}
		$namespace = $page->getTitle()->getNamespace();
		if ( $namespace === NS_CATEGORY ) {
			$type = 'subcat';
		} elseif ( $namespace === NS_FILE ) {
			$type = 'file';
		} else {
			$type = 'page';
		}
		$db->newInsertQueryBuilder()
			->insertInto( 'categorylinks' )
			->ignore()
			->row( [
				'cl_from' => $page->getId(),
				'cl_target_id' => $targetId,
				'cl_sortkey' => substr( $page->getTitle()->getDBkey(), 0, 230 ),
				'cl_sortkey_prefix' => '',
				'cl_timestamp' => $db->timestamp(),
				'cl_type' => $type,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	private function enableCategoryPageWatch( User $user ): void {
		$this->getServiceContainer()->getUserGroupManager()->addUserToGroup( $user, 'sysop' );
		$options = $this->getServiceContainer()->getUserOptionsManager();
		$options->setOption( $user, 'categorywatch-page-watch', 1 );
		$options->saveOptions( $user );
	}

	private function disableCategoryPageWatch( User $user ): void {
		$options = $this->getServiceContainer()->getUserOptionsManager();
		$options->setOption( $user, 'categorywatch-page-watch', 0 );
		$options->saveOptions( $user );
	}

	/**
	 * @return string|false
	 */
	private function storedCategoryExpiry( User $user, Title $category ) {
		return $this->getDb()->newSelectQueryBuilder()
			->select( 'cwe_expiry' )
			->from( 'categorywatch_expiry' )
			->where( [
				'cwe_user' => $user->getId(),
				'cwe_category' => $category->getDBkey(),
			] )
			->caller( __METHOD__ )
			->fetchField();
	}

	private function recordFutureCategoryExpiry( User $user, Title $category ): void {
		$status = $this->getServiceContainer()->getWatchlistManager()->addWatch(
			$user,
			$category,
			'20300101000000'
		);
		$this->assertStatusOK( $status );
	}

	/**
	 * Move a stored future expiry into the past. $purge lets core delete the
	 * watchlist row the way WatchlistExpiryJob does, without the unwatch hooks.
	 */
	private function backdateStoredExpiry( User $user, Title $category, bool $purge ): void {
		$dbw = $this->getDb();
		$dbw->newUpdateQueryBuilder()
			->update( 'categorywatch_expiry' )
			->set( [ 'cwe_expiry' => $dbw->timestamp( '20000101000000' ) ] )
			->where( [
				'cwe_user' => $user->getId(),
				'cwe_category' => $category->getDBkey(),
			] )
			->caller( __METHOD__ )
			->execute();
		$wlId = $dbw->newSelectQueryBuilder()
			->select( 'wl_id' )
			->from( 'watchlist' )
			->where( [
				'wl_user' => $user->getId(),
				'wl_namespace' => NS_CATEGORY,
				'wl_title' => $category->getDBkey(),
			] )
			->caller( __METHOD__ )
			->fetchField();
		$dbw->newUpdateQueryBuilder()
			->update( 'watchlist_expiry' )
			->set( [ 'we_expiry' => $dbw->timestamp( '20000101000000' ) ] )
			->where( [ 'we_item' => $wlId ] )
			->caller( __METHOD__ )
			->execute();
		$this->clearWatchedItemCache();
		if ( !$purge ) {
			return;
		}
		$store = $this->getServiceContainer()->getWatchedItemStore();
		do {
			$store->removeExpired( 100 );
		} while ( $store->countExpired() > 0 );
		$this->clearWatchedItemCache();
	}

	private function denyRead( User $user, Title $title ): void {
		$this->setTemporaryHook(
			'getUserPermissionsErrors',
			static function ( $page, $viewer, $action, &$result ) use ( $user, $title ) {
				if (
					$action === 'read'
					&& $viewer->getId() === $user->getId()
					&& $page->equals( $title )
				) {
					$result = [ 'badaccess-group0' ];
					return false;
				}
				return true;
			}
		);
	}

	private function watchTitle( User $user, Title $title ): void {
		$status = $this->getServiceContainer()->getWatchlistManager()->addWatch( $user, $title );
		$this->assertStatusOK( $status );
	}

	private function unwatchTitle( User $user, Title $title ): void {
		$status = $this->getServiceContainer()->getWatchlistManager()->removeWatch( $user, $title );
		$this->assertStatusOK( $status );
	}

	private function ownedReasonCount( User $user, Title $page, Title $category ): int {
		$subject = $page->getSubjectPage();
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'cmw_user' )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_user' => $user->getId(),
				'cmw_namespace' => $subject->getNamespace(),
				'cmw_title' => $subject->getDBkey(),
				'cmw_category' => $category->getDBkey(),
				'cmw_owned' => 1,
			] )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	private function reasonCount( User $user, Title $page, Title $category ): int {
		$subject = $page->getSubjectPage();
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'cmw_user' )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_user' => $user->getId(),
				'cmw_namespace' => $subject->getNamespace(),
				'cmw_title' => $subject->getDBkey(),
				'cmw_category' => $category->getDBkey(),
			] )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	private function isWatchedBy( User $user, Title $title ): bool {
		return $this->getServiceContainer()->getWatchedItemStore()->isWatched( $user, $title );
	}

	private function clearWatchedItemCache(): void {
		$store = $this->getServiceContainer()->getWatchedItemStore();
		$cache = ( new \ReflectionProperty( $store, 'cache' ) )->getValue( $store );
		$cache->clear();
	}

	private function runCategoryWatchJobs(): void {
		$this->runJobs( [ 'minJobs' => 0 ] );
	}

	private function countEvents( string $type ): int {
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'event_id' )
			->from( 'echo_event' )
			->where( [ 'event_type' => $type ] )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	private function notificationHeader( string $type ): string {
		$row = $this->getDb()->newSelectQueryBuilder()
			->select( [
				'event_id',
				'event_type',
				'event_extra',
				'event_page_id',
				'event_deleted',
				'event_agent_id',
				'event_agent_ip',
			] )
			->from( 'echo_event' )
			->where( [ 'event_type' => $type ] )
			->orderBy( 'event_id', 'DESC' )
			->caller( __METHOD__ )
			->fetchRow();
		$this->assertNotFalse( $row );
		$event = Event::newFromRow( $row );
		$this->assertInstanceOf( Event::class, $event );
		$model = EchoEventPresentationModel::factory(
			$event,
			$this->getServiceContainer()->getLanguageFactory()->getLanguage( 'en' ),
			$this->getTestUser()->getUser(),
			'web'
		);
		return $model->getHeaderMessage()->parse();
	}

	private function latestExtra( string $type ): array {
		$extra = $this->getDb()->newSelectQueryBuilder()
			->select( 'event_extra' )
			->from( 'echo_event' )
			->where( [ 'event_type' => $type ] )
			->orderBy( 'event_id', 'DESC' )
			->caller( __METHOD__ )
			->fetchField();
		if ( !is_string( $extra ) || $extra === '' ) {
			return [];
		}
		// Echo stores event_extra as JSON since 1.45. Older rows are PHP-serialized.
		if ( str_starts_with( $extra, '{' ) || str_starts_with( $extra, '[' ) ) {
			return $this->getServiceContainer()->getJsonCodec()->deserialize( $extra );
		}
		return unserialize( $extra );
	}

	private function latestEvent( string $type ): \stdClass {
		$row = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'event_agent_id', 'event_agent_ip' ] )
			->from( 'echo_event' )
			->where( [ 'event_type' => $type ] )
			->orderBy( 'event_id', 'DESC' )
			->caller( __METHOD__ )
			->fetchRow();
		$this->assertNotFalse( $row, "No $type event was stored" );
		return $row;
	}

	private function latestAgentId( string $type ): ?int {
		$agentId = $this->getDb()->newSelectQueryBuilder()
			->select( 'event_agent_id' )
			->from( 'echo_event' )
			->where( [ 'event_type' => $type ] )
			->orderBy( 'event_id', 'DESC' )
			->caller( __METHOD__ )
			->fetchField();
		if ( $agentId === false ) {
			$this->fail( "No $type event was stored" );
		}
		return $agentId === null ? null : (int)$agentId;
	}

}
