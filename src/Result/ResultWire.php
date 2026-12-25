<?php

declare(strict_types=1);

namespace Knossos\Result;

/** Canonical JSON encoding, byte accounting and bounded overflow response. */
final class ResultWire
{
    public const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    /** Replace a claim whose mandatory fields cannot fit with a bounded retry instruction. */
    public static function error(ResultEnvelope $result, int $bytes, string $profile): ResultEnvelope
    {
        $why = 'Retry with response_profile=full and max_bytes=100000, or narrow the request.';
        $identity = strlen(json_encode([$result->projectId, $result->snapshotId], self::FLAGS)) <= 1000;
        $error = ResultFactory::analysis(
            $identity ? $result->projectId : '',
            $identity ? $result->snapshotId : '',
            'Required fields exceed the response budget. ' . $why,
            [],
            truncated: true,
            staleness: ['state' => $result->staleness['state'] ?? 'not_applicable'],
            nextSteps: [['kind' => 'guidance', 'args' => [], 'why' => $why]],
            answer: Answer::inconclusive('response_budget'),
        );
        $meta = ['max_bytes' => $bytes, 'response_profile' => $profile];
        if (($result->meta['omitted_artifacts'] ?? null) === ['sarif']) {
            $meta['omitted_artifacts'] = ['sarif'];
            $export = self::measured($error->with(nextSteps: [...$result->nextSteps, ...$error->nextSteps], meta: $meta));
            if ($export->meta['result_bytes'] <= $bytes) {
                return $export;
            }
        }
        return self::measured($error->with(meta: $meta));
    }

    /** Measure once with a single digit, then account for the width of the count itself. */
    public static function measured(ResultEnvelope $result): ResultEnvelope
    {
        $meta = ['result_bytes' => 0] + ($result->meta ?? []);
        $wire = $result->with(meta: $meta)->jsonSerialize();
        $base = strlen(json_encode($wire, self::FLAGS)) - 1;
        $length = $base + strlen((string) $base);
        $meta['result_bytes'] = $base + strlen((string) $length);
        return $result->with(meta: $meta, presentation: $wire['presentation'] ?? null);
    }
}
