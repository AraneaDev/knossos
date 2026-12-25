<?php

declare(strict_types=1);

namespace Knossos\Scanner\Worker;

use Knossos\Scanner\Protocol\Protocol;
use Knossos\Scanner\Protocol\ScanContribution;
use Knossos\Scanner\Protocol\ScannerManifest;
use Throwable;

/**
 * Enforces the worker protocol's lifecycle and version agreement.
 *
 * Rejects a worker whose protocol version differs rather than half-understanding
 * it, and keeps request/response ordering so a late reply is never matched to the
 * wrong request.
 */
final class ScannerProtocolSession
{
    /** The field of a result, and of an `input_hashes` part, holding a request's shared reads. */
    private const SHARED_READS = 'reads';

    /** The field of a result, and of an `input_hashes` part, holding the reads no contribution owns. */
    private const UNATTRIBUTED_READS = 'unattributed_reads';

    /** The reads maps a result may carry, each of which parts may split. */
    private const READS_FIELDS = [self::SHARED_READS, self::UNATTRIBUTED_READS];

    private int $nextId = 1;
    private ?ScannerManifest $manifest = null;
    /** @var array<string, mixed> */
    private array $lastScanResult = [];

    public function __construct(
        private readonly ProcessSupervisorInterface $process,
        private readonly RpcChannelInterface $channel,
    ) {}

    /** Handshake with the worker and verify its identity and protocol version. */
    public function initialize(): ScannerManifest
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }

        $result = $this->request(Protocol::METHOD_INITIALIZE, [
            'protocol_version' => Protocol::VERSION,
            'output_schema_version' => Protocol::OUTPUT_SCHEMA_VERSION,
            'accepts' => [Protocol::ACCEPTS_READ_TABLE],
        ]);

        try {
            $manifest = ScannerManifest::fromArray($result);
        } catch (Throwable $error) {
            $this->close(true);
            throw new WorkerException(WorkerErrorCode::ManifestInvalid->value, $error->getMessage(), $error);
        }

        if ($manifest->protocolVersion !== Protocol::VERSION) {
            $this->close(true);
            throw new WorkerException(
                WorkerErrorCode::ProtocolVersionMismatch->value,
                sprintf('Worker protocol %s is incompatible with core protocol %s.', $manifest->protocolVersion, Protocol::VERSION),
            );
        }
        if ($manifest->outputSchemaVersion !== Protocol::OUTPUT_SCHEMA_VERSION) {
            $this->close(true);
            throw new WorkerException(
                WorkerErrorCode::OutputSchemaMismatch->value,
                sprintf(
                    'Worker output schema %s is incompatible with core schema %s.',
                    $manifest->outputSchemaVersion,
                    Protocol::OUTPUT_SCHEMA_VERSION,
                ),
            );
        }

        return $this->manifest = $manifest;
    }

    /**
     * Refuse a worker that does not declare the capabilities this scan needs.
     *
     * @param list<string> $required
     */
    public function requireCapabilities(array $required): ScannerManifest
    {
        $manifest = $this->initialize();
        $missing = array_diff(array_unique($required), $manifest->capabilities);
        if ($missing !== []) {
            $this->close(true);
            throw new WorkerException(
                WorkerErrorCode::CapabilityMismatch->value,
                sprintf('Worker %s does not provide required capabilities: %s.', $manifest->id, implode(', ', $missing)),
            );
        }
        return $manifest;
    }

    /**
     * Send a scan request and decode the contribution it returns.
     *
     * @param array<string, mixed> $request @return iterable<ScanContribution>
     * @param ?callable(int, int): void $progress takes each `scan/progress` the worker sends: files checked, files collected
     */
    public function scan(array $request, ?callable $cancelled = null, ?callable $progress = null): iterable
    {
        $manifest = $this->initialize();
        $id = $this->nextId++;
        $deadline = $this->channel->beginRequest();
        $this->channel->send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => Protocol::METHOD_SCAN,
            'params' => $request,
        ], $cancelled);

        $completed = false;
        // Parts of this request's input_hashes map sent ahead of the result,
        // null until the first one arrives, and of each reads map, which
        // the same parts may carry.
        $inputHashes = null;
        $readsParts = array_fill_keys(self::READS_FIELDS, null);
        // The rows this request's contributions name their reads by.
        $readTable = new ReadTable();
        try {
            while (true) {
                if ($cancelled !== null && $cancelled()) {
                    // Terminated by the catch below, like any other failure.
                    $this->cancel($id);
                    throw new WorkerException(WorkerErrorCode::Cancelled->value, 'Scanner worker request was cancelled.');
                }
                $message = $this->channel->readMessage($deadline, $cancelled);
                if (!array_key_exists('id', $message)) {
                    if (($message['method'] ?? null) === Protocol::NOTIFICATION_INPUT_HASHES) {
                        $this->absorbInputHashes($message, $manifest, $inputHashes, $readsParts);
                        continue;
                    }
                    if (($message['method'] ?? null) === Protocol::NOTIFICATION_READ_TABLE) {
                        $readTable->absorb($message['params'] ?? null);
                        continue;
                    }
                    if (($message['method'] ?? null) === Protocol::NOTIFICATION_PROGRESS) {
                        self::reportProgress($message['params'] ?? null, $progress);
                        continue;
                    }
                    $contribution = $this->decodeContribution($message, $readTable);
                    if ($contribution !== null) {
                        yield $contribution;
                    }
                    continue;
                }

                $this->lastScanResult = $this->finalResult($message, $id, $manifest, $inputHashes, $readsParts);
                $completed = true;
                return;
            }
        } catch (WorkerException $error) {
            $this->close(true);
            throw $error;
        } finally {
            // If the caller abandons the generator before the final response
            // (early break, unset, or an exception unwinding past it), the
            // worker still holds an unread response frame that would fail the
            // NEXT request on this pooled session with a protocol error. Drain
            // it to the final response; if that cannot complete promptly,
            // discard the worker so it is never reused in a poisoned state.
            if (!$completed) {
                $this->drainAbandonedScan($id);
            }
        }
    }

    /**
     * Hands a `scan/progress` notification to `$progress`. Advisory, so one
     * whose counts are not whole numbers is dropped rather than failing the
     * request.
     *
     * @param ?callable(int, int): void $progress
     */
    private static function reportProgress(mixed $params, ?callable $progress): void
    {
        if ($progress !== null && is_array($params) && is_int($params['checked'] ?? null) && is_int($params['collected'] ?? null)) {
            $progress($params['checked'], $params['collected']);
        }
    }

    /**
     * Merge one input_hashes part, and the reads maps it carries, into what
     * the request has received so far.
     *
     * @param array<string, mixed> $message
     * @param array<string, string|null>|null $inputHashes null until the first part arrives
     * @param-out array<string, string|null> $inputHashes
     * @param array<string, array<string, string|null>|null> $readsParts per reads field, null until a part carries it
     */
    private function absorbInputHashes(array $message, ScannerManifest $manifest, ?array &$inputHashes, array &$readsParts): void
    {
        // Merge mutates an owned variable by reference so that
        // accumulating many parts stays linear in their total
        // size; `$inputHashes ?? []` would be a new expression
        // each time and PHP cannot bind a by-reference
        // parameter to it.
        $inputHashes ??= [];
        InputHashesMap::merge($inputHashes, $this->decodeInputHashesPart($message, $manifest));
        foreach (self::READS_FIELDS as $field) {
            if (array_key_exists($field, $message['params'])) {
                $readsParts[$field] ??= [];
                InputHashesMap::merge($readsParts[$field], ReadsMap::decode($message['params'][$field]));
            }
        }
    }

    /**
     * The request's result, completed with the parts sent ahead of it.
     *
     * @param array<string, mixed> $message the response frame
     * @param array<string, string|null>|null $inputHashes
     * @param array<string, array<string, string|null>|null> $readsParts
     * @return array<string, mixed>
     */
    private function finalResult(array $message, int $id, ScannerManifest $manifest, ?array $inputHashes, array $readsParts): array
    {
        $this->assertResponseId($message, $id);
        $this->throwRpcError($message);
        $result = $message['result'] ?? null;
        if (!is_array($result) || ($result !== [] && array_is_list($result))) {
            throw new WorkerException(WorkerErrorCode::ResponseInvalid->value, 'Worker scan result must be an object.');
        }
        if ($inputHashes !== null) {
            $result = $this->withInputHashesParts($result, $inputHashes, $manifest);
        }
        foreach ($readsParts as $field => $parts) {
            if ($parts !== null) {
                $result = self::withReadsParts($result, $field, $parts);
            }
        }

        return $result;
    }

    /**
     * @param int|string $requestId Sent verbatim so the id type stays
     * consistent end-to-end: an int scan id must not be stringified, or a
     * type-strict worker will never match the in-flight request.
     */
    public function cancel(int|string $requestId): void
    {
        if (!$this->process->isRunning()) {
            return;
        }

        $this->channel->send([
            'jsonrpc' => '2.0',
            'method' => Protocol::METHOD_CANCEL,
            'params' => ['request_id' => $requestId],
        ]);
    }

    /** Discard a cancelled scan's pending reply so the channel is reusable rather than desynchronised. */
    private function drainAbandonedScan(int $id): void
    {
        if (!$this->process->isRunning()) {
            return;
        }

        // Bounded budget: already-buffered frames drain in microseconds; a
        // worker still computing must not stall generator destruction, so we
        // fall back to closing it.
        $deadline = hrtime(true) + 250_000_000;
        try {
            while (true) {
                $message = $this->channel->readMessage($deadline);
                if (!array_key_exists('id', $message)) {
                    continue;
                }
                if (($message['id'] ?? null) !== $id) {
                    // A reply to some other request: the channel is out of step,
                    // and this request's own reply may still be on its way, to be
                    // read as the answer to the next request on this worker.
                    $this->close(true);
                    return;
                }
                $result = $message['result'] ?? null;
                if (is_array($result) && !($result !== [] && array_is_list($result))) {
                    $this->lastScanResult = $result;
                }
                return;
            }
        } catch (Throwable) {
            $this->close(true);
        }
    }

    /**
     * Ask the worker to exit cleanly, then release the channel.
     *
     * @param callable(): bool|null $cancelled stop waiting and force cleanup
     */
    public function shutdown(?callable $cancelled = null): void
    {
        if (!$this->process->isRunning()) {
            return;
        }

        try {
            $this->request(Protocol::METHOD_SHUTDOWN, [], $cancelled);
        } catch (WorkerException) {
            // Shutdown remains best-effort; process cleanup below is authoritative.
        } finally {
            $this->close(true);
        }
    }

    /** Release the channel without expecting a reply, for a worker already gone. */
    public function close(bool $terminate): void
    {
        $this->process->close($terminate);
        $this->manifest = null;
    }

    /**
     * The most recent scan reply, retained for diagnostics.
     *
     * @return array<string, mixed>
     */
    public function lastScanResult(): array
    {
        return $this->lastScanResult;
    }

    /**
     * Send one request and read its reply, under the deadline and size caps.
     *
     * @param array<string, mixed> $params
     * @param callable(): bool|null $cancelled
     * @return array<string, mixed>
     */
    private function request(string $method, array $params, ?callable $cancelled = null): array
    {
        $id = $this->nextId++;
        $deadline = $this->channel->beginRequest();
        $this->channel->send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ], $cancelled);

        try {
            while (true) {
                $message = $this->channel->readMessage($deadline, $cancelled);
                if (!array_key_exists('id', $message)) {
                    continue;
                }
                $this->assertResponseId($message, $id);
                $this->throwRpcError($message);
                $result = $message['result'] ?? null;
                if (!is_array($result) || ($result !== [] && array_is_list($result))) {
                    throw new WorkerException(WorkerErrorCode::ResponseInvalid->value, 'Worker result must be an object.');
                }

                return $result;
            }
        } catch (WorkerException $error) {
            $this->close(true);
            throw $error;
        }
    }

    /**
     * Validate one `scan/input_hashes` notification into the part of the map it carries.
     *
     * @param array<string, mixed> $message
     * @return array<string, string|null>
     */
    private function decodeInputHashesPart(array $message, ScannerManifest $manifest): array
    {
        $workerId = $manifest->id;
        $params = $message['params'] ?? null;
        if (!is_array($params) || array_is_list($params) || !array_key_exists(InputHashesMap::FIELD, $params)) {
            throw InputHashesMap::invalid($workerId, sprintf('sent a %s notification whose params are not an object carrying %s', Protocol::NOTIFICATION_INPUT_HASHES, InputHashesMap::FIELD));
        }

        return InputHashesMap::decode($params[InputHashesMap::FIELD], $workerId);
    }

    /**
     * Fold the parts sent ahead of a result into the result's own map.
     *
     * The result's `input_hashes` stays the marker that the worker finished
     * reporting: a declaring worker that sent parts but no field is left
     * without one, which the scan refuses as it would any missing field. A
     * worker that never declared the capability owes no marker, and the parts
     * it sent are still evidence to check.
     *
     * @param array<string, mixed> $result
     * @param array<string, string|null> $parts
     * @return array<string, mixed>
     */
    private function withInputHashesParts(array $result, array $parts, ScannerManifest $manifest): array
    {
        if (array_key_exists(InputHashesMap::FIELD, $result)) {
            $own = InputHashesMap::decode($result[InputHashesMap::FIELD], $manifest->id);
            $result[InputHashesMap::FIELD] = InputHashesMap::merge($parts, $own);
        } elseif (!in_array(Protocol::CAPABILITY_INPUT_HASHES, $manifest->capabilities, true)) {
            $result[InputHashesMap::FIELD] = $parts;
        }

        return $result;
    }

    /**
     * Fold one reads map sent in parts into the result's own field of that name.
     *
     * A path two parts, or a part and the result, report with different values
     * becomes null, the rule `input_hashes` follows, so the two stay comparable.
     *
     * @param array<string, mixed> $result
     * @param array<string, string|null> $parts
     * @return array<string, mixed>
     * @throws WorkerException WORKER_CONTRIBUTION_INVALID for a result field that is not a reads map
     */
    private static function withReadsParts(array $result, string $field, array $parts): array
    {
        if (array_key_exists($field, $result)) {
            InputHashesMap::merge($parts, ReadsMap::decode($result[$field]));
        }
        $result[$field] = $parts;

        return $result;
    }

    /**
     * Validate a reply into a contribution, rejecting anything malformed.
     *
     * A malformed node, edge or diagnostic costs its own file, which arrives
     * with no facts and an error diagnostic, rather than every file of the
     * language ({@see ContributionDecoder::decode()}). A malformed envelope
     * still rejects the reply.
     *
     * @param array<string, mixed> $message
     */
    private function decodeContribution(array $message, ReadTable $readTable): ?ScanContribution
    {
        if (($message['method'] ?? null) !== Protocol::NOTIFICATION_CONTRIBUTION) {
            return null;
        }
        $params = $message['params'] ?? null;
        if (!is_array($params) || array_is_list($params)) {
            throw new WorkerException(WorkerErrorCode::ContributionInvalid->value, ContributionParams::NOT_AN_OBJECT);
        }
        return ContributionDecoder::decode($readTable->expand($params), degradeMalformedFacts: true);
    }

    /**
     * Reject a reply whose id does not match the request, so a late answer is never mismatched.
     *
     * @param array<string, mixed> $message
     */
    private function assertResponseId(array $message, int $expected): void
    {
        if (($message['id'] ?? null) !== $expected) {
            throw new WorkerException(WorkerErrorCode::UnexpectedResponse->value, 'Worker response ID does not match the active request.');
        }
    }

    /**
     * Turn a protocol error reply into a WorkerException with a stable diagnostic code.
     *
     * @param array<string, mixed> $message
     */
    private function throwRpcError(array $message): void
    {
        if (!isset($message['error'])) {
            return;
        }
        $error = $message['error'];
        $detail = is_array($error) && is_string($error['message'] ?? null)
            ? $error['message']
            : 'Scanner worker returned an unspecified JSON-RPC error.';
        throw new WorkerException(WorkerErrorCode::RpcError->value, $detail);
    }
}
