<?php

namespace App\Domain\Documents;

use RuntimeException;

/** The invoice PDF a notification attaches has not arrived from WHMCS yet (ADR-015); the send waits. */
class DocumentPending extends RuntimeException {}
