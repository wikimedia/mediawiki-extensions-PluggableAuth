<?php
/*
 * Permission is hereby granted, free of charge, to any person obtaining a
 * copy of this software and associated documentation files (the "Software"),
 * to deal in the Software without restriction, including without limitation
 * the rights to use, copy, modify, merge, publish, distribute, sublicense,
 * and/or sell copies of the Software, and to permit persons to whom the
 * Software is furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
 * FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER
 * DEALINGS IN THE SOFTWARE.
 */

namespace MediaWiki\Extension\PluggableAuth;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\PluggableAuth\Group\GroupProcessorRunner;
use MediaWiki\Output\OutputPage;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\WebRequest;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\Utils\UrlUtils;
use MWCryptRand;
use MWException;
use Psr\Log\LoggerInterface;
use RuntimeException;

class PluggableAuthService {

	public const CONSTRUCTOR_OPTIONS = [
		'PluggableAuth_EnableAutoLogin',
		'PluggableAuth_EnableLocalLogin',
		'PluggableAuth_EnableFastLogout'
	];

	public const IMG_AUTH_TOKEN_PARAM = 'imgauthtoken';

	private const IMG_AUTH_RETURN_URLS_SESSION_KEY = 'PluggableAuthImgAuthReturnUrls';

	private const MAX_IMG_AUTH_RETURN_URLS = 20;

	/**
	 * @var bool
	 */
	private $enableAutoLogin;

	/**
	 * @var bool
	 */
	private $enableLocalLogin;

	/**
	 * @var bool
	 */
	private $enableFastLogout;

	/**
	 * @var array
	 */
	private $loginSpecialPages;

	/**
	 * @var UserFactory
	 */
	private $userFactory;

	/**
	 * @var PluggableAuthFactory
	 */
	private $pluggableAuthFactory;

	/**
	 * @var GroupProcessorRunner
	 */
	private $groupProcessorRunner;

	/**
	 * @var PermissionManager
	 */
	private $permissionManager;

	/**
	 * @var AuthManager
	 */
	private $authManager;

	/**
	 * @var LoggerInterface
	 */
	private $logger;

	private UrlUtils $urlUtils;

	/**
	 * @param ServiceOptions $options
	 * @param ExtensionRegistry $extensionRegistry
	 * @param UserFactory $userFactory
	 * @param PluggableAuthFactory $pluggableAuthFactory
	 * @param GroupProcessorRunner $groupProcessorRunner
	 * @param PermissionManager $permissionManager
	 * @param AuthManager $authManager
	 * @param LoggerInterface $logger
	 * @param UrlUtils $urlUtils
	 */
	public function __construct(
		ServiceOptions $options,
		ExtensionRegistry $extensionRegistry,
		UserFactory $userFactory,
		PluggableAuthFactory $pluggableAuthFactory,
		GroupProcessorRunner $groupProcessorRunner,
		PermissionManager $permissionManager,
		AuthManager $authManager,
		LoggerInterface $logger,
		UrlUtils $urlUtils
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
		$this->enableAutoLogin = $options->get( 'PluggableAuth_EnableAutoLogin' );
		$this->enableLocalLogin = $options->get( 'PluggableAuth_EnableLocalLogin' );
		$this->enableFastLogout = $options->get( 'PluggableAuth_EnableFastLogout' );
		$this->loginSpecialPages = $extensionRegistry->getAttribute( 'PluggableAuthLoginSpecialPages' );
		$this->userFactory = $userFactory;
		$this->pluggableAuthFactory = $pluggableAuthFactory;
		$this->groupProcessorRunner = $groupProcessorRunner;
		$this->permissionManager = $permissionManager;
		$this->authManager = $authManager;
		$this->logger = $logger;
		$this->urlUtils = $urlUtils;
	}

	/**
	 * Adds PluggableAuth login special pages to allowed list.
	 * @param Title $title being checked
	 * @param bool &$whitelisted whether this title is whitelisted
	 */
	public function allowLoginPage(
		Title $title,
		bool &$whitelisted
	): void {
		foreach ( $this->loginSpecialPages as $page ) {
			if ( $title->isSpecial( $page ) ) {
				$whitelisted = true;
				return;
			}
		}
	}

	/**
	 * Locates login button and extra login fields based on weight parameter in config.
	 * Defaults to below default fields if weight is not specified.
	 * @param array &$formDescriptor The special key weight can be set to
	 *        change the order of the fields.
	 */
	public function moveLoginButton(
		array &$formDescriptor
	): void {
		foreach ( $this->pluggableAuthFactory->getConfig() as $name => $config ) {
			if ( isset( $formDescriptor[$name] ) ) {
				$weight = $config['weight'] ?? ( $formDescriptor[$name]['weight'] ?? 101 );
				$formDescriptor[$name]['weight'] = $weight;
			}
			$extraLoginFields = $config['spec']['class']::getExtraLoginFields();
			foreach ( $extraLoginFields as $fieldname => $field ) {
				if ( isset( $formDescriptor[$fieldname] ) ) {
					$weight = $config['weight'] ?? ( $formDescriptor[$fieldname]['weight'] ?? 101 );
					$formDescriptor[$fieldname]['weight'] = $weight;
				}
			}
		}
	}

	/**
	 * Log out.
	 * @param string $old_name The text of the username that just logged out.
	 */
	public function deauthenticate(
		string $old_name
	) {
		$old_user = $this->userFactory->newFromName( $old_name );
		if ( !$old_user ) {
			return;
		}
		$this->logger->debug( 'Deauthenticating ' . $old_name );
		$pluggableauth = $this->pluggableAuthFactory->getInstance();
		if ( $pluggableauth ) {
			$pluggableauth->deauthenticate( $old_user );
			$this->authManager->getRequest()->getSession()->remove(
				PluggableAuthLogin::AUTHENTICATIONPLUGINNAME_SESSION_KEY
			);
		}
		$this->logger->debug( 'Deauthenticated ' . $old_name );
	}

	/**
	 * Redirects ASAP to login
	 * @param Title &$title being used for request
	 * @param OutputPage $out object
	 * @param User $user current user
	 * @param WebRequest $request why we're here
	 *
	 * Note that $title has to be passed by ref so we can replace it.
	 * @throws MWException
	 */
	public function autoLogin(
		Title &$title,
		OutputPage $out,
		User $user,
		WebRequest $request
	) {
		if ( !$this->shouldRedirectToLogin( $title, $user ) ) {
			return;
		}
		foreach ( $this->loginSpecialPages as $page ) {
			if ( $title->isSpecial( $page ) ) {
				return;
			}
		}

		$oldTitle = $title;
		$title = SpecialPage::getTitleFor( 'Userlogin' );
		$url = $title->getFullURL( [
			'returnto' => $oldTitle,
			'returntoquery' => $request->getRawQueryString()
		] );
		if ( $url ) {
			header( 'Location: ' . $url );
		} else {
			throw new MWException( "Could not determine URL for Special:Userlogin" );
		}
		exit;
	}

	/**
	 * Redirect an anonymous img_auth.php request to the login page. The file URL
	 * is kept in the session under a random token, and only the token goes in the
	 * login URL.
	 *
	 * @param Title $title
	 * @param User $user
	 * @param string $url
	 * @param WebRequest $request
	 * @return void
	 */
	public function autoLoginOnImgAuth( Title $title, User $user, string $url, WebRequest $request ) {
		if ( !$this->shouldRedirectToLogin( $title, $user ) ) {
			return;
		}
		$token = $this->storeImgAuthReturnUrl( $request, $url );
		$title = SpecialPage::getTitleFor( 'Userlogin' );
		$url = $title->getFullURL( [ self::IMG_AUTH_TOKEN_PARAM => $token ] );
		if ( $url ) {
			header( 'Location: ' . $url );
		} else {
			throw new RuntimeException( "Could not determine URL for Special:Userlogin" );
		}
		exit;
	}

	/**
	 * Store an img_auth.php URL in the session and return its token
	 *
	 * @param WebRequest $request
	 * @param string $url
	 * @return string
	 */
	public function storeImgAuthReturnUrl( WebRequest $request, string $url ): string {
		$token = MWCryptRand::generateHex( 32 );
		$session = $request->getSession();
		$urls = $session->get( self::IMG_AUTH_RETURN_URLS_SESSION_KEY );
		$urls = is_array( $urls ) ? $urls : [];
		$urls[$token] = $url;
		$urls = array_slice( $urls, -self::MAX_IMG_AUTH_RETURN_URLS, null, true );
		$session->set( self::IMG_AUTH_RETURN_URLS_SESSION_KEY, $urls );
		$session->persist();
		$session->save();
		return $token;
	}

	/**
	 * Look up the img_auth.php URL stored for the token in the request
	 *
	 * @param WebRequest $request
	 * @param bool $remove whether to remove the URL from the session
	 * @return string|null
	 */
	public function getImgAuthReturnUrl( WebRequest $request, bool $remove ): ?string {
		$token = $request->getVal( self::IMG_AUTH_TOKEN_PARAM );
		if ( $token === null || $token === '' ) {
			return null;
		}
		$session = $request->getSession();
		$urls = $session->get( self::IMG_AUTH_RETURN_URLS_SESSION_KEY );
		if ( !is_array( $urls ) || !isset( $urls[$token] ) ) {
			return null;
		}
		$url = $urls[$token];
		if ( $remove ) {
			unset( $urls[$token] );
			$session->set( self::IMG_AUTH_RETURN_URLS_SESSION_KEY, $urls );
		}
		return $url;
	}

	/**
	 * @param Title $title
	 * @param User $user
	 * @return bool
	 */
	private function shouldRedirectToLogin( Title $title, User $user ): bool {
		if ( !$this->enableAutoLogin || $user->isRegistered() ) {
			return false;
		}
		// Auto login hides the wiki from anonymous readers even when everyone may
		// read it. Otherwise, only pages anonymous readers may not see redirect,
		// so pages in $wgWhitelistRead stay readable.
		return $this->permissionManager->isEveryoneAllowed( 'read' ) ||
			!$this->permissionManager->userCan( 'read', $user, $title );
	}

	/**
	 * Remove logout link from skin if auto login is enabled and local login is not enabled.
	 * @param array &$links URLs to modify
	 */
	public function modifyLogoutLink( array &$links ) {
		if ( !isset( $links['user-menu']['logout'] ) ) {
			return;
		}

		if ( $this->enableAutoLogin && !$this->enableLocalLogin ) {
			unset( $links['user-menu']['logout'] );
			return;
		}

		$pluggableauth = $this->pluggableAuthFactory->getInstance();
		if ( !$pluggableauth || !$pluggableauth->shouldOverrideDefaultLogout() ) {
			return;
		}

		$links['user-menu']['pluggableauth-logout'] = $links['user-menu']['logout'];
		if ( $this->enableFastLogout ) {
			$parsedOrigHref = $this->urlUtils->parse(
				$this->urlUtils->expand( $links['user-menu']['pluggableauth-logout']['href'] ) ?? ''
			);
			$query = wfCgiToArray( $parsedOrigHref['query'] ?? '' );
			if ( isset( $query['title'] ) ) {
				unset( $query['title'] );
			}
			$pluggableAuthLogout = SpecialPage::getTitleFor( 'PluggableAuthLogout' );
			$links['user-menu']['pluggableauth-logout']['href'] = $pluggableAuthLogout->getLinkURL( $query );
		}
		unset( $links['user-menu']['logout'] );
	}

	/**
	 * Populate groups after the local user is created
	 * Called immediately after a local user has been created and saved to the database.
	 * @param User $user current user
	 * @param bool $autocreated whether the user was autocreated
	 */
	public function populateGroups(
		User $user,
		bool $autocreated
	) {
		if ( $autocreated ) {
			$pluggableauth = $this->pluggableAuthFactory->getInstance();
			if ( $pluggableauth ) {
				$userIdentity = new UserIdentityValue( $user->getId(), $user->getName() );
				$this->groupProcessorRunner->run( $userIdentity, $pluggableauth );
			}
		}
	}

	/**
	 * Removes CreateAccount special page if local login is not enabled.
	 * @param array &$list
	 */
	public function updateSpecialPages( array &$list ) {
		if ( !$this->enableLocalLogin ) {
			unset( $list['CreateAccount'] );
		}
	}
}
