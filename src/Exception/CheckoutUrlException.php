<?php

declare(strict_types=1);

namespace Paymos\Yii2\Exception;

/**
 * Thrown when a Paymos checkout redirect URL or API base URL fails strict origin pinning.
 */
final class CheckoutUrlException extends PaymosExtensionException
{
}
