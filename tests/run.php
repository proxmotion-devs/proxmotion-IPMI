<?php

declare(strict_types=1);

/**
 * Fixture and contract test runner for Proxmotion Hardware Monitor (Redfish).
 *
 * Usage:
 *   php tests/run.php <path-to-panel-runtime.php>
 */
const ALLOWED_UNITS = [
    'celsius', 'percent', 'rpm', 'watt', 'kwh', 'volt', 'ampere',
    'bytes', 'bytes_per_second', 'seconds', 'count',
];

const ALLOWED_KINDS = [
    'cpu', 'memory', 'temperature', 'fan', 'psu', 'disk', 'raid',
    'volume', 'network', 'battery', 'system', 'other',
];

const ALLOWED_HEALTH = ['ok', 'warning', 'critical', 'unknown'];

const IMM2_REQUESTS = [
    'GET /designs/imm/index.php', 'POST /data/login', 'GET /designs/imm/dataproviders/imm_status_hardware.php',
    'GET /designs/imm/dataproviders/raid_alldevices.php', 'GET /data/logout',
    'GET /designs/imm/dataproviders/power-allocation.php', 'GET /designs/imm/dataproviders/imm_props_environ_tmp.php',
    'GET /designs/imm/dataproviders/imm_cooling.php', 'GET /designs/imm/dataproviders/imm_power_supplies.php',
];

const WHOLE_EXTENSIONS = ['Core', 'json', 'pcre', 'date', 'hash', 'random', 'SPL'];

const ALLOWED_FUNCTIONS = 'krsort ksort count sizeof natsort natcasesort asort arsort sort rsort usort uasort uksort end prev next reset current key min max '
    .'array_walk array_walk_recursive in_array array_search compact array_fill array_fill_keys range array_pop array_shift array_unshift array_push array_splice array_slice '
    .'array_merge array_merge_recursive array_replace array_replace_recursive array_keys array_key_first array_key_last array_values array_count_values array_column array_reverse '
    .'array_pad array_flip array_change_key_case array_unique array_intersect_key array_intersect array_intersect_assoc array_uintersect array_intersect_ukey array_diff_key array_diff array_diff_assoc '
    .'array_udiff array_diff_ukey array_multisort array_sum array_product array_reduce array_filter array_map array_key_exists key_exists array_chunk array_combine array_is_list array_find array_find_key array_any array_all '
    .'base64_encode base64_decode ip2long long2ip inet_ntop inet_pton call_user_func call_user_func_array crc32 md5 sha1 hrtime microtime bin2hex hex2bin strspn strcspn trim rtrim ltrim chop wordwrap '
    .'explode implode join strtok strtoupper strtolower stristr strstr strchr strpos stripos strrpos strripos strrchr str_contains str_starts_with str_ends_with chunk_split substr substr_replace '
    .'ord chr ucfirst lcfirst ucwords strtr strrev similar_text addcslashes addslashes stripslashes str_replace str_ireplace nl2br strip_tags parse_str str_getcsv str_repeat count_chars '
    .'strnatcmp strnatcasecmp substr_count str_pad sscanf str_split strpbrk substr_compare htmlspecialchars htmlspecialchars_decode html_entity_decode htmlentities '
    .'sprintf vsprintf http_build_query levenshtein abs ceil floor round sin cos tan asin acos atan atan2 pi is_finite is_nan intdiv is_infinite pow exp log log10 sqrt hypot '
    .'bindec hexdec octdec decbin decoct dechex base_convert number_format fmod fdiv pack unpack gettype get_debug_type settype intval floatval doubleval boolval strval '
    .'is_null is_resource is_bool is_int is_integer is_long is_float is_double is_numeric is_string is_array is_object is_scalar is_callable is_iterable is_countable '
    .'parse_url urlencode urldecode rawurlencode rawurldecode var_export version_compare fgets fwrite fflush ob_start';

const MAX_EXTENSION_REQUESTS = 119;

if ($argc < 2 || trim($argv[1]) === '') {
    fwrite(STDERR, "Usage: php tests/run.php <path-to-runtime.php>\n");
    exit(2);
}

$runtimePath = $argv[1];
if (! is_file($runtimePath) || ! is_readable($runtimePath)) {
    fwrite(STDERR, "Runtime file not found or not readable: {$runtimePath}\n");
    exit(2);
}

$rawRuntime = (string) file_get_contents($runtimePath);
$runtimeCode = str_starts_with($rawRuntime, '<?php') ? substr($rawRuntime, 5) : $rawRuntime;

$rootDir = realpath(dirname(__DIR__));
if ($rootDir === false) {
    fwrite(STDERR, "Could not resolve extension root directory.\n");
    exit(2);
}

$failures = [];

$manifestPath = $rootDir.DIRECTORY_SEPARATOR.'extension.json';
$manifest = loadJsonFile($manifestPath, $failures);
$allowedRules = [];
if (is_array($manifest)) {
    $allowedRules = validateManifest($manifest, $failures);
}

$trPath = $rootDir.DIRECTORY_SEPARATOR.'lang'.DIRECTORY_SEPARATOR.'tr.json';
$translations = loadJsonFile($trPath, $failures);
if (is_array($translations)) {
    foreach ($translations as $en => $tr) {
        if (! is_string($en) || trim($en) === '' || ! is_string($tr) || trim($tr) === '') {
            $failures[] = "lang/tr.json contains an empty key or translation near key: {$en}";
        }
    }
} else {
    $translations = [];
}

if ($allowedRules !== []) {
    verifyManifestRequestGate($allowedRules, $failures);
}

$deniedFunctions = computeDeniedFunctions();
$srcFiles = collectPhpSources($rootDir);
if ($srcFiles === []) {
    $failures[] = 'No PHP files were found under src/.';
}

$fixtureDir = $rootDir.DIRECTORY_SEPARATOR.'fixtures';
$fixtureFiles = glob($fixtureDir.DIRECTORY_SEPARATOR.'*.json') ?: [];
$fixtureFiles = array_values(array_filter(
    $fixtureFiles,
    static fn (string $f): bool => ! str_ends_with($f, '.expected.json')
));
sort($fixtureFiles);

if ($fixtureFiles === []) {
    $failures[] = 'No fixture files were found under fixtures/.';
}

foreach ($fixtureFiles as $fixtureFile) {
    $name = basename($fixtureFile, '.json');
    $expectedFile = $fixtureDir.DIRECTORY_SEPARATOR.$name.'.expected.json';
    if (! is_file($expectedFile)) {
        $failures[] = "[{$name}] Missing expected file: {$expectedFile}";

        continue;
    }

    $fixture = loadJsonFile($fixtureFile, $failures);
    $expected = loadJsonFile($expectedFile, $failures);
    if (! is_array($fixture) || ! is_array($expected)) {
        continue;
    }

    $fixtureErrors = [];
    $outcome = runFixtureInProcess(
        $rootDir,
        (string) ($manifest['namespace'] ?? 'Proxmotion\\HardwareMonitor'),
        $srcFiles,
        $runtimeCode,
        $deniedFunctions,
        $allowedRules,
        $fixture,
        $fixtureErrors
    );

    if ($outcome === null) {
        foreach ($fixtureErrors as $err) {
            $failures[] = "[{$name}] {$err}";
        }
        fwrite(STDOUT, "FAIL {$name}\n");

        continue;
    }

    checkFixtureOutcome($name, $outcome, $expected, $translations, $fixtureErrors);

    if ($fixtureErrors === []) {
        fwrite(STDOUT, "PASS {$name} ({$outcome['requests']} requests)\n");
    } else {
        fwrite(STDOUT, "FAIL {$name}\n");
        foreach ($fixtureErrors as $err) {
            $failures[] = "[{$name}] {$err}";
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, "\n".count($failures)." failure(s):\n");
    foreach ($failures as $failure) {
        fwrite(STDERR, "  - {$failure}\n");
    }
    exit(1);
}

fwrite(STDOUT, "\nAll ".count($fixtureFiles)." fixture checks passed.\n");
exit(0);

/**
 * @param  list<string>  $failures
 * @return array<string, mixed>|null
 */
function loadJsonFile(string $path, array &$failures): ?array
{
    if (! is_file($path)) {
        $failures[] = "Missing file: {$path}";

        return null;
    }

    try {
        $decoded = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        $failures[] = "Invalid JSON in {$path}: {$e->getMessage()}";

        return null;
    }

    if (! is_array($decoded)) {
        $failures[] = "Top-level JSON value in {$path} must be an object.";

        return null;
    }

    return $decoded;
}

/**
 * @param  array<string, mixed>  $manifest
 * @param  list<string>  $failures
 * @return list<array{method: string, pattern: string}>
 */
function validateManifest(array $manifest, array &$failures): array
{
    $expectedValues = [
        'format' => 1,
        'id' => 'hardware-monitor',
        'name' => 'Hardware monitor',
        'version' => '0.4.1',
        'publisher' => 'proxmotion-devs',
        'api' => '1.0',
        'namespace' => 'Proxmotion\\HardwareMonitor',
        'category' => 'hardware',
        'panel' => '>=1.1.0 <2.0.0',
    ];

    foreach ($expectedValues as $key => $val) {
        if (($manifest[$key] ?? null) !== $val) {
            $failures[] = "extension.json {$key} expected ".json_encode($val).', got '.json_encode($manifest[$key] ?? null);
        }
    }

    foreach (['description', 'notes'] as $textBlock) {
        if (! is_array($manifest[$textBlock] ?? null)
            || ! is_string($manifest[$textBlock]['en'] ?? null) || trim($manifest[$textBlock]['en']) === ''
            || ! is_string($manifest[$textBlock]['tr'] ?? null) || trim($manifest[$textBlock]['tr']) === '') {
            $failures[] = "extension.json {$textBlock} must define non-empty en and tr texts.";
        }
    }

    $conn = $manifest['connection'] ?? null;
    if ($conn !== ['scheme' => 'https', 'port' => 443, 'auth' => 'basic']) {
        $failures[] = 'extension.json connection must be https / 443 / basic.';
    }

    foreach (is_array($manifest['settings'] ?? null) ? $manifest['settings'] : [] as $setting) {
        $sKey = strtolower((string) ($setting['key'] ?? ''));
        if (in_array($sKey, ['username', 'password', 'secret', 'token', 'api_key'], true)) {
            $failures[] = "extension.json must not define a secret setting ({$sKey}).";
        }
    }

    $rules = [];
    $rawRequests = $manifest['requests'] ?? null;
    if (! is_array($rawRequests) || $rawRequests === []) {
        $failures[] = 'extension.json requests must be a non-empty list.';

        return [];
    }

    foreach ($rawRequests as $rawRule) {
        if (! is_string($rawRule)) {
            $failures[] = 'extension.json request entry must be a string.';

            continue;
        }
        $parsed = parseAllowedRequest($rawRule);
        if ($parsed === null) {
            $failures[] = "Invalid AllowedRequest in extension.json: {$rawRule}";

            continue;
        }
        if (! str_starts_with($parsed['pattern'], '/redfish/v1') && ! in_array($rawRule, IMM2_REQUESTS, true)) {
            $failures[] = "extension.json request must stay under /redfish/v1 or be one of the IMM2 requests ({$rawRule}).";
        }
        if ($parsed['method'] !== 'GET' && $rawRule !== 'POST /data/login') {
            $failures[] = "extension.json must not allow {$parsed['method']} requests ({$rawRule}).";
        }
        $rules[] = $parsed;
    }

    return $rules;
}

/** @return array{method: string, pattern: string}|null */
function parseAllowedRequest(string $rule): ?array
{
    if (preg_match('~\A(GET|POST) (/[A-Za-z0-9._\~!$&\'()+,;=:@%/?*-]*)\z~', $rule, $m) !== 1
        || ! isSafeRequestTarget($m[2])
        || substr_count($m[2], '?') > 1) {
        return null;
    }

    if ($m[1] === 'POST' && str_contains($m[2], '*')) {
        return null;
    }

    return ['method' => $m[1], 'pattern' => $m[2]];
}

/** @param list<array{method: string, pattern: string}> $rules */
function manifestAllows(array $rules, string $method, string $target): bool
{
    if (! isSafeRequestTarget($target)) {
        return false;
    }

    foreach ($rules as $rule) {
        if ($rule['method'] !== $method) {
            continue;
        }
        $parts = explode('?', $rule['pattern'], 2);
        $path = $parts[0];
        $query = $parts[1] ?? null;
        $regex = str_replace('\*', '[^?#]*', preg_quote($path, '~'));
        if ($query !== null) {
            $regex .= '\?'.str_replace('\*', '[^&?#]*', preg_quote($query, '~'));
        }
        if (preg_match('~\A'.$regex.'\z~', $target) === 1) {
            return true;
        }
    }

    return false;
}

function isSafeRequestTarget(string $target): bool
{
    $path = explode('?', $target, 2)[0];

    return strlen($target) <= 2000
        && str_starts_with($target, '/')
        && ! str_starts_with($target, '//')
        && preg_match('/[^\x21-\x7E]|[\\\\#]/', $target) !== 1
        && preg_match('/%(2e|2f|5c|0|1|7f)/i', $path) !== 1
        && preg_match('~(\A|/)\.\.?(/|;|\z)~', $path) !== 1;
}

/**
 * @param  list<array{method: string, pattern: string}>  $rules
 * @param  list<string>  $failures
 */
function verifyManifestRequestGate(array $rules, array &$failures): void
{
    $mustAllow = [
        ['GET', '/redfish/v1'],
        ['GET', '/redfish/v1/Systems'],
        ['GET', '/redfish/v1/Systems/1/'],
        ['GET', '/redfish/v1/Systems?$expand=.($levels=1)'],
    ];
    foreach ($mustAllow as [$method, $path]) {
        if (! manifestAllows($rules, $method, $path)) {
            $failures[] = "Manifest should allow {$method} {$path}, but refused it.";
        }
    }

    $mustRefuse = [
        ['POST', '/redfish/v1/Systems/1/Actions/ComputerSystem.Reset'],
        ['POST', '/redfish/v1/SessionService/Sessions'],
        ['GET', '/api/v1/health'],
        ['GET', '/redfish/v1/../etc/passwd'],
        ['GET', '/redfish/v1/Systems?only=true'],
    ];
    foreach ($mustRefuse as [$method, $path]) {
        if (manifestAllows($rules, $method, $path)) {
            $failures[] = "Manifest should refuse {$method} {$path}, but allowed it.";
        }
    }
}

function computeDeniedFunctions(): string
{
    $code = 'foreach (get_loaded_extensions() as $e) if (!in_array($e, $argv, true)) foreach (get_extension_funcs($e) ?: [] as $f) echo $f, "\n";';
    $process = proc_open(
        [PHP_BINARY, '-n', '-r', $code, '--', ...WHOLE_EXTENSIONS],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        []
    );
    if (! is_resource($process)) {
        throw new RuntimeException('Failed to inspect built-in PHP functions.');
    }

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) {
        throw new RuntimeException("Inspecting built-in PHP functions exited with {$exit}.");
    }

    $functions = array_filter(array_map('trim', explode("\n", $output)));

    return implode(',', array_diff($functions, explode(' ', ALLOWED_FUNCTIONS)));
}

/** @return list<string> */
function collectPhpSources(string $rootDir): array
{
    $srcDir = $rootDir.DIRECTORY_SEPARATOR.'src';
    if (! is_dir($srcDir)) {
        return [];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS)
    );
    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if ($file->isFile() && ! $file->isLink() && $file->getExtension() === 'php') {
            $files[] = str_replace('\\', '/', $file->getPathname());
        }
    }
    sort($files);

    return $files;
}

/**
 * @param  list<string>  $srcFiles
 * @param  list<array{method: string, pattern: string}>  $allowedRules
 * @param  array<string, mixed>  $fixture
 * @param  list<string>  $errors
 * @return array{type: 'result'|'error', data?: array<string, mixed>, error?: string, message?: string, requests: int}|null
 */
function runFixtureInProcess(
    string $rootDir,
    string $namespace,
    array $srcFiles,
    string $runtimeCode,
    string $deniedFunctions,
    array $allowedRules,
    array $fixture,
    array &$errors,
): ?array {
    $cmd = [
        PHP_BINARY,
        '-n',
        '-d', 'open_basedir='.$rootDir.DIRECTORY_SEPARATOR,
        '-d', 'allow_url_fopen=0',
        '-d', 'memory_limit=64M',
        '-d', 'display_errors=stderr',
        '-d', 'log_errors=0',
        '-d', 'date.timezone=UTC',
        '-d', 'opcache.enable_cli=0',
        '-d', 'disable_functions='.$deniedFunctions,
        '-r', $runtimeCode,
    ];

    $process = proc_open(
        $cmd,
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
        $rootDir,
        []
    );
    if (! is_resource($process)) {
        $errors[] = 'Could not start PHP child process.';

        return null;
    }

    $protocolDir = str_replace('\\', '/', $rootDir);
    $startMessage = json_encode([
        'directory' => $protocolDir,
        'namespace' => $namespace,
        'files' => $srcFiles,
        'settings' => (object) [],
        // What an earlier reading remembered, when the recording says so.
        'state' => (object) ($fixture['state'] ?? []),
        'now' => 1735430400,
    ], JSON_THROW_ON_ERROR)."\n";

    fwrite($pipes[0], $startMessage);
    fflush($pipes[0]);

    $requests = 0;
    $outcome = null;

    try {
        while (true) {
            $line = fgets($pipes[1]);
            if ($line === false) {
                $stderr = trim((string) stream_get_contents($pipes[2]));
                $errors[] = 'Extension child process exited without a final message'.($stderr !== '' ? ": {$stderr}" : '.');
                break;
            }

            try {
                $message = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $errors[] = 'Child process emitted invalid JSON: '.$e->getMessage();
                break;
            }

            if (! is_array($message)) {
                $errors[] = 'Child process emitted a non-object JSON line.';
                break;
            }

            if (is_array($message['result'] ?? null)) {
                $outcome = ['type' => 'result', 'data' => $message['result'], 'requests' => $requests];
                break;
            }

            if (isset($message['error'])) {
                $outcome = [
                    'type' => 'error',
                    'error' => (string) $message['error'],
                    'message' => (string) ($message['message'] ?? ''),
                    'requests' => $requests,
                ];
                break;
            }

            if (! is_array($message['request'] ?? null)) {
                $errors[] = 'Unexpected protocol message from child: '.trim($line);
                break;
            }

            $requests++;
            if ($requests > MAX_EXTENSION_REQUESTS) {
                $errors[] = "Extension exceeded the 120-request budget ({$requests} requests).";
                break;
            }

            $req = $message['request'];
            $method = is_string($req['method'] ?? null) ? $req['method'] : '';
            $path = is_string($req['path'] ?? null) ? $req['path'] : '';

            if (! manifestAllows($allowedRules, $method, $path)) {
                $errors[] = "Manifest refused request made by extension: {$method} {$path}";
                $reply = ['refused' => "The extension asked for a request its manifest does not list: {$method} {$path}"];
            } else {
                $reply = answerFromFixture($fixture, $method, $path);
            }

            fwrite($pipes[0], json_encode($reply, JSON_THROW_ON_ERROR)."\n");
            fflush($pipes[0]);
        }
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }

    return $outcome;
}

/**
 * @param  array<string, mixed>  $fixture
 * @return array<string, mixed>
 */
function answerFromFixture(array $fixture, string $method, string $path): array
{
    $key = "{$method} {$path}";
    if (! isset($fixture[$key]) || ! is_array($fixture[$key])) {
        return [
            'status' => 404,
            'headers' => (object) ['content-type' => 'application/json'],
            'body' => base64_encode('{"error":{"message":"Resource not found."}}'),
        ];
    }

    $entry = $fixture[$key];
    if (isset($entry['unreachable'])) {
        return ['unreachable' => (string) $entry['unreachable']];
    }

    $status = is_int($entry['status'] ?? null) ? $entry['status'] : 200;
    $hasJson = array_key_exists('json', $entry);
    $headers = is_array($entry['headers'] ?? null)
        ? $entry['headers']
        : ['content-type' => $hasJson ? 'application/json' : 'text/plain'];
    $body = $hasJson
        ? json_encode($entry['json'], JSON_THROW_ON_ERROR)
        : (string) ($entry['body'] ?? '');

    return [
        'status' => $status,
        'headers' => (object) $headers,
        'body' => base64_encode($body),
    ];
}

/**
 * @param  array{type: 'result'|'error', data?: array<string, mixed>, error?: string, message?: string, requests: int}  $outcome
 * @param  array<string, mixed>  $expected
 * @param  array<string, mixed>  $translations
 * @param  list<string>  $errors
 */
function checkFixtureOutcome(
    string $name,
    array $outcome,
    array $expected,
    array $translations,
    array &$errors,
): void {
    if (isset($expected['error'])) {
        if ($outcome['type'] !== 'error') {
            $errors[] = "Expected error '{$expected['error']}', but collect() succeeded.";

            return;
        }
        if ($outcome['error'] !== $expected['error']) {
            $errors[] = "Expected error kind '{$expected['error']}', got '{$outcome['error']}'.";
        }
        if (($expected['message'] ?? '') !== $outcome['message']) {
            $errors[] = "Expected error message '{$expected['message']}', got '{$outcome['message']}'.";
        }
        if ($outcome['error'] === 'failed') {
            assertTranslated($outcome['message'] ?? '', 'CollectFailed message', $translations, $errors);
        }

        return;
    }

    if ($outcome['type'] !== 'result') {
        $errors[] = "Expected successful observation, got error '{$outcome['error']}': {$outcome['message']}";

        return;
    }

    $actual = validateAndNormalizeObservation($outcome['data'] ?? [], $translations, $errors);
    $normalizedExpected = normalizeForComparison($expected);

    compareSection('device', $normalizedExpected['device'] ?? [], $actual['device'], $errors);
    compareListByKey('components', 'id', $normalizedExpected['components'] ?? [], $actual['components'], $errors);
    compareListByKey('metrics', 'key', $normalizedExpected['metrics'] ?? [], $actual['metrics'], $errors);
    // Panels before 1.1.0-beta.22 have no event log.
    $hasLog = array_key_exists('events', $outcome['data'] ?? []);
    $log = $actual['state']['log'] ?? null;
    unset($actual['state']['log']);
    compareSection('state', $normalizedExpected['state'] ?? [], $actual['state'], $errors);
    if ($hasLog) {
        $events = array_map(static fn (array $e): array => [$e['time'], $e['severity'], $e['message']], $outcome['data']['events'] ?? []);
        if (($outcome['data']['events'] === null) !== ! isset($expected['events'])) {
            $errors[] = isset($expected['events']) ? 'The event log is missing.' : 'There should be no event log.';
        }
        if ($events !== ($expected['events'] ?? [])) {
            $errors[] = 'Events differ: '.json_encode($events, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (isset($expected['events']) && ($log['entries'] ?? null) !== $events) {
            $errors[] = 'The event log is not kept for the next reading.';
        }
    }
}

function textLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

/**
 * Mirrors App\Domain\Extensions\Observation::check() and verifies every produced
 * label, detail key, and problem exists in lang/tr.json.
 *
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $translations
 * @param  list<string>  $errors
 * @return array{device: array<string, mixed>, components: list<array<string, mixed>>, metrics: list<array<string, mixed>>, state: array<string, mixed>}
 */
function validateAndNormalizeObservation(array $data, array $translations, array &$errors): array
{
    $device = [];
    $rawDevice = is_array($data['device'] ?? null) ? $data['device'] : [];
    foreach ($rawDevice as $k => $v) {
        if (! in_array($k, ['vendor', 'model', 'serial', 'firmware', 'name'], true)) {
            $errors[] = "Unknown device field: {$k}";

            continue;
        }
        if (! is_string($v) || trim($v) === '' || textLength($v) > 120) {
            $errors[] = "Invalid device.{$k} value.";

            continue;
        }
        $device[$k] = $v;
    }

    $rawComponents = $data['components'] ?? null;
    if (! is_array($rawComponents) || ! array_is_list($rawComponents) || count($rawComponents) > 500) {
        $errors[] = 'components must be a list of at most 500 items.';
        $rawComponents = [];
    }

    $components = [];
    $componentIds = [];
    foreach ($rawComponents as $idx => $comp) {
        if (! is_array($comp)) {
            $errors[] = "component[{$idx}] is not an object.";

            continue;
        }
        $id = $comp['id'] ?? null;
        $label = $comp['label'] ?? null;
        $kind = $comp['kind'] ?? null;
        $health = $comp['health'] ?? null;
        $details = is_array($comp['details'] ?? null) ? $comp['details'] : [];
        $problem = $comp['problem'] ?? null;

        if (! is_string($id) || trim($id) === '' || textLength($id) > 80) {
            $errors[] = "component[{$idx}] has invalid id.";

            continue;
        }
        if (isset($componentIds[$id])) {
            $errors[] = "Duplicate component id: {$id}";
        }
        $componentIds[$id] = true;

        if (! is_string($label) || trim($label) === '' || textLength($label) > 120) {
            $errors[] = "Component {$id} has invalid label.";
        } else {
            assertTranslated($label, "component '{$id}' label", $translations, $errors);
        }

        if (! in_array($kind, ALLOWED_KINDS, true)) {
            $errors[] = "Component {$id} has invalid kind: ".json_encode($kind);
        }
        if (! in_array($health, ALLOWED_HEALTH, true)) {
            $errors[] = "Component {$id} has invalid health: ".json_encode($health);
        }
        if (count($details) > 30) {
            $errors[] = "Component {$id} has more than 30 detail entries.";
        }

        foreach ($details as $dKey => $dVal) {
            $dKeyStr = (string) $dKey;
            if (trim($dKeyStr) === '' || textLength($dKeyStr) > 80) {
                $errors[] = "Component {$id} has invalid detail key.";
            } else {
                assertTranslated($dKeyStr, "component '{$id}' detail label", $translations, $errors);
            }

            $validVal = (is_string($dVal) && trim($dVal) !== '' && textLength($dVal) <= 200)
                || is_int($dVal)
                || is_bool($dVal)
                || (is_float($dVal) && is_finite($dVal));
            if (! $validVal) {
                $errors[] = "Component {$id} detail '{$dKeyStr}' has invalid value: ".json_encode($dVal);
            }
        }

        if ($problem !== null) {
            if (! is_string($problem) || trim($problem) === '' || textLength($problem) > 300) {
                $errors[] = "Component {$id} has invalid problem text.";
            } else {
                assertTranslated($problem, "component '{$id}' problem", $translations, $errors);
            }
        }

        $components[] = [
            'kind' => $kind,
            'id' => $id,
            'label' => $label,
            'health' => $health,
            'details' => $details,
            'problem' => $problem,
        ];
    }

    $rawMetrics = $data['metrics'] ?? null;
    if (! is_array($rawMetrics) || ! array_is_list($rawMetrics) || count($rawMetrics) > 500) {
        $errors[] = 'metrics must be a list of at most 500 items.';
        $rawMetrics = [];
    }

    $metrics = [];
    $metricKeys = [];
    foreach ($rawMetrics as $idx => $metric) {
        if (! is_array($metric)) {
            $errors[] = "metric[{$idx}] is not an object.";

            continue;
        }
        $key = $metric['key'] ?? null;
        $label = $metric['label'] ?? null;
        $value = $metric['value'] ?? null;
        $unit = $metric['unit'] ?? null;
        $component = $metric['component'] ?? null;

        if (! is_string($key) || preg_match('/\A[a-z0-9][a-z0-9_.-]{0,79}\z/', $key) !== 1) {
            $errors[] = 'Invalid metric key: '.json_encode($key);

            continue;
        }
        if (isset($metricKeys[$key])) {
            $errors[] = "Duplicate metric key: {$key}";
        }
        $metricKeys[$key] = true;

        if (! is_string($label) || trim($label) === '' || textLength($label) > 120) {
            $errors[] = "Metric {$key} has invalid label.";
        } else {
            assertTranslated($label, "metric '{$key}' label", $translations, $errors);
        }

        if (! (is_int($value) || is_float($value)) || ! is_finite((float) $value) || abs((float) $value) > 1e18) {
            $errors[] = "Metric {$key} has invalid value: ".json_encode($value);
        }

        if (! in_array($unit, ALLOWED_UNITS, true)) {
            $errors[] = "Metric {$key} has invalid unit: ".json_encode($unit);
        }

        if ($component !== null && (! is_string($component) || ! isset($componentIds[$component]))) {
            $errors[] = "Metric {$key} references unknown component: ".json_encode($component);
        }

        $metrics[] = [
            'key' => $key,
            'label' => $label,
            'value' => (float) $value,
            'unit' => $unit,
            'component' => $component,
        ];
    }

    $state = is_array($data['state'] ?? null) ? $data['state'] : [];
    if (strlen((string) json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE)) > 65536) {
        $errors[] = 'Observation state exceeds 64 KB.';
    }

    return [
        'device' => $device,
        'components' => $components,
        'metrics' => $metrics,
        'state' => $state,
    ];
}

/**
 * @param  array<string, mixed>  $translations
 * @param  list<string>  $errors
 */
function assertTranslated(string $english, string $context, array $translations, array &$errors): void
{
    if (preg_match('/^(Fan [1-5]?\d[A-D]?|DIMM [A-P]1?\d)$/', $english) === 1) {
        return; // Printed on the server like this, the same in every language.
    }
    $tr = $translations[$english] ?? null;
    if (! is_string($tr) || trim($tr) === '') {
        $errors[] = "Missing Turkish translation in lang/tr.json for {$context}: \"{$english}\"";
    }
}

/**
 * @param  array<string, mixed>  $expected
 * @return array<string, mixed>
 */
function normalizeForComparison(array $expected): array
{
    if (is_array($expected['metrics'] ?? null)) {
        foreach ($expected['metrics'] as $i => $m) {
            if (is_array($m) && (is_int($m['value'] ?? null) || is_float($m['value'] ?? null))) {
                $expected['metrics'][$i]['value'] = (float) $m['value'];
            }
        }
    }

    return $expected;
}

/**
 * @param  array<string, mixed>  $expected
 * @param  array<string, mixed>  $actual
 * @param  list<string>  $errors
 */
function compareSection(string $section, array $expected, array $actual, array &$errors): void
{
    if ($expected !== $actual) {
        $errors[] = "{$section} mismatch:\n    expected: ".json_encode($expected, JSON_UNESCAPED_UNICODE)
            ."\n    actual:   ".json_encode($actual, JSON_UNESCAPED_UNICODE);
    }
}

/**
 * @param  list<array<string, mixed>>  $expectedList
 * @param  list<array<string, mixed>>  $actualList
 * @param  list<string>  $errors
 */
function compareListByKey(string $section, string $idField, array $expectedList, array $actualList, array &$errors): void
{
    // The order in which parts were read is not part of the result.
    usort($expectedList, static fn (array $a, array $b): int => $a[$idField] <=> $b[$idField]);
    usort($actualList, static fn (array $a, array $b): int => $a[$idField] <=> $b[$idField]);
    if (count($expectedList) !== count($actualList)) {
        $expIds = array_map(static fn (array $x): string => (string) ($x[$idField] ?? '?'), $expectedList);
        $actIds = array_map(static fn (array $x): string => (string) ($x[$idField] ?? '?'), $actualList);
        $errors[] = "{$section} count mismatch: expected ".count($expectedList).' ('.implode(', ', $expIds).'), got '
            .count($actualList).' ('.implode(', ', $actIds).')';
    }

    $max = max(count($expectedList), count($actualList));
    for ($i = 0; $i < $max; $i++) {
        if (! isset($expectedList[$i])) {
            $errors[] = "Unexpected extra {$section}[{$i}]: ".json_encode($actualList[$i], JSON_UNESCAPED_UNICODE);

            continue;
        }
        if (! isset($actualList[$i])) {
            $errors[] = "Missing expected {$section}[{$i}]: ".json_encode($expectedList[$i], JSON_UNESCAPED_UNICODE);

            continue;
        }
        if ($expectedList[$i] !== $actualList[$i]) {
            $itemKey = (string) ($expectedList[$i][$idField] ?? $i);
            $errors[] = "{$section} '{$itemKey}' at index {$i} differs:\n    expected: "
                .json_encode($expectedList[$i], JSON_UNESCAPED_UNICODE)
                ."\n    actual:   ".json_encode($actualList[$i], JSON_UNESCAPED_UNICODE);
        }
    }
}
