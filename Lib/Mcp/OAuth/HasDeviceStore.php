<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

/**
 * A Store that can keep the device flow's requests (RFC 8628), which the flow needs: MemoryStore and PdoStore are.
 * A project's own Store implements it to offer the device flow.
 */
interface HasDeviceStore
{
    public function devices(): DeviceStore;
}
