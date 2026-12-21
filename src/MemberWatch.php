<?php

namespace CategoryWatch;

use InvalidArgumentException;
use Iterator;
use MediaWiki\Category\Category;
use MediaWiki\Config\Config;
use MediaWiki\Deferred\LinksUpdate\CategoryLinksTable;
use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\PageReference;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\Title;
use MediaWiki\User\Options\UserOptionsLookup;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;
use MediaWiki\Utils\BatchRowIterator;
use MediaWiki\Watchlist\WatchedItemStoreInterface;
use RecursiveIteratorIterator;
use Wikimedia\IPUtils;
use Wikimedia\ParamValidator\TypeDef\ExpiryDef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILBFactory;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\RawSQLValue;
use Wikimedia\Rdbms\ReadOnlyMode;
use Wikimedia\Rdbms\SelectQueryBuilder;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat as TS;
use WikiPage;

/**
 * Keeps a page and its subject/talk pair on a watchlist while the page belongs
 * to a category that the user watches with categorywatch-page-watch on.
 *
 * A row in categorywatch_member is one reason, stored on the subject page.
 * A talk page in the category uses that same row. cmw_owned is 1 when this
 * class created the subject's watchlist row, or when the user unwatched that
 * page and the category still requires it. cmw_assoc_owned is 1 in the same
 * cases for the other page of the pair. A watch the user already had, and has
 * not unwatched, is left in place when the reason goes away.
 *
 * Heavy work is queued. CategoryAfterPageAdded runs under LinksUpdate, and
 * starring a category must return before every member is written.
 */
class MemberWatch {

	private const BATCH_SIZE = 100;

	/** Seconds one job run spends on further batches before queueing again. */
	private const BATCH_SECONDS = 3.0;

	/** categorylinks.cl_type, in index order. */
	private const CL_TYPES = [ 'page', 'subcat', 'file' ];

	private ILBFactory $dbProvider;
	private WatchedItemStoreInterface $store;
	private UserOptionsLookup $userOptionsLookup;
	private PermissionManager $permissionManager;
	private UserFactory $userFactory;
	private JobQueueGroup $jobQueueGroup;
	private NamespaceInfo $namespaceInfo;
	private ReadOnlyMode $readOnlyMode;
	private ExtensionRegistry $extensionRegistry;
	private MembershipMailer $membershipMailer;
	private Config $mainConfig;
	private bool $watchlistExpiry;

	private ?string $watchlistExpiryMaxDuration;

	public function __construct(
		ILBFactory $dbProvider,
		WatchedItemStoreInterface $store,
		UserOptionsLookup $userOptionsLookup,
		PermissionManager $permissionManager,
		UserFactory $userFactory,
		JobQueueGroup $jobQueueGroup,
		NamespaceInfo $namespaceInfo,
		ReadOnlyMode $readOnlyMode,
		ExtensionRegistry $extensionRegistry,
		MembershipMailer $membershipMailer,
		Config $mainConfig,
		bool $watchlistExpiry,
		?string $watchlistExpiryMaxDuration
	) {
		$this->dbProvider = $dbProvider;
		$this->store = $store;
		$this->userOptionsLookup = $userOptionsLookup;
		$this->permissionManager = $permissionManager;
		$this->userFactory = $userFactory;
		$this->jobQueueGroup = $jobQueueGroup;
		$this->namespaceInfo = $namespaceInfo;
		$this->readOnlyMode = $readOnlyMode;
		$this->extensionRegistry = $extensionRegistry;
		$this->membershipMailer = $membershipMailer;
		$this->mainConfig = $mainConfig;
		$this->watchlistExpiry = $watchlistExpiry;
		$this->watchlistExpiryMaxDuration = $watchlistExpiryMaxDuration;
	}

	/**
	 * Whether a stored or submitted preference value turns the behavior on.
	 * Prefer UserOptionsLookup::getBoolOption for values already in storage.
	 * @param mixed $value
	 */
	public function optionIsOn( $value ): bool {
		return $value === true || $value === 1 || $value === '1';
	}

	/**
	 * This user may copy category members onto the watchlist.
	 * The user needs categorywatch-watch-pages. The preference is a separate opt-in.
	 */
	public function userMayWatchPages( UserIdentity $user ): bool {
		return $user->isRegistered()
			&& $this->permissionManager->userHasRight( $user, 'categorywatch-watch-pages' );
	}

	/**
	 * Queue one reconcile for this user and category.
	 * Watch and unwatch share that job. A second request does not add another
	 * while the first is still waiting. The resume point lives in
	 * categorywatch_reconcile, so the waiting job reads the latest generation.
	 */
	public function queueSyncCategory( UserIdentity $user, Title $category ): void {
		if ( !$this->canWrite( $user ) || $category->getNamespace() !== NS_CATEGORY ) {
			return;
		}
		$dbw = $this->db();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'categorywatch_reconcile' )
			->row( [
				'cmr_user' => $user->getId(),
				'cmr_category' => $category->getDBkey(),
				'cmr_generation' => 1,
				'cmr_type' => '',
				'cmr_sortkey' => '',
				'cmr_from' => 0,
			] )
			->onDuplicateKeyUpdate()
			->uniqueIndexFields( [ 'cmr_user', 'cmr_category' ] )
			->set( [
				'cmr_generation' => new RawSQLValue( 'cmr_generation + 1' ),
				'cmr_type' => '',
				'cmr_sortkey' => '',
				'cmr_from' => 0,
			] )
			->caller( __METHOD__ )
			->execute();
		$this->enqueueReconcile( $user, $category );
	}

	/**
	 * Queue watches for a page that joined a category.
	 */
	public function queuePageAdded( Category $cat, WikiPage $page ): void {
		$this->queueMemberChange( $cat, $page, 'add' );
	}

	/**
	 * Queue removal of the category reason for a page that left.
	 */
	public function queuePageRemoved( Category $cat, WikiPage $page ): void {
		$this->queueMemberChange( $cat, $page, 'remove' );
	}

	/**
	 * One batch towards the watchlist state for this user and category.
	 * The preference and the category watch are read at the start of the
	 * batch. A queued follow-up uses the same job identity, so a watch or
	 * unwatch that arrived while this batch was waiting replaces the direction
	 * when that job runs.
	 */
	public function reconcileCategoryBatch( UserIdentity $user, Title $category ): bool {
		return $this->runForAWhile(
			fn () => $this->reconcileCategoryStep( $user, $category ),
			function () use ( $user, $category ) {
				$this->enqueueReconcile( $user, $category );
			}
		);
	}

	/**
	 * @return bool|null true when finished, false when the job must be tried
	 *   again, null when another batch is ready
	 */
	private function reconcileCategoryStep( UserIdentity $user, Title $category ): ?bool {
		if ( $this->readOnlyMode->isReadOnly() ) {
			return false;
		}
		if ( !$user->isRegistered() || $category->getNamespace() !== NS_CATEGORY ) {
			return true;
		}
		$state = $this->reconcileState( $user, $category );
		if ( $state === null ) {
			return true;
		}
		$generation = $state['generation'];
		if ( $this->wantsMembersWatched( $user, $category ) ) {
			if ( $this->caughtUpReplica( CategoryLinksTable::VIRTUAL_DOMAIN ) === null ) {
				return false;
			}
			$next = $this->syncCategoryBatch( $user, $category, $state['cursor'] );
			if (
				$next === null ||
				$this->sameCursor( $state['cursor'], $next )
			) {
				$this->deleteReconcile( $user, $category, $generation );
				return true;
			}
			if ( !$this->saveCursor( $user, $category, $generation, $next ) ) {
				return true;
			}
			return null;
		}
		if ( !$this->deleteReasonBatch( $user, $category->getDBkey() ) ) {
			$this->deleteReconcile( $user, $category, $generation );
			return true;
		}
		$now = $this->reconcileState( $user, $category );
		if ( $now === null || $now['generation'] !== $generation ) {
			return true;
		}
		return null;
	}

	/**
	 * Copy one batch of category members onto the watchlist.
	 * Returns the next resume point, or null when this batch is the last one
	 * or the category should no longer be copied onto the watchlist.
	 *
	 * @param UserIdentity $user
	 * @param Title $category
	 * @param array{type?:string,sortkey?:string,from?:int} $cursor
	 * @return array{type:string,sortkey:string,from:int}|null
	 */
	public function syncCategoryBatch(
		UserIdentity $user,
		Title $category,
		array $cursor = []
	): ?array {
		if ( !$this->canWrite( $user ) || $category->getNamespace() !== NS_CATEGORY ) {
			return null;
		}
		if ( !$this->wantsMembersWatched( $user, $category ) ) {
			return null;
		}
		$cursor += [ 'type' => '', 'sortkey' => '', 'from' => 0 ];
		[ $members, $next ] = $this->memberBatch( $category->getDBkey(), $cursor );
		$this->ensureBatch( $user, $members, $category->getDBkey() );
		return $next;
	}

	/**
	 * True when this user should have the category's pages on the watchlist.
	 * A category page this extension put on the watchlist is only a member of
	 * another category. cmw_owned = 1 records that. A category the user
	 * already watched has cmw_owned = 0 and still counts.
	 */
	private function wantsMembersWatched( UserIdentity $user, Title $category ): bool {
		if ( !$this->userMayWatchPages( $user ) ) {
			return false;
		}
		if ( !$this->userOptionsLookup->getBoolOption( $user, 'categorywatch-page-watch' ) ) {
			return false;
		}
		if ( !$this->store->isWatched( $user, $category ) ) {
			return false;
		}
		return !$this->categoryWatchIsOwned( $user, $category );
	}

	/**
	 * Deliver one membership notice from the snapshot taken in the hook.
	 * Echo when it is installed, otherwise email. Returns false when the wiki
	 * is read-only so the job is tried again.
	 *
	 * @param array<string,mixed> $params
	 */
	public function notifyFromParams( array $params ): bool {
		if ( $this->readOnlyMode->isReadOnly() ) {
			return false;
		}
		$category = Title::makeTitle( NS_CATEGORY, (string)$params['category'] );
		$page = Title::makeTitle( (int)$params['pageNamespace'], (string)$params['pageTitle'] );
		if ( !$category || !$page ) {
			return true;
		}
		$agent = null;
		if ( !empty( $params['agentId'] ) ) {
			$agent = $this->userFactory->newFromId( (int)$params['agentId'] );
		} elseif ( !empty( $params['agentName'] ) ) {
			$agent = $this->userFactory->newAnonymous( (string)$params['agentName'] );
		}
		if ( !$this->extensionRegistry->isLoaded( 'Echo' ) ) {
			return $this->emailWatchersFromParams( $params, $category, $page, $agent );
		}
		$revId = (int)( $params['revId'] ?? 0 );
		$info = [
			'type' => (string)$params['type'],
			'title' => $category,
			'extra' => [
				'pageid' => (int)( $params['pageId'] ?? 0 ),
				'revid' => $revId > 0 ? $revId : null,
				// Echo's setTitle writes page_namespace and page_title when the
				// category has no page row. The member page lives in its own keys.
				'member_namespace' => (int)$params['pageNamespace'],
				'member_title' => (string)$params['pageTitle'],
			],
		];
		if ( $agent ) {
			$info['agent'] = $agent;
		}
		Event::create( $info );
		return true;
	}

	/**
	 * One batch towards the watchlist state for this subject page and category.
	 * The page is in the category when categorylinks says the subject or its
	 * talk page is a member. A later change resets the cursor in
	 * categorywatch_member_sync.
	 *
	 * Returns false when the wiki is read-only or the replica is behind, so
	 * the job is tried again.
	 */
	public function applyMembershipBatch( Title $page, string $categoryKey ): bool {
		return $this->runForAWhile(
			fn () => $this->applyMembershipStep( $page, $categoryKey ),
			function () use ( $page, $categoryKey ) {
				$this->enqueueMemberChange( $this->subjectTitle( $page ), $categoryKey );
			}
		);
	}

	/**
	 * @return bool|null true when finished, false when the job must be tried
	 *   again, null when another batch is ready
	 */
	private function applyMembershipStep( Title $page, string $categoryKey ): ?bool {
		if ( $this->readOnlyMode->isReadOnly() ) {
			return false;
		}
		$subject = $this->subjectTitle( $page );
		$state = $this->memberSyncState( $subject, $categoryKey );
		if ( $state === null ) {
			return true;
		}
		$replica = $this->caughtUpReplica( CategoryLinksTable::VIRTUAL_DOMAIN );
		if ( $replica === null ) {
			return false;
		}
		$inCategory = $this->pairInCategory( $replica, $subject, $categoryKey );
		if ( $inCategory ) {
			$next = $this->addWatchersBatch( $subject, $categoryKey, $state['after'] );
		} else {
			$next = $this->dropReasonForWatchers( $subject, $categoryKey, $state['after'] );
		}
		if ( $next === false ) {
			return false;
		}
		$now = $this->memberSyncState( $subject, $categoryKey );
		if ( $now === null || $now['generation'] !== $state['generation'] ) {
			return true;
		}
		if ( $next === null ) {
			$this->deleteMemberSync( $subject, $categoryKey, $state['generation'] );
			return true;
		}
		if ( !$this->saveMemberSyncCursor( $subject, $categoryKey, $state['generation'], $next ) ) {
			return true;
		}
		return null;
	}

	/**
	 * The user stopped watching a category. Drop every page that was watched
	 * because of it.
	 */
	public function onCategoryUnwatched( UserIdentity $user, Title $category ): void {
		$this->deleteCategoryExpiry( $user->getId(), $category->getDBkey() );
		$this->queueSyncCategory( $user, $category );
	}

	/**
	 * A category watch was given an expiry. A finite time is stored in
	 * categorywatch_expiry. jobReleaseTimestamp is not part of the
	 * deduplication key, so the expiry is a job parameter too: a sooner
	 * expiry must not be dropped while an older job is still queued.
	 *
	 * Null leaves the stored expiry alone. Infinity clears it. The watch
	 * form and the API send durations such as "1 week"; those are turned into
	 * a timestamp the same way the watchlist row is, including the cap in
	 * $wgWatchlistExpiryMaxDuration. A queue that cannot delay a job would
	 * run a future expiry immediately, so that case waits in the table until
	 * the time has passed.
	 */
	public function scheduleCategoryExpiry( UserIdentity $user, Title $category, ?string $expiry ): void {
		if ( !$this->watchlistExpiry || !$this->canWrite( $user ) || $category->getNamespace() !== NS_CATEGORY ) {
			return;
		}
		if ( $expiry === null ) {
			return;
		}
		try {
			$timestamp = ExpiryDef::normalizeUsingMaxExpiry(
				$expiry,
				$this->watchlistExpiryMaxDuration,
				TS::MW
			);
		} catch ( InvalidArgumentException ) {
			return;
		}
		if ( $timestamp === null ) {
			return;
		}
		if ( $timestamp === 'infinity' ) {
			$this->deleteCategoryExpiry( $user->getId(), $category->getDBkey() );
			return;
		}
		$this->saveCategoryExpiry( $user->getId(), $category->getDBkey(), $timestamp );
		$params = [
			'category' => $category->getDBkey(),
			'afterUser' => 0,
			'userId' => $user->getId(),
			'expiry' => $timestamp,
		];
		$queue = $this->jobQueueGroup->get( 'categoryWatchDropExpired' );
		if ( $queue->delayedJobsEnabled() ) {
			$params['jobReleaseTimestamp'] = $timestamp;
		} elseif ( $timestamp > ConvertibleTimestamp::now() ) {
			return;
		}
		$this->enqueueJob( 'categoryWatchDropExpired', $params, $category );
	}

	/**
	 * JobQueueDB cannot hold a job until a future expiry, and WatchlistExpiryJob
	 * deletes the watch row without the unwatch hooks. The stored expiry row
	 * remains. This enqueues one deduplicated job the way core enqueues
	 * watchlistExpiry: only while expiry is on, the queue cannot delay a job,
	 * and with probability $wgWatchlistPurgeRate. The job reads due rows and
	 * stops when none are left.
	 */
	public function queueExpiredCategoryFallback(): void {
		if ( !$this->watchlistExpiry || $this->readOnlyMode->isReadOnly() ) {
			return;
		}
		if ( $this->jobQueueGroup->get( 'categoryWatchDropExpired' )->delayedJobsEnabled() ) {
			return;
		}
		$max = mt_getrandmax();
		$rate = (float)$this->mainConfig->get( MainConfigNames::WatchlistPurgeRate );
		if ( mt_rand( 0, $max ) >= $max * $rate ) {
			return;
		}
		$this->enqueueDropDue( '', 0, '' );
	}

	/**
	 * Reconcile category watches whose stored expiry has passed. One step is
	 * a batch of due rows, ordered by the expiry index. A category with no
	 * stored expiry is not read. Returns false when the wiki is read-only so
	 * the job is tried again.
	 */
	public function dropDueExpiries(
		string $afterExpiry,
		int $afterUser = 0,
		string $afterCategory = ''
	): bool {
		if ( !$this->watchlistExpiry ) {
			return true;
		}
		return $this->runForAWhile(
			function () use ( &$afterExpiry, &$afterUser, &$afterCategory ) {
				if ( $this->readOnlyMode->isReadOnly() ) {
					return false;
				}
				$rows = $this->nextDueExpiries( $afterExpiry, $afterUser, $afterCategory );
				if ( !$rows ) {
					return true;
				}
				foreach ( $rows as $row ) {
					$afterExpiry = (string)$row->cwe_expiry;
					$afterUser = (int)$row->cwe_user;
					$afterCategory = (string)$row->cwe_category;
					if ( !$this->reconcileStoredExpiry( $afterUser, $afterCategory, false ) ) {
						return false;
					}
				}
				return count( $rows ) < self::BATCH_SIZE ? true : null;
			},
			function () use ( &$afterExpiry, &$afterUser, &$afterCategory ) {
				$this->enqueueDropDue( $afterExpiry, $afterUser, $afterCategory );
			}
		);
	}

	/**
	 * The scheduled expiry woke up. Read the watch again. A later expiry waits
	 * again. A permanent watch drops the stored row. A missing or passed
	 * expiry reconciles that user. A job already walking users keeps walking.
	 */
	public function dropExpiredCategoryIfDue( string $categoryKey, int $userId, int $afterUser ): bool {
		if ( $this->readOnlyMode->isReadOnly() ) {
			return false;
		}
		if ( !$this->watchlistExpiry ) {
			return true;
		}
		if ( $afterUser > 0 ) {
			return $this->dropExpiredCategoryBatch( $categoryKey, $afterUser );
		}
		return $this->reconcileStoredExpiry( $userId, $categoryKey, true );
	}

	/**
	 * One batch of users who still have a reason for this category but no
	 * live watch of their own. Another person's watch does not keep theirs.
	 * Each user gets the same reconcile as an unwatch.
	 *
	 * The batch walks users on (cmw_category, cmw_user). A grouped read of
	 * that index still visits every page, so each step is the next user id.
	 * One watchlist read covers the whole batch. A missing row and a row
	 * whose expiry has passed both count: removeExpired() deletes both
	 * watchlist and watchlist_expiry and does not run the unwatch hooks.
	 * The cursor is the last user looked at, watched or not.
	 *
	 * With no watchlist expiry, a watch row leaves only through the unwatch
	 * hooks, which already reconcile. This job then has nothing to do.
	 *
	 * Returns false when the wiki is read-only so the job is tried again.
	 */
	public function dropExpiredCategoryBatch( string $categoryKey, int $afterUser ): bool {
		if ( !$this->watchlistExpiry ) {
			return true;
		}
		$category = Title::makeTitleSafe( NS_CATEGORY, $categoryKey );
		if ( !$category ) {
			return true;
		}
		return $this->runForAWhile(
			function () use ( $category, &$afterUser ) {
				if ( $this->readOnlyMode->isReadOnly() ) {
					return false;
				}
				$ids = [];
				while ( count( $ids ) < self::BATCH_SIZE ) {
					$userId = $this->nextMemberUser( $category, $afterUser );
					if ( $userId === null ) {
						break;
					}
					$ids[] = $userId;
					$afterUser = $userId;
				}
				if ( !$ids ) {
					return true;
				}
				$live = $this->liveCategoryWatcherIds( $category, $ids );
				foreach ( $ids as $userId ) {
					if ( !isset( $live[$userId] ) ) {
						$this->queueSyncCategory( $this->userFactory->newFromId( $userId ), $category );
					}
				}
				if ( count( $ids ) < self::BATCH_SIZE ) {
					return true;
				}
				return $this->nextMemberUser( $category, $afterUser ) === null ? true : null;
			},
			function () use ( $category, &$afterUser ) {
				$this->enqueueDropExpired( $category, $afterUser );
			}
		);
	}

	private function enqueueDropExpired( Title $category, int $afterUser ): void {
		$this->enqueueJob(
			'categoryWatchDropExpired',
			[
				'category' => $category->getDBkey(),
				'afterUser' => $afterUser,
			],
			$category
		);
	}

	private function enqueueDropDue( string $afterExpiry, int $afterUser, string $afterCategory ): void {
		$this->enqueueJob(
			'categoryWatchDropDue',
			[
				'afterExpiry' => $afterExpiry,
				'afterUser' => $afterUser,
				'afterCategory' => $afterCategory,
			],
			Title::makeTitle( NS_SPECIAL, 'Watchlist' )
		);
	}

	/**
	 * @return list<object>
	 */
	private function nextDueExpiries( string $afterExpiry, int $afterUser, string $afterCategory ): array {
		$db = $this->db();
		$query = $db->newSelectQueryBuilder()
			->select( [ 'cwe_user', 'cwe_category', 'cwe_expiry' ] )
			->from( 'categorywatch_expiry' )
			->where( $db->expr( 'cwe_expiry', '<=', $db->timestamp( ConvertibleTimestamp::now() ) ) )
			->orderBy( [ 'cwe_expiry', 'cwe_user', 'cwe_category' ] )
			->limit( self::BATCH_SIZE )
			->caller( __METHOD__ );
		if ( $afterExpiry !== '' ) {
			$query->andWhere( $db->buildComparison( '>', [
				'cwe_expiry' => $afterExpiry,
				'cwe_user' => $afterUser,
				'cwe_category' => $afterCategory,
			] ) );
		}
		return iterator_to_array( $query->fetchResultSet() );
	}

	/**
	 * Read this user's category watch. A later expiry stays stored. A
	 * permanent watch clears the row. A missing or passed expiry is the same
	 * reconcile as an unwatch. $reschedule arms a delayed job for a later time.
	 */
	private function reconcileStoredExpiry( int $userId, string $categoryKey, bool $reschedule ): bool {
		if ( $this->readOnlyMode->isReadOnly() ) {
			return false;
		}
		$category = Title::makeTitleSafe( NS_CATEGORY, $categoryKey );
		$user = $this->userFactory->newFromId( $userId );
		if ( !$category || !$user->isRegistered() ) {
			$this->deleteCategoryExpiry( $userId, $categoryKey );
			return true;
		}
		$item = $this->store->getWatchedItem( $user, $category );
		if ( $item && $item->getExpiry() !== null ) {
			$expiry = ConvertibleTimestamp::convert( TS::MW, $item->getExpiry() );
			if ( $expiry > ConvertibleTimestamp::now() ) {
				if ( $reschedule ) {
					$this->scheduleCategoryExpiry( $user, $category, $expiry );
				} else {
					$this->saveCategoryExpiry( $userId, $categoryKey, $expiry );
				}
				return true;
			}
		} elseif ( $item ) {
			$this->deleteCategoryExpiry( $userId, $categoryKey );
			return true;
		}
		$this->queueSyncCategory( $user, $category );
		$this->deleteCategoryExpiry( $userId, $categoryKey );
		return true;
	}

	private function saveCategoryExpiry( int $userId, string $categoryKey, string $timestamp ): void {
		$db = $this->db();
		$expiry = $db->timestamp( ConvertibleTimestamp::convert( TS::MW, $timestamp ) );
		$db->newInsertQueryBuilder()
			->insertInto( 'categorywatch_expiry' )
			->row( [
				'cwe_user' => $userId,
				'cwe_category' => $categoryKey,
				'cwe_expiry' => $expiry,
			] )
			->onDuplicateKeyUpdate()
			->uniqueIndexFields( [ 'cwe_user', 'cwe_category' ] )
			->set( [ 'cwe_expiry' => $expiry ] )
			->caller( __METHOD__ )
			->execute();
	}

	private function deleteCategoryExpiry( int $userId, string $categoryKey ): void {
		$this->db()->newDeleteQueryBuilder()
			->deleteFrom( 'categorywatch_expiry' )
			->where( [
				'cwe_user' => $userId,
				'cwe_category' => $categoryKey,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * Next user id with a reason for this category, or null.
	 * One index lookup on (cmw_category, cmw_user).
	 */
	private function nextMemberUser( Title $category, int $afterUser ): ?int {
		$db = $this->db();
		$userId = $db->newSelectQueryBuilder()
			->select( 'cmw_user' )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_category' => $category->getDBkey(),
				$db->expr( 'cmw_user', '>', $afterUser ),
			] )
			->orderBy( 'cmw_user' )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchField();
		if ( $userId === false ) {
			return null;
		}
		return (int)$userId;
	}

	/**
	 * User ids from $userIds who still have a live watch on this category.
	 * One read for the batch. No row, and a row whose expiry has passed,
	 * are absent. A watch with no expiry is present.
	 *
	 * @param Title $category
	 * @param int[] $userIds
	 * @return array<int,true>
	 */
	private function liveCategoryWatcherIds( Title $category, array $userIds ): array {
		$db = $this->db();
		$query = $db->newSelectQueryBuilder()
			->select( 'wl_user' )
			->from( 'watchlist' )
			->where( [
				'wl_user' => $userIds,
				'wl_namespace' => NS_CATEGORY,
				'wl_title' => $category->getDBkey(),
			] )
			->caller( __METHOD__ );
		$this->excludeExpiredWatches( $query, $db );
		$live = [];
		foreach ( $query->fetchFieldValues() as $id ) {
			$live[(int)$id] = true;
		}
		return $live;
	}

	/**
	 * The user unwatched a page themselves. Forget every category reason and
	 * do not put the page back while it stays in those categories.
	 */
	public function onPageUnwatched( UserIdentity $user, Title $page ): void {
		if ( !$user->isRegistered() ) {
			return;
		}
		$subject = $this->subjectTitle( $page );
		$this->db()->newDeleteQueryBuilder()
			->deleteFrom( 'categorywatch_member' )
			->where( [
				'cmw_user' => $user->getId(),
				'cmw_namespace' => $subject->getNamespace(),
				'cmw_title' => $subject->getDBkey(),
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * The page is on the watchlist because of a category the user still watches.
	 * A talk-page unwatch is decided by the subject page.
	 */
	public function categoryStillRequiresWatch( UserIdentity $user, Title $page ): bool {
		if ( !$this->userCanRead( $user, $page ) ) {
			return false;
		}
		return $this->requiredCategoryKey( $user, $page ) !== null;
	}

	/**
	 * True when this user is allowed to read the page.
	 */
	private function userCanRead( UserIdentity $user, Title $page ): bool {
		return $this->permissionManager->getPermissionStatus(
			'read',
			$this->userFactory->newFromUserIdentity( $user ),
			$page
		)->isGood();
	}

	/**
	 * The user unwatched a page that a watched category still lists.
	 * The watchlist row is still there. Mark it as one this extension holds.
	 */
	public function keepUnwatchedPage( UserIdentity $user, Title $page ): void {
		$this->keepBecauseOfCategory( $user, $page, false );
	}

	/**
	 * Put the subject page and its talk page back after a removal that bypassed
	 * UnwatchArticle. Ownership moves onto a reason, so dropping that category
	 * later still removes the watches the user tried to clear.
	 *
	 * @return bool true when the watch was restored and reasons must be kept
	 */
	public function restoreWatchIfCategoryRequires( UserIdentity $user, Title $page ): bool {
		return $this->keepBecauseOfCategory( $user, $page, true );
	}

	/**
	 * A watched category still lists this page, so the user's unwatch does not
	 * end the watch. The subject row, and the talk row when this unwatch covers
	 * it, become watches this extension added.
	 *
	 * @return bool true when a category still requires the watch
	 */
	private function keepBecauseOfCategory( UserIdentity $user, Title $page, bool $restoreMissing ): bool {
		$categoryKey = $this->requiredCategoryKey( $user, $page );
		if ( $categoryKey === null ) {
			return false;
		}
		$subject = $this->subjectTitle( $page );
		$assoc = $this->associatedTitle( $subject );
		$dbw = $this->db();
		$alreadyOwned = $dbw->newSelectQueryBuilder()
			->select( 'cmw_category' )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_user' => $user->getId(),
				'cmw_namespace' => $subject->getNamespace(),
				'cmw_title' => $subject->getDBkey(),
				'cmw_owned' => 1,
			] )
			->caller( __METHOD__ )
			->fetchField();
		$subjectWatched = $this->store->isWatched( $user, $subject );
		$assocWatched = $assoc && $this->store->isWatched( $user, $assoc );
		$ownerKey = $alreadyOwned !== false ? (string)$alreadyOwned : $categoryKey;
		// Talk is part of the same unwatch. Claim it when it is still watched
		// or when this call puts it back. Leave an existing flag alone when
		// this unwatch does not cover a talk watch.
		$keepTalk = $assoc
			&& $this->userCanRead( $user, $assoc )
			&& ( $assocWatched || $restoreMissing );
		$set = [ 'cmw_owned' => 1 ];
		if ( $keepTalk ) {
			$set['cmw_assoc_owned'] = 1;
		}
		$dbw->newUpdateQueryBuilder()
			->update( 'categorywatch_member' )
			->set( $set )
			->where( $this->reasonWhere( $user, $subject, $ownerKey ) )
			->caller( __METHOD__ )
			->execute();
		if ( !$restoreMissing ) {
			return true;
		}
		$toWatch = [];
		if ( !$subjectWatched && $this->userCanRead( $user, $subject ) ) {
			$toWatch[] = $subject;
		}
		if ( $assoc && !$assocWatched && $this->userCanRead( $user, $assoc ) ) {
			$toWatch[] = $assoc;
		}
		if ( $toWatch ) {
			$this->store->addWatchBatchForUser( $user, $toWatch, $this->watchExpiry() );
		}
		return true;
	}

	/**
	 * The preference changed. Turning it on catches up categories the user
	 * already watches. Turning it off drops every reason this preference added.
	 */
	public function onPreferenceSet( UserIdentity $user, bool $enabled ): void {
		if ( !$user->isRegistered() || $this->readOnlyMode->isReadOnly() ) {
			return;
		}
		if ( $enabled ) {
			// Turning the checkbox on does nothing without the right.
			// Turning it off still drops watches that were added before.
			if ( !$this->permissionManager->userHasRight( $user, 'categorywatch-watch-pages' ) ) {
				return;
			}
			$this->enqueueJob(
				'categoryWatchEnablePreference',
				[ 'userId' => $user->getId() ],
				Title::makeTitle( NS_SPECIAL, 'Blankpage' )
			);
			return;
		}

		$this->enqueueJob(
			'categoryWatchDropReasons',
			[ 'userId' => $user->getId() ],
			Title::makeTitle( NS_SPECIAL, 'Blankpage' )
		);
	}

	/**
	 * Drop every derived watch for this user before returning.
	 * The caller turns the preference off first. Returns false when the wiki
	 * is read-only so nothing was deleted.
	 */
	public function dropAllReasons( UserIdentity $user ): bool {
		if ( $this->readOnlyMode->isReadOnly() ) {
			return false;
		}
		if ( !$user->isRegistered() ) {
			return true;
		}
		do {
			$more = $this->deleteReasonBatch( $user, null );
		} while ( $more );
		return true;
	}

	/**
	 * Drop one batch of reasons for every category. The next batch is a new
	 * job with the same identity, so a second preference-off does not queue
	 * another walk. Stop when the preference is on again.
	 * A category key belongs to reconcileCategoryBatch.
	 */
	public function dropReasonsBatch( UserIdentity $user, ?string $categoryKey ): bool {
		if ( $categoryKey !== null ) {
			return $this->reconcileCategoryBatch(
				$user,
				Title::makeTitle( NS_CATEGORY, $categoryKey )
			);
		}
		return $this->runForAWhile(
			fn () => $this->dropReasonsStep( $user ),
			function () use ( $user ) {
				$this->enqueueJob(
					'categoryWatchDropReasons',
					[ 'userId' => $user->getId() ],
					Title::makeTitle( NS_SPECIAL, 'Blankpage' )
				);
			}
		);
	}

	/**
	 * @return bool|null true when finished, false when the job must be tried
	 *   again, null when another batch is ready
	 */
	private function dropReasonsStep( UserIdentity $user ): ?bool {
		if ( $this->readOnlyMode->isReadOnly() ) {
			return false;
		}
		if ( !$user->isRegistered() ) {
			return true;
		}
		if ( $this->userOptionsLookup->getBoolOption( $user, 'categorywatch-page-watch' ) ) {
			return true;
		}
		if ( !$this->deleteReasonBatch( $user, null ) ) {
			return true;
		}
		return null;
	}

	/**
	 * Queue rewrite of reasons after MovePage when this extension has rows.
	 */
	public function queueTitleMoved( Title $old, Title $new ): void {
		if ( !$this->hasRowsForTitleMove( $old, $new ) ) {
			return;
		}
		$this->enqueueJob(
			'categoryWatchTitleMoved',
			[
				'oldNamespace' => $old->getNamespace(),
				'oldTitle' => $old->getDBkey(),
				'newNamespace' => $new->getNamespace(),
				'newTitle' => $new->getDBkey(),
			],
			$new
		);
	}

	/**
	 * MovePage copies watchlist rows to the new title. Update one batch of
	 * reasons and drop an owned watch left on a page that is no longer a member.
	 *
	 * A reason is stored on the subject, including when only the talk page is
	 * in the category. categorylinks after the move say whether the old pair
	 * and the new pair are still members. A row stays, follows the member, or
	 * both pairs keep one when each side is in the category.
	 *
	 * Returns false when the wiki is read-only so the job is tried again.
	 */
	public function onTitleMoved(
		Title $old,
		Title $new,
		string $afterCategory = '',
		int $afterUser = 0
	): bool {
		return $this->runForAWhile(
			function () use ( $old, $new, &$afterCategory, &$afterUser ) {
				if ( $this->readOnlyMode->isReadOnly() ) {
					return false;
				}
				$next = $this->moveMemberBatch( $old, $new, $afterCategory, $afterUser );
				if ( $next === null ) {
					return true;
				}
				$afterCategory = $next['category'];
				$afterUser = $next['user'];
				return null;
			},
			function () use ( $old, $new, &$afterCategory, &$afterUser ) {
				$this->enqueueJob(
					'categoryWatchTitleMoved',
					[
						'oldNamespace' => $old->getNamespace(),
						'oldTitle' => $old->getDBkey(),
						'newNamespace' => $new->getNamespace(),
						'newTitle' => $new->getDBkey(),
						'afterCategory' => $afterCategory,
						'afterUser' => $afterUser,
					],
					$new
				);
			}
		);
	}

	/**
	 * One batch of categories this user already watches. Each category gets
	 * its own reconcile. The next batch is the same job with a title cursor.
	 *
	 * Returns false when the wiki is read-only so the job is tried again.
	 */
	public function enablePreferenceBatch( UserIdentity $user, string $afterTitle ): bool {
		return $this->runForAWhile(
			function () use ( $user, &$afterTitle ) {
				return $this->enablePreferenceStep( $user, $afterTitle );
			},
			function () use ( $user, &$afterTitle ) {
				$this->enqueueJob(
					'categoryWatchEnablePreference',
					[
						'userId' => $user->getId(),
						'afterTitle' => $afterTitle,
					],
					Title::makeTitle( NS_SPECIAL, 'Blankpage' )
				);
			}
		);
	}

	/**
	 * @return bool|null true when finished, false when the job must be tried
	 *   again, null when another batch is ready
	 */
	private function enablePreferenceStep( UserIdentity $user, string &$afterTitle ): ?bool {
		if ( $this->readOnlyMode->isReadOnly() ) {
			return false;
		}
		if ( !$this->userMayWatchPages( $user ) ) {
			return true;
		}
		if ( !$this->userOptionsLookup->getBoolOption( $user, 'categorywatch-page-watch' ) ) {
			return true;
		}
		$options = [
			'forWrite' => true,
			'namespaces' => [ NS_CATEGORY ],
			'limit' => self::BATCH_SIZE + 1,
		];
		if ( $afterTitle !== '' ) {
			$options['offsetConds'] = [ $this->db()->buildComparison( '>', [
				'wl_namespace' => NS_CATEGORY,
				'wl_title' => $afterTitle,
			] ) ];
		}
		$items = $this->store->getWatchedItemsForUser( $user, $options );
		if ( !$items ) {
			return true;
		}
		$more = count( $items ) > self::BATCH_SIZE;
		if ( $more ) {
			$items = array_slice( $items, 0, self::BATCH_SIZE );
		}
		$titles = [];
		foreach ( $items as $item ) {
			$titles[] = $item->getTarget()->getDBkey();
		}
		$owned = $this->ownedCategoryTitles( $user, $titles );
		foreach ( $items as $item ) {
			$target = $item->getTarget();
			// The cursor still moves past a category this extension added.
			// Skipping it inside the batch would otherwise see it again.
			if ( isset( $owned[$target->getDBkey()] ) ) {
				continue;
			}
			$this->queueSyncCategory( $user, Title::newFromPageReference( $target ) );
		}
		if ( !$more ) {
			return true;
		}
		$afterTitle = $items[self::BATCH_SIZE - 1]->getTarget()->getDBkey();
		return null;
	}

	/**
	 * Email one batch of category watchers and, when more remain, queue the
	 * next batch after the last user id. A retry repeats this batch only.
	 *
	 * @param array<string,mixed> $params notify job parameters, including afterUser
	 * @param Title $category watched category
	 * @param Title $page page that joined or left
	 * @param UserIdentity|null $agent editor, who is not emailed
	 * @param int $limit watchers in this batch
	 */
	private function emailWatchersFromParams(
		array $params,
		Title $category,
		Title $page,
		?UserIdentity $agent,
		int $limit = self::BATCH_SIZE
	): bool {
		if ( !$this->membershipMailer->canSend() ) {
			return true;
		}
		$afterUser = (int)( $params['afterUser'] ?? 0 );
		$ids = $this->watcherIdsAfter( $category, $afterUser, $limit + 1 );
		if ( !$ids ) {
			return true;
		}
		$more = count( $ids ) > $limit;
		if ( $more ) {
			$ids = array_slice( $ids, 0, $limit );
		}
		$watchers = [];
		foreach ( $ids as $id ) {
			$watchers[] = $this->userFactory->newFromId( $id );
		}
		$this->membershipMailer->send(
			(string)$params['type'],
			$category,
			$page,
			$agent,
			$watchers
		);
		if ( !$more ) {
			return true;
		}
		$params['afterUser'] = $ids[count( $ids ) - 1];
		$this->enqueueJob( 'categoryWatchNotify', $params, $page );
		return true;
	}

	/**
	 * @return int[]
	 */
	private function watcherIdsAfter( Title $target, int $afterUser, int $limit ): array {
		$db = $this->caughtUpReplica() ?? $this->db();
		$query = $db->newSelectQueryBuilder()
			->select( 'wl_user' )
			->from( 'watchlist' )
			->where( [
				'wl_namespace' => $target->getNamespace(),
				'wl_title' => $target->getDBkey(),
			] )
			->orderBy( 'wl_user' )
			->limit( $limit )
			->caller( __METHOD__ );
		if ( $afterUser > 0 ) {
			$query->andWhere( $db->expr( 'wl_user', '>', $afterUser ) );
		}
		$this->excludeExpiredWatches( $query, $db );
		if ( $target->getNamespace() === NS_CATEGORY ) {
			$this->excludeOwnedCategoryWatches( $query, $db );
		}
		$ids = [];
		foreach ( $query->fetchFieldValues() as $id ) {
			$ids[] = (int)$id;
		}
		return $ids;
	}

	/**
	 * Watchers of a title, in batches. Keeps watchlist expiry filtering;
	 * core Echo's locator does not. Reads a replica caught up to the primary.
	 *
	 * @return Iterator<UserIdentity>
	 */
	public function getWatchers( Title $target ): Iterator {
		$db = $this->caughtUpReplica() ?? $this->db();
		$query = $db->newSelectQueryBuilder()
			->select( 'wl_user' )
			->from( 'watchlist' )
			->where( [
				'wl_namespace' => $target->getNamespace(),
				'wl_title' => $target->getDBkey(),
			] )
			->caller( __METHOD__ );
		$this->excludeExpiredWatches( $query, $db );
		if ( $target->getNamespace() === NS_CATEGORY ) {
			$this->excludeOwnedCategoryWatches( $query, $db );
		}
		$batchRowIt = new BatchRowIterator( $db, $query, [ 'wl_user' ], 500 );
		foreach ( new RecursiveIteratorIterator( $batchRowIt ) as $row ) {
			yield $this->userFactory->newFromId( (int)$row->wl_user );
		}
	}

	/**
	 * Category key of a still-watched category that lists this page, or null.
	 */
	private function requiredCategoryKey( UserIdentity $user, Title $page ): ?string {
		if ( !$this->userMayWatchPages( $user ) ) {
			return null;
		}
		if ( !$this->userOptionsLookup->getBoolOption( $user, 'categorywatch-page-watch' ) ) {
			return null;
		}
		$subject = $this->subjectTitle( $page );
		$db = $this->db();
		$query = $db->newSelectQueryBuilder()
			->select( 'cmw_category' )
			->from( 'categorywatch_member' )
			->join( 'watchlist', null, [
				'wl_user = cmw_user',
				'wl_namespace' => NS_CATEGORY,
				'wl_title = cmw_category',
			] )
			->where( [
				'cmw_user' => $user->getId(),
				'cmw_namespace' => $subject->getNamespace(),
				'cmw_title' => $subject->getDBkey(),
			] )
			->caller( __METHOD__ );
		$this->excludeExpiredWatches( $query, $db );
		$categoryKey = $query->fetchField();
		return $categoryKey === false ? null : (string)$categoryKey;
	}

	private function subjectTitle( Title $page ): Title {
		return Title::newFromLinkTarget( $this->namespaceInfo->getSubjectPage( $page ) );
	}

	/**
	 * The other page of the subject/talk pair, or null when the title cannot have one.
	 */
	private function associatedTitle( Title $page ): ?Title {
		if ( !$this->namespaceInfo->canHaveTalkPage( $page ) ) {
			return null;
		}
		return Title::newFromLinkTarget( $this->namespaceInfo->getAssociatedPage( $page ) );
	}

	/**
	 * The other page of the pair, when this user is allowed to read it.
	 */
	private function readableTalk( UserIdentity $user, Title $page ): ?Title {
		$talk = $this->associatedTitle( $page );
		if ( !$talk || !$this->userCanRead( $user, $talk ) ) {
			return null;
		}
		return $talk;
	}

	/**
	 * Delete up to BATCH_SIZE reasons. Owned watchlist rows go with the last
	 * reason. Returns true when the batch was full, so another batch may remain.
	 */
	private function deleteReasonBatch( UserIdentity $user, ?string $categoryKey ): bool {
		$this->waitForReplicas();

		$where = [ 'cmw_user' => $user->getId() ];
		if ( $categoryKey !== null ) {
			$where['cmw_category'] = $categoryKey;
		}
		$dbw = $this->db();
		$res = $dbw->newSelectQueryBuilder()
			->select( [ 'cmw_namespace', 'cmw_title', 'cmw_category', 'cmw_owned', 'cmw_assoc_owned' ] )
			->from( 'categorywatch_member' )
			->where( $where )
			->orderBy( [ 'cmw_namespace', 'cmw_title', 'cmw_category' ] )
			->limit( self::BATCH_SIZE )
			->caller( __METHOD__ )
			->fetchResultSet();
		$reasonConds = [];
		$pages = [];
		$count = 0;
		foreach ( $res as $row ) {
			$count++;
			$reasonConds[] = $dbw->andExpr( [
				'cmw_namespace' => (int)$row->cmw_namespace,
				'cmw_title' => $row->cmw_title,
				'cmw_category' => $row->cmw_category,
			] );
			$key = (int)$row->cmw_namespace . "\0" . $row->cmw_title;
			if ( !isset( $pages[$key] ) ) {
				$pages[$key] = [
					'ns' => (int)$row->cmw_namespace,
					'title' => $row->cmw_title,
					'owned' => 0,
					'assoc' => 0,
				];
			}
			if ( (int)$row->cmw_owned === 1 ) {
				$pages[$key]['owned'] = 1;
			}
			if ( (int)$row->cmw_assoc_owned === 1 ) {
				$pages[$key]['assoc'] = 1;
			}
		}
		if ( !$count ) {
			return false;
		}
		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'categorywatch_member' )
			->where( [ 'cmw_user' => $user->getId(), $dbw->orExpr( $reasonConds ) ] )
			->caller( __METHOD__ )
			->execute();
		$this->releaseOwnedPages( $user, $pages );
		$this->waitForReplicas();
		return $count === self::BATCH_SIZE;
	}

	/**
	 * @param UserIdentity $user
	 * @param array<string,array{ns:int,title:string,owned:int,assoc:int}> $pages
	 */
	private function releaseOwnedPages( UserIdentity $user, array $pages ): void {
		$need = [];
		foreach ( $pages as $key => $info ) {
			if ( $info['owned'] || $info['assoc'] ) {
				$need[$key] = $info;
			}
		}
		if ( !$need ) {
			return;
		}
		$dbw = $this->db();
		$or = [];
		foreach ( $need as $info ) {
			$or[] = $dbw->andExpr( [
				'cmw_namespace' => $info['ns'],
				'cmw_title' => $info['title'],
			] );
		}
		$res = $dbw->newSelectQueryBuilder()
			->select( [ 'cmw_namespace', 'cmw_title', 'cmw_category' ] )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_user' => $user->getId(),
				$dbw->orExpr( $or ),
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$handoff = [];
		foreach ( $res as $row ) {
			$key = (int)$row->cmw_namespace . "\0" . $row->cmw_title;
			if ( !isset( $handoff[$key] ) ) {
				$handoff[$key] = $row->cmw_category;
			}
		}
		foreach ( $need as $key => $info ) {
			$page = Title::makeTitle( $info['ns'], $info['title'] );
			if ( isset( $handoff[$key] ) ) {
				$set = [];
				if ( $info['owned'] ) {
					$set['cmw_owned'] = 1;
				}
				if ( $info['assoc'] ) {
					$set['cmw_assoc_owned'] = 1;
				}
				$dbw->newUpdateQueryBuilder()
					->update( 'categorywatch_member' )
					->set( $set )
					->where( $this->reasonWhere( $user, $page, $handoff[$key] ) )
					->caller( __METHOD__ )
					->execute();
				continue;
			}
			$targets = $this->titlesToUnwatch( $page, (bool)$info['owned'], (bool)$info['assoc'] );
			if ( $targets ) {
				$this->store->removeWatchBatchForUser( $user, $targets );
			}
		}
	}

	/**
	 * @return array{category:string,user:int}|null Next cursor when another batch remains.
	 */
	private function moveMemberBatch(
		Title $old,
		Title $new,
		string $afterCategory,
		int $afterUser
	): ?array {
		$oldSubject = $this->subjectTitle( $old );
		$newSubject = $this->subjectTitle( $new );
		if ( $oldSubject->equals( $newSubject ) ) {
			return null;
		}
		$dbw = $this->db();
		$query = $dbw->newSelectQueryBuilder()
			->select( [ 'cmw_user', 'cmw_category', 'cmw_owned', 'cmw_assoc_owned' ] )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_namespace' => $oldSubject->getNamespace(),
				'cmw_title' => $oldSubject->getDBkey(),
			] )
			->orderBy( [ 'cmw_category', 'cmw_user' ] )
			->limit( self::BATCH_SIZE )
			->caller( __METHOD__ );
		if ( $afterCategory !== '' ) {
			$query->andWhere( $dbw->buildComparison( '>', [
				'cmw_category' => $afterCategory,
				'cmw_user' => $afterUser,
			] ) );
		}
		$rows = [];
		foreach ( $query->fetchResultSet() as $row ) {
			$rows[] = $row;
		}
		if ( !$rows ) {
			return null;
		}
		$last = $rows[count( $rows ) - 1];
		$more = count( $rows ) === self::BATCH_SIZE
			? [ 'category' => (string)$last->cmw_category, 'user' => (int)$last->cmw_user ]
			: null;

		$categoryKeys = [];
		foreach ( $rows as $row ) {
			$categoryKeys[(string)$row->cmw_category] = true;
		}
		$categoryKeys = array_keys( $categoryKeys );
		$oldTalk = $this->associatedTitle( $oldSubject );
		$newTalk = $this->associatedTitle( $newSubject );
		$titles = [ $oldSubject, $newSubject ];
		if ( $oldTalk ) {
			$titles[] = $oldTalk;
		}
		if ( $newTalk ) {
			$titles[] = $newTalk;
		}
		$present = $this->titlesInCategories( $titles, $categoryKeys );
		$dest = $this->reasonKeysForTitle( $newSubject, $categoryKeys );

		$delete = [];
		$move = [];
		$ensure = [];
		$release = [];
		$keepWatch = [];
		$ownedWatch = [];
		$leaked = [];
		foreach ( $rows as $row ) {
			$userId = (int)$row->cmw_user;
			$category = (string)$row->cmw_category;
			$oldIn = $this->titleInCategory( $present, $oldSubject, $category )
				|| ( $oldTalk && $this->titleInCategory( $present, $oldTalk, $category ) );
			$newIn = $this->titleInCategory( $present, $newSubject, $category )
				|| ( $newTalk && $this->titleInCategory( $present, $newTalk, $category ) );
			$owned = (int)$row->cmw_owned === 1;
			$assoc = (int)$row->cmw_assoc_owned === 1;
			$destKey = $userId . "\0" . $category;
			$oldKey = $dbw->andExpr( [
				'cmw_user' => $userId,
				'cmw_namespace' => $oldSubject->getNamespace(),
				'cmw_title' => $oldSubject->getDBkey(),
				'cmw_category' => $category,
			] );
			if ( $oldIn && $newIn ) {
				if ( !isset( $dest[$destKey] ) ) {
					// MovePage already copied the watches. ensureBatch would
					// treat that copy as the user's own watch and never drop it.
					$ensure[$userId][$category] = [
						'owned' => $owned,
						'assoc' => $assoc,
					];
				}
				$this->notePairWatch( $keepWatch, $userId, $newSubject, $newTalk );
				continue;
			}
			if ( $oldIn ) {
				$this->noteLeakedWatch( $leaked, $userId, $newSubject, $newTalk, $oldTalk, $owned, $assoc );
				continue;
			}
			if ( $newIn && !isset( $dest[$destKey] ) ) {
				$move[] = $oldKey;
				$this->noteRelease( $release, $userId, $oldSubject, $owned, $assoc );
				$this->notePairWatch( $keepWatch, $userId, $newSubject, $newTalk );
				$this->noteOwnedWatch( $ownedWatch, $userId, $newSubject, $newTalk, $owned, $assoc );
				continue;
			}
			$delete[] = $oldKey;
			$this->noteRelease( $release, $userId, $oldSubject, $owned, $assoc );
			if ( $newIn ) {
				$this->notePairWatch( $keepWatch, $userId, $newSubject, $newTalk );
			}
		}
		if ( $delete ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'categorywatch_member' )
				->where( $dbw->orExpr( $delete ) )
				->caller( __METHOD__ )
				->execute();
		}
		if ( $move ) {
			$dbw->newUpdateQueryBuilder()
				->update( 'categorywatch_member' )
				->set( [
					'cmw_namespace' => $newSubject->getNamespace(),
					'cmw_title' => $newSubject->getDBkey(),
				] )
				->where( $dbw->orExpr( $move ) )
				->caller( __METHOD__ )
				->execute();
		}
		foreach ( $release as $userId => $pages ) {
			$this->releaseOwnedPages( $this->userFactory->newFromId( $userId ), $pages );
		}
		foreach ( $ensure as $userId => $categories ) {
			$user = $this->userFactory->newFromId( $userId );
			foreach ( $categories as $category => $flags ) {
				$this->ensureBatch( $user, [ $newSubject ], $category );
				$dbw->newUpdateQueryBuilder()
					->update( 'categorywatch_member' )
					->set( [
						'cmw_owned' => $flags['owned'] ? 1 : 0,
						'cmw_assoc_owned' => $flags['assoc'] ? 1 : 0,
					] )
					->where( $this->reasonWhere( $user, $newSubject, $category ) )
					->caller( __METHOD__ )
					->execute();
			}
		}
		$this->addMissingPairWatches( $ownedWatch );
		foreach ( $leaked as $userId => $titles ) {
			$drop = [];
			foreach ( $titles as $key => $title ) {
				if ( !isset( $keepWatch[$userId][$key] ) ) {
					$drop[] = $title;
				}
			}
			if ( $drop ) {
				$this->store->removeWatchBatchForUser( $this->userFactory->newFromId( $userId ), $drop );
			}
		}
		$this->waitForReplicas();
		return $more;
	}

	/**
	 * @param Title[] $titles
	 * @param string[] $categoryKeys
	 * @return array<string,true> ns, title and category of pages that are members
	 */
	private function titlesInCategories( array $titles, array $categoryKeys ): array {
		$unique = [];
		foreach ( $titles as $title ) {
			$unique[$title->getNamespace() . "\0" . $title->getDBkey()] = $title;
		}
		if ( !$unique || !$categoryKeys ) {
			return [];
		}
		// Same domain as the other categorylinks reads. Unmapped, this is the
		// local primary. The move has committed, so a replica miss would drop
		// a reason that is still a member.
		$db = $this->dbProvider->getPrimaryDatabase( CategoryLinksTable::VIRTUAL_DOMAIN );
		$or = [];
		foreach ( $unique as $title ) {
			$or[] = $db->andExpr( [
				'page_namespace' => $title->getNamespace(),
				'page_title' => $title->getDBkey(),
			] );
		}
		$res = $db->newSelectQueryBuilder()
			->select( [ 'page_namespace', 'page_title', 'lt_title' ] )
			->from( 'categorylinks' )
			->join( 'page', null, 'cl_from = page_id' )
			->join( 'linktarget', null, 'cl_target_id = lt_id' )
			->where( [
				'lt_namespace' => NS_CATEGORY,
				'lt_title' => $categoryKeys,
				$db->orExpr( $or ),
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$present = [];
		foreach ( $res as $row ) {
			$present[(int)$row->page_namespace . "\0" . $row->page_title . "\0" . $row->lt_title] = true;
		}
		return $present;
	}

	/**
	 * @param array<string,true> $present
	 */
	private function titleInCategory( array $present, Title $title, string $category ): bool {
		return isset( $present[$title->getNamespace() . "\0" . $title->getDBkey() . "\0" . $category] );
	}

	/**
	 * @param Title $page
	 * @param string[] $categoryKeys
	 * @return array<string,true> user id and category of a reason already on this subject
	 */
	private function reasonKeysForTitle( Title $page, array $categoryKeys ): array {
		if ( !$categoryKeys ) {
			return [];
		}
		$res = $this->db()->newSelectQueryBuilder()
			->select( [ 'cmw_user', 'cmw_category' ] )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_namespace' => $page->getNamespace(),
				'cmw_title' => $page->getDBkey(),
				'cmw_category' => $categoryKeys,
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$keys = [];
		foreach ( $res as $row ) {
			$keys[(int)$row->cmw_user . "\0" . $row->cmw_category] = true;
		}
		return $keys;
	}

	/**
	 * @param array<int,array<string,array{ns:int,title:string,owned:int,assoc:int}>> &$release
	 */
	private function noteRelease(
		array &$release,
		int $userId,
		Title $page,
		bool $owned,
		bool $assoc
	): void {
		if ( !$owned && !$assoc ) {
			return;
		}
		$key = $page->getNamespace() . "\0" . $page->getDBkey();
		if ( !isset( $release[$userId][$key] ) ) {
			$release[$userId][$key] = [
				'ns' => $page->getNamespace(),
				'title' => $page->getDBkey(),
				'owned' => 0,
				'assoc' => 0,
			];
		}
		if ( $owned ) {
			$release[$userId][$key]['owned'] = 1;
		}
		if ( $assoc ) {
			$release[$userId][$key]['assoc'] = 1;
		}
	}

	/**
	 * @param array<int,array<string,Title>> &$keep
	 */
	private function notePairWatch( array &$keep, int $userId, Title $subject, ?Title $talk ): void {
		$keep[$userId][$subject->getNamespace() . "\0" . $subject->getDBkey()] = $subject;
		if ( $talk ) {
			$keep[$userId][$talk->getNamespace() . "\0" . $talk->getDBkey()] = $talk;
		}
	}

	/**
	 * Core copies a watch onto the new title even when that page is not the member.
	 *
	 * @param array<int,array<string,Title>> &$leaked
	 */
	private function noteLeakedWatch(
		array &$leaked,
		int $userId,
		Title $newSubject,
		?Title $newTalk,
		?Title $oldTalk,
		bool $owned,
		bool $assoc
	): void {
		if ( $owned ) {
			$key = $newSubject->getNamespace() . "\0" . $newSubject->getDBkey();
			$leaked[$userId][$key] = $newSubject;
		}
		if ( $assoc && $newTalk && ( !$oldTalk || !$newTalk->equals( $oldTalk ) ) ) {
			$key = $newTalk->getNamespace() . "\0" . $newTalk->getDBkey();
			$leaked[$userId][$key] = $newTalk;
		}
	}

	/**
	 * The moved row still says CategoryWatch owns the watch. Core usually
	 * copied it already; add it when this job runs without that copy.
	 *
	 * @param array<int,array<string,Title>> $owned
	 */
	private function addMissingPairWatches( array $owned ): void {
		foreach ( $owned as $userId => $titles ) {
			$user = $this->userFactory->newFromId( $userId );
			$missing = [];
			foreach ( $titles as $title ) {
				if (
					!$this->store->isWatched( $user, $title )
					&& $this->userCanRead( $user, $title )
				) {
					$missing[] = $title;
				}
			}
			if ( $missing ) {
				$this->store->addWatchBatchForUser( $user, $missing, $this->watchExpiry() );
			}
		}
	}

	/**
	 * @param array<int,array<string,Title>> &$owned
	 */
	private function noteOwnedWatch(
		array &$owned,
		int $userId,
		Title $subject,
		?Title $talk,
		bool $ownsSubject,
		bool $ownsTalk
	): void {
		if ( $ownsSubject ) {
			$owned[$userId][$subject->getNamespace() . "\0" . $subject->getDBkey()] = $subject;
		}
		if ( $ownsTalk && $talk ) {
			$owned[$userId][$talk->getNamespace() . "\0" . $talk->getDBkey()] = $talk;
		}
	}

	/**
	 * @param UserIdentity $user
	 * @param Title[] $pages
	 * @param string $categoryKey
	 */
	private function ensureBatch( UserIdentity $user, array $pages, string $categoryKey ): void {
		$rows = [];
		$this->collectEnsure( $user, $pages, $categoryKey, null, $rows );
		$this->insertReasonRows( $rows );
	}

	/**
	 * @param UserIdentity $user
	 * @param Title[] $pages
	 * @param string $categoryKey
	 * @param array<string,array{owned:bool,assoc:bool}>|null $known
	 *   Null loads the reason rows. An array is those rows already loaded.
	 * @param list<array<string,int|string>> &$rows
	 * @param array<string,true>|null $watchedKeys Live primary rows for this
	 *   user. Null reads them. An empty array means none of the targets are watched.
	 */
	private function collectEnsure(
		UserIdentity $user,
		array $pages,
		string $categoryKey,
		?array $known,
		array &$rows,
		?array $watchedKeys = null
	): void {
		$pages = $this->uniqueSubjects( $pages );
		if ( !$this->canWrite( $user ) || !$pages ) {
			return;
		}
		$existing = $known ?? $this->reasonFlagsForUser( $user, $pages, $categoryKey );

		$pending = [];
		$restore = [];
		foreach ( $pages as $page ) {
			if ( !$this->userCanRead( $user, $page ) ) {
				continue;
			}
			$key = $page->getNamespace() . "\0" . $page->getDBkey();
			if ( !isset( $existing[$key] ) ) {
				$pending[] = $page;
				continue;
			}
			// Expiry removes the watchlist row and does not run the unwatch
			// hooks. The reason stays, so put back a watch this extension made.
			$flags = $existing[$key];
			if ( $flags['owned'] || $flags['assoc'] ) {
				$restore[] = [ $page, $flags ];
			}
		}
		if ( !$pending && !$restore ) {
			return;
		}

		$targets = [];
		foreach ( array_merge( $pending, array_map( static fn ( $item ) => $item[0], $restore ) ) as $page ) {
			$targets[] = $page;
			$assoc = $this->readableTalk( $user, $page );
			if ( $assoc ) {
				$targets[] = $assoc;
			}
		}
		// loadWatchedItemsBatch() reads a replica and cannot be told to use
		// the primary. A miss is not "unwatched": it is stored as cmw_owned = 1
		// and later removes a watch the user added. An expired row stays out,
		// the same way that method filters it.
		if ( $watchedKeys === null ) {
			$watchedKeys = $this->liveWatchKeys( [ $user->getId() ], $targets )[$user->getId()] ?? [];
		}
		$toWatch = [];
		foreach ( $pending as $page ) {
			$key = $page->getNamespace() . "\0" . $page->getDBkey();
			$isWatched = isset( $watchedKeys[$key] );
			$assoc = $this->readableTalk( $user, $page );
			$assocWatched = false;
			if ( $assoc ) {
				$assocKey = $assoc->getNamespace() . "\0" . $assoc->getDBkey();
				$assocWatched = isset( $watchedKeys[$assocKey] );
			}
			if ( !$isWatched ) {
				$toWatch[] = $page;
			}
			if ( $assoc && !$assocWatched ) {
				$toWatch[] = $assoc;
			}
			$rows[] = $this->reasonWhere( $user, $page, $categoryKey ) + [
				'cmw_owned' => $isWatched ? 0 : 1,
				'cmw_assoc_owned' => ( $assoc && !$assocWatched ) ? 1 : 0,
			];
		}
		foreach ( $restore as [ $page, $flags ] ) {
			$key = $page->getNamespace() . "\0" . $page->getDBkey();
			if ( $flags['owned'] && !isset( $watchedKeys[$key] ) ) {
				$toWatch[] = $page;
			}
			$assoc = $this->readableTalk( $user, $page );
			if ( $flags['assoc'] && $assoc ) {
				$assocKey = $assoc->getNamespace() . "\0" . $assoc->getDBkey();
				if ( !isset( $watchedKeys[$assocKey] ) ) {
					$toWatch[] = $assoc;
				}
			}
		}
		if ( $toWatch ) {
			// null expiry leaves a past we_expiry in place; infinity clears it.
			$this->store->addWatchBatchForUser( $user, $toWatch, $this->watchExpiry() );
		}
	}

	/**
	 * Reason flags for one user and these subject pages.
	 *
	 * @param UserIdentity $user
	 * @param Title[] $pages
	 * @param string $categoryKey
	 * @return array<string,array{owned:bool,assoc:bool}>
	 */
	private function reasonFlagsForUser( UserIdentity $user, array $pages, string $categoryKey ): array {
		$dbw = $this->db();
		$orConds = [];
		foreach ( $pages as $page ) {
			$orConds[] = $dbw->andExpr( [
				'cmw_namespace' => $page->getNamespace(),
				'cmw_title' => $page->getDBkey(),
			] );
		}
		$existing = [];
		$res = $dbw->newSelectQueryBuilder()
			->select( [ 'cmw_namespace', 'cmw_title', 'cmw_owned', 'cmw_assoc_owned' ] )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_user' => $user->getId(),
				'cmw_category' => $categoryKey,
				$dbw->orExpr( $orConds ),
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $res as $row ) {
			$existing[(int)$row->cmw_namespace . "\0" . $row->cmw_title] = [
				'owned' => (int)$row->cmw_owned === 1,
				'assoc' => (int)$row->cmw_assoc_owned === 1,
			];
		}
		return $existing;
	}

	/**
	 * Reason flags for many users and one subject page. One read on the
	 * primary key (cmw_user, cmw_namespace, cmw_title, cmw_category).
	 *
	 * @param int[] $userIds
	 * @return array<int,array<string,array{owned:bool,assoc:bool}>>
	 */
	private function reasonFlagsForUsers( array $userIds, Title $subject, string $categoryKey ): array {
		$flags = [];
		foreach ( $userIds as $userId ) {
			$flags[$userId] = [];
		}
		if ( !$userIds ) {
			return $flags;
		}
		$key = $subject->getNamespace() . "\0" . $subject->getDBkey();
		$res = $this->db()->newSelectQueryBuilder()
			->select( [ 'cmw_user', 'cmw_owned', 'cmw_assoc_owned' ] )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_user' => $userIds,
				'cmw_namespace' => $subject->getNamespace(),
				'cmw_title' => $subject->getDBkey(),
				'cmw_category' => $categoryKey,
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $res as $row ) {
			$flags[(int)$row->cmw_user][$key] = [
				'owned' => (int)$row->cmw_owned === 1,
				'assoc' => (int)$row->cmw_assoc_owned === 1,
			];
		}
		return $flags;
	}

	/**
	 * @param list<array<string,int|string>> $rows
	 */
	private function insertReasonRows( array $rows ): void {
		if ( !$rows ) {
			return;
		}
		$this->db()->newInsertQueryBuilder()
			->insertInto( 'categorywatch_member' )
			->ignore()
			->rows( $rows )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * Drop one batch of reasons for this subject page.
	 *
	 * @return int|null Next user id, or null when the walk is finished.
	 */
	private function dropReasonForWatchers( Title $page, string $categoryKey, int $afterUserId ): ?int {
		$dbw = $this->db();
		$res = $dbw->newSelectQueryBuilder()
			->select( [ 'cmw_user', 'cmw_owned', 'cmw_assoc_owned' ] )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_namespace' => $page->getNamespace(),
				'cmw_title' => $page->getDBkey(),
				'cmw_category' => $categoryKey,
				$dbw->expr( 'cmw_user', '>', $afterUserId ),
			] )
			->orderBy( 'cmw_user' )
			->limit( self::BATCH_SIZE + 1 )
			->caller( __METHOD__ )
			->fetchResultSet();
		$users = [];
		foreach ( $res as $row ) {
			$users[] = $row;
		}
		if ( !$users ) {
			return null;
		}
		$continueAfterUserId = null;
		if ( count( $users ) > self::BATCH_SIZE ) {
			$users = array_slice( $users, 0, self::BATCH_SIZE );
			$continueAfterUserId = (int)$users[self::BATCH_SIZE - 1]->cmw_user;
		}
		$ids = [];
		$flags = [];
		foreach ( $users as $row ) {
			$id = (int)$row->cmw_user;
			$ids[] = $id;
			$flags[$id] = [
				'owned' => (int)$row->cmw_owned === 1,
				'assoc' => (int)$row->cmw_assoc_owned === 1,
			];
		}
		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'categorywatch_member' )
			->where( [
				'cmw_namespace' => $page->getNamespace(),
				'cmw_title' => $page->getDBkey(),
				'cmw_category' => $categoryKey,
				'cmw_user' => $ids,
			] )
			->caller( __METHOD__ )
			->execute();

		$touch = [];
		foreach ( $flags as $id => $flag ) {
			if ( $flag['owned'] || $flag['assoc'] ) {
				$touch[] = $id;
			}
		}
		$handoff = [];
		if ( $touch ) {
			$other = $dbw->newSelectQueryBuilder()
				->select( [ 'cmw_user', 'cmw_category' ] )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user' => $touch,
					'cmw_namespace' => $page->getNamespace(),
					'cmw_title' => $page->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $other as $row ) {
				$id = (int)$row->cmw_user;
				if ( !isset( $handoff[$id] ) ) {
					$handoff[$id] = $row->cmw_category;
				}
			}
		}
		foreach ( $touch as $id ) {
			$user = $this->userFactory->newFromId( $id );
			if ( isset( $handoff[$id] ) ) {
				$set = [];
				if ( $flags[$id]['owned'] ) {
					$set['cmw_owned'] = 1;
				}
				if ( $flags[$id]['assoc'] ) {
					$set['cmw_assoc_owned'] = 1;
				}
				$dbw->newUpdateQueryBuilder()
					->update( 'categorywatch_member' )
					->set( $set )
					->where( $this->reasonWhere( $user, $page, $handoff[$id] ) )
					->caller( __METHOD__ )
					->execute();
				continue;
			}
			$targets = $this->titlesToUnwatch( $page, $flags[$id]['owned'], $flags[$id]['assoc'] );
			if ( $targets ) {
				$this->store->removeWatchBatchForUser( $user, $targets );
			}
		}
		return $continueAfterUserId;
	}

	/**
	 * @return Title[]
	 */
	private function titlesToUnwatch( Title $page, bool $owned, bool $assocOwned ): array {
		$titles = [];
		if ( $owned ) {
			$titles[] = $page;
		}
		if ( $assocOwned ) {
			$assoc = $this->associatedTitle( $page );
			if ( $assoc ) {
				$titles[] = $assoc;
			}
		}
		return $titles;
	}

	/**
	 * Preference watchers of a category with wl_user > $afterUserId, ordered.
	 * Join user_properties so a sparse preference does not scan the whole watchlist in PHP.
	 * Match UserOptionsLookup::getBoolOption: when the site default is on, users
	 * without a user_properties row count; an explicit off row does not.
	 * Read from a replica caught up to the primary. A miss after that wait
	 * would skip a watcher, so the caller retries the job instead.
	 *
	 * @return UserIdentity[]|null null when the replica did not catch up
	 */
	private function watchersWithOptionAfter(
		Title $category,
		int $afterUserId,
		int $limit
	): ?array {
		$db = $this->caughtUpReplica();
		if ( $db === null ) {
			return null;
		}
		$defaultOn = $this->optionIsOn(
			$this->userOptionsLookup->getDefaultOption( 'categorywatch-page-watch' )
		);
		$query = $db->newSelectQueryBuilder()
			->select( 'wl_user' )
			->from( 'watchlist' )
			->where( [
				'wl_namespace' => $category->getNamespace(),
				'wl_title' => $category->getDBkey(),
				$db->expr( 'wl_user', '>', $afterUserId ),
			] )
			->orderBy( 'wl_user' )
			->limit( $limit )
			->caller( __METHOD__ );
		if ( $defaultOn ) {
			$query->leftJoin( 'user_properties', null, [
				'up_user = wl_user',
				'up_property' => 'categorywatch-page-watch',
			] );
			$query->andWhere(
				$db->expr( 'up_value', '=', null )->or( 'up_value', '=', '1' )
			);
		} else {
			$query->join( 'user_properties', null, [
				'up_user = wl_user',
				'up_property' => 'categorywatch-page-watch',
				'up_value' => '1',
			] );
		}
		$this->excludeExpiredWatches( $query, $db );
		$this->excludeOwnedCategoryWatches( $query, $db );
		$users = [];
		foreach ( $query->fetchFieldValues() as $id ) {
			$users[] = $this->userFactory->newFromId( (int)$id );
		}
		return $users;
	}

	/**
	 * Live watchlist rows on the primary, keyed by user id and then
	 * namespace and title. One query for the whole batch.
	 *
	 * @param int[] $userIds
	 * @param Title[] $targets
	 * @return array<int,array<string,true>>
	 */
	private function liveWatchKeys( array $userIds, array $targets ): array {
		$keys = [];
		foreach ( $userIds as $userId ) {
			$keys[(int)$userId] = [];
		}
		if ( !$keys || !$targets ) {
			return $keys;
		}
		$db = $this->db();
		$or = [];
		$seen = [];
		foreach ( $targets as $target ) {
			$sig = $target->getNamespace() . "\0" . $target->getDBkey();
			if ( isset( $seen[$sig] ) ) {
				continue;
			}
			$seen[$sig] = true;
			$or[] = $db->andExpr( [
				'wl_namespace' => $target->getNamespace(),
				'wl_title' => $target->getDBkey(),
			] );
		}
		$query = $db->newSelectQueryBuilder()
			->select( [ 'wl_user', 'wl_namespace', 'wl_title' ] )
			->from( 'watchlist' )
			->where( [
				'wl_user' => array_keys( $keys ),
				$db->orExpr( $or ),
			] )
			->caller( __METHOD__ );
		$this->excludeExpiredWatches( $query, $db );
		foreach ( $query->fetchResultSet() as $row ) {
			$keys[(int)$row->wl_user][(int)$row->wl_namespace . "\0" . $row->wl_title] = true;
		}
		return $keys;
	}

	/**
	 * Same filter as WatchedItemStore::modifyQueryBuilderForExpiry().
	 * That helper is private, so the predicate is copied here.
	 */
	private function excludeExpiredWatches( SelectQueryBuilder $queryBuilder, IReadableDatabase $db ): void {
		if ( !$this->watchlistExpiry ) {
			return;
		}
		$queryBuilder->where( $db->expr( 'we_expiry', '=', null )->or( 'we_expiry', '>', $db->timestamp() ) );
		$queryBuilder->leftJoin( 'watchlist_expiry', null, 'wl_id = we_item' );
	}

	/**
	 * Live category watch on the primary. countWatchers() reads a replica, and
	 * a miss there drops the membership change for good.
	 */
	private function categoryHasLiveWatcher( Title $category ): bool {
		$db = $this->db();
		$query = $db->newSelectQueryBuilder()
			->select( 'wl_id' )
			->from( 'watchlist' )
			->where( [
				'wl_namespace' => $category->getNamespace(),
				'wl_title' => $category->getDBkey(),
			] )
			->limit( 1 )
			->caller( __METHOD__ );
		$this->excludeExpiredWatches( $query, $db );
		$this->excludeOwnedCategoryWatches( $query, $db );
		return $query->fetchField() !== false;
	}

	/**
	 * @param string $categoryKey
	 * @param array{type:string,sortkey:string,from:int} $cursor
	 * @return array{0:Title[],1:?array{type:string,sortkey:string,from:int}}
	 */
	private function memberBatch( string $categoryKey, array $cursor ): array {
		$type = $cursor['type'] !== '' ? $cursor['type'] : self::CL_TYPES[0];
		$sortkey = $cursor['type'] !== '' ? $cursor['sortkey'] : '';
		$from = $cursor['type'] !== '' ? (int)$cursor['from'] : 0;
		$members = [];
		$db = $this->caughtUpReplica( CategoryLinksTable::VIRTUAL_DOMAIN )
			?? $this->dbProvider->getPrimaryDatabase( CategoryLinksTable::VIRTUAL_DOMAIN );
		while ( true ) {
			$room = self::BATCH_SIZE - count( $members );
			$query = $db->newSelectQueryBuilder()
				->select( [ 'page_namespace', 'page_title', 'cl_sortkey', 'cl_from' ] )
				->from( 'categorylinks' )
				->join( 'page', null, [ 'cl_from = page_id' ] )
				->join( 'linktarget', null, 'cl_target_id = lt_id' )
				->where( [
					'lt_title' => $categoryKey,
					'lt_namespace' => NS_CATEGORY,
					'cl_type' => $type,
				] )
				->orderBy( [ 'cl_sortkey', 'cl_from' ] )
				->limit( $room + 1 )
				->useIndex( [ 'categorylinks' => 'cl_sortkey_id' ] )
				->caller( __METHOD__ );
			if ( $sortkey !== '' || $from !== 0 ) {
				$query->andWhere( $db->buildComparison( '>', [
					'cl_sortkey' => $sortkey,
					'cl_from' => $from,
				] ) );
			}
			$lastSortkey = null;
			$lastFrom = null;
			foreach ( $query->fetchResultSet() as $row ) {
				if ( count( $members ) === self::BATCH_SIZE ) {
					return [ $members, [
						'type' => $type,
						'sortkey' => (string)$lastSortkey,
						'from' => (int)$lastFrom,
					] ];
				}
				$members[] = Title::makeTitle( (int)$row->page_namespace, $row->page_title );
				$lastSortkey = $row->cl_sortkey;
				$lastFrom = $row->cl_from;
			}
			$nextType = $this->nextClType( $type );
			if ( $nextType === null ) {
				return [ $members, null ];
			}
			if ( count( $members ) === self::BATCH_SIZE ) {
				return [ $members, [
					'type' => $nextType,
					'sortkey' => '',
					'from' => 0,
				] ];
			}
			$type = $nextType;
			$sortkey = '';
			$from = 0;
		}
	}

	private function nextClType( string $type ): ?string {
		$index = array_search( $type, self::CL_TYPES, true );
		if ( $index === false || !isset( self::CL_TYPES[$index + 1] ) ) {
			return null;
		}
		return self::CL_TYPES[$index + 1];
	}

	private function queueMemberChange( Category $cat, WikiPage $page, string $action ): void {
		$category = $cat->getTitle();
		if ( !$category || $this->readOnlyMode->isReadOnly() ) {
			return;
		}
		$title = $page->getTitle();
		$subject = $this->subjectTitle( $title );
		// No live watch means no Echo audience and nothing to add.
		// The check is the one primary read: a replica miss here would drop
		// the change for good.
		if ( !$this->categoryHasLiveWatcher( $category ) ) {
			return;
		}
		$this->enqueueNotify( $action === 'remove' ? 'categorywatch-remove' : 'categorywatch-add', $category, $page );
		// Echo needs every category watcher. The member-list job writes a
		// cursor on the save path, so it runs only when a watcher has the
		// preference or a reason row still has to be cleared.
		if ( !$this->memberListNeedsUpdate( $category, $subject, $action ) ) {
			return;
		}
		$this->resetMemberSync( $subject, $category->getDBkey() );
		$this->enqueueMemberChange( $subject, $category->getDBkey() );
	}

	/**
	 * True when this membership change can add or remove a derived watch.
	 * The site default counts every live watcher. An explicit opt-in is one
	 * indexed lookup from this category's watchlist, not a scan of every user.
	 */
	private function memberListNeedsUpdate( Title $category, Title $subject, string $action ): bool {
		$key = $category->getDBkey();
		if ( $action !== 'add' ) {
			if ( $this->hasMemberReasons( $subject, $key ) ) {
				return true;
			}
			// An in-flight add still has the cursor. Reset it or that job
			// keeps watching a page that has left the category.
			if ( $this->memberSyncState( $subject, $key ) !== null ) {
				return true;
			}
		}
		if ( $this->optionIsOn( $this->userOptionsLookup->getDefaultOption( 'categorywatch-page-watch' ) ) ) {
			return true;
		}
		return $this->categoryHasExplicitPreferenceWatcher( $category );
	}

	private function categoryHasExplicitPreferenceWatcher( Title $category ): bool {
		$db = $this->db();
		$query = $db->newSelectQueryBuilder()
			->select( 'wl_user' )
			->from( 'watchlist' )
			->join( 'user_properties', null, [
				'up_user = wl_user',
				'up_property' => 'categorywatch-page-watch',
				'up_value' => '1',
			] )
			->where( [
				'wl_namespace' => $category->getNamespace(),
				'wl_title' => $category->getDBkey(),
			] )
			->limit( 1 )
			->caller( __METHOD__ );
		$this->excludeExpiredWatches( $query, $db );
		$this->excludeOwnedCategoryWatches( $query, $db );
		return $query->fetchField() !== false;
	}

	/**
	 * The extension created this user's watch of the category page.
	 */
	private function categoryWatchIsOwned( UserIdentity $user, Title $category ): bool {
		return $this->ownedCategoryTitles( $user, [ $category->getDBkey() ] ) !== [];
	}

	/**
	 * Category dbkeys whose watchlist row this extension created.
	 *
	 * @param UserIdentity $user
	 * @param string[] $titles
	 * @return array<string,true>
	 */
	private function ownedCategoryTitles( UserIdentity $user, array $titles ): array {
		if ( !$titles ) {
			return [];
		}
		$owned = [];
		$rows = $this->db()->newSelectQueryBuilder()
			->select( 'cmw_title' )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_user' => $user->getId(),
				'cmw_namespace' => NS_CATEGORY,
				'cmw_title' => $titles,
				'cmw_owned' => 1,
			] )
			->caller( __METHOD__ )
			->fetchFieldValues();
		foreach ( $rows as $title ) {
			$owned[$title] = true;
		}
		return $owned;
	}

	/**
	 * Drop watchlist rows for category pages this extension added.
	 * Those rows are member watches. A category the user chose has no
	 * cmw_owned = 1 row, or the row says 0, and stays in the query.
	 */
	private function excludeOwnedCategoryWatches( SelectQueryBuilder $query, IReadableDatabase $db ): void {
		$query->where(
			'NOT EXISTS (' . $db->newSelectQueryBuilder()
				->select( '1' )
				->from( 'categorywatch_member' )
				->where( [
					'cmw_user = wl_user',
					'cmw_namespace' => NS_CATEGORY,
					'cmw_title = wl_title',
					'cmw_owned' => 1,
				] )
				->caller( __METHOD__ )
				->getSQL() . ')'
		);
	}

	private function hasMemberReasons( Title $page, string $categoryKey ): bool {
		return (bool)$this->db()->newSelectQueryBuilder()
			->select( 'cmw_user' )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_namespace' => $page->getNamespace(),
				'cmw_title' => $page->getDBkey(),
				'cmw_category' => $categoryKey,
			] )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchField();
	}

	private function hasRowsForTitleMove( Title $old, Title $new ): bool {
		$oldSubject = $this->subjectTitle( $old );
		$newSubject = $this->subjectTitle( $new );
		if ( $oldSubject->equals( $newSubject ) ) {
			return false;
		}
		// Rows are stored on the subject. A talk-page move does not match the
		// talk title, and the job only rewrites rows of the old subject.
		return (bool)$this->db()->newSelectQueryBuilder()
			->select( 'cmw_user' )
			->from( 'categorywatch_member' )
			->where( [
				'cmw_namespace' => $oldSubject->getNamespace(),
				'cmw_title' => $oldSubject->getDBkey(),
			] )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * Watch one batch of preference users for the subject page.
	 *
	 * @return int|null|false Next user id, null when finished, false when the replica did not catch up
	 */
	private function addWatchersBatch( Title $subject, string $categoryKey, int $afterUserId ) {
		$category = Title::makeTitle( NS_CATEGORY, $categoryKey );
		$users = $this->watchersWithOptionAfter( $category, $afterUserId, self::BATCH_SIZE + 1 );
		if ( $users === null ) {
			return false;
		}
		if ( !$users ) {
			return null;
		}
		$continueAfterUserId = null;
		if ( count( $users ) > self::BATCH_SIZE ) {
			$users = array_slice( $users, 0, self::BATCH_SIZE );
			$continueAfterUserId = $users[self::BATCH_SIZE - 1]->getId();
		}
		$this->waitForReplicas();
		// The store watches one user at a time. Whether those rows already
		// exist is one primary read for the batch. The reason rows are one
		// read and one insert.
		$userIds = [];
		foreach ( $users as $user ) {
			if (
				$this->canWrite( $user )
				&& $this->permissionManager->userHasRight( $user, 'categorywatch-watch-pages' )
			) {
				$userIds[] = $user->getId();
			}
		}
		$known = $this->reasonFlagsForUsers( $userIds, $subject, $categoryKey );
		$targets = [ $subject ];
		$assoc = $this->associatedTitle( $subject );
		if ( $assoc ) {
			$targets[] = $assoc;
		}
		$watchedByUser = $this->liveWatchKeys( $userIds, $targets );
		$rows = [];
		foreach ( $users as $user ) {
			$id = $user->getId();
			if ( !isset( $watchedByUser[$id] ) ) {
				continue;
			}
			$this->collectEnsure(
				$user,
				[ $subject ],
				$categoryKey,
				$known[$id] ?? [],
				$rows,
				$watchedByUser[$id] ?? []
			);
		}
		$this->insertReasonRows( $rows );
		$this->waitForReplicas();
		return $continueAfterUserId;
	}

	/**
	 * True when categorylinks lists the subject page or its talk page.
	 */
	private function pairInCategory( IReadableDatabase $db, Title $subject, string $categoryKey ): bool {
		$or = [
			$db->andExpr( [
				'page_namespace' => $subject->getNamespace(),
				'page_title' => $subject->getDBkey(),
			] ),
		];
		$assoc = $this->associatedTitle( $subject );
		if ( $assoc ) {
			$or[] = $db->andExpr( [
				'page_namespace' => $assoc->getNamespace(),
				'page_title' => $assoc->getDBkey(),
			] );
		}
		return (bool)$db->newSelectQueryBuilder()
			->select( 'cl_from' )
			->from( 'categorylinks' )
			->join( 'page', null, 'cl_from = page_id' )
			->join( 'linktarget', null, 'cl_target_id = lt_id' )
			->where( [
				'lt_namespace' => NS_CATEGORY,
				'lt_title' => $categoryKey,
				$db->orExpr( $or ),
			] )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * @param Title[] $pages
	 * @return Title[]
	 */
	private function uniqueSubjects( array $pages ): array {
		$out = [];
		foreach ( $pages as $page ) {
			$subject = $this->subjectTitle( $page );
			$out[$subject->getNamespace() . "\0" . $subject->getDBkey()] = $subject;
		}
		return array_values( $out );
	}

	private function resetMemberSync( Title $subject, string $categoryKey ): void {
		$dbw = $this->db();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'categorywatch_member_sync' )
			->row( [
				'cms_namespace' => $subject->getNamespace(),
				'cms_title' => $subject->getDBkey(),
				'cms_category' => $categoryKey,
				'cms_generation' => 1,
				'cms_after_user' => 0,
			] )
			->onDuplicateKeyUpdate()
			->uniqueIndexFields( [ 'cms_namespace', 'cms_title', 'cms_category' ] )
			->set( [
				'cms_generation' => new RawSQLValue( 'cms_generation + 1' ),
				'cms_after_user' => 0,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * @return array{generation:int,after:int}|null
	 */
	private function memberSyncState( Title $subject, string $categoryKey ): ?array {
		$row = $this->db()->newSelectQueryBuilder()
			->select( [ 'cms_generation', 'cms_after_user' ] )
			->from( 'categorywatch_member_sync' )
			->where( [
				'cms_namespace' => $subject->getNamespace(),
				'cms_title' => $subject->getDBkey(),
				'cms_category' => $categoryKey,
			] )
			->caller( __METHOD__ )
			->fetchRow();
		if ( $row === false ) {
			return null;
		}
		return [
			'generation' => (int)$row->cms_generation,
			'after' => (int)$row->cms_after_user,
		];
	}

	private function saveMemberSyncCursor(
		Title $subject,
		string $categoryKey,
		int $generation,
		int $afterUser
	): bool {
		$dbw = $this->db();
		$dbw->newUpdateQueryBuilder()
			->update( 'categorywatch_member_sync' )
			->set( [ 'cms_after_user' => $afterUser ] )
			->where( [
				'cms_namespace' => $subject->getNamespace(),
				'cms_title' => $subject->getDBkey(),
				'cms_category' => $categoryKey,
				'cms_generation' => $generation,
			] )
			->caller( __METHOD__ )
			->execute();
		if ( $dbw->affectedRows() > 0 ) {
			return true;
		}
		$state = $this->memberSyncState( $subject, $categoryKey );
		return $state !== null && $state['generation'] === $generation;
	}

	private function deleteMemberSync( Title $subject, string $categoryKey, int $generation ): void {
		$this->db()->newDeleteQueryBuilder()
			->deleteFrom( 'categorywatch_member_sync' )
			->where( [
				'cms_namespace' => $subject->getNamespace(),
				'cms_title' => $subject->getDBkey(),
				'cms_category' => $categoryKey,
				'cms_generation' => $generation,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	private function enqueueNotify( string $type, Title $category, WikiPage $page ): void {
		$revision = $page->getRevisionRecord();
		$agent = $this->publicAgent( $revision );
		$title = $page->getTitle();
		$params = [
			'type' => $type,
			'category' => $category->getDBkey(),
			'pageNamespace' => $title->getNamespace(),
			'pageTitle' => $title->getDBkey(),
			'pageId' => $page->getId(),
			'revId' => $revision ? $revision->getId() : 0,
		];
		if ( $agent && $agent->isRegistered() ) {
			$params['agentId'] = $agent->getId();
		} elseif ( $agent ) {
			$params['agentName'] = $agent->getName();
		}
		$this->enqueueJob( 'categoryWatchNotify', $params, $title );
	}

	/**
	 * Replica at the primary position. Null when the wait times out.
	 *
	 * With no streaming replica, getReplicaDatabase() is the primary. A
	 * binary log still makes getPrimaryPos() return a position, and
	 * primaryPosWait() on that same server returns -1 or null. Core skips
	 * the wait unless the load balancer has streaming replicas.
	 * Otherwise this is LoadBalancer::waitForPrimaryPos(), including its
	 * timeout and the immediate return when the connection is the writer.
	 */
	private function caughtUpReplica( string|false $domain = false ): ?IReadableDatabase {
		$lb = $this->dbProvider->getLoadBalancer( $domain );
		$replica = $this->dbProvider->getReplicaDatabase( $domain );
		if ( !$lb->hasStreamingReplicaServers() ) {
			return $replica;
		}
		if ( !$replica instanceof IDatabase || !$lb->waitForPrimaryPos( $replica ) ) {
			return null;
		}
		return $replica;
	}

	/**
	 * @return array{generation:int,cursor:array{type:string,sortkey:string,from:int}}|null
	 */
	private function reconcileState( UserIdentity $user, Title $category ): ?array {
		$row = $this->db()->newSelectQueryBuilder()
			->select( [ 'cmr_generation', 'cmr_type', 'cmr_sortkey', 'cmr_from' ] )
			->from( 'categorywatch_reconcile' )
			->where( [
				'cmr_user' => $user->getId(),
				'cmr_category' => $category->getDBkey(),
			] )
			->caller( __METHOD__ )
			->fetchRow();
		if ( $row === false ) {
			return null;
		}
		return [
			'generation' => (int)$row->cmr_generation,
			'cursor' => [
				'type' => (string)$row->cmr_type,
				'sortkey' => (string)$row->cmr_sortkey,
				'from' => (int)$row->cmr_from,
			],
		];
	}

	/**
	 * @param UserIdentity $user
	 * @param Title $category
	 * @param int $generation
	 * @param array{type:string,sortkey:string,from:int} $cursor
	 */
	private function saveCursor(
		UserIdentity $user,
		Title $category,
		int $generation,
		array $cursor
	): bool {
		$dbw = $this->db();
		$dbw->newUpdateQueryBuilder()
			->update( 'categorywatch_reconcile' )
			->set( [
				'cmr_type' => $cursor['type'],
				'cmr_sortkey' => $cursor['sortkey'],
				'cmr_from' => $cursor['from'],
			] )
			->where( [
				'cmr_user' => $user->getId(),
				'cmr_category' => $category->getDBkey(),
				'cmr_generation' => $generation,
			] )
			->caller( __METHOD__ )
			->execute();
		if ( $dbw->affectedRows() > 0 ) {
			return true;
		}
		$state = $this->reconcileState( $user, $category );
		return $state !== null && $state['generation'] === $generation;
	}

	private function deleteReconcile( UserIdentity $user, Title $category, int $generation ): void {
		$this->db()->newDeleteQueryBuilder()
			->deleteFrom( 'categorywatch_reconcile' )
			->where( [
				'cmr_user' => $user->getId(),
				'cmr_category' => $category->getDBkey(),
				'cmr_generation' => $generation,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * @param array{type:string,sortkey:string,from:int} $left
	 * @param array{type:string,sortkey:string,from:int} $right
	 */
	private function sameCursor( array $left, array $right ): bool {
		return $left['type'] === $right['type']
			&& $left['sortkey'] === $right['sortkey']
			&& (int)$left['from'] === (int)$right['from'];
	}

	private function enqueueReconcile( UserIdentity $user, Title $category ): void {
		$this->enqueueJob(
			'categoryWatchSyncCategory',
			[
				'userId' => $user->getId(),
				'category' => $category->getDBkey(),
			],
			$category
		);
	}

	private function enqueueMemberChange( Title $page, string $categoryKey ): void {
		$this->enqueueJob(
			'categoryWatchMemberChange',
			[
				'category' => $categoryKey,
				'pageNamespace' => $page->getNamespace(),
				'pageTitle' => $page->getDBkey(),
			],
			$page
		);
	}

	/**
	 * @param callable():(bool|null) $step true when finished, false when the
	 *   job must be tried again, null when another batch is ready
	 * @param callable():void $again
	 */
	private function runForAWhile( callable $step, callable $again ): bool {
		$deadline = microtime( true ) + self::BATCH_SECONDS;
		while ( true ) {
			$result = $step();
			if ( $result !== null ) {
				return $result;
			}
			// The next batch must see this batch's writes, including on replicas.
			$this->waitForReplicas();
			if ( microtime( true ) >= $deadline ) {
				$again();
				return true;
			}
		}
	}

	private function enqueueJob( string $type, array $params, PageReference $page ): void {
		$job = new JobSpecification(
			$type,
			$params,
			[ 'removeDuplicates' => true ],
			$page
		);
		// CLI lazyPush calls push immediately, on a separate autocommit
		// connection. The cursor is on the local primary. categorylinks may
		// live on virtual-links, and CategoryAfterPageAdded runs before that
		// transaction commits. Wait for both. On one database the inner
		// callback runs as soon as the outer one does.
		$links = $this->dbProvider->getPrimaryDatabase( CategoryLinksTable::VIRTUAL_DOMAIN );
		$fname = __METHOD__;
		$this->db()->onTransactionCommitOrIdle(
			function () use ( $job, $links, $fname ) {
				$links->onTransactionCommitOrIdle(
					function () use ( $job ) {
						$this->jobQueueGroup->lazyPush( $job );
					},
					$fname
				);
			},
			$fname
		);
	}

	private function reasonWhere( UserIdentity $user, Title $page, string $categoryKey ): array {
		return [
			'cmw_user' => $user->getId(),
			'cmw_namespace' => $page->getNamespace(),
			'cmw_title' => $page->getDBkey(),
			'cmw_category' => $categoryKey,
		];
	}

	private function publicAgent( ?RevisionRecord $revision ): ?UserIdentity {
		$user = $revision?->getUser( RevisionRecord::FOR_PUBLIC );
		if ( !$user || ( !$user->isRegistered() && !IPUtils::isValid( $user->getName() ) ) ) {
			return null;
		}
		return $user;
	}

	private function canWrite( UserIdentity $user ): bool {
		return $user->isRegistered() && !$this->readOnlyMode->isReadOnly();
	}

	private function watchExpiry(): ?string {
		return $this->watchlistExpiry ? 'infinity' : null;
	}

	private function db(): IDatabase {
		return $this->dbProvider->getPrimaryDatabase();
	}

	private function waitForReplicas(): void {
		$ticket = $this->dbProvider->getEmptyTransactionTicket( __METHOD__ );
		$this->dbProvider->commitAndWaitForReplication( __METHOD__, $ticket );
	}
}
