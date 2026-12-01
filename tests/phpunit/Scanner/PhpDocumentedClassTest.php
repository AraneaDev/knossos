<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use KnossosPhpScanner\DocblockTypes;
use KnossosPhpScanner\DocumentedClass;
use KnossosPhpScanner\VariableTypeScope;
use PhpParser\Node\Expr;
use PHPUnit\Framework\Attributes\Group;

/**
 * The class a docblock names travels as a {@see DocumentedClass}: its name
 * and, apart from it, whether it is a `@template` parameter. Whatever reads
 * a list's element type, a shape's key or a closure's result reads a class
 * name as written, never one carrying a mark only a variable's binding
 * strips, and the template flag reaches the binding.
 */
#[Group('php-scanner')]
final class PhpDocumentedClassTest extends KnossosTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once self::repositoryRoot() . '/workers/php/vendor/autoload.php';
    }

    /** A template parameter is flagged and named in the namespace; any other class is read as the code reads it. */
    public function testADocumentedClassCarriesItsTemplateFlagBesideItsName(): void
    {
        $docblocks = new DocblockTypes();

        self::assertEquals(new DocumentedClass('App\T', true), $docblocks->documentedClass('T', 0, 'App', 'App\Box', ['T']));
        self::assertEquals(new DocumentedClass('App\Item'), $docblocks->documentedClass('Item', 0, 'App', 'App\Box', ['T']));
        self::assertEquals(new DocumentedClass('Vendor\Item'), $docblocks->documentedClass('\Vendor\Item', 0, 'App', 'App\Box', ['Item']));
        self::assertEquals(new DocumentedClass('App\Box'), $docblocks->documentedClass('static', 0, 'App', 'App\Box'));
        self::assertNull($docblocks->documentedClass('self', 0, 'App', null));
        self::assertNull($docblocks->documentedClass('int', 0, 'App', 'App\Box'));
        self::assertEquals(
            ['x' => new DocumentedClass('App\T', true), 'b' => new DocumentedClass('App\Item')],
            $docblocks->documentedShape(['x' => 'T', 'a' => 'string', 'b' => 'Item'], 0, 'App', 'App\Box', ['T']),
        );
    }

    /**
     * What a variable's list, shape or closure holds is the documented class
     * itself; binding it types the variable by the plain name and keeps the
     * flag apart.
     */
    public function testAVariableReadsTheDocumentedClassAndBindsItsPlainName(): void
    {
        $variables = new VariableTypeScope();
        $template = new DocumentedClass('App\T', true);
        $variables->setElement('items', $template);
        $variables->setShape('pair', ['first' => $template]);
        $variables->setInvokes('run', new DocumentedClass('App\Result'));

        self::assertSame($template, $variables->element('items'));
        self::assertSame($template, $variables->shapeKey('pair', 'first'));
        self::assertEquals(new DocumentedClass('App\Result'), $variables->invokes('run'));

        $variables->setDocumented('item', $template, 'probable');
        $variables->setDocumented('result', new DocumentedClass('App\Result'));
        self::assertSame('App\T', $variables->type('item'));
        self::assertTrue($variables->template('item'));
        self::assertSame('probable', $variables->confidence('item'));
        self::assertSame('App\Result', $variables->type('result'));
        self::assertFalse($variables->template('result'));
    }

    /**
     * A closure that takes a variable by reference and leaves its binding as
     * it was, or rebinds it to an equal one read anew from a docblock, does
     * not cost the code around it the type; a different one does.
     */
    public function testAByReferenceCaptureComparesDocumentedClassesByValue(): void
    {
        $variables = new VariableTypeScope();
        $variables->setElement('kept', new DocumentedClass('App\Item'));
        $variables->setElement('reread', new DocumentedClass('App\Item'));
        $variables->setElement('changed', new DocumentedClass('App\Item'));
        $variables->enter(new Expr\Closure(['uses' => [
            new Expr\ClosureUse(new Expr\Variable('kept'), true),
            new Expr\ClosureUse(new Expr\Variable('reread'), true),
            new Expr\ClosureUse(new Expr\Variable('changed'), true),
        ]]));
        $variables->clear('reread');
        $variables->setElement('reread', new DocumentedClass('App\Item'));
        $variables->clear('changed');
        $variables->setElement('changed', new DocumentedClass('App\Item', true));
        $variables->leave();

        self::assertEquals(new DocumentedClass('App\Item'), $variables->element('kept'));
        self::assertEquals(new DocumentedClass('App\Item'), $variables->element('reread'));
        self::assertNull($variables->element('changed'));
    }
}
