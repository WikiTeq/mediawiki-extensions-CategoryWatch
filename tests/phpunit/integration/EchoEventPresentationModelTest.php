<?php

namespace CategoryWatch\Tests\Integration;

use CategoryWatch\EchoEventPresentationModel as CategoryWatchModel;
use MediaWiki\Extension\Notifications\Formatters\EchoEventPresentationModel;
use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * @covers \CategoryWatch\EchoEventPresentationModel
 * @group Database
 */
class EchoEventPresentationModelTest extends MediaWikiIntegrationTestCase {
	use EchoSchemaTrait;

	/**
	 * @dataProvider provideMembershipChangeType
	 */
	public function testCanRenderRequiresATitle( string $type ) {
		$this->assertTrue( $this->newModel( $type )->canRender() );

		$event = Event::newFromRow( (object)[
			'event_id' => 1,
			'event_type' => $type,
			'event_variant' => '',
			'event_agent_id' => 0,
			'event_agent_ip' => '',
			'event_page_id' => 0,
			'event_deleted' => 0,
			'event_extra' => '',
		] );
		$model = EchoEventPresentationModel::factory(
			$event,
			$this->getServiceContainer()->getLanguageFactory()->getLanguage( 'en' ),
			$this->getTestUser()->getUser(),
			'web'
		);

		$this->assertFalse( $model->canRender() );
	}

	/**
	 * @dataProvider provideMembershipChangeType
	 */
	public function testIconIsCategoryWatch( string $type ) {
		$this->assertSame( 'categorywatch', $this->newModel( $type )->getIconType() );
	}

	/**
	 * @dataProvider provideMembershipChangeType
	 */
	public function testHeaderNamesThePageAndCategory( string $type ) {
		$html = $this->newModel( $type )->getHeaderMessage()->parse();

		$this->assertStringContainsString( 'CategoryWatch member', $html );
		$this->assertStringContainsString( 'CategoryWatch target', $html );
	}

	/**
	 * @dataProvider provideMembershipChangeType
	 */
	public function testCompactHeaderNamesThePage( string $type ) {
		$html = $this->newModel( $type )->getCompactHeaderMessage()->parse();

		$this->assertStringContainsString( 'CategoryWatch member', $html );
		$this->assertStringNotContainsString( 'CategoryWatch target', $html );
	}

	/**
	 * Echo uses this as the email subject. It stays plain text: the header is
	 * wikitext, and a missing subject message would be that header with the
	 * links stripped.
	 *
	 * @dataProvider provideMembershipChangeType
	 */
	public function testSubjectNamesTheAgentPageAndCategory( string $type ) {
		$text = $this->newModel( $type )->getSubjectMessage()->text();

		$this->assertStringNotContainsString( '[[', $text );
		$this->assertStringNotContainsString( '<', $text );
		$this->assertStringContainsString( $this->getTestSysop()->getUser()->getName(), $text );
		$this->assertStringContainsString( 'CategoryWatch member', $text );
		$this->assertStringContainsString( 'Category:CategoryWatch target', $text );
	}

	public function testBundleCountIsFormatted(): void {
		$this->clearHook( 'PageSaveComplete' );
		$page = $this->getExistingTestPage( 'CategoryWatch member' );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch target' );
		$agent = $this->getTestSysop()->getUser();
		$row = [
			'event_type' => 'categorywatch-add',
			'event_variant' => '',
			'event_agent_id' => $agent->getId(),
			'event_page_id' => $category->getId(),
			'event_deleted' => 0,
			'event_extra' => serialize( [
				'pageid' => $page->getId(),
				'page_namespace' => $page->getTitle()->getNamespace(),
				'page_title' => $page->getTitle()->getDBkey(),
			] ),
		];
		$main = Event::newFromRow( (object)( [ 'event_id' => 1 ] + $row ) );
		$bundled = [];
		for ( $i = 2; $i <= 1000; $i++ ) {
			$bundled[] = Event::newFromRow( (object)( [ 'event_id' => $i ] + $row ) );
		}
		$main->setBundledEvents( $bundled );
		$model = EchoEventPresentationModel::factory(
			$main,
			$this->getServiceContainer()->getLanguageFactory()->getLanguage( 'en' ),
			$this->getTestUser()->getUser(),
			'web'
		);

		$html = $model->getHeaderMessage()->parse();

		$this->assertStringContainsString( '1,000', $html );
		$this->assertStringContainsString( 'Category:CategoryWatch target', $html );
	}

	/**
	 * @dataProvider provideMembershipChangeType
	 */
	public function testSummaryNamesThePageAndCategory( string $type ) {
		$summary = $this->newModel( $type )->getRevisionEditSummary();

		$this->assertStringContainsString( 'CategoryWatch member', $summary->parse() );
		$this->assertStringContainsString( 'CategoryWatch target', $summary->parse() );
	}

	/**
	 * Echo overwrites page_namespace and page_title with the category when
	 * that category has no page row. The member page id is left alone.
	 *
	 * @dataProvider provideMembershipChangeType
	 */
	public function testPageIdWinsOverTheCategoryKeysEchoStored( string $type ) {
		$this->clearHook( 'PageSaveComplete' );
		$page = $this->getExistingTestPage( 'CategoryWatch member' );
		$category = Title::makeTitle( NS_CATEGORY, 'CategoryWatch target without a page' );
		$agent = $this->getTestSysop()->getUser();
		$event = Event::newFromRow( (object)[
			'event_id' => 1,
			'event_type' => $type,
			'event_variant' => '',
			'event_agent_id' => $agent->getId(),
			'event_page_id' => 0,
			'event_deleted' => 0,
			'event_extra' => serialize( [
				'pageid' => $page->getId(),
				'page_namespace' => $category->getNamespace(),
				'page_title' => $category->getDBkey(),
			] ),
		] );
		$model = EchoEventPresentationModel::factory(
			$event,
			$this->getServiceContainer()->getLanguageFactory()->getLanguage( 'en' ),
			$this->getTestUser()->getUser(),
			'web'
		);

		$this->assertSame( 'CategoryWatch member', $model->getPageTitle()->getPrefixedText() );
	}

	/**
	 * @dataProvider provideMembershipChangeType
	 */
	public function testPageTitleIsTheMemberPage( string $type ) {
		$this->assertSame(
			'CategoryWatch member',
			$this->newModel( $type )->getPageTitle()->getPrefixedText()
		);
	}

	/**
	 * The body is a plain sentence. Page and agent links are the notification
	 * links, not wikitext inside the sentence.
	 *
	 * @dataProvider provideMembershipChangeType
	 */
	public function testBodyMessageIsAPlainSentence( string $type ) {
		$html = $this->newModel( $type )->getBodyMessage()->parse();

		$this->assertStringContainsString( 'CategoryWatch member', $html );
		$this->assertStringNotContainsString( '<a ', $html );
		$this->assertStringNotContainsString( '[[', $html );
	}

	/**
	 * Special:Notifications prints the body with Message::text(). The agent
	 * name is already formatted, and the page links are separate.
	 *
	 * @dataProvider provideMembershipChangeType
	 */
	public function testBodyTextNamesTheAgentWithoutWikitext( string $type ) {
		$text = $this->newModel( $type )->getBodyMessage()->text();

		$this->assertStringNotContainsString( '[[', $text );
		$this->assertStringContainsString( 'CategoryWatch member', $text );
		$this->assertStringContainsString( 'Category:CategoryWatch target', $text );
		$this->assertStringContainsString( $this->getTestSysop()->getUser()->getName(), $text );
	}

	/**
	 * @dataProvider provideMembershipChangeType
	 */
	public function testPrimaryLinkOpensTheCategory( string $type ) {
		$link = $this->newModel( $type )->getPrimaryLink();

		$this->assertSame( 'Category:CategoryWatch target', $link['label'] );
		$this->assertStringContainsString( 'Category:CategoryWatch_target', $link['url'] );
	}

	/**
	 * @dataProvider provideMembershipChangeType
	 */
	public function testSecondaryLinkOpensTheMemberPage( string $type ) {
		$urls = array_column( $this->newModel( $type )->getSecondaryLinks(), 'url' );
		$member = array_filter(
			$urls,
			static fn ( $url ) => str_contains( (string)$url, 'CategoryWatch_member' )
		);

		$this->assertNotEmpty( $member );
	}

	/**
	 * The flyout inserts the body with jQuery append, so Echo escapes it.
	 * parse() would wrap the sentence in a paragraph.
	 *
	 * @dataProvider provideMembershipChangeType
	 */
	public function testFlyoutBodyIsEscaped( string $type ) {
		$model = $this->newModel( $type );
		$data = $model->jsonSerialize();

		$this->assertSame( $model->getBodyMessage()->escaped(), $data['body'] );
		$this->assertStringNotContainsString( '<p>', $data['body'] );
	}

	public function testCanRenderIsFalseWhenTheViewerCannotReadThePage(): void {
		$model = $this->newModel( 'categorywatch-add' );
		$page = $model->getPageTitle();
		$viewer = $this->getTestUser()->getUser();
		$this->setTemporaryHook(
			'getUserPermissionsErrors',
			static function ( $title, $user, $action, &$result ) use ( $page, $viewer ) {
				if (
					$action === 'read'
					&& $user->getId() === $viewer->getId()
					&& $title->equals( $page )
				) {
					$result = [ 'badaccess-group0' ];
					return false;
				}
				return true;
			}
		);

		$this->assertFalse( $model->canRender() );
	}

	public function testCanRenderIsFalseWhenTheDeletionIsSuppressed(): void {
		$this->clearHook( 'PageSaveComplete' );
		$page = $this->getExistingTestPage( 'CategoryWatch suppressed member' );
		$pageId = $page->getId();
		$member = $page->getTitle();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch suppressed target' );
		$this->suppressPage( $page );

		$hidden = $this->modelForMember(
			'categorywatch-remove',
			$category,
			$pageId,
			$member,
			$this->getTestUser()->getUser()
		);
		$this->assertFalse( $hidden->canRender() );

		$oversight = $this->modelForMember(
			'categorywatch-remove',
			$category,
			$pageId,
			$member,
			$this->getTestUser( [ 'suppress' ] )->getUser()
		);
		$this->assertTrue( $oversight->canRender() );
	}

	public function testCanRenderStaysTrueAfterAPublicDeletion(): void {
		$this->clearHook( 'PageSaveComplete' );
		$page = $this->getExistingTestPage( 'CategoryWatch public deleted member' );
		$pageId = $page->getId();
		$member = $page->getTitle();
		$category = $this->getExistingTestPage( 'Category:CategoryWatch public deleted target' );
		$this->deletePage( $page );

		$model = $this->modelForMember(
			'categorywatch-remove',
			$category,
			$pageId,
			$member,
			$this->getTestUser()->getUser()
		);
		$this->assertTrue( $model->canRender() );
	}

	public static function provideMembershipChangeType(): array {
		return [
			'page added' => [ 'categorywatch-add' ],
			'page removed' => [ 'categorywatch-remove' ],
		];
	}

	private function suppressPage( $page ): void {
		$status = $this->getServiceContainer()->getDeletePageFactory()
			->newDeletePage( $page, $this->getTestSysop()->getUser() )
			->setSuppress( true )
			->deleteUnsafe( 'suppress for test' );
		$this->assertStatusOK( $status );
	}

	private function modelForMember(
		string $type,
		$pageCategory,
		int $pageId,
		Title $member,
		$user
	): CategoryWatchModel {
		$agent = $this->getTestSysop()->getUser();
		$event = Event::newFromRow( (object)[
			'event_id' => 1,
			'event_type' => $type,
			'event_variant' => '',
			'event_agent_id' => $agent->getId(),
			'event_page_id' => $pageCategory->getId(),
			'event_deleted' => 0,
			'event_extra' => serialize( [
				'pageid' => $pageId,
				'member_namespace' => $member->getNamespace(),
				'member_title' => $member->getDBkey(),
			] ),
		] );

		return EchoEventPresentationModel::factory(
			$event,
			$this->getServiceContainer()->getLanguageFactory()->getLanguage( 'en' ),
			$user,
			'web'
		);
	}

	private function newModel( string $type ): CategoryWatchModel {
		// Page creation notifies Echo. Those tables are not part of this test.
		$this->clearHook( 'PageSaveComplete' );
		$page = $this->getExistingTestPage( 'CategoryWatch member' );
		$category = $this->getExistingTestPage( 'Category:CategoryWatch target' );
		$agent = $this->getTestSysop()->getUser();

		$event = Event::newFromRow( (object)[
			'event_id' => 1,
			'event_type' => $type,
			'event_variant' => '',
			'event_agent_id' => $agent->getId(),
			'event_page_id' => $category->getId(),
			'event_deleted' => 0,
			'event_extra' => serialize( [
				'pageid' => $page->getId(),
				'page_namespace' => $page->getTitle()->getNamespace(),
				'page_title' => $page->getTitle()->getDBkey(),
			] ),
		] );

		return EchoEventPresentationModel::factory(
			$event,
			$this->getServiceContainer()->getLanguageFactory()->getLanguage( 'en' ),
			$this->getTestUser()->getUser(),
			'web'
		);
	}

}
