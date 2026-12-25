<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\QueryCommand;
use Knossos\Mcp\ResponseOptions;
use Knossos\Mcp\ToolCatalog;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('mcp')]
final class ResponseProfilesTest extends KnossosTestCase
{
    use ToolArgumentProbes;

    public function testProfilesAgreeAcrossClients(): void
    {
        $map = QueryCommand::optionArguments('explain-flow');
        self::assertSame('response_profile', $map['response-profile'] ?? null);
        self::assertSame('max_bytes', $map['max-bytes'] ?? null);
        self::assertSame('profile', $map['profile']);
        [$tools, $project] = $this->tools();
        $query = ['project_id' => $project, 'from' => 'App\\Checkout', 'to' => 'App\\InvoiceService', 'profile' => 'prod'];
        $keys = ToolCatalog::schemaFor('explain_flow')['properties'];
        foreach ([
            [[], 'standard', 6000],
            [['max_bytes' => 100000], 'standard', 6000],
            [['response_profile' => 'minimal'], 'minimal', 2000],
            [['response_profile' => 'standard', 'max_bytes' => 2000], 'standard', 2000],
            [['response_profile' => 'detailed'], 'detailed', 16000],
            [['response_profile' => 'full', 'max_bytes' => 100000], 'full', 100000],
            [['response_profile' => 'full'], 'full', 100000],
        ] as [$options, $profile, $bytes]) {
            [$parsed, $arguments] = ResponseOptions::take('explain_flow', $keys, $query + $options);
            self::assertSame($profile, $parsed->profile);
            self::assertSame($bytes, $parsed->maxBytes);
            self::assertSame($options, $parsed->explicit);
            self::assertSame($query, $arguments);
            $cli = [];
            foreach ($options as $key => $value) {
                $cli[str_replace('_', '-', $key)] = [(string) $value];
            }
            self::assertEquals($parsed, (new CliOptionParser())->response('explain-flow', $cli));
        }
        $result = $tools->call('explain_flow', $query + ['response_profile' => 'detailed']);
        self::assertSame('prod', $result->data['profile_filter']['requested']);
        self::assertSame('detailed', $result->meta['response_profile']);
        foreach (['max_bytes' => [1999, 100001, null, '6000'], 'response_profile' => ['compact', 'unknown', null]] as $option => $values) {
            foreach ($values as $invalid) {
                self::assertStringContainsString($option, (string) self::errorFrom($tools, 'explain_flow', $query + [$option => $invalid]));
            }
        }
        foreach ([['response-profile', 'compact'], ['max-bytes', '1999'], ['max-bytes', '100001'], ['max-bytes', '1.2']] as [$key, $invalid]) {
            assertThrows(static fn() => (new CliOptionParser())->response('explain-flow', [$key => [$invalid]]), \InvalidArgumentException::class);
        }
        self::assertStringContainsString('standard', (string) self::errorFrom($tools, 'explain_flow', $query + ['verbosity' => 'compact']));
        $legacy = captureThrows(static fn() => (new CliOptionParser())->validate(['verbosity' => ['compact']], array_keys($map)), \InvalidArgumentException::class);
        self::assertStringContainsString('standard', $legacy->getMessage());
        foreach (['verbosity' => 'response_profile', 'max_chars' => 'max_bytes'] as $old => $new) {
            self::assertNotContains($old, $keys);
            $error = captureThrows(static fn() => (new CliOptionParser())->validate([str_replace('_', '-', $old) => ['4000']], array_keys($map)), \InvalidArgumentException::class);
            self::assertStringContainsString(str_replace('_', '-', $new), $error->getMessage());
            self::assertStringContainsString($new, (string) self::errorFrom($tools, 'explain_flow', $query + [$old => 4000]));
        }
    }
}
