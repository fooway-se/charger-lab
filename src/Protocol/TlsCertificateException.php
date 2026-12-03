<?php

declare(strict_types=1);

namespace ChargerEmulator\Protocol;

use RuntimeException;

/** Indicates that a secure CSMS endpoint presented an invalid TLS server certificate. */
final class TlsCertificateException extends RuntimeException
{
}
