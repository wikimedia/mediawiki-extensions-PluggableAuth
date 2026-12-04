<?php

namespace MediaWiki\Extension\PluggableAuth\Test;

use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\PluggableAuth\ContinueAuthenticationRequest;
use MediaWiki\Extension\PluggableAuth\PluggableAuthFactory;
use MediaWiki\Extension\PluggableAuth\PrimaryAuthenticationProvider;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWikiIntegrationTestCase;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\Extension\PluggableAuth\PrimaryAuthenticationProvider
 */
class PrimaryAuthenticationProviderTest extends MediaWikiIntegrationTestCase {

	private function newProvider( UserFactory $userFactory ): PrimaryAuthenticationProvider {
		$config = new HashConfig( [ 'PluggableAuth_EnableLocalProperties' => false ] );
		$provider = new PrimaryAuthenticationProvider(
			$config,
			$userFactory,
			$this->createMock( PluggableAuthFactory::class )
		);
		$authManager = $this->createMock( AuthManager::class );
		$authManager->method( 'getAuthenticationSessionData' )->willReturn( null );
		$provider->init(
			new NullLogger(),
			$authManager,
			$this->getServiceContainer()->getHookContainer(),
			$config,
			$this->getServiceContainer()->getUserNameUtils()
		);
		return $provider;
	}

	public function testContinuePrimaryAuthenticationWithoutUsername() {
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->expects( $this->never() )->method( 'newFromName' );
		$provider = $this->newProvider( $userFactory );

		$response = $provider->continuePrimaryAuthentication( [ new ContinueAuthenticationRequest() ] );

		$this->assertSame( AuthenticationResponse::FAIL, $response->status );
		$this->assertSame( 'pluggableauth-authentication-workflow-failure', $response->message->getKey() );
	}

	public function testContinuePrimaryAuthenticationWithUsername() {
		$user = $this->createMock( User::class );
		$user->method( 'getId' )->willReturn( 0 );
		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newFromName' )->with( 'NewPluggableAuthUser' )->willReturn( $user );
		$provider = $this->newProvider( $userFactory );
		$request = new ContinueAuthenticationRequest();
		$request->username = 'NewPluggableAuthUser';

		$response = $provider->continuePrimaryAuthentication( [ $request ] );

		$this->assertSame( AuthenticationResponse::PASS, $response->status );
		$this->assertSame( 'NewPluggableAuthUser', $response->username );
	}
}
