<?php

namespace CategoryWatch;

use MediaWiki\Mail\IEmailer;
use MediaWiki\Mail\MailAddress;
use MediaWiki\Message\Message;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Title\Title;
use MediaWiki\User\Options\UserOptionsLookup;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;

/**
 * Email category watchers when Echo is not installed.
 *
 * One letter per watcher for one page joining or leaving one category.
 * The same people Echo would notify: live category watchers except the editor.
 * A watcher who cannot read the page is skipped. A suppressed deletion
 * is skipped too, because that title is not public. A watcher gets the letter
 * only when the wiki sends watchlist email and that person's address is
 * confirmed, matching core's watchlist mail.
 *
 * @license GPL-2.0-or-later
 */
class MembershipMailer {

	private IEmailer $emailer;
	private UserOptionsLookup $userOptionsLookup;
	private UserFactory $userFactory;
	private PermissionManager $permissionManager;
	private DeletionVisibility $deletionVisibility;
	private bool $enableEmail;
	private bool $enotifWatchlist;
	private string $senderAddress;

	public function __construct(
		IEmailer $emailer,
		UserOptionsLookup $userOptionsLookup,
		UserFactory $userFactory,
		PermissionManager $permissionManager,
		DeletionVisibility $deletionVisibility,
		bool $enableEmail,
		bool $enotifWatchlist,
		string $senderAddress
	) {
		$this->emailer = $emailer;
		$this->userOptionsLookup = $userOptionsLookup;
		$this->userFactory = $userFactory;
		$this->permissionManager = $permissionManager;
		$this->deletionVisibility = $deletionVisibility;
		$this->enableEmail = $enableEmail;
		$this->enotifWatchlist = $enotifWatchlist;
		$this->senderAddress = $senderAddress;
	}

	/**
	 * The wiki sends watchlist email and the sender address is usable.
	 */
	public function canSend(): bool {
		return $this->enableEmail
			&& $this->enotifWatchlist
			&& Sanitizer::validateEmail( $this->senderAddress );
	}

	/**
	 * @param string $type categorywatch-add or categorywatch-remove
	 * @param Title $category watched category
	 * @param Title $page page that joined or left
	 * @param UserIdentity|null $agent editor, who is not emailed
	 * @param iterable<UserIdentity> $watchers category watchers
	 */
	public function send(
		string $type,
		Title $category,
		Title $page,
		?UserIdentity $agent,
		iterable $watchers
	): void {
		if ( !$this->canSend() ) {
			return;
		}
		if ( $type === 'categorywatch-add' ) {
			$bodyKey = 'categorywatch-email-add';
		} elseif ( $type === 'categorywatch-remove' ) {
			$bodyKey = 'categorywatch-email-remove';
		} else {
			return;
		}
		$subject = Message::newFromKey( 'categorywatch-email-subject' )
			->params( $category->getPrefixedText() )
			->inContentLanguage()
			->text();
		$body = Message::newFromKey( $bodyKey )
			->params(
				$page->getPrefixedText(),
				$category->getPrefixedText(),
				$page->getCanonicalURL(),
				$category->getCanonicalURL()
			)
			->inContentLanguage()
			->text();
		$from = new MailAddress(
			$this->senderAddress,
			Message::newFromKey( 'emailsender' )->inContentLanguage()->text()
		);
		foreach ( $watchers as $watcher ) {
			if ( $this->isAgent( $watcher, $agent ) ) {
				continue;
			}
			$user = $this->userFactory->newFromUserIdentity( $watcher );
			if ( !$this->permissionManager->getPermissionStatus( 'read', $user, $page )->isGood() ) {
				continue;
			}
			if ( $this->deletionVisibility->hidesTitle( $user, $page ) ) {
				continue;
			}
			// '0' is stored as a string and is false. A cast to bool would be true.
			if ( !$this->userOptionsLookup->getOption( $user, 'enotifwatchlistpages' ) ) {
				continue;
			}
			if ( !$user->isEmailConfirmed() ) {
				continue;
			}
			$this->emailer->send(
				[ MailAddress::newFromUser( $user ) ],
				$from,
				$subject,
				$body
			);
		}
	}

	private function isAgent( UserIdentity $watcher, ?UserIdentity $agent ): bool {
		if ( !$agent ) {
			return false;
		}
		if ( $agent->isRegistered() && $watcher->isRegistered() ) {
			return $agent->getId() === $watcher->getId();
		}
		return $agent->getName() === $watcher->getName();
	}
}
