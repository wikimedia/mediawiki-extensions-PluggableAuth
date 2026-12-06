<?php

namespace MediaWiki\Extension\PluggableAuth\Test;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\PluggableAuth\Group\GroupProcessorRunner;
use MediaWiki\Extension\PluggableAuth\PluggableAuthFactory;
use MediaWiki\Extension\PluggableAuth\PluggableAuthPlugin;
use MediaWiki\Extension\PluggableAuth\PluggableAuthService;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWikiIntegrationTestCase;
use Psr\Log\LoggerInterface;
use Wikimedia\TestingAccessWrapper;

class PluggableAuthServiceTest extends MediaWikiIntegrationTestCase {

	/**
	 * @param array $links
	 * @param array $expectedLinks
	 * @param array $options
	 * @param bool $shouldOverrideDefaultLogout
	 * @param string $msg
	 * @return void
	 * @throws \PHPUnit\Framework\MockObject\Exception
	 * @covers       MediaWiki\Extension\PluggableAuth\PluggableAuthService::modifyLogoutLink
	 * @dataProvider provideTestModifyLogoutLinkData
	 */
	public function testModifyLogoutLink( $links, $expectedLinks, $options, $shouldOverrideDefaultLogout, $msg ) {
		$serviceOptions = new ServiceOptions(
			PluggableAuthService::CONSTRUCTOR_OPTIONS,
			$options
		);
		$extensionRegistry = $this->createMock( ExtensionRegistry::class );
		$userFactory = $this->createMock( UserFactory::class );
		$pluggableAuthPlugin = $this->createMock( PluggableAuthPlugin::class );
		$pluggableAuthPlugin->method( 'shouldOverrideDefaultLogout' )->willReturn( $shouldOverrideDefaultLogout );
		$pluggableAuthFactory = $this->createMock( PluggableAuthFactory::class );
		$pluggableAuthFactory->method( 'getInstance' )->willReturn( $pluggableAuthPlugin );
		$groupProcessorRunner = $this->createMock( GroupProcessorRunner::class );
		$permissionManager = $this->createMock( PermissionManager::class );
		$authManager = $this->createMock( AuthManager::class );
		$logger = $this->createMock( LoggerInterface::class );
		$service = new PluggableAuthService(
			$serviceOptions,
			$extensionRegistry,
			$userFactory,
			$pluggableAuthFactory,
			$groupProcessorRunner,
			$permissionManager,
			$authManager,
			$logger,
			$this->getServiceContainer()->getUrlUtils()
		);

		$service->modifyLogoutLink( $links );

		$this->assertEquals( $expectedLinks, $links, $msg );
	}

	public static function provideTestModifyLogoutLinkData() {
		return [
			'no-replacement' => [
				[
					'user-menu' => [
						'logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:Userlogout&returnto=Main_Page'
						]
					]
				],
				[
					'user-menu' => [
						'logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:Userlogout&returnto=Main_Page'
						]
					]
				],
				[
					'PluggableAuth_EnableAutoLogin' => false,
					'PluggableAuth_EnableLocalLogin' => false,
					'PluggableAuth_EnableFastLogout' => false
				],
				false,
				'Should not replace link',
			],
			'no-logout-link' => [
				[],
				[],
				[
					'PluggableAuth_EnableAutoLogin' => false,
					'PluggableAuth_EnableLocalLogin' => false,
					'PluggableAuth_EnableFastLogout' => false
				],
				true,
				'Should not add a custom logout link or emit errors',
			],
			'regular-replacement' => [
				[
					'user-menu' => [
						'logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:Userlogout&returnto=Main_Page'
						]
					]
				],
				[
					'user-menu' => [
						'pluggableauth-logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:Userlogout&returnto=Main_Page'
						]
					]
				],
				[
					'PluggableAuth_EnableAutoLogin' => false,
					'PluggableAuth_EnableLocalLogin' => false,
					'PluggableAuth_EnableFastLogout' => false
				],
				true,
				'Should add custom Special:Userlogout url with proper `returnto`',
			],
			'regular-replacement-fast' => [
				[
					'user-menu' => [
						'logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:Userlogout&returnto=Main_Page'
						]
					]
				],
				[
					'user-menu' => [
						'pluggableauth-logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:PluggableAuthLogout&returnto=Main_Page'
						]
					]
				],
				[
					'PluggableAuth_EnableAutoLogin' => false,
					'PluggableAuth_EnableLocalLogin' => false,
					'PluggableAuth_EnableFastLogout' => true
				],
				true,
				'Should add custom Special:PluggableAuthLogout url with proper `returnto`',
			],
			'remove-link-due-to-autologin' => [
				[
					'user-menu' => [
						'logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:Userlogout&returnto=Main_Page'
						]
					]
				],
				[
					'user-menu' => []
				],
				[
					'PluggableAuth_EnableAutoLogin' => true,
					'PluggableAuth_EnableLocalLogin' => false,
					'PluggableAuth_EnableFastLogout' => false
				],
				true,
				'Should remove logout link because of `AutoLogin`',
			],
			'replacement-due-to-local-login-with-auto-login' => [
				[
					'user-menu' => [
						'logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:Userlogout&returnto=Main_Page'
						]
					]
				],
				[
					'user-menu' => [
						'pluggableauth-logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:Userlogout&returnto=Main_Page'
						]
					]
				],
				[
					'PluggableAuth_EnableAutoLogin' => true,
					'PluggableAuth_EnableLocalLogin' => true,
					'PluggableAuth_EnableFastLogout' => false
				],
				true,
				'Should replace logout link because of `LocalLogin`',
			],
			'replacement-due-to-local-login-with-auto-login-fast' => [
				[
					'user-menu' => [
						'logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:Userlogout&returnto=Main_Page'
						]
					]
				],
				[
					'user-menu' => [
						'pluggableauth-logout' => [
							'text' => 'Log out',
							'href' => '/index.php?title=Special:PluggableAuthLogout&returnto=Main_Page'
						]
					]
				],
				[
					'PluggableAuth_EnableAutoLogin' => true,
					'PluggableAuth_EnableLocalLogin' => true,
					'PluggableAuth_EnableFastLogout' => true
				],
				true,
				'Should replace logout link (fast) because of `LocalLogin`',
			]
		];
	}

	/**
	 * @covers MediaWiki\Extension\PluggableAuth\PluggableAuthService::shouldRedirectToLogin
	 * @dataProvider provideShouldRedirectToLogin
	 */
	public function testShouldRedirectToLogin(
		bool $enableAutoLogin, bool $registered, bool $everyoneCanRead, bool $userCanRead, bool $expected
	) {
		$serviceOptions = new ServiceOptions(
			PluggableAuthService::CONSTRUCTOR_OPTIONS,
			[
				'PluggableAuth_EnableAutoLogin' => $enableAutoLogin,
				'PluggableAuth_EnableLocalLogin' => false,
				'PluggableAuth_EnableFastLogout' => false
			]
		);
		$permissionManager = $this->createMock( PermissionManager::class );
		$permissionManager->method( 'isEveryoneAllowed' )->with( 'read' )->willReturn( $everyoneCanRead );
		$permissionManager->method( 'userCan' )->willReturn( $userCanRead );
		$user = $this->createMock( User::class );
		$user->method( 'isRegistered' )->willReturn( $registered );
		$service = TestingAccessWrapper::newFromObject( new PluggableAuthService(
			$serviceOptions,
			$this->createMock( ExtensionRegistry::class ),
			$this->createMock( UserFactory::class ),
			$this->createMock( PluggableAuthFactory::class ),
			$this->createMock( GroupProcessorRunner::class ),
			$permissionManager,
			$this->createMock( AuthManager::class ),
			$this->createMock( LoggerInterface::class ),
			$this->getServiceContainer()->getUrlUtils()
		) );

		$this->assertSame(
			$expected,
			$service->shouldRedirectToLogin( $this->createMock( Title::class ), $user )
		);
	}

	/**
	 * @covers MediaWiki\Extension\PluggableAuth\PluggableAuthService::updateSpecialPages
	 * @dataProvider provideUpdateSpecialPages
	 */
	public function testUpdateSpecialPages( bool $enableLocalLogin, array $expected ) {
		$service = new PluggableAuthService(
			new ServiceOptions(
				PluggableAuthService::CONSTRUCTOR_OPTIONS,
				[
					'PluggableAuth_EnableAutoLogin' => false,
					'PluggableAuth_EnableLocalLogin' => $enableLocalLogin,
					'PluggableAuth_EnableFastLogout' => false
				]
			),
			$this->createMock( ExtensionRegistry::class ),
			$this->createMock( UserFactory::class ),
			$this->createMock( PluggableAuthFactory::class ),
			$this->createMock( GroupProcessorRunner::class ),
			$this->createMock( PermissionManager::class ),
			$this->createMock( AuthManager::class ),
			$this->createMock( LoggerInterface::class ),
			$this->getServiceContainer()->getUrlUtils()
		);
		$list = [
			'ChangeCredentials' => 'ChangeCredentials',
			'ChangePassword' => 'ChangePassword',
			'CreateAccount' => 'CreateAccount',
		];

		$service->updateSpecialPages( $list );

		$this->assertSame( $expected, array_keys( $list ) );
	}

	public static function provideUpdateSpecialPages() {
		return [
			'local login enabled' => [ true, [ 'ChangeCredentials', 'ChangePassword', 'CreateAccount' ] ],
			'local login disabled' => [ false, [ 'ChangeCredentials' ] ],
		];
	}

	public static function provideShouldRedirectToLogin() {
		// enableAutoLogin, registered, everyoneCanRead, userCanRead, expected
		return [
			'auto login disabled' => [ false, false, true, true, false ],
			'registered user' => [ true, true, true, true, false ],
			'public wiki' => [ true, false, true, true, true ],
			'private wiki' => [ true, false, false, false, true ],
			'private wiki, page in $wgWhitelistRead' => [ true, false, false, true, false ],
		];
	}
}
