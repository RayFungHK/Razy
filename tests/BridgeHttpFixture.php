<?php

/**
 * R1: the dist the HTTP bridge tests boot (module acme/notes). Not a test case.
 *
 * Globals the controller reads: r1_endpoint (mounted in __onLoad), r1_remount (mounted
 * first, then replaced by r1_endpoint), r1_mount_in_init (tries a mount in __onInit and
 * records the refusal in r1_init_refused). It records gate calls in r1_gate and handler
 * runs in r1_ran. R1b: `refuse` throws a BridgeRefusal of the kind it is given, `big`
 * returns a string of the length it is given, `refusebare` throws a BridgeRefusal built without its
 * constructor (no kind), and the gate refuses `gaterefuse` as a conflict.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use Razy\Util\PathUtil;

final class BridgeHttpFixture
{
    private const CONTROLLER = <<<'PHP'
        <?php
        use Razy\Controller;
        use Razy\Exception\ConfigurationException;
        return new class(null) extends Controller {
            public function __onInit($agent): bool
            {
                $agent->addBridgeCommand(['put' => 'put', 'boom' => 'boom', 'locked' => 'put', 'wipe' => 'put', 'hookboom' => 'boom', 'jsthrow' => 'jsthrow', 'jsprint' => 'jsprint', 'refuse' => 'refuse', 'big' => 'big', 'gaterefuse' => 'put', 'refusebare' => 'refusebare', 'nan' => 'nan']);
                $agent->addLazyRoute(['hello' => 'hello']);
                if (!empty($GLOBALS['r1_mount_in_init'])) {
                    try {
                        $agent->serveBridgeHttp($GLOBALS['r1_endpoint']);
                    } catch (ConfigurationException $e) {
                        $GLOBALS['r1_init_refused'] = $e->getMessage();
                    }
                }
                return true;
            }
            public function __onLoad($agent): bool
            {
                if (isset($GLOBALS['r1_remount'])) {
                    $agent->serveBridgeHttp($GLOBALS['r1_remount']);
                }
                $agent->serveBridgeHttp($GLOBALS['r1_endpoint']);
                return true;
            }
            public function __onError(string $path, \Throwable $exception): void
            {
                if ($path === 'hookboom') {
                    $GLOBALS['r1_ran'][] = 'hook';
                    throw new \LogicException('hook detail /srv/secret.sql');
                }
                parent::__onError($path, $exception);
            }
            public function __onBridgeCall(string $source, string $command): bool
            {
                $GLOBALS['r1_gate'][] = [$source, $command];
                if ($command === 'gaterefuse') {
                    throw new \Razy\Bridge\BridgeRefusal('conflict', new \RuntimeException('gate cause /srv/secret.sql'));
                }
                return $command !== 'locked';
            }
        };
        PHP;

    public static function make(string $dist): void
    {
        $root = PathUtil::append(SITES_FOLDER, $dist);
        $controller = PathUtil::append($root, 'acme', 'notes', 'default', 'controller');
        \mkdir($controller, 0o777, true);
        \file_put_contents($root . '/dist.php', "<?php\nreturn ['dist' => '" . $dist . "'];\n");
        \file_put_contents($root . '/acme/notes/module.php', "<?php\nreturn ['module_code' => 'acme/notes', 'author' => 't', 'description' => 't'];\n");
        \file_put_contents($root . '/acme/notes/default/package.php', "<?php\nreturn ['alias' => 'notes'];\n");
        \file_put_contents($controller . '/notes.php', self::CONTROLLER);
        $handlers = [
            'put' => "function (string \$id, string \$title) {\n\$GLOBALS['r1_ran'][] = 'put';\nreturn ['stored' => \$id . ':' . \$title];\n}",
            'boom' => "function () {\n\$GLOBALS['r1_ran'][] = 'boom';\nthrow new \\RuntimeException('internal detail /srv/secret.sql');\n}",
            'hello' => "function () {\necho 'hello';\n}",
            'jsthrow' => "function () {\nreturn new class() implements \\JsonSerializable { public function jsonSerialize(): mixed { throw new \\RuntimeException('serializer detail /srv/secret.sql'); } };\n}",
            'refuse' => "function (string \$kind) {\n\$GLOBALS['r1_ran'][] = 'refuse';\nthrow new \\Razy\\Bridge\\BridgeRefusal(\$kind, new \\RuntimeException('refusal cause /srv/secret.sql'));\n}",
            'refusebare' => "function () {\n\$GLOBALS['r1_ran'][] = 'refusebare';\nthrow (new \\ReflectionClass(\\Razy\\Bridge\\BridgeRefusal::class))->newInstanceWithoutConstructor();\n}",
            'big' => "function (int \$bytes) {\n\$GLOBALS['r1_ran'][] = 'big';\nreturn \\str_repeat('x', \$bytes);\n}",
            'nan' => "function () {\nreturn \\NAN;\n}",
            'jsprint' => "function () {\nreturn new class() implements \\JsonSerializable { public function jsonSerialize(): mixed { echo 'PRINTED-BY-SERIALIZER'; return 1; } };\n}",
        ];
        foreach ($handlers as $name => $code) {
            \file_put_contents($controller . '/notes.' . $name . '.php', "<?php\nreturn " . $code . ";\n");
        }
    }

    public static function remove(string $dist): void
    {
        self::removeDir(PathUtil::append(SITES_FOLDER, $dist));
    }

    public static function removeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach ((array) \scandir($dir) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            \is_dir($p) && !\is_link($p) ? self::removeDir($p) : \unlink($p);
        }
        \rmdir($dir);
    }
}
