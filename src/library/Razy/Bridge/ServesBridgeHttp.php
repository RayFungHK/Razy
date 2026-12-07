<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace Razy\Bridge;

use Razy\Exception\ConfigurationException;
use Razy\Module\ModuleStatus;

/**
 * R1: the Agent door that mounts the HTTP bridge (kept beside the bridge so
 * Agent.php stays within its size baseline).
 *
 * @internal Used by Razy\Agent only
 */
trait ServesBridgeHttp
{
    /**
     * R1: answer signed bridge calls over HTTP at `$endpoint`'s path for this dist.
     *
     * The endpoint runs in the request-resolver stage, before the route table, and
     * dispatches to the bridge commands (`addBridgeCommand`) of every loaded module,
     * through each module's `__onBridgeCall()`. Mount it once per dist, in
     * `__onLoad`: a compiled boot does not re-run `__onInit`, so a mount there is
     * refused instead of vanishing silently. Protocol: docs/bridge-http.md.
     *
     * @return $this Fluent interface
     *
     * @throws ConfigurationException When called from __onInit
     */
    public function serveBridgeHttp(HttpEndpoint $endpoint): static
    {
        if ($this->module->getStatus() === ModuleStatus::Initialing) {
            throw new ConfigurationException('Mount the HTTP bridge in __onLoad, not __onInit: a compiled boot does not re-run __onInit.');
        }
        $this->module->serveBridgeHttp($endpoint);

        return $this;
    }
}
