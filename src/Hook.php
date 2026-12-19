<?php

namespace CategoryWatch;

use Iterator;
use MediaWiki\Actions\Hook\UnwatchArticleCompleteHook;
use MediaWiki\Actions\Hook\UnwatchArticleHook;
use MediaWiki\Actions\Hook\WatchArticleCompleteHook;
use MediaWiki\Actions\Hook\WatchArticleHook;
use MediaWiki\Category\Category;
use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\Hook\PageMoveCompleteHook;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\Hook\CategoryAfterPageAddedHook;
use MediaWiki\Page\Hook\CategoryAfterPageRemovedHook;
use MediaWiki\Preferences\Hook\GetPreferencesHook;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Status\Status;
use MediaWiki\Storage\Hook\PageSaveCompleteHook;
use MediaWiki\Title\Title;
use MediaWiki\User\Options\Hook\SaveUserOptionsHook;
use MediaWiki\User\Options\UserOptionsLookup;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use WikiPage;

/**
 * Hooks for CategoryWatch.
 *
 * Echo hook methods stay off the core interfaces: Echo is optional, and this
 * class must load when it is not installed. {@see self::userLocater} stays
 * static because Echo calls it by name.
 *
 * @license GPL-2.0-or-later
 * @author Mark A. Hershberger <mah@nichework.com>
 */
class Hook implements
	CategoryAfterPageAddedHook,
	CategoryAfterPageRemovedHook,
	GetPreferencesHook,
	PageMoveCompleteHook,
	PageSaveCompleteHook,
	SaveUserOptionsHook,
	UnwatchArticleCompleteHook,
	UnwatchArticleHook,
	WatchArticleCompleteHook,
	WatchArticleHook
{

	private UserOptionsLookup $userOptionsLookup;
	private MemberWatch $memberWatch;

	/**
	 * Expiry seen in WatchArticle, applied in WatchArticleComplete.
	 * The watch row does not exist yet, and a later handler can still abort.
	 *
	 * @var array<string,string|null>
	 */
	private array $pendingCategoryExpiry = [];

	public function __construct(
		UserOptionsLookup $userOptionsLookup,
		MemberWatch $memberWatch
	) {
		$this->userOptionsLookup = $userOptionsLookup;
		$this->memberWatch = $memberWatch;
	}

	/**
	 * Explain bundling
	 *
	 * @param Event $event to bundle
	 * @param string &$bundleString to use
	 */
	public function onEchoGetBundleRules( Event $event, &$bundleString ) {
		switch ( $event->getType() ) {
			case 'categorywatch-add':
			case 'categorywatch-remove':
				// One bundle per category. Adds and removes of that category
				// stay together. Echo's own page bundles use the same shape.
				$bundleString = 'categorywatch';
				$title = $event->getTitle();
				if ( $title ) {
					$bundleString .= '-' . $title->getNamespace() . '-' . $title->getDBkey();
				}
				break;
		}
	}

	/**
	 * Define the CategoryWatch notifications
	 *
	 * @param array &$notifications assoc array of notification types
	 * @param array &$notificationCategories assoc array describing
	 *        categories
	 * @param array &$icons assoc array of icons we define
	 */
	public function onBeforeCreateEchoEvent(
		array &$notifications, array &$notificationCategories, array &$icons
	) {
		$icons['categorywatch']['path'] = 'CategoryWatch/assets/catwatch.svg';

		$notifications['categorywatch-add'] = [
			'bundle' => [
				'web' => true,
				'email' => true,
				'expandable' => true,
			],
			'title-message' => 'categorywatch-add-title',
			'category' => 'categorywatch',
			'group' => 'neutral',
			'user-locators' => [ 'CategoryWatch\\Hook::userLocater' ],
			'user-filters' => [ 'CategoryWatch\\Hook::userFilter' ],
			'presentation-model' => 'CategoryWatch\\EchoEventPresentationModel',
		];

		$notifications['categorywatch-remove'] = [
			'bundle' => [
				'web' => true,
				'email' => true,
				'expandable' => true,
			],
			'title-message' => 'categorywatch-remove-title',
			'category' => 'categorywatch',
			'group' => 'neutral',
			'user-locators' => [ 'CategoryWatch\\Hook::userLocater' ],
			'user-filters' => [ 'CategoryWatch\\Hook::userFilter' ],
			'presentation-model' => 'CategoryWatch\\EchoEventPresentationModel',
		];

		$notificationCategories['categorywatch'] = [
			'priority' => 2,
			'tooltip' => 'echo-pref-tooltip-categorywatch'
		];
	}

	/**
	 * Hook for page being added to a category.
	 *
	 * @param Category $cat that page is being add to
	 * @param WikiPage $page that is being added
	 */
	public function onCategoryAfterPageAdded( $cat, $page ) {
		$this->memberWatch->queuePageAdded( $cat, $page );
	}

	/**
	 * Preferences for catwatch
	 *
	 * @param User $user User whose preferences are being modified
	 * @param array &$preferences Preferences description array, to be fed to an HTMLForm object
	 * @see https://www.mediawiki.org/wiki/Manual:Hooks/GetPreferences
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 */
	public function onGetPreferences( $user, &$preferences ) {
		if ( !$this->memberWatch->userMayWatchPages( $user ) ) {
			return;
		}
		$preferences['categorywatch-page-watch'] = [
			'type' => 'toggle',
			'label-message' => 'categorywatch-page-watch-pref',
			'section' => 'watchlist/advancedwatchlist'
		];
	}

	/**
	 * Hook for page being taken out of a category.
	 *
	 * @param Category $cat that page is being removed from
	 * @param WikiPage $page that is being removed
	 * @param int $pageID Page ID that this happened in.
	 * @see https://www.mediawiki.org/wiki/Special:MyLanguage/Manual:Hooks/CategoryAfterPageRemoved
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 */
	public function onCategoryAfterPageRemoved( $cat, $page, $pageID ) {
		$this->memberWatch->queuePageRemoved( $cat, $page );
	}

	/**
	 * @param WikiPage $wikiPage
	 * @param UserIdentity $user
	 * @param string $summary
	 * @param int $flags
	 * @param RevisionRecord $revisionRecord
	 * @param \MediaWiki\Storage\EditResult $editResult
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 */
	public function onPageSaveComplete(
		$wikiPage,
		$user,
		$summary,
		$flags,
		$revisionRecord,
		$editResult
	) {
		// JobQueueDB cannot wait for a future expiry. This atomic section only
		// queues one job, with the same probability as core's watchlistExpiry.
		// Due rows are read in that job.
		$this->memberWatch->queueExpiredCategoryFallback();
	}

	/**
	 * @param UserIdentity $user
	 * @param WikiPage $page
	 * @param Status &$status
	 * @param string|null $expiry
	 */
	public function onWatchArticle( $user, $page, &$status, $expiry ) {
		// The hook receives the clicked page. Core watches the subject and the
		// talk page together, so Category talk is the same category watch.
		// The watch row is written only if every handler continues, so the
		// expiry is stored here and applied in WatchArticleComplete.
		$title = $page->getTitle()->getSubjectPage();
		if ( $title->getNamespace() !== NS_CATEGORY ) {
			return;
		}
		$this->pendingCategoryExpiry[$this->categoryExpiryKey( $user, $title )] = $expiry;
	}

	/**
	 * @param UserIdentity $user
	 * @param WikiPage $page
	 */
	public function onWatchArticleComplete( $user, $page ) {
		$title = $page->getTitle()->getSubjectPage();
		if ( $title->getNamespace() !== NS_CATEGORY ) {
			return;
		}
		$key = $this->categoryExpiryKey( $user, $title );
		if ( array_key_exists( $key, $this->pendingCategoryExpiry ) ) {
			$expiry = $this->pendingCategoryExpiry[$key];
			unset( $this->pendingCategoryExpiry[$key] );
			// null leaves an existing expiry unchanged. infinity is not a time.
			$this->memberWatch->scheduleCategoryExpiry( $user, $title, $expiry );
		}
		if (
			!$this->memberWatch->userMayWatchPages( $user )
			|| !$this->userOptionsLookup->getBoolOption( $user, 'categorywatch-page-watch' )
		) {
			return;
		}
		$this->memberWatch->queueSyncCategory( $user, $title );
	}

	private function categoryExpiryKey( UserIdentity $user, Title $category ): string {
		$who = $user->isRegistered() ? (string)$user->getId() : $user->getName();
		return $who . "\n" . $category->getDBkey();
	}

	/**
	 * @param User $user
	 * @param WikiPage $page
	 * @param Status &$status
	 * @return bool
	 */
	public function onUnwatchArticle( $user, $page, &$status ) {
		if ( !$this->memberWatch->categoryStillRequiresWatch( $user, $page->getTitle() ) ) {
			return true;
		}
		// The watch stays. Record it as one this extension holds, so dropping
		// the category later removes this page with the other members.
		$this->memberWatch->keepUnwatchedPage( $user, $page->getTitle() );
		$status = Status::newFatal( 'categorywatch-unwatch-kept' );
		return false;
	}

	/**
	 * @param UserIdentity $user
	 * @param WikiPage $page
	 */
	public function onUnwatchArticleComplete( $user, $page ) {
		$clicked = $page->getTitle();
		$subject = $clicked->getSubjectPage();
		// Unwatching the talk page removes the category watch as well.
		if ( $subject->getNamespace() === NS_CATEGORY ) {
			$this->memberWatch->onCategoryUnwatched( $user, $subject );
		}
		if ( $this->memberWatch->restoreWatchIfCategoryRequires( $user, $clicked ) ) {
			return;
		}
		$this->memberWatch->onPageUnwatched( $user, $clicked );
	}

	/**
	 * @param UserIdentity $user
	 * @param array &$modifiedOptions
	 * @param array $originalOptions
	 */
	public function onSaveUserOptions( $user, array &$modifiedOptions, array $originalOptions ) {
		if ( !array_key_exists( 'categorywatch-page-watch', $modifiedOptions ) ) {
			return;
		}
		$now = $this->memberWatch->optionIsOn( $modifiedOptions['categorywatch-page-watch'] );
		$before = $this->memberWatch->optionIsOn( $originalOptions['categorywatch-page-watch'] ?? null );
		if ( $now === $before ) {
			return;
		}
		$this->memberWatch->onPreferenceSet( $user, $now );
	}

	/**
	 * @param \MediaWiki\Linker\LinkTarget $old
	 * @param \MediaWiki\Linker\LinkTarget $new
	 * @param UserIdentity $user
	 * @param int $pageid
	 * @param int $redirid
	 * @param string $reason
	 * @param RevisionRecord $revision
	 */
	public function onPageMoveComplete(
		$old, $new, $user, $pageid, $redirid, $reason, $revision
	) {
		$this->memberWatch->queueTitleMoved(
			Title::newFromLinkTarget( $old ),
			Title::newFromLinkTarget( $new )
		);
	}

	/**
	 * Get users that should be notified for this event.
	 * Echo calls this as a static locator, so the service is loaded here.
	 *
	 * @param Event $event to be looked at
	 * @return Iterator<User>
	 */
	public static function userLocater( Event $event ): Iterator {
		$title = $event->getTitle();
		if ( !$title ) {
			return new \ArrayIterator( [] );
		}
		return MediaWikiServices::getInstance()
			->get( 'CategoryWatchMemberWatch' )
			->getWatchers( $title );
	}

	/**
	 * Filter out the person performing the action
	 *
	 * @param Event $event to be looked at
	 * @return array
	 */
	public static function userFilter( Event $event ) {
		$agent = $event->getAgent();
		return $agent ? [ $agent ] : [];
	}
}
