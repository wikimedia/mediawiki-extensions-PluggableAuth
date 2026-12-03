<?php

namespace MediaWiki\Extension\PluggableAuth;

use MediaWiki\Rest\RequestInterface;
use MediaWiki\Rest\ResponseInterface;
use MediaWiki\Session\SessionManagerInterface;

interface BackchannelLogoutAwarePlugin {

	public function canHandle( RequestInterface $request ): bool;

	public function performBackchannelLogout(
		RequestInterface $request,
		ResponseInterface $response,
		SessionManagerInterface $sessionManager
	): void;
}
