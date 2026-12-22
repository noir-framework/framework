<?php

declare(strict_types=1);

namespace Noirapi\Tests\Support;

use Noirapi\Lib\Attributes\RateLimited;

/**
 * Inherits its action, for RateLimitRouteTest.
 */
#[RateLimited('child')]
final class ThrottledChildController extends ThrottledController
{
}
