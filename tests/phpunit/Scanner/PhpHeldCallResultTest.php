<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A variable that holds what a call returned stands for that call: a member
 * read or called through it is the one the same expression names inline.
 */
#[Group('php-scanner')]
final class PhpHeldCallResultTest extends KnossosTestCase
{
    public function testAVariableNamesTheCallsItsValueCameFrom(): void
    {
        self::assertSame([
            'php:method_of_property:App\Context::jobs()::purge()::render' => 'probable',
            'php:method_of_property:App\Services::wire()::$health::check' => 'probable',
            'php:method_of_return:App\Context::jobs::purge' => 'probable',
        ], $this->calls(<<<'PHP'
            $result = $context->jobs()->purge();
            $result->render();
            $services = Services::wire();
            $services->health->check();
            PHP));
    }

    public function testAReassignedVariableNamesTheCallOnItsFormerValue(): void
    {
        self::assertSame([
            'php:method:App\Context::narrowed' => 'certain',
            'php:method_of_property:App\Context::narrowed()::$options::flag' => 'probable',
        ], $this->calls(<<<'PHP'
            $context = $context->narrowed();
            $context->options->flag();
            PHP));
    }

    public function testANullsafeCallIsReadAsTheCallItMakes(): void
    {
        self::assertSame([
            'php:method:App\Context::early' => 'certain',
            'php:method_of_return:App\Context::early::stop' => 'probable',
        ], $this->calls(<<<'PHP'
            $early = $context?->early() ?? throw new \LogicException();
            $early->stop();
            PHP));
    }

    public function testAValueBuiltOnFirstUseNamesTheCallThatBuildsIt(): void
    {
        self::assertSame(['php:method_of_return:App\Paths::forProject::tracks' => 'probable'], $this->calls(<<<'PHP'
            $paths = null;
            $paths ??= Paths::forProject();
            $paths->tracks();
            PHP));
    }

    public function testAnElementOfADocumentedPropertyIsTyped(): void
    {
        self::assertSame([
            'php:method:App\Client::ping' => 'probable',
            'php:method:App\Client::stop' => 'probable',
        ], $this->calls(<<<'PHP'
            $client = $this->clients['php'] ?? null;
            $client?->stop();
            $other = $this->clients['js'];
            $other->ping();
            PHP));
    }

    /** @return array<string, string> the target and confidence of every method call that body makes */
    private function calls(string $body): array
    {
        require_once self::repositoryRoot() . '/workers/php/vendor/autoload.php';
        $root = self::scratchPath('knossos-stale-php-held-call-result');
        mkdir($root);
        file_put_contents(
            $root . '/Runner.php',
            "<?php\nnamespace App;\n\nfinal class Runner\n{\n    /** @var array<string, Client> */\n    private array \$clients = [];\n\n    public function run(Context \$context): void\n    {\n{$body}\n    }\n}\n",
        );
        try {
            $edges = (new \KnossosPhpScanner\PhpScanner())->scan($root, $root . '/Runner.php', 'Runner.php')['edges'];
        } finally {
            $this->removeTempTree($root);
        }
        $calls = [];
        foreach ($edges as $edge) {
            if ($edge['kind'] === 'calls' && !str_ends_with($edge['target'], '::wire') && !str_ends_with($edge['target'], '::jobs')
                && !str_ends_with($edge['target'], '::forProject')) {
                $calls[$edge['target']] = $edge['confidence'];
            }
        }
        ksort($calls);

        return $calls;
    }
}
