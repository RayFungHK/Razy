<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy;

use Razy\Http\LogTarget;

/**
 * Prints RepositoryManager::getTrustReport() for the CLI commands. A repository
 * is named by its host: its URL can carry a credential.
 *
 * @internal
 */
final class RepositoryTrustBanner
{
    /**
     * The lookup `install` and `pkg` share: print the trust report it filled,
     * found or not, then say how to search when the code is unknown.
     *
     * @param string $notFound The command's own "not found" line
     * @param string $plural What to search for, e.g. "modules"
     */
    public static function moduleInfo(Terminal $terminal, RepositoryManager $repositories, string $code, string $notFound, string $plural): ?array
    {
        $info = $repositories->getModuleInfo($code);
        self::write($terminal, $repositories);

        if (!$info) {
            $terminal->writeLineLogging($notFound, true);
            $terminal->writeLineLogging('', true);
            $terminal->writeLineLogging('Use search command to find available ' . $plural . ':', true);
            $terminal->writeLineLogging('  {@c:cyan}php Razy.phar search ' . $code . '{@reset}', true);
        }

        return $info;
    }

    public static function write(Terminal $terminal, RepositoryManager $repositories): void
    {
        foreach ($repositories->getTrustReport() as $url => $state) {
            [$label, $outcome] = match ($state) {
                RepositoryManager::TRUST_INVALID => ['{@c:red}[SIGNATURE INVALID]', 'index.sig failed verification against the pinned publisher key; index REFUSED.'],
                RepositoryManager::TRUST_UNSIGNED => ['{@c:yellow}[UNVERIFIED]', 'no index.sig (or no pinned key): integrity is checksum-only.'],
                default => ['{@c:green}[SIGNED]', 'index verified against the pinned publisher key.'],
            };
            $terminal->writeLineLogging($label . '{@reset} ' . LogTarget::host((string) $url, 'a repository') . ' — ' . $outcome, true);
        }
    }
}
