<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\ScanLimits;
use PHPUnit\Framework\Attributes\Group;

/**
 * `{ tick: board.tick }` hands an interface's method on as a value: the
 * wrapper's callers reach it through the field. The read named a method
 * signature, which counted as no declaration, so the member read as unused.
 */
#[Group('typescript-scanner')]
final class TypescriptMemberValueTest extends KnossosTestCase
{
    public function testAnInterfaceMethodReadAsAValueIsReferenced(): void
    {
        $client = $this->typescriptWorkerClient();
        try {
            $contributions = iterator_to_array($client->scan(['limits' => ScanLimits::DEFAULT,
                'root' => self::repositoryRoot() . '/tests/Fixtures/ts-member-values',
                'files' => ['src/board.ts', 'src/wrap.ts'],
                'config_files' => ['tsconfig.json'],
            ]), false);
        } finally {
            $client->shutdown();
        }
        $uses = [];
        foreach ($contributions as $contribution) {
            foreach ($contribution->edges as $edge) {
                if (in_array($edge->kind, ['references', 'calls'], true) && str_contains($edge->targetReference, '#PlayerBoard::')) {
                    $uses[] = $edge->kind . ' ' . $edge->targetReference;
                }
            }
        }
        sort($uses);

        // Read as a value, called, and neither: `idle` stays unreferenced.
        self::assertSame([
            'calls ts:method:src/board.ts#PlayerBoard::size',
            'references ts:method:src/board.ts#PlayerBoard::tick',
        ], $uses);
    }

    /** A cast changes what the checker sees of a function, and nothing of its being handed on. */
    public function testAFunctionHandedOnThroughACastIsReferenced(): void
    {
        $client = $this->typescriptWorkerClient();
        try {
            $contributions = iterator_to_array($client->scan(['limits' => ScanLimits::DEFAULT,
                'root' => self::repositoryRoot() . '/tests/Fixtures/ts-member-values',
                'files' => ['src/cast.ts'],
                'config_files' => ['tsconfig.json'],
            ]), false);
        } finally {
            $client->shutdown();
        }
        $uses = [];
        foreach ($contributions[0]->edges as $edge) {
            if ($edge->kind === 'references' && str_starts_with($edge->targetReference, 'ts:function:')) {
                $uses[] = substr($edge->targetReference, strlen('ts:function:src/cast.ts#'));
            }
        }
        sort($uses);

        // `measured` is named in a type alone, which runs nothing.
        self::assertSame(['checked', 'iterate', 'lookup', 'sure'], $uses);
    }
}
