<?php

namespace CategoryWatch;

use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;

class SchemaHooks implements LoadExtensionSchemaUpdatesHook {

	/**
	 * @param DatabaseUpdater $updater
	 */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		$dir = dirname( __DIR__ ) . '/sql/' . $updater->getDB()->getType();
		$updater->addExtensionTable(
			'categorywatch_member',
			"$dir/tables-generated.sql"
		);
		// Tables from an earlier patch may already exist without these.
		$updater->addExtensionField(
			'categorywatch_member',
			'cmw_assoc_owned',
			"$dir/patch-categorywatch_member-cmw_assoc_owned.sql"
		);
		$updater->addExtensionIndex(
			'categorywatch_member',
			'cmw_user_category_page',
			"$dir/patch-categorywatch_member-index-cmw_user_category_page.sql"
		);
		$updater->addExtensionIndex(
			'categorywatch_member',
			'cmw_page_category_user',
			"$dir/patch-categorywatch_member-index-cmw_page_category_user.sql"
		);
		$updater->dropExtensionIndex(
			'categorywatch_member',
			'cmw_user_category',
			"$dir/patch-categorywatch_member-drop-index-cmw_user_category.sql"
		);
		$updater->addExtensionIndex(
			'categorywatch_member',
			'cmw_category',
			"$dir/patch-categorywatch_member-index-cmw_category.sql"
		);
		$updater->addExtensionTable(
			'categorywatch_reconcile',
			"$dir/categorywatch_reconcile.sql"
		);
		$updater->addExtensionTable(
			'categorywatch_member_sync',
			"$dir/categorywatch_member_sync.sql"
		);
		$updater->addExtensionTable(
			'categorywatch_expiry',
			"$dir/categorywatch_expiry.sql"
		);
	}
}
