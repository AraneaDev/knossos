<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

use Knossos\Configuration\EnricherDefinition;
use Knossos\Filesystem\AnalysisHash;
use Knossos\Scanner\Protocol\ScannerManifest;

/**
 * Identity of the analyzer set, so a change invalidates incremental reuse.
 */
final class ScannerSetHash
{
    /**
     * The core sources whose code decides the facts a scan stores, relative to
     * the installation root: discovery and manifest parsing, the contribution
     * protocol, classification, boundary inference, test fidelity, enrichment,
     * reconciliation, the scan pipeline that drives them, the configuration
     * they read, the owner key named file components are stored under, and
     * the stable ids every stored row is keyed by. Query, store and transport
     * code is left out: it reads or writes what these produce, so a change
     * there does not make a stored graph wrong.
     */
    public const CORE_SOURCES = [
        'src/Boundary/**',
        'src/Classification/**',
        'src/Configuration/**',
        'src/Discovery/**',
        'src/Enrichment/**',
        'src/Filesystem/AnalysisHash.php',
        'src/Filesystem/RelativePathRule.php',
        'src/Reconciliation/**',
        'src/Scan/**',
        'src/Scanner/**',
        'src/Store/NamedFileOwner.php',
        'src/Store/SharedNodeKinds.php',
        'src/Store/StableId.php',
        'src/TestFidelity/**',
    ];

    /** The running installation's core-source hash, read once per process. */
    private static ?string $runningCoreSource = null;

    /**
     * The hash of the scanners, the active external enrichers, the
     * test-fidelity rules and the core sources that shape stored facts.
     *
     * The enrichers count by name, command and the native node kinds they
     * take: adding, removing or changing one changes the facts a scan
     * produces. Their timeout and environment do not.
     *
     * The test-fidelity rules count by id, which carries the rule's version:
     * the findings a graph stores were judged by them, so adding, removing or
     * revising one has to rebuild the graph rather than take the fast path.
     *
     * The core sources that shape stored facts count by content (see
     * CORE_SOURCES), so an upgrade that changes a classification rule or the
     * reconciler rebuilds a stored graph even when no worker changed. A
     * change to any of these, an upgrade included, rebuilds a stored graph
     * once.
     *
     * @param list<ScannerManifest> $scanners
     * @param list<EnricherDefinition> $enrichers
     * @param list<string> $testFidelityRules the ids of the registered test-fidelity rules
     */
    public static function of(array $scanners, array $enrichers = [], array $testFidelityRules = []): string
    {
        // A key no scanner id takes, since none starts with a colon.
        $serialized = [':core' => self::runningCoreSource()];
        foreach ($scanners as $scanner) {
            $serialized[$scanner->id] = $scanner->jsonSerialize();
        }
        ksort($serialized, SORT_STRING);
        if ($enrichers !== []) {
            $active = [];
            foreach ($enrichers as $enricher) {
                $active[$enricher->name] = ['command' => $enricher->command, 'input_node_kinds' => $enricher->inputNodeKinds];
            }
            ksort($active, SORT_STRING);
            // A key no scanner id takes, since none starts with a colon.
            $serialized[':enrichers'] = $active;
        }
        if ($testFidelityRules !== []) {
            $rules = array_values(array_unique($testFidelityRules));
            sort($rules, SORT_STRING);
            $serialized[':test_fidelity'] = $rules;
        }
        return hash('sha256', json_encode($serialized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The hash of the core sources below an installation root: their sorted
     * relative paths and contents, never their mtimes, so the same source
     * hashes the same from a checkout, a release archive or an image.
     */
    public static function coreSourceOf(string $installationRoot): string
    {
        return AnalysisHash::of($installationRoot, self::CORE_SOURCES);
    }

    /**
     * Remembered for the life of the process, unlike a worker's analysis
     * hash: core classes load into this process once, so the code that shapes
     * this process's facts is the code it started with, and a scan pays for
     * the read only once.
     */
    private static function runningCoreSource(): string
    {
        return self::$runningCoreSource ??= self::coreSourceOf(dirname(__DIR__, 2));
    }
}
