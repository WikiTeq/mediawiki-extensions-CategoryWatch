<?php

namespace CategoryWatch\Tests\Integration;

use CategoryWatch\MembershipMailer;
use MediaWiki\Mail\IEmailer;
use MediaWiki\Mail\MailAddress;
use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use StatusValue;

/**
 * @covers \CategoryWatch\MembershipMailer
 * @group Database
 */
class MembershipMailerTest extends MediaWikiIntegrationTestCase {

	public function testSendsToAConfirmedWatcherAndSkipsTheEditor(): void {
		$watcher = $this->confirmedUser( 'watcher@example.test', true );
		$editor = $this->confirmedUser( 'editor@example.test', true );
		$emailer = $this->newEmailer();

		$this->mailer( $emailer, true )->send(
			'categorywatch-add',
			Title::makeTitle( NS_CATEGORY, 'Mail target' ),
			Title::makeTitle( NS_MAIN, 'Mail member' ),
			$editor,
			[ $watcher, $editor ]
		);

		$this->assertCount( 1, $emailer->sent );
		$this->assertSame( 'watcher@example.test', $emailer->sent[0]['to'] );
		$this->assertStringContainsString( 'Category:Mail target', $emailer->sent[0]['subject'] );
		$this->assertStringContainsString( 'Mail member', $emailer->sent[0]['body'] );
		$this->assertStringContainsString( 'was added to', $emailer->sent[0]['body'] );
	}

	public function testRemovalUsesTheRemoveSentence(): void {
		$watcher = $this->confirmedUser( 'watcher-remove@example.test', true );
		$emailer = $this->newEmailer();

		$this->mailer( $emailer, true )->send(
			'categorywatch-remove',
			Title::makeTitle( NS_CATEGORY, 'Mail target' ),
			Title::makeTitle( NS_MAIN, 'Mail member' ),
			null,
			[ $watcher ]
		);

		$this->assertCount( 1, $emailer->sent );
		$this->assertStringContainsString( 'was removed from', $emailer->sent[0]['body'] );
	}

	public function testSkipsAnUnconfirmedAddress(): void {
		$this->overrideConfigValue( MainConfigNames::EmailAuthentication, true );
		$user = $this->getMutableTestUser()->getUser();
		$user->setEmail( 'pending@example.test' );
		$user->saveSettings();
		$this->setWatchlistEmail( $user, true );
		$emailer = $this->newEmailer();

		$this->mailer( $emailer, true )->send(
			'categorywatch-add',
			Title::makeTitle( NS_CATEGORY, 'Mail target' ),
			Title::makeTitle( NS_MAIN, 'Mail member' ),
			null,
			[ $user ]
		);

		$this->assertSame( [], $emailer->sent );
	}

	public function testSkipsWhenTheUserTurnsWatchlistEmailOff(): void {
		$watcher = $this->confirmedUser( 'silent@example.test', false );
		$emailer = $this->newEmailer();

		$this->mailer( $emailer, true )->send(
			'categorywatch-add',
			Title::makeTitle( NS_CATEGORY, 'Mail target' ),
			Title::makeTitle( NS_MAIN, 'Mail member' ),
			null,
			[ $watcher ]
		);

		$this->assertSame( [], $emailer->sent );
	}

	public function testSkipsAWatcherWhoCannotReadThePage(): void {
		$blocked = $this->confirmedUser( 'blocked-read@example.test', true );
		$allowed = $this->confirmedUser( 'allowed-read@example.test', true );
		$page = Title::makeTitle( NS_MAIN, 'Mail hidden member' );
		$this->setTemporaryHook(
			'getUserPermissionsErrors',
			static function ( $title, $user, $action, &$result ) use ( $blocked, $page ) {
				if (
					$action === 'read'
					&& $user->getId() === $blocked->getId()
					&& $title->equals( $page )
				) {
					$result = [ 'badaccess-group0' ];
					return false;
				}
				return true;
			}
		);
		$emailer = $this->newEmailer();

		$this->mailer( $emailer, true )->send(
			'categorywatch-add',
			Title::makeTitle( NS_CATEGORY, 'Mail hidden target' ),
			$page,
			null,
			[ $blocked, $allowed ]
		);

		$this->assertCount( 1, $emailer->sent );
		$this->assertSame( 'allowed-read@example.test', $emailer->sent[0]['to'] );
	}

	public function testSkipsAWatcherWhoCannotSeeASuppressedDeletion(): void {
		$page = $this->getExistingTestPage( 'Mail suppressed member' );
		$title = $page->getTitle();
		$this->suppressPage( $page );
		$hidden = $this->confirmedUser( 'suppressed-hidden@example.test', true );
		$oversight = $this->confirmedUser( 'suppressed-oversight@example.test', true, [ 'suppress' ] );
		$emailer = $this->newEmailer();

		$this->mailer( $emailer, true )->send(
			'categorywatch-remove',
			Title::makeTitle( NS_CATEGORY, 'Mail suppressed target' ),
			$title,
			null,
			[ $hidden, $oversight ]
		);

		$this->assertCount( 1, $emailer->sent );
		$this->assertSame( 'suppressed-oversight@example.test', $emailer->sent[0]['to'] );
	}

	public function testSendsAfterAPublicDeletion(): void {
		$page = $this->getExistingTestPage( 'Mail public deleted member' );
		$title = $page->getTitle();
		$this->deletePage( $page );
		$watcher = $this->confirmedUser( 'public-delete@example.test', true );
		$emailer = $this->newEmailer();

		$this->mailer( $emailer, true )->send(
			'categorywatch-remove',
			Title::makeTitle( NS_CATEGORY, 'Mail public target' ),
			$title,
			null,
			[ $watcher ]
		);

		$this->assertCount( 1, $emailer->sent );
		$this->assertStringContainsString( 'Mail public deleted member', $emailer->sent[0]['body'] );
	}

	public function testSkipsWhenTheWikiDoesNotSendWatchlistEmail(): void {
		$watcher = $this->confirmedUser( 'wiki-off@example.test', true );
		$emailer = $this->newEmailer();

		$this->mailer( $emailer, false )->send(
			'categorywatch-add',
			Title::makeTitle( NS_CATEGORY, 'Mail target' ),
			Title::makeTitle( NS_MAIN, 'Mail member' ),
			null,
			[ $watcher ]
		);

		$this->assertSame( [], $emailer->sent );
	}

	private function mailer( IEmailer $emailer, bool $enotifWatchlist ): MembershipMailer {
		return new MembershipMailer(
			$emailer,
			$this->getServiceContainer()->getUserOptionsLookup(),
			$this->getServiceContainer()->getUserFactory(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->get( 'CategoryWatchDeletionVisibility' ),
			true,
			$enotifWatchlist,
			'wiki@example.test'
		);
	}

	private function suppressPage( $page ): void {
		$status = $this->getServiceContainer()->getDeletePageFactory()
			->newDeletePage( $page, $this->getTestSysop()->getUser() )
			->setSuppress( true )
			->deleteUnsafe( 'suppress for test' );
		$this->assertStatusOK( $status );
	}

	private function confirmedUser( string $email, bool $watchlistEmail, array $groups = [] ): User {
		$this->overrideConfigValue( MainConfigNames::EmailAuthentication, true );
		$user = $this->getMutableTestUser( $groups )->getUser();
		$user->setEmail( $email );
		$user->setEmailAuthenticationTimestamp( '20200101000000' );
		$user->saveSettings();
		$this->setWatchlistEmail( $user, $watchlistEmail );
		return $user;
	}

	private function setWatchlistEmail( User $user, bool $on ): void {
		$options = $this->getServiceContainer()->getUserOptionsManager();
		$options->setOption( $user, 'enotifwatchlistpages', $on ? '1' : '0' );
		$options->saveOptions( $user );
	}

	private function newEmailer(): IEmailer {
		return new class implements IEmailer {
			/** @var list<array{to:string,subject:string,body:string}> */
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
				$this->sent[] = [
					'to' => $address,
					'subject' => $subject,
					'body' => $bodyText,
				];
				return StatusValue::newGood();
			}
		};
	}
}
