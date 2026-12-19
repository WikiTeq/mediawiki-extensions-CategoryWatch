<?php

namespace CategoryWatch\Maintenance;

use CategoryWatch\MemberWatch;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;

require_once getenv( 'MW_INSTALL_PATH' ) !== false
	? getenv( 'MW_INSTALL_PATH' ) . '/maintenance/Maintenance.php'
	: __DIR__ . '/../../../maintenance/Maintenance.php';

/**
 * List or clear category-member watches left on after categorywatch-watch-pages
 * was taken away. With no arguments this only prints a report.
 *
 * @license GPL-2.0-or-later
 */
class CleanupWatchPages extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Report or clear category-member watches. By default, list users who no longer ' .
			'have categorywatch-watch-pages but still have the preference or copied pages.'
		);
		$this->addOption( 'user', 'Username to report or clear', false, true );
		$this->addOption(
			'all',
			'Select every user who still has the preference or copied pages'
		);
		$this->addOption(
			'execute',
			'Turn the preference off and drop the copied pages'
		);
		$this->addOption(
			'include-with-right',
			'Also select users who still have categorywatch-watch-pages'
		);
		$this->requireExtension( 'CategoryWatch' );
	}

	public function execute() {
		$hasUser = $this->hasOption( 'user' );
		$all = $this->hasOption( 'all' );
		$execute = $this->hasOption( 'execute' );
		$includeWithRight = $this->hasOption( 'include-with-right' );
		if ( $hasUser && $all ) {
			$this->fatalError( 'Pass only one of --user and --all.' );
		}
		if ( $execute && !$hasUser && !$all ) {
			$this->fatalError( 'Pass --user or --all with --execute.' );
		}
		if ( $execute && $this->getServiceContainer()->getReadOnlyMode()->isReadOnly() ) {
			$this->fatalError( 'The wiki is read-only.' );
		}

		$only = $hasUser ? $this->loadUser( $this->getOption( 'user' ) ) : null;
		$rows = $this->rowsFor( $only );
		$shown = $rows;
		if ( $only === null && !$includeWithRight ) {
			$shown = array_values( array_filter(
				$rows,
				static fn ( array $row ): bool => !$row['right']
			) );
		}
		$this->printRows( $shown );
		if ( !$execute ) {
			$this->printHint();
			return;
		}

		$targets = $shown;
		if ( $only !== null ) {
			$targets = $rows;
			$row = $targets[0];
			if ( $row['right'] && !$includeWithRight ) {
				$this->fatalError(
					$row['user']->getName() . ' still has categorywatch-watch-pages. ' .
					'Pass --include-with-right to clear this user.'
				);
			}
			if ( !$row['preference'] && !$row['pages'] ) {
				$this->output( 'Nothing to clear for ' . $row['user']->getName() . ".\n" );
				return;
			}
		}
		foreach ( $targets as $row ) {
			$this->clearUser( $row['user'] );
			$this->output( 'Cleared ' . $row['user']->getName() . ".\n" );
		}
		if ( !$targets ) {
			$this->output( "Nothing to clear.\n" );
		}
	}

	private function loadUser( string $name ): User {
		$user = $this->getServiceContainer()->getUserFactory()->newFromName( $name );
		if ( !$user ) {
			$this->fatalError( "User name $name is not valid." );
		}
		if ( !$user->isRegistered() ) {
			$this->fatalError( "User $name was not found." );
		}
		return $user;
	}

	/**
	 * Users who still have the preference or at least one copied page.
	 * A named user is included even when both are empty.
	 *
	 * @return list<array{user:User,right:bool,preference:bool,pages:bool}>
	 */
	private function rowsFor( ?User $only ): array {
		$services = $this->getServiceContainer();
		$factory = $services->getUserFactory();
		$permissions = $services->getPermissionManager();
		$options = $services->getUserOptionsLookup();
		if ( $only ) {
			$id = $only->getId();
			$ids = [ $id ];
			$withPages = $this->userHasCopiedPages( $id ) ? [ $id => true ] : [];
		} else {
			$withPages = $this->userIdsWithCopiedPages();
			$ids = $this->candidateIds( $withPages );
		}
		$rows = [];
		foreach ( $ids as $id ) {
			$user = $only ?? $factory->newFromId( $id );
			if ( !$user->isRegistered() ) {
				continue;
			}
			$pages = isset( $withPages[(int)$id] );
			$preference = $options->getBoolOption( $user, 'categorywatch-page-watch' );
			if ( $only === null && !$preference && !$pages ) {
				continue;
			}
			$rows[] = [
				'user' => $user,
				'right' => $permissions->userHasRight( $user, 'categorywatch-watch-pages' ),
				'preference' => $preference,
				'pages' => $pages,
			];
		}
		usort(
			$rows,
			static fn ( array $a, array $b ): int => strcasecmp(
				$a['user']->getName(),
				$b['user']->getName()
			)
		);
		return $rows;
	}

	/**
	 * @param array<int,true> $withPages
	 * @return int[]
	 */
	private function candidateIds( array $withPages ): array {
		$db = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$fromOption = $db->newSelectQueryBuilder()
			->select( 'up_user' )
			->from( 'user_properties' )
			->where( [
				'up_property' => 'categorywatch-page-watch',
				'up_value' => '1',
			] )
			->caller( __METHOD__ )
			->fetchFieldValues();
		foreach ( $fromOption as $id ) {
			$withPages[(int)$id] = true;
		}
		return array_keys( $withPages );
	}

	/**
	 * Users who still have at least one copied page. The id is the key.
	 *
	 * @return array<int,true>
	 */
	private function userIdsWithCopiedPages(): array {
		$db = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$ids = $db->newSelectQueryBuilder()
			->select( 'cmw_user' )
			->distinct()
			->from( 'categorywatch_member' )
			->caller( __METHOD__ )
			->fetchFieldValues();
		$withPages = [];
		foreach ( $ids as $id ) {
			$withPages[(int)$id] = true;
		}
		return $withPages;
	}

	private function userHasCopiedPages( int $userId ): bool {
		$db = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$found = $db->newSelectQueryBuilder()
			->select( 'cmw_user' )
			->from( 'categorywatch_member' )
			->where( [ 'cmw_user' => $userId ] )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchField();
		return $found !== false;
	}

	/**
	 * @param list<array{user:User,right:bool,preference:bool,pages:bool}> $rows
	 */
	private function printRows( array $rows ): void {
		if ( !$rows ) {
			$this->output( "No users to list.\n" );
			return;
		}
		foreach ( $rows as $row ) {
			$this->output( sprintf(
				"%s\tright=%s\tpreference=%s\tpages=%s\n",
				$row['user']->getName(),
				$row['right'] ? 'yes' : 'no',
				$row['preference'] ? 'on' : 'off',
				$row['pages'] ? 'yes' : 'no'
			) );
		}
		$this->output( sprintf( "%d users.\n", count( $rows ) ) );
	}

	private function printHint(): void {
		$this->output( "Nothing was changed.\n" );
		$this->output(
			"Clear every listed user with --all --execute.\n" .
			"One user: --user=NAME --execute.\n" .
			"A user who still has categorywatch-watch-pages is cleared only with " .
			"--include-with-right.\n"
		);
	}

	private function clearUser( UserIdentity $user ): void {
		$services = $this->getServiceContainer();
		$options = $services->getUserOptionsManager();
		$options->setOption( $user, 'categorywatch-page-watch', 0 );
		$options->saveOptions( $user );
		$cleared = $services->get( 'CategoryWatchMemberWatch' );
		if ( !$cleared instanceof MemberWatch || !$cleared->dropAllReasons( $user ) ) {
			$this->fatalError( 'The wiki is read-only.' );
		}
	}
}

// @codeCoverageIgnoreStart
$maintClass = CleanupWatchPages::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
