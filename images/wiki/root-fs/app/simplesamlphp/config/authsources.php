<?php

$idpRemoteMetaData = require( __DIR__ . '/_bluespice-saml20-idp-remote-meta.php' );

$baseUrl = $GLOBALS['wgServer'] = bsAssembleURL( 'WIKI_PROTOCOL', 'WIKI_HOST', 'WIKI_PORT' );

$config = [
	'admin' => [
		'core:AdminPassword',
	],
	'default-sp' => [
		'saml:SP',
		'entityID' => $baseUrl,
		'idp' => $idpRemoteMetaData['entityid'],
		'discoURL' => null,
		// Can be mounted from secrets (Kubernetes: Secret)
		'privatekey' => getenv( 'SAML_PRIVATE_KEY_FILE' ) ?: '/data/simplesamlphp/certs/saml.pem',
		'certificate' => getenv( 'SAML_CERTIFICATE_FILE' ) ?: '/data/simplesamlphp/certs/saml.crt',
		'NameIDPolicy' => []
	]
];

unset( $idpRemoteMetaData );
unset( $baseUrl );
