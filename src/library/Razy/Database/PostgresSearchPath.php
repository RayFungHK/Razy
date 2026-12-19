<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * The schema names of a PostgreSQL `search_path` setting.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Database;

use Razy\Exception\DatabaseException;

/**
 * Splits a `search_path` value (as `current_setting('search_path')` returns
 * it) into schema names by PostgreSQL's identifier-list rules
 * (SplitIdentifierString in the server):
 *
 *  - entries are separated by commas; whitespace (space, tab, newline,
 *    carriage return, form feed; not vertical tab) around an entry is ignored;
 *  - a double-quoted entry keeps its case and may contain commas, spaces and
 *    `""` for one double quote;
 *  - an unquoted entry ends at whitespace or a comma (a `"` inside it is
 *    part of the name) and is lower-cased (A-Z only, as the server does);
 *  - after that, an entry equal to `$user` (so also unquoted `$USER`, but not
 *    quoted `"$USER"`) is the current user's name (current_user);
 *  - an empty quoted entry `""` names no schema and is dropped (the server
 *    accepts it; no schema can have an empty name).
 *
 * A value that does not follow these rules, an empty unquoted entry, a name longer
 * than 63 bytes (the server would truncate it, and where it cuts depends on
 * the encoding), or an unquoted non-ASCII name where the caller says the
 * encoding makes its lower-casing uncertain cannot be decided reliably: that throws, so a caller fails
 * closed instead of guessing.
 */
final class PostgresSearchPath
{
    private const MAX_NAME_BYTES = 63;

    /**
     * @param bool $highBitUndecidable true when an unquoted non-ASCII byte cannot be lower-cased reliably here: a
     *                                 single-byte server encoding (the server lower-cases by its locale) or a
     *                                 client encoding whose trail bytes fall in ASCII (SJIS, BIG5, GBK, ...)
     *
     * @return list<string>
     *
     * @throws DatabaseException When the value cannot be split reliably
     */
    public static function schemas(string $setting, string $currentUser, bool $highBitUndecidable = false): array
    {
        $names = [];
        $length = \strlen($setting);
        $i = self::skipSpace($setting, 0);
        if ($i === $length) {
            return [];
        }

        while (true) {
            [$name, $quoted, $i] = $setting[$i] === '"' ? self::quoted($setting, $i) : self::unquoted($setting, $i);
            if (\strlen($name) > self::MAX_NAME_BYTES) {
                self::fail($setting, 'a schema name is longer than 63 bytes');
            }
            if ($highBitUndecidable && !$quoted && \preg_match('/[\x80-\xFF]/', $name) === 1) {
                self::fail($setting, 'an unquoted name has non-ASCII bytes, which this encoding may lower-case by locale');
            }
            // The server lower-cases an unquoted name first and then compares it with $user (so `$USER` is the user too).
            $name = $quoted ? $name : self::asciiLower($name);
            if ($name === '$user') {
                $names[] = $currentUser;
            } elseif ($name !== '') {
                // An empty quoted name ("") is accepted by the server and names no schema: no schema can have it.
                $names[] = $name;
            }

            $i = self::skipSpace($setting, $i);
            if ($i === $length) {
                return $names;
            }
            if ($setting[$i] !== ',') {
                self::fail($setting, 'an entry is followed by something other than a comma');
            }
            $i = self::skipSpace($setting, $i + 1);
            if ($i === $length) {
                self::fail($setting, 'it ends with a comma');
            }
        }
    }

    /**
     * @return array{string, bool, int} name, quoted, position after it
     */
    private static function quoted(string $setting, int $i): array
    {
        $name = '';
        $length = \strlen($setting);
        for (++$i; $i < $length; ++$i) {
            if ($setting[$i] !== '"') {
                $name .= $setting[$i];
            } elseif ($i + 1 < $length && $setting[$i + 1] === '"') {
                $name .= '"';
                ++$i;
            } else {
                return [$name, true, $i + 1];
            }
        }

        self::fail($setting, 'a quoted name is not closed');
    }

    /**
     * @return array{string, bool, int} name, quoted, position after it
     */
    private static function unquoted(string $setting, int $i): array
    {
        $start = $i;
        $length = \strlen($setting);
        while ($i < $length && $setting[$i] !== ',' && !self::isSpace($setting[$i])) {
            ++$i;
        }
        if ($i === $start) {
            self::fail($setting, 'it has an empty entry');
        }

        return [\substr($setting, $start, $i - $start), false, $i];
    }

    private static function skipSpace(string $setting, int $i): int
    {
        $length = \strlen($setting);
        while ($i < $length && self::isSpace($setting[$i])) {
            ++$i;
        }

        return $i;
    }

    /** The server's whitespace for identifier lists (PostgreSQL 16, measured): no vertical tab. */
    private static function isSpace(string $char): bool
    {
        return $char === ' ' || $char === "\t" || $char === "\n" || $char === "\r" || $char === "\f";
    }

    /** A-Z only, as the server lower-cases identifiers in a multi-byte database (`ÉCOLE` is `École`). */
    private static function asciiLower(string $name): string
    {
        return \strtr($name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    private static function fail(string $setting, string $why): never
    {
        throw new DatabaseException("Migration status cannot read search_path {$setting}: {$why}. Its schemas cannot be "
            . 'decided reliably, so this is a read failure, not a missing ledger.');
    }
}
