<?php

namespace FleekyTransferBilling\Tests\Unit\Compliance;

use PHPUnit\Framework\TestCase;

/**
 * Syntax rules of Plenty's Build 2 code check ("allowedCalls") beyond the function/class allowlist. Found in
 * the first deployment on 13.10.2026 (docs/stub-checks.md 5 (ao)), messages verbatim:
 *  - "clone or new are not allowed": `new` only directly after `throw`, no `clone`;
 *  - 'php function "call" is not allowed': no call of a closure held in a variable ($call());
 *  - "dynamic property names are not allowed": no $object->{$name} or $object->$name.
 * Further dynamic forms are rejected here as well, as the same kind of access, although Plenty's messages for
 * them are unknown: variable variables, variable class names (`$class::x`, `instanceof $class`), `Foo::$m()`,
 * `Foo::{$m}()`, calls of string literals, `->__invoke()` (`->call()` stays allowed: it is also a regular method name, e.g. LibraryCallContract::call), eval/include/require and
 * backticks. `new` nested inside a `throw` expression (`throw (new X)`, `throw new X(new Y)`) is reported too,
 * which is stricter than needed.
 */
class PlentyBuildRulesTest extends TestCase
{
    public function testSourceFollowsPlentyBuildRules()
    {
        $violations = [];
        foreach ($this->phpFiles(__DIR__ . '/../../../src') as $file) {
            foreach ($this->violations((string)file_get_contents($file)) as $v) {
                $violations[] = $this->relative($file) . ':' . $v[1] . ' ' . $v[0];
            }
        }
        $this->assertSame([], $violations, "Plenty Build 2 would reject:\n" . implode("\n", $violations));
    }

    public function testScannerDetectsEveryRule()
    {
        $code = <<<'PHP'
<?php
function f($a, $call, $name, $o)
{
    throw new \RuntimeException('allowed');
    $x = new \DateTimeImmutable('now');
    $y = (new \DateTime());
    $z = clone $a;
    $r = $call();
    $s = $a['fn']();
    $t = (function () { return 1; })();
    $u = $o->{$name};
    $v = $o->$name;
    $w = $$name;
    $q = \Foo::$method();
    throw new $name();
    $k = $name::create();
    $l = \Foo::{$name}();
    $m = $a instanceof $name;
    $n = 'strtolower'('X');
    $p = $call->__invoke();
    $r2 = $call->call($o);
    eval('1;');
    include 'x.php';
    $sh = `ls`;
}
PHP;
        $found = array_map(function (array $v) {
            return $v[1] . ' ' . $v[0];
        }, $this->violations($code));

        $this->assertSame([
            '5 new outside throw',
            '6 new outside throw',
            '7 clone',
            '8 call of a variable',
            '9 call of an expression',
            '10 call of an expression',
            '11 dynamic property name',
            '12 dynamic property name',
            '13 variable variable',
            '14 dynamic static call',
            '15 new with a variable class name',
            '16 variable class name',
            '17 dynamic static call',
            '18 variable class name',
            '19 call of an expression',
            '20 call of a closure method',
            '22 eval/include/require',
            '23 eval/include/require',
            '24 backticks',
        ], $found);
    }

    public function testScannerAcceptsRegularCode()
    {
        $code = <<<'PHP'
<?php
class C
{
    private static $cache = [];
    public function f(array $a, $o)
    {
        $list = array_map(function ($x) use ($a) { return $x + count($a); }, $a);
        $o->method($a)->other();
        $value = self::$cache['k'] ?? null;
        $b = pluginApp(C::class);
        if (isset($a['x'])) {
            throw new \InvalidArgumentException("x {$a['x']}");
        }
        return $o->prop . $list[0];
    }
}
PHP;
        $this->assertSame([], $this->violations($code));
    }

    /**
     * @return array[] list of [rule, line]
     */
    private function violations(string $code): array
    {
        $tokens = array_values(array_filter(token_get_all($code), function ($t) {
            return !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
        }));
        $objectOperators = [T_OBJECT_OPERATOR];
        if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
            $objectOperators[] = T_NULLSAFE_OBJECT_OPERATOR;
        }
        $found = [];
        $line = 1;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token)) {
                $line = $token[2];
            }
            $id = is_array($token) ? $token[0] : $token;
            $prev = $i > 0 ? $tokens[$i - 1] : null;
            $prevId = is_array($prev) ? $prev[0] : $prev;
            $next = $tokens[$i + 1] ?? null;
            $nextId = is_array($next) ? $next[0] : $next;

            if ($id === T_NEW) {
                if ($nextId === T_VARIABLE) {
                    $found[] = ['new with a variable class name', $line];
                } elseif ($prevId !== T_THROW) {
                    $found[] = ['new outside throw', $line];
                }
            } elseif ($id === T_CLONE) {
                $found[] = ['clone', $line];
            } elseif ($id === T_VARIABLE && $nextId === T_DOUBLE_COLON) {
                $found[] = ['variable class name', $line];
            } elseif ($id === T_INSTANCEOF && $nextId === T_VARIABLE) {
                $found[] = ['variable class name', $line];
            } elseif ($id === T_DOUBLE_COLON && $nextId === '{') {
                $found[] = ['dynamic static call', $line];
            } elseif ($id === T_CONSTANT_ENCAPSED_STRING && $nextId === '(') {
                $found[] = ['call of an expression', $line];
            } elseif (in_array($id, $objectOperators, true) && is_array($next)
                && strtolower($next[1]) === '__invoke' && ($tokens[$i + 2] ?? null) === '(') {
                $found[] = ['call of a closure method', $line];
            } elseif (in_array($id, [T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                $found[] = ['eval/include/require', $line];
            } elseif ($id === '`') {
                $found[] = ['backticks', $line];
                $i = $this->skipTo($tokens, $i + 1, '`');
            } elseif ($id === T_VARIABLE && $nextId === '(' && $prevId !== T_NEW) {
                if ($prevId === T_DOUBLE_COLON) {
                    $found[] = ['dynamic static call', $line];
                } elseif (!in_array($prevId, $objectOperators, true)) {
                    $found[] = ['call of a variable', $line];
                }
            } elseif (($id === ')' || $id === ']') && $nextId === '(') {
                $found[] = ['call of an expression', $line];
            } elseif (in_array($id, $objectOperators, true) && ($nextId === '{' || $nextId === T_VARIABLE)) {
                $found[] = ['dynamic property name', $line];
            } elseif ($id === '$' && ($nextId === T_VARIABLE || $nextId === '{')) {
                $found[] = ['variable variable', $line];
            }
        }
        return $found;
    }

    private function skipTo(array $tokens, int $from, string $token): int
    {
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            if ($tokens[$i] === $token) {
                return $i;
            }
        }
        return $count;
    }

    private function phpFiles(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        return $files;
    }

    private function relative(string $file): string
    {
        return str_replace(realpath(__DIR__ . '/../../..') . '/', '', realpath($file));
    }
}
