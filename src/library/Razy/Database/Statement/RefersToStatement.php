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

namespace Razy\Database\Statement;

use Razy\Database\Statement;
use Razy\Exception\QueryException;
use WeakReference;

/**
 * The link from a part of a Statement back to it.
 *
 * RZ-DB-SESSION: a Statement gives the parts it owns a WeakReference. A strong
 * link would make every Statement a cycle that keeps its Database, and with it
 * the server session, until PHP's cycle collector runs. A part created directly
 * with a Statement keeps it alive.
 *
 * @internal
 */
trait RefersToStatement
{
    /**
     * @param Statement|WeakReference<Statement> $statement
     */
    public function __construct(private readonly Statement|WeakReference $statement)
    {
    }

    private function statement(): Statement
    {
        $statement = $this->statement;

        return ($statement instanceof WeakReference ? $statement->get() : $statement) ?? throw new QueryException('The Statement this object belongs to was released.');
    }
}
