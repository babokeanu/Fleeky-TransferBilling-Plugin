<?php

namespace FleekyTransferBilling\Tests\Unit\Compliance;

use PHPUnit\Framework\TestCase;

/**
 * Write paths of src/ in v0.1 (spec 5.7, 7.0: Douglas WritePathsTest extended by create( and the document upload).
 * v0.1 is read-only towards Plenty, so the rule is stricter than in later versions: no call site at all for creating,
 * changing, deleting or uploading orders, documents or stock; no mail service; every Plenty repository is used only with
 * its reading methods; the plugin storage is written only by StateStore (status, archive, capture) and the lock is the
 * only object ever deleted; the External SDK is called only by CounterpartClient. From v0.2 each write gets exactly one
 * call site with WriteGate::assertPermits() before it (as in the Douglas plugin).
 */
class WritePathsTest extends TestCase
{
    /** Never called in src/ in v0.1 (instance calls and static calls on classes outside the plugin). */
    const BANNED_METHODS = [
        'create', 'createorder', 'update', 'updateorder', 'delete', 'deleteorder', 'deleteorderitem', 'deleteall',
        'generateorderdocument', 'previewupdate', 'uploadorderdocuments', 'archiveorderdocument', 'settags', 'put',
        'deletemultiple', 'reverse', 'cancel', 'updatecurrency', 'createbulk', 'updatebulk', 'correctstock',
        'bookincomingitems', 'bookoutgoingitems', 'bookstocktaking', 'redistributestock', 'unpackvariation', 'send',
        'sendpreview', 'sendhtml', 'sendfromtwig', 'sendfrommime', 'createmultiorderbycontact',
    ];
    const BANNED_PREFIXES = ['deleteorderdocument', 'createorder', 'createreversal', 'cancelorder', 'upload', 'book', 'send'];
    /** uploadObject is the storage write; allowed only here. */
    const STORAGE_WRITES = ['uploadObject' => ['StateStore', 'writeBody'], 'deleteObject' => ['StateStore', 'releaseLock']];
    /** Class names that never appear in src/ in v0.1. */
    const BANNED_CLASSES = ['MailerContract', 'EmailTemplatesSendServiceContract', 'DocumentRepositoryContract', 'OrderDocumentStorageContract', 'OrderItemRepositoryContract'];
    /** Receiver => methods it may be called with (all Plenty repositories of v0.1, read only). */
    const READ_ONLY_RECEIVERS = [
        'this->orders' => ['clearfilters', 'setfilters', 'getfilters', 'searchorders', 'allordersbycontact'],
        'this->stock' => ['clearfilters', 'setfilters', 'getfilters', 'liststockmovements'],
        'this->variations' => ['findbyid'],
        'this->salesPrices' => ['show'],
        'this->warehouses' => ['findbyid'],
        'this->webstores' => ['findbyplentyid'],
        'this->storage' => ['doesobjectexist', 'getobject', 'uploadobject', 'deleteobject'],
        'this->library' => ['call'],
    ];

    /** @var array|null */
    private static $calls;
    /** @var array|null */
    private static $names;

    public function testNoWriteCallExists()
    {
        $own = array_flip(array_unique(array_column($this->calls(), 'class')));
        $violations = [];
        foreach ($this->calls() as $call) {
            if ($call['kind'] === '::' && (isset($own[$call['receiver']]) || in_array(strtolower($call['receiver']), ['self', 'static', 'parent'], true))) {
                continue;
            }
            if ($call['receiver'] === 'this->storage' && isset(self::STORAGE_WRITES[$call['name']])) {
                continue; // plugin storage, see testStorageIsWrittenOnlyByStateStore
            }
            $name = strtolower($call['name']);
            $banned = in_array($name, self::BANNED_METHODS, true);
            foreach (self::BANNED_PREFIXES as $prefix) {
                $banned = $banned || strpos($name, $prefix) === 0;
            }
            if ($banned) {
                $violations[] = $this->describe([$call]);
            }
        }
        $this->assertSame([], $violations);
    }

    public function testRepositoriesAreOnlyRead()
    {
        $violations = [];
        foreach ($this->calls() as $call) {
            $allowed = self::READ_ONLY_RECEIVERS[$call['receiver']] ?? null;
            if ($allowed !== null && !in_array(strtolower($call['name']), $allowed, true)) {
                $violations[] = $this->describe([$call]);
            }
        }
        $this->assertSame([], $violations);
    }

    public function testStorageIsWrittenOnlyByStateStore()
    {
        foreach (self::STORAGE_WRITES as $method => $site) {
            $calls = $this->callsNamed($method);
            $this->assertCount(1, $calls, $method . ': ' . $this->describe($calls));
            $this->assertSame($site, [$calls[0]['class'], $calls[0]['function']]);
            $this->assertSame('this->storage', $calls[0]['receiver']);
        }
    }

    public function testTheExternalSdkIsCalledOnlyByCounterpartClient()
    {
        $calls = array_values(array_filter($this->calls(), function (array $call) {
            return $call['receiver'] === 'this->library';
        }));
        $this->assertSame([['CounterpartClient', 'call', 'call']], array_map(function (array $call) {
            return [$call['class'], $call['function'], $call['name']];
        }, $calls));
        $users = [];
        foreach ($this->names() as $name) {
            if (stripos($name['text'], 'LibraryCallContract') !== false) {
                $users[$name['file']] = true;
            }
        }
        $this->assertSame(['src/Services/CounterpartClient.php'], array_keys($users));
    }

    public function testNoMailOrDocumentServiceIsUsed()
    {
        $violations = [];
        foreach ($this->names() as $name) {
            foreach (self::BANNED_CLASSES as $class) {
                if (stripos($name['text'], $class) !== false) {
                    $violations[] = $name['file'] . ':' . $name['line'] . ' ' . $name['text'];
                }
            }
        }
        $this->assertSame([], $violations);
    }

    public function testTheLibOnlyLogsInAndReadsOrders()
    {
        $lib = (string)file_get_contents(__DIR__ . '/../../../resources/lib/FtbPlentyHttp.php');
        $this->assertStringContainsString("const LOGIN_PATH = '/rest/login';", $lib);
        $this->assertStringContainsString("const GET_PATH_PATTERN = '#^/rest/orders(/\\d{1,12}(/documents)?)?\\z#';", $lib);
        $this->assertSame(1, substr_count($lib, "send('POST'"), 'one POST: the login');
        $this->assertSame(1, substr_count($lib, "send('GET'"), 'one GET');
        $this->assertStringNotContainsString("'PUT'", $lib);
        $this->assertStringNotContainsString("'DELETE'", $lib);
        $this->assertStringNotContainsString('CURLOPT_CUSTOMREQUEST', $lib);
    }

    // ---------------------------------------------------------------- scanner

    /**
     * @return array[] calls named $name (case-insensitive)
     */
    private function callsNamed(string $name): array
    {
        return array_values(array_filter($this->calls(), function (array $call) use ($name) {
            return strcasecmp($call['name'], $name) === 0;
        }));
    }

    private function calls(): array
    {
        $this->scanSources();
        return self::$calls;
    }

    private function names(): array
    {
        $this->scanSources();
        return self::$names;
    }

    private function scanSources()
    {
        if (self::$calls !== null) {
            return;
        }
        self::$calls = [];
        self::$names = [];
        $root = realpath(__DIR__ . '/../../..');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        foreach ($files as $file) {
            $scan = $this->scan((string)file_get_contents($file), str_replace($root . '/', '', $file));
            self::$calls = array_merge(self::$calls, $scan['calls']);
            self::$names = array_merge(self::$names, $scan['names']);
        }
        $this->assertNotEmpty(self::$calls, 'no calls found in src/');
    }

    /**
     * Method calls (->name( and ::name() with the class and method they are written in (closures belong to their
     * method) and the receiver ($var, $this->property or the class name), plus every class-like name token.
     *
     * @return array ['calls' => [kind, receiver, name, class, function, file, line, index], 'names' => [text, file, line]]
     */
    private function scan(string $code, string $file): array
    {
        $tokens = array_values(array_filter(token_get_all($code), function ($token) {
            return !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
        }));
        $objectOperators = [T_OBJECT_OPERATOR];
        if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
            $objectOperators[] = T_NULLSAFE_OBJECT_OPERATOR;
        }
        $nameTokens = [T_STRING];
        foreach (['T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE'] as $constant) {
            if (defined($constant)) {
                $nameTokens[] = constant($constant);
            }
        }
        $calls = [];
        $names = [];
        $depth = 0;
        $class = null;
        $classDepth = null;
        $function = null;
        $functionDepth = null;
        $pendingClass = null;
        $pendingFunction = null;
        $line = 1;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token)) {
                $line = $token[2];
            }
            $id = is_array($token) ? $token[0] : $token;
            $prev = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            $after = $tokens[$i + 2] ?? null;
            $nextId = is_array($next) ? $next[0] : $next;

            if (is_array($token) && in_array($id, $nameTokens, true)) {
                $names[] = ['text' => $token[1], 'file' => $file, 'line' => $line];
            }
            if ($id === T_CLASS && !(is_array($prev) && $prev[0] === T_DOUBLE_COLON) && $nextId === T_STRING) {
                $pendingClass = $next[1];
            } elseif ($id === T_FUNCTION) {
                $j = $i + 1;
                if (($tokens[$j] ?? null) === '&') {
                    $j++;
                }
                if (is_array($tokens[$j] ?? null) && $tokens[$j][0] === T_STRING) {
                    $pendingFunction = $tokens[$j][1];
                }
            } elseif ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                if ($id === '{' && $pendingClass !== null) {
                    $class = $pendingClass;
                    $classDepth = $depth;
                    $pendingClass = null;
                } elseif ($id === '{' && $pendingFunction !== null) {
                    $function = $pendingFunction;
                    $functionDepth = $depth;
                    $pendingFunction = null;
                }
            } elseif ($id === '}') {
                if ($functionDepth === $depth) {
                    $function = null;
                    $functionDepth = null;
                }
                if ($classDepth === $depth) {
                    $class = null;
                    $classDepth = null;
                }
                $depth--;
            } elseif ($id === ';') {
                // An abstract or interface method has no body.
                $pendingFunction = null;
            }

            $isCall = is_array($next) && $next[0] === T_STRING && $after === '(';
            if ($isCall && in_array($id, $objectOperators, true)) {
                $calls[] = ['kind' => '->', 'receiver' => self::receiver($tokens, $i, $objectOperators), 'name' => $next[1],
                    'class' => $class, 'function' => $function, 'file' => $file, 'line' => $line, 'index' => $i];
            } elseif ($isCall && $id === T_DOUBLE_COLON) {
                $calls[] = ['kind' => '::', 'receiver' => is_array($prev) ? $prev[1] : '?', 'name' => $next[1],
                    'class' => $class, 'function' => $function, 'file' => $file, 'line' => $line, 'index' => $i];
            }
        }
        return ['calls' => $calls, 'names' => $names];
    }

    /**
     * "this->orders" for $this->orders->x(, "result" for $result->x(, "?" for a chained call.
     */
    private static function receiver(array $tokens, int $i, array $objectOperators): string
    {
        $prev = $tokens[$i - 1] ?? null;
        if (is_array($prev) && $prev[0] === T_VARIABLE) {
            return ltrim($prev[1], '$');
        }
        $operator = $tokens[$i - 2] ?? null;
        $variable = $tokens[$i - 3] ?? null;
        if (is_array($prev) && $prev[0] === T_STRING && is_array($operator) && in_array($operator[0], $objectOperators, true)
            && is_array($variable) && $variable[0] === T_VARIABLE) {
            return ltrim($variable[1], '$') . '->' . $prev[1];
        }
        return '?';
    }

    private function describe(array $calls): string
    {
        return implode(', ', array_map(function (array $call) {
            return $call['file'] . ':' . $call['line'] . ' ' . $call['class'] . '::' . $call['function'] . ' $' . $call['receiver'] . $call['kind'] . $call['name'] . '()';
        }, $calls));
    }
}
