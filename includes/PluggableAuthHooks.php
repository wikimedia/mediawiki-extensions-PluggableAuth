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

use MediaWiki\Actions\ActionEntryPoint;
use MediaWiki\Auth\Hook\AuthPreserveQueryParamsHook;
use MediaWiki\Auth\Hook\LocalUserCreatedHook;
use MediaWiki\Context\RequestContext;
use MediaWiki\Hook\BeforeInitializeHook;
use MediaWiki\Hook\ImgAuthBeforeStreamHook;
use MediaWiki\Hook\LoginFormValidErrorMessagesHook;
use MediaWiki\Hook\PostLoginRedirectHook;
use MediaWiki\Hook\SkinTemplateNavigation__UniversalHook;
use MediaWiki\Hook\UserLogoutCompleteHook;
use MediaWiki\Output\OutputPage;
use MediaWiki\Permissions\Hook\TitleReadWhitelistHook;
use MediaWiki\Request\WebRequest;
use MediaWiki\SpecialPage\Hook\AuthChangeFormFieldsHook;
use MediaWiki\SpecialPage\Hook\SpecialPage_initListHook;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MWException;

class PluggableAuthHooks implements
	TitleReadWhitelistHook,
	AuthChangeFormFieldsHook,
	UserLogoutCompleteHook,
	BeforeInitializeHook,
	SkinTemplateNavigation__UniversalHook,
	LocalUserCreatedHook,
	SpecialPage_initListHook,
	LoginFormValidErrorMessagesHook,
	ImgAuthBeforeStreamHook,
	AuthPreserveQueryParamsHook,
	PostLoginRedirectHook
{

	/**
	 * @var PluggableAuthService
	 */
	private $pluggableAuthService;

	/**
	 * @param PluggableAuthService $pluggableAuthService
	 */
	public function __construct( PluggableAuthService $pluggableAuthService ) {
		$this->pluggableAuthService = $pluggableAuthService;
	}

	/**
	 * Implements TitleReadWhitelist hook.
	 * See https://www.mediawiki.org/wiki/Manual:Hooks/TitleReadWhitelist
	 * Adds PluggableAuth login special pages to whitelist.
	 *
	 * @param Title $title being checked
	 * @param User $user Current user
	 * @param bool &$whitelisted whether this title is whitelisted
	 * @since 2.0
	 */
	public function onTitleReadWhitelist( $title, $user, &$whitelisted ) {
		$this->pluggableAuthService->allowLoginPage( $title, $whitelisted );
	}

	/**
	 * Implements AuthChangeFormFields hook.
	 * See https://www.mediawiki.org/wiki/Manual:Hooks/AuthChangeFormFields
	 * Moves login button to bottom of form.
	 *
	 * @since 2.0
	 * @param array $requests AuthenticationRequests the fields are created from
	 * @param array $fieldInfo union of AuthenticationRequest::getFieldInfo()
	 * @param array &$formDescriptor The special key weight can be set to
	 *        change the order of the fields.
	 * @param string $action one of the AuthManager::ACTION_* constants.
	 */
	public function onAuthChangeFormFields( $requests, $fieldInfo, &$formDescriptor, $action ) {
		$this->pluggableAuthService->moveLoginButton( $formDescriptor );
	}

	/**
	 * Implements UserLogoutComplete hook.
	 * See https://www.mediawiki.org/wiki/Manual:Hooks/UserLogoutComplete
	 * Calls deauthenticate hook in authentication plugin.
	 *
	 * @since 2.0
	 * @param User $user User after logout (won't have name, ID, etc.)
	 * @param string &$inject_html Any HTML to inject after the logout message.
	 * @param string $oldName The text of the username that just logged out.
	 */
	public function onUserLogoutComplete( $user, &$inject_html, $oldName ) {
		$this->pluggableAuthService->deauthenticate( $oldName );
	}

	/**
	 * Grab the page request early
	 * See https://www.mediawiki.org/wiki/Manual:Hooks/BeforeInitialize
	 * Redirects ASAP to login
	 * @param Title $title being used for request
	 * @param null $unused
	 * @param OutputPage $output object
	 * @param User $user current user
	 * @param WebRequest $request why we're here
	 * @param ActionEntryPoint $mediaWikiEntryPoint
	 *
	 * Note that $title has to be passed by ref so we can replace it.
	 * @throws MWException
	 */
	public function onBeforeInitialize( $title, $unused, $output, $user, $request, $mediaWikiEntryPoint ) {
		$this->pluggableAuthService->autoLogin( $title, $output, $user, $request );
	}

	/**
	 * Try to authenticate if the user is trying to view an image
	 * Step 1: Check if the user is trying to view an image redirect to login if necessary
	 *
	 * @param Title &$title
	 * @param string &$path
	 * @param string &$name
	 * @param array &$result
	 * @return void
	 */
	public function onImgAuthBeforeStream( &$title, &$path, &$name, &$result ) {
		if ( $this->isImageWhitelisted( $title ) ) {
			return;
		}
		$context = RequestContext::getMain();
		$request = $context->getRequest();
		$this->pluggableAuthService->autoLoginOnImgAuth(
			$title, $context->getUser(), $request->getFullRequestURL(), $request
		);
	}

	/**
	 * @param Title $title
	 * @return bool
	 */
	private function isImageWhitelisted( Title $title ): bool {
		$config = RequestContext::getMain()->getConfig();
		$list = $config->get( 'WhitelistRead' ) ?: [];
		$regExpressions = $config->get( 'WhitelistReadRegexp' ) ?: [];

		foreach ( $list as $whitelistedTitle ) {
			if ( $title->getPrefixedText() === $whitelistedTitle ) {
				return true;
			}
		}

		foreach ( $regExpressions as $regExp ) {
			if ( preg_match( $regExp, $title->getPrefixedText() ) === 1 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Step 2: Keep the img_auth.php token through the login flow
	 *
	 * @param array &$params
	 * @param array $options
	 * @return void
	 */
	public function onAuthPreserveQueryParams( array &$params, array $options ) {
		$request = RequestContext::getMain()->getRequest();
		if ( $this->pluggableAuthService->getImgAuthReturnUrl( $request, false ) === null ) {
			return;
		}
		$params[PluggableAuthService::IMG_AUTH_TOKEN_PARAM] =
			$request->getVal( PluggableAuthService::IMG_AUTH_TOKEN_PARAM );
	}

	/**
	 * Step 3: Redirect to the img_auth.php URL after login
	 * @param string &$returnTo
	 * @param string[] &$returnToQuery
	 * @param string &$type
	 * @return void
	 */
	public function onPostLoginRedirect( &$returnTo, &$returnToQuery, &$type ) {
		$context = RequestContext::getMain();
		$returnToUrl = $this->pluggableAuthService->getImgAuthReturnUrl( $context->getRequest(), true );
		if ( $returnToUrl === null ) {
			return;
		}
		// Core redirects to $returnTo only for 'successredirect'; with any other
		// type it leaves this redirect in place
		$context->getOutput()->redirect( $returnToUrl );
		$type = 'success';
	}

	// phpcs:disable MediaWiki.NamingConventions.LowerCamelFunctionsName.FunctionName
	// phpcs:disable MediaWiki.Commenting.FunctionAnnotations.UnrecognizedAnnotation

	/**
	 * Implements SkinTemplateNavigation::Universal hook.
	 * See https://www.mediawiki.org/wiki/Manual:Hooks/SkinTemplateNavigation::Universal
	 * Removes logout link from skin if auto login is enabled and local login
	 * is not enabled.
	 *
	 * @inheritDoc
	 * @SuppressWarnings(PHPMD.CamelCaseMethodName)
	 */
	public function onSkinTemplateNavigation__Universal( $sktemplate, &$links ): void {
		$this->pluggableAuthService->modifyLogoutLink( $links );
	}

	/**
	 * Implements LocalUserCreated hook.
	 * See https://www.mediawiki.org/wiki/Manual:Hooks/LocalUserCreated
	 * Populate groups after the local user is created
	 * Called immediately after a local user has been created and saved to the database.
	 *
	 * @since 5.5
	 *
	 * @param User $user current user
	 * @param bool $autocreated whether the user was autocreated
	 */
	public function onLocalUserCreated( $user, $autocreated ) {
		$this->pluggableAuthService->populateGroups( $user, $autocreated );
	}

	/**
	 * Implements SpecialPage_initList hook.
	 * See https://www.mediawiki.org/wiki/Manual:Hooks/SpecialPage_initList
	 * Removes CreateAccount special page if local login is not enabled.
	 *
	 * @since 6.0
	 *
	 * @param array &$list
	 * @phpcs:disable MediaWiki.NamingConventions.LowerCamelFunctionsName.FunctionName
	 */
	public function onSpecialPage_initList( &$list ) {
		$this->pluggableAuthService->updateSpecialPages( $list );
	}

	/**
	 * Implements extension registration callback.
	 * See https://www.mediawiki.org/wiki/Manual:Extension_registration#Customizing_registration
	 * Removes password providers if local login is not enabled.
	 *
	 * @since 2.0
	 */
	public static function onRegistration() {
		if ( $GLOBALS['wgPluggableAuth_EnableLocalLogin'] ) {
			return;
		}
		$passwordProviders = [
			'MediaWiki\Auth\LocalPasswordPrimaryAuthenticationProvider',
			'MediaWiki\Auth\TemporaryPasswordPrimaryAuthenticationProvider'
		];
		$providers = $GLOBALS['wgAuthManagerAutoConfig'];
		if ( isset( $providers['primaryauth'] ) ) {
			$primaries = $providers['primaryauth'];
			foreach ( $primaries as $key => $provider ) {
				if ( in_array( $provider['class'], $passwordProviders ) ) {
					unset( $GLOBALS['wgAuthManagerAutoConfig']['primaryauth'][$key] );
				}
			}
		}
	}

	/**
	 * @param array &$messages
	 * @return void
	 *
	 * @since 7.3.0
	 */
	public function onLoginFormValidErrorMessages( array &$messages ) {
		$messages[] = 'pluggableauth-fatal-error';
	}
}
