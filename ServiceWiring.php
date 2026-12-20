<?php

use CategoryWatch\DeletionVisibility;
use CategoryWatch\MembershipMailer;
use CategoryWatch\MemberWatch;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;

/** @phpcs-require-sorted-array */
return [
	'CategoryWatchDeletionVisibility' => static function ( MediaWikiServices $services ): DeletionVisibility {
		return new DeletionVisibility( $services->getConnectionProvider() );
	},
	'CategoryWatchMembershipMailer' => static function ( MediaWikiServices $services ): MembershipMailer {
		$config = $services->getMainConfig();
		return new MembershipMailer(
			$services->getEmailer(),
			$services->getUserOptionsLookup(),
			$services->getUserFactory(),
			$services->getPermissionManager(),
			$services->get( 'CategoryWatchDeletionVisibility' ),
			(bool)$config->get( MainConfigNames::EnableEmail ),
			(bool)$config->get( MainConfigNames::EnotifWatchlist ),
			(string)$config->get( MainConfigNames::PasswordSender )
		);
	},
	'CategoryWatchMemberWatch' => static function ( MediaWikiServices $services ): MemberWatch {
		$maxExpiry = $services->getMainConfig()->get( MainConfigNames::WatchlistExpiryMaxDuration );
		return new MemberWatch(
			$services->getDBLoadBalancerFactory(),
			$services->getWatchedItemStore(),
			$services->getUserOptionsLookup(),
			$services->getPermissionManager(),
			$services->getUserFactory(),
			$services->getJobQueueGroup(),
			$services->getNamespaceInfo(),
			$services->getReadOnlyMode(),
			$services->getExtensionRegistry(),
			$services->get( 'CategoryWatchMembershipMailer' ),
			$services->getMainConfig(),
			(bool)$services->getMainConfig()->get( MainConfigNames::WatchlistExpiry ),
			is_string( $maxExpiry ) ? $maxExpiry : null
		);
	},
];
