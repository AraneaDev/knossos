<?php

declare(strict_types=1);

namespace Knossos\Query;

use PDO;

/**
 * The methods code outside the graph calls, each with the stand-ins whose
 * reach reaches it: a Rust type's impl of a trait outside the project
 * ({@see ExternalTraitImpls}), an object literal handed out as a declared
 * type ({@see ObjectLiteralContracts}) and an anonymous PHP class's override
 * of a vendor supertype's member ({@see AnonymousVendorOverrides}). The
 * dispatch runs through a type the graph holds no member edge for, so the
 * method is reached as its stand-in is. {@see UntestedQueryService} reads it
 * forward from the tests, {@see TestReachSearch} backward from a change.
 * Read once per project for the life of an instance.
 */
final class UnseenDispatch
{
    /** @var array<string, array<string, list<string>>> project id => {@see self::of()} */
    private array $read = [];

    private readonly ExternalTraitImpls $traitImpls;

    public function __construct(private readonly PDO $pdo)
    {
        $this->traitImpls = new ExternalTraitImpls($pdo);
    }

    /**
     * Each such method of the project, with its stand-ins. Read on first ask
     * and kept for the instance.
     *
     * @return array<string, list<string>> method id => stand-in ids
     */
    public function of(string $projectId): array
    {
        return $this->read[$projectId] ??= $this->traitImpls->of($projectId)
            + ObjectLiteralContracts::of($this->pdo, $projectId)
            + AnonymousVendorOverrides::of($this->pdo, $projectId);
    }
}
