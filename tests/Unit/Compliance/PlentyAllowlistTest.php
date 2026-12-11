<?php

namespace FleekyTransferBilling\Tests\Unit\Compliance;

use PHPUnit\Framework\TestCase;

/**
 * Plenty's plugin build only accepts a whitelist of native PHP functions and classes in src/
 * (docs-raw NativePHPFunctionsAndClasses.adoc, extracted to tools/plenty/). resources/lib is exempt:
 * it runs on the External SDK server and is not code-checked. Syntax rules of the Build 2 check (no `new`
 * outside `throw`, no variable calls, no dynamic property names) are in PlentyBuildRulesTest.
 */
class PlentyAllowlistTest extends TestCase
{
    /** Global helpers provided by Plenty itself (functions_stub.php). */
    const PLENTY_FUNCTIONS = ['pluginapp', 'publicpath', 'pluginsetid'];

    public function testSourceUsesOnlyAllowedFunctionsAndClasses()
    {
        $allowedFunctions = array_flip(array_merge($this->readList('allowed-functions.txt'), self::PLENTY_FUNCTIONS));
        $allowedClasses = array_flip(array_map('strtolower', $this->readList('allowed-classes.txt')));

        $violations = [];
        foreach ($this->phpFiles(__DIR__ . '/../../../src') as $file) {
            foreach ($this->scan($file) as $usage) {
                list($kind, $name, $line) = $usage;
                $key = strtolower($name);
                if ($kind === 'function' && !isset($allowedFunctions[$key])) {
                    $violations[] = sprintf('%s:%d function %s()', $this->relative($file), $line, $name);
                }
                if ($kind === 'class' && !isset($allowedClasses[$key])) {
                    $violations[] = sprintf('%s:%d class \\%s', $this->relative($file), $line, $name);
                }
            }
        }

        $this->assertSame([], $violations, "Not allowed in Plenty plugin code:\n" . implode("\n", $violations));
    }

    /**
     * Function names passed as callable strings (array_map('intval', ...)) are not T_STRING calls, so the token
     * scan above does not see them; the plugin build may still check them.
     */
    public function testCallableStringsUseOnlyAllowedFunctions()
    {
        $allowedFunctions = array_flip($this->readList('allowed-functions.txt'));
        $violations = [];
        foreach ($this->phpFiles(__DIR__ . '/../../../src') as $file) {
            foreach ($this->callableStrings(file_get_contents($file)) as $name) {
                if (!isset($allowedFunctions[strtolower($name)])) {
                    $violations[] = $this->relative($file) . ' callable \'' . $name . '\'';
                }
            }
        }
        $this->assertSame([], $violations, "Not allowed in Plenty plugin code:\n" . implode("\n", $violations));
    }

    public function testCallableStringScannerFindsNames()
    {
        $code = "array_map('intval', \$a); array_filter(\$b, 'is_array'); usort(\$c, 'strcmp'); call_user_func('abs', 1); array_map(function () {}, \$d);";
        $this->assertSame(['intval', 'abs', 'is_array', 'strcmp'], $this->callableStrings($code));
    }

    /**
     * @return string[]
     */
    private function callableStrings(string $code): array
    {
        $names = [];
        preg_match_all('/\b(?:array_map|call_user_func|call_user_func_array)\(\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]/', $code, $first);
        preg_match_all('/\b(?:array_filter|usort|uasort|uksort|array_walk|array_reduce)\([^;]*?,\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\s*[,)]/', $code, $second);
        foreach (array_merge($first[1], $second[1]) as $name) {
            $names[] = $name;
        }
        return $names;
    }

    public function testScannerDetectsViolations()
    {
        $code = '<?php namespace X; use DateTimeImmutable; use SplFileObject; use Plenty\Foo;'
            . ' class C { use Loggable; }'
            . ' function f($a) { $o->abs(1); X::intdiv(2); $b = abs($a); $c = \intdiv(4, 2); new \ArgumentCountError(); return count([]); }';
        $file = tempnam(sys_get_temp_dir(), 'scan');
        file_put_contents($file, $code);
        $found = $this->scan($file);
        unlink($file);

        $names = array_map(function ($u) {
            return $u[0] . ':' . $u[1];
        }, $found);
        $this->assertContains('function:abs', $names);
        $this->assertContains('function:intdiv', $names);
        $this->assertContains('function:count', $names);
        $this->assertContains('class:SplFileObject', $names);
        $this->assertContains('class:DateTimeImmutable', $names);
        $this->assertContains('class:ArgumentCountError', $names);
        $this->assertNotContains('class:Plenty\Foo', $names);
        $this->assertNotContains('class:Loggable', $names, 'trait use inside a class is not an import');
        $this->assertCount(6, $names, 'method calls ($o->abs, X::intdiv) must not count as function calls');
    }

    /**
     * @return array[] list of [kind, name, line]
     */
    private function scan(string $file): array
    {
        $tokens = array_values(array_filter(token_get_all(file_get_contents($file)), function ($t) {
            return !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
        }));
        $usages = [];
        $count = count($tokens);
        $depth = 0;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($token === '}') {
                $depth--;
            }
            if (!is_array($token)) {
                continue;
            }
            $prev = $i > 0 ? $tokens[$i - 1] : null;
            $next = $i + 1 < $count ? $tokens[$i + 1] : null;
            $prevId = is_array($prev) ? $prev[0] : $prev;

            // use Foo; (top-level import of a global class; "use Trait;" inside a class body is not an import)
            if ($token[0] === T_USE && $depth === 0 && is_array($next) && $this->isName($next) && strpos(ltrim($next[1], '\\'), '\\') === false
                && ($tokens[$i + 2] ?? null) === ';') {
                $usages[] = ['class', ltrim($next[1], '\\'), $token[2]];
                continue;
            }

            if (!$this->isName($token)) {
                continue;
            }
            $name = $token[1];
            $isGlobalQualified = $name[0] === '\\' && strpos(substr($name, 1), '\\') === false;
            $isUnqualified = strpos($name, '\\') === false;

            if ($next === '(' && ($isUnqualified || $isGlobalQualified)
                && !in_array($prevId, [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST], true)
                && !(defined('T_NULLSAFE_OBJECT_OPERATOR') && $prevId === T_NULLSAFE_OBJECT_OPERATOR)) {
                $usages[] = ['function', ltrim($name, '\\'), $token[2]];
                continue;
            }
            if ($isGlobalQualified && $next !== '(') {
                $usages[] = ['class', ltrim($name, '\\'), $token[2]];
            } elseif ($isGlobalQualified && $prevId === T_NEW) {
                $usages[] = ['class', ltrim($name, '\\'), $token[2]];
            }
        }
        return $usages;
    }

    private function isName($token): bool
    {
        if (!is_array($token)) {
            return false;
        }
        $types = [T_STRING];
        foreach (['T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE'] as $constant) {
            if (defined($constant)) {
                $types[] = constant($constant);
            }
        }
        return in_array($token[0], $types, true);
    }

    private function readList(string $name): array
    {
        $lines = file(__DIR__ . '/../../../tools/plenty/' . $name, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        return array_values(array_filter(array_map('trim', $lines), function ($line) {
            return $line !== '' && $line[0] !== '#';
        }));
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
