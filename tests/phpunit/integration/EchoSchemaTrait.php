<?php

namespace CategoryWatch\Tests\Integration;

use MediaWiki\Extension\Notifications\Model\Event;
use ReflectionClass;
use Wikimedia\Rdbms\IMaintainableDatabase;

/**
 * Echo tables for whichever Echo build is loaded in this run.
 */
trait EchoSchemaTrait {

	/** @inheritDoc */
	protected function getSchemaOverrides( IMaintainableDatabase $db ) {
		$echoRoot = dirname( ( new ReflectionClass( Event::class ) )->getFileName(), 3 );
		$sqlDir = $echoRoot . '/sql/' . $db->getType();
		$extensionRoot = dirname( __DIR__, 3 );
		// Echo 1.43 keeps the push tables in tables-generated.sql. The separate
		// push file exists only after that schema was split.
		$scripts = array_values( array_filter(
			[
				"$sqlDir/tables-generated.sql",
				"$sqlDir/tables-push-generated.sql",
				"$sqlDir/tables-sharedtracking-generated.sql",
				$extensionRoot . '/sql/' . $db->getType() . '/tables-generated.sql',
			],
			'file_exists'
		) );

		return [
			'scripts' => $scripts,
			'create' => [
				'echo_event',
				'echo_notification',
				'echo_email_batch',
				'echo_target_page',
				'echo_push_provider',
				'echo_push_subscription',
				'echo_push_topic',
				'echo_unread_wikis',
				'categorywatch_member',
				'categorywatch_reconcile',
				'categorywatch_member_sync',
			],
		];
	}
}
