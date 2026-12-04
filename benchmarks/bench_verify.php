<?php
declare(strict_types=1);

/**
 * GLUE v1.0 PHP benchmark & cross-language verification script.
 * Intended for placement in: glue-php/benchmarks/bench_verify.php
 */

$autoloadCandidates = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../vendor/autoload.php',
];

$autoloadLoaded = false;
foreach ($autoloadCandidates as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        $autoloadLoaded = true;
        break;
    }
}

if (!$autoloadLoaded) {
    $srcBase = realpath(__DIR__ . '/../src');
    if ($srcBase !== false) {
        spl_autoload_register(static function (string $class) use ($srcBase): void {
            $prefix = 'Glue\\';
            if (strncmp($class, $prefix, strlen($prefix)) === 0) {
                $rel = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                $file = $srcBase . '/' . $rel;
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
    }
}

use Glue\GlueContainer;

function usage(int $exitCode = 1): void
{
    fwrite(STDERR, "Usage: php bench_verify.php --dir <path> [--iterations <n>] [--report <json_path>]\n");
    exit($exitCode);
}

$options = getopt('', ['dir:', 'iterations:', 'report:', 'help']);
if (isset($options['help'])) {
    usage(0);
}

$dir = isset($options['dir']) && is_string($options['dir']) ? $options['dir'] : '/tmp/glue-rag-bench';
$iterations = isset($options['iterations']) && is_numeric($options['iterations']) ? max(1, (int) $options['iterations']) : 1;
$reportPath = isset($options['report']) && is_string($options['report']) ? $options['report'] : null;

$generalGlue = rtrim($dir, '/') . '/general.glue';
$manifestFile = rtrim($dir, '/') . '/general_manifest.json';
$ragGlue = rtrim($dir, '/') . '/rag_corpus.glue';

if (!is_file($generalGlue)) {
    fwrite(STDERR, "Missing general container: {$generalGlue}\n");
    exit(1);
}
if (!is_file($manifestFile)) {
    fwrite(STDERR, "Missing manifest file: {$manifestFile}\n");
    exit(1);
}

$manifestRaw = file_get_contents($manifestFile);
if ($manifestRaw === false) {
    fwrite(STDERR, "Unable to read manifest file: {$manifestFile}\n");
    exit(1);
}

/** @var array{items: array<int, array{key: string, size: int, sha256: string}>, updated_keys: array<int, string>, deleted_keys: array<int, string>, updated_expected_len: int} $manifest */
$manifest = json_decode($manifestRaw, true, 512, JSON_THROW_ON_ERROR);

$updatedSet = array_flip($manifest['updated_keys'] ?? []);
$deletedSet = array_flip($manifest['deleted_keys'] ?? []);
$expectedUpdatedLen = (int) ($manifest['updated_expected_len'] ?? 2048);

$openReadTimesMs = [];
$verifyAllTimesMs = [];
$verifiedActiveCount = 0;
$verifiedUpdatedCount = 0;
$verifiedDeletedCount = 0;

for ($iter = 0; $iter < $iterations; $iter++) {
    $t0 = hrtime(true);
    $container = GlueContainer::open($generalGlue, true);
    $openReadTimesMs[] = (hrtime(true) - $t0) / 1e6;

    $t1 = hrtime(true);
    $activeCount = 0;
    $updatedCount = 0;
    $deletedCount = 0;

    foreach ($manifest['items'] as $entry) {
        $key = (string) $entry['key'];
        if (isset($deletedSet[$key])) {
            if ($container->exists($key)) {
                throw new RuntimeException("Deleted key still exists in container: {$key}");
            }
            $deletedCount++;
            continue;
        }

        if (!$container->exists($key)) {
            throw new RuntimeException("Expected key missing from container: {$key}");
        }

        $record = $container->read($key, true);
        $data = (string) ($record['data'] ?? '');

        if (isset($updatedSet[$key])) {
            if (strlen($data) !== $expectedUpdatedLen) {
                throw new RuntimeException(
                    "Updated key {$key} length mismatch: expected {$expectedUpdatedLen}, got " . strlen($data)
                );
            }
            $updatedCount++;
        } else {
            $actualSha = hash('sha256', $data);
            if ($actualSha !== $entry['sha256']) {
                throw new RuntimeException("SHA-256 mismatch for {$key}: expected {$entry['sha256']}, got {$actualSha}");
            }
            $activeCount++;
        }
    }

    $verifyAllTimesMs[] = (hrtime(true) - $t1) / 1e6;
    $container->close();

    if ($iter === 0) {
        $verifiedActiveCount = $activeCount;
        $verifiedUpdatedCount = $updatedCount;
        $verifiedDeletedCount = $deletedCount;
    }
}

$ragSummary = null;
if (is_file($ragGlue)) {
    $tRag0 = hrtime(true);
    $ragContainer = GlueContainer::open($ragGlue, true);
    $ragOpenMs = (hrtime(true) - $tRag0) / 1e6;

    $keys = $ragContainer->keys();
    $sampleKeys = array_slice($keys, 0, min(50, count($keys)));

    $tSample0 = hrtime(true);
    foreach ($sampleKeys as $k) {
        $item = $ragContainer->read((string) $k, true);
        if (strlen((string) ($item['data'] ?? '')) === 0) {
            throw new RuntimeException("Empty RAG payload for key {$k}");
        }
    }
    $ragSampleReadMs = (hrtime(true) - $tSample0) / 1e6;
    $ragContainer->close();

    $ragSummary = [
        'rag_glue_path' => $ragGlue,
        'rag_glue_bytes' => filesize($ragGlue),
        'rag_keys_total' => count($keys),
        'rag_open_ms' => round($ragOpenMs, 3),
        'rag_sample_read_count' => count($sampleKeys),
        'rag_sample_read_ms' => round($ragSampleReadMs, 3),
    ];
}

$avgOpenMs = array_sum($openReadTimesMs) / count($openReadTimesMs);
$avgVerifyMs = array_sum($verifyAllTimesMs) / count($verifyAllTimesMs);

$result = [
    'php_version' => PHP_VERSION,
    'os' => PHP_OS_FAMILY,
    'iterations' => $iterations,
    'general_glue_path' => $generalGlue,
    'general_glue_bytes' => filesize($generalGlue),
    'open_read_only_avg_ms' => round($avgOpenMs, 3),
    'verify_all_items_avg_ms' => round($avgVerifyMs, 3),
    'verified_active_count' => $verifiedActiveCount,
    'verified_updated_count' => $verifiedUpdatedCount,
    'verified_deleted_count' => $verifiedDeletedCount,
    'rag' => $ragSummary,
];

if ($reportPath !== null) {
    $reportDir = dirname($reportPath);
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0777, true);
    }
    file_put_contents($reportPath, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

echo "=== GLUE PHP BENCHMARK & INTEROP VERIFICATION ===" . PHP_EOL;
echo "PHP version            : " . $result['php_version'] . " (" . $result['os'] . ")" . PHP_EOL;
echo "Iterations             : " . $result['iterations'] . PHP_EOL;
echo "General .glue size     : " . $result['general_glue_bytes'] . " bytes" . PHP_EOL;
echo "Avg open (read-only)   : " . $result['open_read_only_avg_ms'] . " ms" . PHP_EOL;
echo "Avg full verify        : " . $result['verify_all_items_avg_ms'] . " ms" . PHP_EOL;
echo "Active / Updated / Del : "
    . $result['verified_active_count'] . " / "
    . $result['verified_updated_count'] . " / "
    . $result['verified_deleted_count'] . PHP_EOL;

if ($ragSummary !== null) {
    echo "--- RAG Container ---" . PHP_EOL;
    echo "RAG .glue size         : " . $ragSummary['rag_glue_bytes'] . " bytes" . PHP_EOL;
    echo "Total RAG keys         : " . $ragSummary['rag_keys_total'] . PHP_EOL;
    echo "RAG open (read-only)   : " . $ragSummary['rag_open_ms'] . " ms" . PHP_EOL;
    echo "RAG sample read (" . $ragSummary['rag_sample_read_count'] . ") : " . $ragSummary['rag_sample_read_ms'] . " ms" . PHP_EOL;
}
if ($reportPath !== null) {
    echo "JSON report saved to   : " . $reportPath . PHP_EOL;
}