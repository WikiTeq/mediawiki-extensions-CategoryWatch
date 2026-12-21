<?php

namespace CategoryWatch;

/**
 * Category watch events.
 *
 * @license GPL-2.0-or-later
 * @author Mark A. Hershberger <mah@nichework.com>
 */

use MediaWiki\Extension\Notifications\Formatters\EchoEventPresentationModel as EchoPresentationModel;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Title\Title;

class EchoEventPresentationModel extends EchoPresentationModel {
	/**
	 * Tell the caller if this event can be rendered.
	 *
	 * @return bool
	 */
	public function canRender() {
		$page = $this->getPageTitle();
		if ( !$this->event->getTitle() || !$page ) {
			return false;
		}
		$services = MediaWikiServices::getInstance();
		$user = $this->getUser();
		if ( !$services->getPermissionManager()
			->getPermissionStatus( 'read', $user, $page )
			->isGood()
		) {
			return false;
		}
		return !$services->get( 'CategoryWatchDeletionVisibility' )
			->hidesTitle( $user, $page );
	}

	/**
	 * Which of the registered icons to use.
	 *
	 * @return string
	 */
	public function getIconType() {
		return 'categorywatch';
	}

	/**
	 * The header of this event's display
	 *
	 * @return Message
	 */
	public function getHeaderMessage() {
		if ( $this->isBundled() ) {
			$msg = $this->msg( 'categorywatch-notification-bundle' );
			$msg->numParams( $this->getBundleCount() );
			$msg->params( $this->getTruncatedTitleText( $this->event->getTitle(), true ) );
			$msg->params( $this->getViewingUserForGender() );
		} else {
			$msg = $this->msg( 'categorywatch-notification-' . $this->event->getType() . '-header' );
			$msg->params( $this->getPageTitle() );
			$msg->params( $this->getTruncatedTitleText( $this->getPageTitle(), true ) );
			$msg->params( $this->event->getTitle() );
			$msg->params( $this->getTruncatedTitleText( $this->event->getTitle(), true ) );
		}
		return $msg;
	}

	/**
	 * Shorter display
	 *
	 * @return Message
	 */
	public function getCompactHeaderMessage() {
		// The bundle header already names the category. A row inside it names
		// the page. A missing compact message would repeat the full header.
		$msg = $this->msg( 'notification-compact-header-' . $this->event->getType() );
		$msg->params( $this->getPageTitle() );
		$msg->params( $this->getTruncatedTitleText( $this->getPageTitle(), true ) );
		return $msg;
	}

	/**
	 * Plain subject for a single Echo email. The header is wikitext, so Echo
	 * would otherwise strip its links and use that as the subject.
	 *
	 * @return Message
	 */
	public function getSubjectMessage() {
		return parent::getSubjectMessage()
			->params( $this->getPageTitle()->getPrefixedText() )
			->params( $this->event->getTitle()->getPrefixedText() );
	}

	/**
	 * Summary of edit
	 *
	 * @return string
	 */
	public function getRevisionEditSummary() {
		$msg = $this->getMessageWithAgent(
			'categorywatch-notification-' . $this->event->getType() . '-summary'
		);
		$msg->params( $this->getPageTitle() );
		$msg->params( $this->getTruncatedTitleText( $this->getPageTitle(), true ) );
		$msg->params( $this->event->getTitle() );
		$msg->params( $this->getTruncatedTitleText( $this->event->getTitle(), true ) );
		return $msg;
	}

	/**
	 * Body to display
	 *
	 * @return Message
	 */
	public function getBodyMessage() {
		$msg = $this->getMessageWithAgent(
			'categorywatch-notification-' . $this->event->getType() . '-body'
		);
		$msg->params( $this->getPageTitle() );
		$msg->params( $this->event->getTitle() );
		return $msg;
	}

	/**
	 * The page that joined or left the category.
	 *
	 * pageid is the member page. Echo stores the category in page_namespace
	 * and page_title when that category has no page row, so those keys are
	 * used only when they are not the category itself.
	 *
	 * @return Title
	 */
	public function getPageTitle() {
		$pageId = (int)$this->event->getExtraParam( 'pageid' );
		if ( $pageId > 0 ) {
			$page = MediaWikiServices::getInstance()->getWikiPageFactory()
				->newFromID( $pageId );
			if ( $page ) {
				return $page->getTitle();
			}
		}
		$member = $this->titleFromExtra( 'member_namespace', 'member_title' );
		if ( $member ) {
			return $member;
		}
		$stored = $this->titleFromExtra( 'page_namespace', 'page_title' );
		$category = $this->event->getTitle();
		if ( $stored && ( !$category || !$stored->equals( $category ) ) ) {
			return $stored;
		}
		return Title::makeTitle( NS_SPECIAL, 'Badtitle/' . __METHOD__ );
	}

	private function titleFromExtra( string $nsKey, string $titleKey ): ?Title {
		$ns = $this->event->getExtraParam( $nsKey );
		$dbkey = $this->event->getExtraParam( $titleKey );
		if ( $ns === null || !is_string( $dbkey ) || $dbkey === '' ) {
			return null;
		}
		return Title::makeTitle( (int)$ns, $dbkey );
	}

	/**
	 * Provide the main link
	 *
	 * @return array
	 */
	public function getPrimaryLink() {
		$title = $this->event->getTitle();
		return [
			'url' => $title->getFullURL(),
			'label' => $title->getPrefixedText()
		];
	}

	/**
	 * Aux links
	 *
	 * @return array
	 */
	public function getSecondaryLinks() {
		if ( $this->isBundled() ) {
			// For the bundle, we don't need secondary actions
			return [];
		} else {
			return [
				$this->getAgentLink(),
				[
					'url' => $this->getPageTitle()->getFullURL(),
					'label' => $this->getPageTitle()->getPrefixedText()
				]
			];
		}
	}
}
