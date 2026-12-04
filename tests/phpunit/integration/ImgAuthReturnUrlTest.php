<?php

namespace MediaWiki\Extension\PluggableAuth\Test;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\PluggableAuth\PluggableAuthHooks;
use MediaWiki\Extension\PluggableAuth\PluggableAuthService;
use MediaWiki\Request\FauxRequest;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\PluggableAuth\PluggableAuthService
 * @covers \MediaWiki\Extension\PluggableAuth\PluggableAuthHooks
 */
class ImgAuthReturnUrlTest extends MediaWikiIntegrationTestCase {

	private const URL = 'https://wiki.example/w/img_auth.php/a/ab/Example.png';

	private function getService(): PluggableAuthService {
		return $this->getServiceContainer()->get( 'PluggableAuthService' );
	}

	private function getHooks(): PluggableAuthHooks {
		return new PluggableAuthHooks( $this->getService() );
	}

	public function testStoredUrlIsFoundByToken() {
		$service = $this->getService();
		$request = new FauxRequest();
		$token = $service->storeImgAuthReturnUrl( $request, self::URL );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $token );
		$this->assertNull( $service->getImgAuthReturnUrl( $request, false ), 'no token in request' );

		$request->setVal( PluggableAuthService::IMG_AUTH_TOKEN_PARAM, $token );
		$this->assertSame( self::URL, $service->getImgAuthReturnUrl( $request, false ) );
		$this->assertSame( self::URL, $service->getImgAuthReturnUrl( $request, true ), 'still there' );
		$this->assertNull( $service->getImgAuthReturnUrl( $request, false ), 'removed' );
	}

	public function testUnknownTokenIsIgnored() {
		$service = $this->getService();
		$request = new FauxRequest();
		$service->storeImgAuthReturnUrl( $request, self::URL );
		$request->setVal( PluggableAuthService::IMG_AUTH_TOKEN_PARAM, str_repeat( '0', 32 ) );

		$this->assertNull( $service->getImgAuthReturnUrl( $request, false ) );
	}

	public function testOldestUrlsAreDropped() {
		$service = $this->getService();
		$request = new FauxRequest();
		$tokens = [];
		for ( $i = 0; $i < 21; $i++ ) {
			$tokens[] = $service->storeImgAuthReturnUrl( $request, self::URL . "?$i" );
		}

		$request->setVal( PluggableAuthService::IMG_AUTH_TOKEN_PARAM, $tokens[0] );
		$this->assertNull( $service->getImgAuthReturnUrl( $request, false ) );
		$request->setVal( PluggableAuthService::IMG_AUTH_TOKEN_PARAM, $tokens[1] );
		$this->assertSame( self::URL . '?1', $service->getImgAuthReturnUrl( $request, false ) );
		$request->setVal( PluggableAuthService::IMG_AUTH_TOKEN_PARAM, $tokens[20] );
		$this->assertSame( self::URL . '?20', $service->getImgAuthReturnUrl( $request, false ) );
	}

	public function testPreserveQueryParamsKeepsKnownToken() {
		$request = new FauxRequest();
		$token = $this->getService()->storeImgAuthReturnUrl( $request, self::URL );
		$request->setVal( PluggableAuthService::IMG_AUTH_TOKEN_PARAM, $token );
		RequestContext::getMain()->setRequest( $request );

		$params = [];
		$this->getHooks()->onAuthPreserveQueryParams( $params, [] );

		$this->assertSame( [ PluggableAuthService::IMG_AUTH_TOKEN_PARAM => $token ], $params );
	}

	public function testPreserveQueryParamsIgnoresOtherParams() {
		RequestContext::getMain()->setRequest( new FauxRequest( [
			PluggableAuthService::IMG_AUTH_TOKEN_PARAM => str_repeat( '0', 32 ),
			'auth_for' => 'img_auth',
			'returntourl' => 'https://other.example/',
		] ) );

		$params = [];
		$this->getHooks()->onAuthPreserveQueryParams( $params, [] );

		$this->assertSame( [], $params );
	}

	public function testPostLoginRedirectGoesToStoredUrl() {
		$request = new FauxRequest();
		$token = $this->getService()->storeImgAuthReturnUrl( $request, self::URL );
		$request->setVal( PluggableAuthService::IMG_AUTH_TOKEN_PARAM, $token );
		$context = RequestContext::getMain();
		$context->setRequest( $request );

		$returnTo = 'Main_Page';
		$returnToQuery = [];
		$type = 'successredirect';
		$this->getHooks()->onPostLoginRedirect( $returnTo, $returnToQuery, $type );

		$this->assertSame( self::URL, $context->getOutput()->getRedirect() );
		$this->assertSame( 'success', $type );
		$this->assertSame( 'Main_Page', $returnTo );
		$this->assertNull( $this->getService()->getImgAuthReturnUrl( $request, false ), 'token used up' );
	}

	public function testPostLoginRedirectIgnoresOtherParams() {
		$context = RequestContext::getMain();
		$context->setRequest( new FauxRequest( [
			PluggableAuthService::IMG_AUTH_TOKEN_PARAM => str_repeat( '0', 32 ),
			'auth_for' => 'img_auth',
			'returntourl' => 'https://other.example/',
		] ) );

		$returnTo = 'Main_Page';
		$returnToQuery = [];
		$type = 'successredirect';
		$this->getHooks()->onPostLoginRedirect( $returnTo, $returnToQuery, $type );

		$this->assertSame( '', $context->getOutput()->getRedirect() );
		$this->assertSame( 'successredirect', $type );
	}
}
