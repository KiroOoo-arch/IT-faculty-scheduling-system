<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when Track A demo database target verification fails closed.
 *
 * Messages describe the violated safety rule only and never embed credentials,
 * passwords, DSNs, or connection strings.
 */
final class DemoDatabaseTargetException extends RuntimeException
{
}
