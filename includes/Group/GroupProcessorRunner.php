<?php

namespace MediaWiki\Extension\PluggableAuth\Group;

use MediaWiki\Extension\PluggableAuth\CaseInsensitiveHashConfig;
use MediaWiki\Extension\PluggableAuth\PluggableAuthPlugin;
use MediaWiki\User\UserIdentity;
use MWException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class GroupProcessorRunner implements LoggerAwareInterface {

	private LoggerInterface $logger;

	public function __construct(
		private readonly GroupProcessorFactory $groupProcessorFactory,
	) {
		$this->logger = new NullLogger();
	}

	/**
	 * @inheritDoc
	 */
	public function setLogger( LoggerInterface $logger ): void {
		$this->logger = $logger;
	}

	public function run( UserIdentity $user, PluggableAuthPlugin $pluggableauth ): void {
		$groupSyncs = $pluggableauth->getGroupSyncs();
		if ( $groupSyncs === [] ) {
			$this->logger->debug( "No groupsync set." );
			return;
		}
		$pluginAttributes = $pluggableauth->getAttributes( $user );
		foreach ( $groupSyncs as $name => $config ) {
			try {
				$groupSyncConfig = new CaseInsensitiveHashConfig( $config );
				if ( !$groupSyncConfig->has( 'type' ) ) {
					throw new MWException( "No type set for '$name' groupsync!" );
				}
				$type = $groupSyncConfig->get( 'type' );
				$this->logger->debug( "Running '$name' groupsync of type '$type' with attributes: "
					. json_encode( $pluginAttributes )
				);
				$processor = $this->groupProcessorFactory->getInstance( $type );
				$processor->run( $user, $pluginAttributes, $groupSyncConfig );
			} catch ( MWException $e ) {
				$this->logger->error(
					"Error creating '$name' groupsync: {$e->getMessage()}"
				);
			}
		}
	}
}
