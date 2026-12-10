<?php

use MediaWiki\Maintenance\LoggedUpdateMaintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

class PopulatePageReadConfirmationsActor extends LoggedUpdateMaintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Populates page_read_confirmations.prc_actor from page_read_confirmations.prc_user' );
		$this->setBatchSize( 100 );
		$this->requireExtension( 'PageReadConfirmations' );
	}

	/**
	 * @return string
	 */
	protected function getUpdateKey() {
		return 'PageReadConfirmations-' . __CLASS__;
	}

	/**
	 * @return bool
	 */
	protected function doDBUpdates() {
		$dbw = $this->getPrimaryDB();
		if ( !$dbw->fieldExists( 'page_read_confirmations', 'prc_actor', __METHOD__ ) ) {
			$this->output( "Field page_read_confirmations.prc_actor does not exist, run update.php first\n" );
			return false;
		}
		$userIdentityLookup = $this->getServiceContainer()->getUserIdentityLookup();
		$actorNormalization = $this->getServiceContainer()->getActorNormalization();

		$updated = 0;
		$unknown = 0;
		$lastUserId = 0;
		while ( true ) {
			$userIds = $dbw->newSelectQueryBuilder()
				->select( 'prc_user' )
				->distinct()
				->from( 'page_read_confirmations' )
				->where( [
					'prc_actor' => 0,
					$dbw->expr( 'prc_user', '>', $lastUserId ),
				] )
				->orderBy( 'prc_user' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ )
				->fetchFieldValues();
			if ( !$userIds ) {
				break;
			}
			foreach ( $userIds as $userId ) {
				$lastUserId = (int)$userId;
				$user = $userIdentityLookup->getUserIdentityByUserId( $lastUserId );
				if ( !$user ) {
					$this->output( "User with ID $lastUserId does not exist, skipping\n" );
					$unknown++;
					continue;
				}
				$actorId = $actorNormalization->acquireActorId( $user, $dbw );
				$dbw->newUpdateQueryBuilder()
					->update( 'page_read_confirmations' )
					->set( [ 'prc_actor' => $actorId ] )
					->where( [ 'prc_user' => $lastUserId, 'prc_actor' => 0 ] )
					->caller( __METHOD__ )
					->execute();
				$updated += $dbw->affectedRows();
			}
			$this->waitForReplication();
		}

		$this->output( "Populated prc_actor for $updated rows, $unknown unknown user IDs skipped\n" );
		return true;
	}
}

$maintClass = PopulatePageReadConfirmationsActor::class;
require_once RUN_MAINTENANCE_IF_MAIN;
