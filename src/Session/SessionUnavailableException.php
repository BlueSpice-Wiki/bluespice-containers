<?php

namespace MediaWiki\Extension\CollabPads\Backend\Session;

use RuntimeException;

/**
 * Thrown when a session can not be served by this node, e.g. because another
 * node holds its lease
 */
class SessionUnavailableException extends RuntimeException {
}
