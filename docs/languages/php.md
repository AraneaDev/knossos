# PHP

Knossos scans PHP with the bundled PHP worker, which parses each `.php` file
with `nikic/php-parser` and never runs your code. It reads one file at a time:
anything that depends on another file, such as which class a call reaches, is
settled when the facts of every file are put together. The
[Laravel](php-laravel.md) (with [Livewire](php-laravel.md#livewire)) and
[Symfony](php-symfony.md) pages describe what each framework adds on top.

## Variables and closures

A call is attributed to a class when the receiver's type is known in the scope
the call is written in:

- a typed parameter or property, `$this`, or `(new Foo())`, which are certain
- the variable of `catch (Foo $error)`, which is certain; a catch of several
  classes (`catch (Foo | Bar $error)`) leaves it untyped
- a local `$x = new Foo()` or the declared return type of a call, which are
  probable
- `$x ??= new Foo()` when `$x` held no other type, which is probable
- the value of `foreach ($items as $item)` when `$items` is a parameter whose
  docblock names its element type (`@param list<Foo> $items`, `array<K, Foo>`,
  `iterable<Foo>` or `Foo[]`), which is probable
- the value of `foreach ($this->rules as $rule)` when the property's docblock
  names its element type (`@var list<Foo>`), or when the property is a promoted
  constructor parameter whose `@param list<Foo> $rules` does, which is probable
- a call made directly on a call whose declared return type is `?Foo`, as in
  `Readers::json($kind)?->read()`, which is probable; a return type of `Foo`
  keeps the call certain
- a ternary with `null` as one branch, as in
  `($kind === null ? null : Readers::json($kind))?->read()`, which types its
  receiver from the other branch
- `$x = $y` when `$y`'s type is known, which is probable
- `$x = $this->reader ?? new Reader()` when both operands have the same class,
  which is probable
- variables destructured from a call whose docblock names an array shape:
  `[$a, $b] = $this->pair()` under `@return array{Graph, Record}`, or
  `['graph' => $g] = self::named()` under `@return array{graph: Graph}`, take
  the class the shape names at that position or key, which is probable. The
  method is one of the same file, as for other docblock returns. A shape that
  mixes positions and keys is read by its keys only. A variable the shape does
  not name, and every variable a destructuring of an undocumented value binds,
  loses whatever type it held before
- `foreach ($pairs as [$k, $v])` and the keyed `['a' => $x]` form, when the
  iterated list is documented with an element shape: `@param
list<array{Graph, Record}> $pairs`, a same-file method's `@return
list<array{…}>`, or a statement-level `@var list<array{…}> $pairs` (or
  `@phpstan-var` / `@psalm-var`, which win over `@var`) naming the variable on
  the loop or on its assignment. The loop's variables take the classes the
  shape names, which is probable. A loop's key and value variables forget
  whatever type they held before, and are bound after the iterated value is
  read, so `foreach ($x->all() as $x)` calls on the earlier `$x`
- `($a ?? $b)->run()` when both operands have the same class, which is
  probable; when they differ, or one is unknown, the receiver stays untyped
- `$result = $run()` when `$run` holds a closure that declares its return type,
  or one returned by a method of the same file documented as
  `@return \Closure(): Foo`, which is probable
- `$x = $typed->property`, including a property declared in another file, so
  that `$x->run()` and `$x->other?->run()` follow the declared property types,
  which is probable

A docblock element type that names a `@template` parameter of the class or
method around it, as `T` in `@param list<T> $items`, names no class. A call on
such a value is at most speculative: it is kept only when the graph confirms
the member. Any other name in a docblock is read as the code would read it,
through the imports or in the namespace.

A closure and an arrow function have their own variables. A typed parameter of
`fn (Foo $x) => $x->run()` types its calls even when the method around it has a
`$x` of another type, and an assignment inside a closure does not change the
type of the variable outside. An arrow function sees every variable around it,
and a closure sees its `use` list. After a closure takes a variable by reference
and assigns it, the code around it no longer knows that variable's type.

## Names and case

PHP reads the names of namespaces, classes, interfaces, traits, enums, functions
and methods without regard to case, so `new foo()` builds the `Foo` that another
file declares. Knossos matches these names the same way, including a class name built
at runtime from a namespace literal and a method called on a receiver no scan
could type. Property names stay case-sensitive, as PHP keeps them.

A declared symbol keeps the name its declaration spells, and its ID with it:
the graph does not lower-case names. A name written in another case is matched
only when no exact spelling matches, so code that spells its names as declared
is unaffected. A symbol that nothing in the scan declares, such as `\DateTime`
written in two ways, is one external node, named by the spelling the
declaration of its type uses or else by the first of the spellings in use, in
byte order.

## Processes it starts

An array that reads as the argv of a process links the code that builds it to
the file the process runs, with a probable `launches` edge to that file's
module. The array starts with an interpreter (`PHP_BINARY`, or a literal such
as `'node'`, `'python3'` or `'/usr/bin/php'`) followed by the script's path, or
starts with a path joined to a root (`$root . '/target/release/tool'`). A path
is a string literal, or the literal a concatenation ends with, so
`$root . '/workers/run.js'` names `workers/run.js`; a name with no directory
counts only with a script's extension. A path a call builds, such as
`self::helper('x.php')`, is known only by its tail, the literal the call is
given last, and a method of the class that only returns such a call
(`$this->tool()`) is read through it. When the helper is a method given just
that literal, and it (or the method it inherits, from any file) joins its one
parameter below a literal directory, as
`(getenv('TOOLS') ?: $root . '/tools') . '/' . $name` does, the core puts that
directory before the tail: `self::guardTool('x.php')` names `tools/x.php` and no
other `x.php`, and `self::guardTool('coverage')` names `tools/coverage` though
the bare name alone names nothing. A leading `env`, `nice`, `timeout`,
`exec` or `nohup` runs the command after it, `sh -c SCRIPT NAME ARGS` runs the
files its ARGS name, and `-d auto_prepend_file=` names a file PHP loads before
the script. The core resolves a path to the module of the project file at that
path. A tail with a `/` binds first to the file at exactly that path; failing
that, a tail binds to the one project file whose path ends with it, and when
none or two files do, there is no edge. Where the process is started does not
matter: impact on a worker reaches the code that names it, in any language.

Items spread into the array (`...$args`) are skipped, so the rest of the array
is still read. A command name such as `'orders:poll'` is read only when it
directly follows the script, so `[PHP_BINARY, 'artisan', ...$args, 'orders:hidden']`
yields no command: anything after a spread may not be what it looks like.

## Properties

A read or a write of a property is a `references` edge to the property, so
`list_usages` on a property lists its readers and writers. The edge carries an
`access` attribute: `read`, `write` or `read_write` (`$this->count++`,
`$this->total += 1`). `unset($this->cache)` and `$this->items = []` are writes;
`$this->items[] = $x` and `$this->items['key'] = $x` change the array the
property already holds, so they are `read_write`. A read and a write on one line stay two sites, and each
reader or writer is listed once per access, not once per occurrence. Only a
receiver the scan can type gets the edge: `$this`, a typed variable or
parameter, or `self::`, `static::`, `parent::` or a named class (`Foo::$count`) for a
static property. A
chained access such as `$this->a->b` gets none.

## Visitors and traversers

The hooks of a class that extends `PhpParser\NodeVisitorAbstract` or implements
`PhpParser\NodeVisitor` (`beforeTraverse`, `enterNode`, `leaveNode` and
`afterTraverse`) are called by the traverser, so [dead-code
candidates](../guides/dead-code-candidates.md) never lists them, with or
without `#[\Override]`. A traverser that is handed a visitor
(`$traverser->addVisitor($visitor)` or `new NodeTraverser($visitor)`) gets a
probable `calls` edge to each of those hooks the visitor's class declares or
inherits, so the visitor's hooks have the code that wires them as a caller.
The visitor's class must be known: `new Visitor()`, a typed variable, a
property whose declared type is a class (`$traverser->addVisitor($this->collector)`),
or the class itself handing over `$this`.

## Test doubles

In a test file (one under `tests/`, or named like `FooTest.php`), the worker
reports each mock, stub and spy as a `test_double` fact, which the
test-fidelity rules hold against the class it stands in for. It reads
PHPUnit's `createMock()`, `createStub()`, `createConfiguredMock()`,
`createPartialMock()`, `getMockForAbstractClass()`, `getMockForTrait()` and
`getMockBuilder()`,
Mockery's `Mockery::mock()` and `Mockery::spy()` under any alias, Pest's
`mock()`, Laravel's `$this->mock()`, `$this->partialMock()` and
`$this->spy()`, and Prophecy's `$this->prophesize()`. A Laravel facade's
`Cache::shouldReceive()` is one Mockery double per facade, with no class to
hold it against.

The class is the one a `Foo::class` constant names, through the file's
namespace and imports, or a string such as `'App\Foo'`. A class name held in a
variable or built at runtime names nothing. A Mockery double made to be
several types, `Mockery::mock(Foo::class, Bar::class)` or
`Mockery::mock('Foo, Bar')`, keeps every one, so a member of `Bar` is no
ghost; when a further argument may name a type the code does not show (a
variable), the double's members are not judged as ghosts at all. A double
assigned to a variable serves the rest of its method; assigned to a `$this`
property in `setUp()`, it serves every test of the class. Its members are the
names `method()`, `shouldReceive()` and Prophecy's calls configure, with the
values `willReturn()` and `andReturn()` pin them to and the argument counts
`with()` expects. Mockery's `anyArgs()`, `noArgs()`, `andAnyOtherArgs()` and
`andAnyOthers()`, and Prophecy's `Argument::cetera()`, leave the count open.
The names PHPUnit's `addMethods()` lists are the double's own and never a
ghost, and so are those of PHPUnit 9's `setMethods()`, which adds any the
class lacks; a name `onlyMethods()` lists must be the class's.
`willReturnSelf()` and `andReturnSelf()` pin an instance of the class the
double stands in for, and a function written in place for
`willReturnCallback()` or `andReturnUsing()` gives the member its
parameters. A spy assertion, `$spy->shouldHaveReceived('m')`, names the member
`m`, and the arguments it is given or `->with()` lists after it are counted the
same way. A member whose name is computed, such as `method($name)`, is left
out. A method whose own body calls `func_get_args()`, `func_num_args()` or
`func_get_arg()` takes any number of arguments, and its signature says
`"variadic": true`. A method production hands to a call as a
callable argument (`array_walk($xs, [$repo, 'save'], 7)`,
`[Repo::class, 'save']`, `$repo->save(...)`, or `'App\Repo::save'` given to
`Closure::fromCallable()` or to a PHP function known to take a callback) is
reached through a `calls` edge marked `callable`, since what it is handed to
may pass it more arguments than it takes. A value given to `new` (an
exception's message), returned, yielded or assigned hands nothing on, nor
does a test file's; a class a string names must be qualified, as a list of
two bare words is more often data. In a Pest file, a double that `beforeEach()` assigns
to a `$this` property serves every test of the file.

## Test cases

The same test files report each test as a `test_case` fact. A test is a public
method of a class whose name ends in `Test`, when it is named `test*`, marked
`#[Test]` or documented `@test`, or a closure handed to Pest's `it()` or
`test()`. Each one lists:

- its assertions: PHPUnit's `assertSame()`, `assertEquals()`,
  `assertNotSame()`, `assertNotEquals()`, `assertTrue()`, `assertFalse()`,
  `assertNull()`, `assertCount()` and `assertInstanceOf()`; Pest's
  `expect($x)->toBe(...)` and every other `to*` matcher, through `->not` and
  `->and()`; and Mockery's `shouldHaveReceived()` and `shouldNotHaveReceived()`.
- where each operand's value comes from: a stub's pinned value, a double,
  the code under test, a literal, a parameter of the test (a data provider's or
  dataset's row), or unknown.
- its production calls and the project files they land in.

A local variable is followed to its value only when it is assigned once and
nothing else changes it: no `++` or `.=`, no write to an element or property of
it (`$x[] = 1`, `unset($x['k'])`), no destructuring at any depth (`[[$x]] =`,
`foreach ($rows as [$x])`), no reference, and no call it is handed to, inside
a double's configuration too (`->with(Mockery::capture($x))`); the value a
link such as `willReturn($x)` pins is only read.
The rule is coarse on purpose. A function that may write its locals indirectly
(`global`, `extract()`, `get_defined_vars()`, a one-argument `parse_str()`, a
variable variable, an `include` or `require`, `eval()`) proves no local's value. A `$this` property, in a PHPUnit
class or a Pest file, and a static property are never a literal: code the file
does not show (a parent class, a trait's hook, `__set()`, a helper handed
Pest's `test()`) may write them at any time. A property holding a double is
that double, for its identity (`mock-call`), but a call on it never gives the
value pinned on it: a helper or hook may have swapped it for something else.
Only a double held in a local variable, or used inline, gives its pin
(`mock-config`). Any other property assigned code under test in the test or in `setUp()` / `beforeEach()` is
production; any other is unknown. A call on a stub gives its pinned value
only when exactly one way the member answers is set in the test or its setup,
and that is one value for any call: not a value for some arguments only
(`with()`), one of several in turn, or a callback's. A one-value assertion such
as `assertTrue()` has one operand; its failure message is never one. A call counts as production when it constructs a class, calls a
static method of one, or calls a method on a variable bound to `new X()`. It
also counts when it is a method the test case inherits, such as Laravel's
`$this->get('/')`, or a function that is not PHP's own. A class of PHP or of a
test framework, one the test file declares, and one in a test module run no
code under test. The file a counted class lives in comes from composer's PSR-4
maps, read from the nearest `composer.json`; no autoloader is run.

A test file whose doubles or tests cannot be read reports the warning
`PHP_TEST_FACTS_FAILED` and keeps every other fact.

## How the rules judge PHP tests

The test-fidelity rules read these facts as they read TypeScript's, with PHP's
own semantics:

- Names are matched without regard to case, as PHP calls methods. A class
  that declares `__call()` or `__callStatic()`, or forwards with `@mixin`, may
  answer any name, so no stubbed name on it is a ghost; nor is one on a class
  whose parent or trait does. A parent's, interface's or trait's `@method`
  names count as the class's own.
- Visibility holds at run time. Stubbing a `private` method is a definite
  breach. A `protected` one is definite only under `createMock()` or
  `createStub()` for a method that is not abstract, or under Mockery, Pest or
  Prophecy without `shouldAllowMockingProtectedMethods()`: PHPUnit's other
  doubles reach protected methods.
- A pinned value is held against the native return type only; a docblock's
  `@return` is not read. PHPUnit checks the value strictly, so `null` for a
  `void` method is drift. Mockery, Pest and Prophecy let PHP coerce one scalar
  into another, turn a `Stringable` object into a `string` and drop a `null`
  given to `void`, so those fits are unknown. The double itself pinned on a
  `void` method (`willReturnSelf()`) breaks nothing at run time, so it is a
  warning. `self` and `static` declared in a trait stand for the class using
  it.
- A class the scan does not hold, or a relation that could live in `vendor/` or
  PHP itself, makes drift a warning at most. A class built into PHP and pinned
  with `new` is what PHP's own Reflection, run in the worker, says it extends
  and implements, so `new \DateTimeImmutable()` fits `\DateTimeInterface`;
  a project class is never loaded to ask. A class, interface, trait or enum
  several files declare is read from the project's declaration rather than a
  `vendor/` copy; two project declarations that differ leave it unknown, so
  nothing is held against it. A facade double names no class,
  so nothing it stubs is held against one.
- A matcher's literal is held against an enum parameter's cases
  (`ARITY_MISMATCH/enum_case`). `with('rail')` for `reroute(Leg $to)`, when
  `Leg`'s cases are `air` and `sea`, is definite: the string is the enum's
  backing type and the list is closed, so the case is surely gone. A string
  naming no case of a pure enum is definite too. A literal of another type
  than the backing (an integer for a string-backed enum) is only a warning.
  Nothing is judged where the evidence runs out: an argument that is no
  string or integer literal (`Leg::Air`, `Leg::from('air')`, `$leg`), a
  parameter typed by anything but the enum alone (`?Leg`, `Leg|string`), a
  spread or negated matcher, or an enum whose case list is cut short or holds
  a computed case. A literal pinned on the return side stays `RETURN_DRIFT`,
  since no literal is an enum instance. A stubbed `willReturn(Order::Random)`
  that names no case of a project enum with a closed list is the same
  finding, definite; silent for a constant on a class that is no enum, an
  enum outside the scan, a constant the enum declares, an enum that inherits
  from an interface or trait, and an open case list.

## Field facts

A class, interface or trait sends the fields it declares, instance properties
and promoted constructor properties alike, and a backed enum sends its cases
with their values. Every enum also sends its `backing`: `string`, `int`, or
`none` for a pure enum. `type` holds the class name fully qualified, as the scanner
resolves it. A field with a default is optional, and so is an untyped one,
which defaults to null; a nullable type alone keeps the key required.
Inherited fields come from `extends` and `uses_trait`, so a list is whole only
when every such ancestor is in the scan with a whole list of its own.

The list is open when a Symfony Serializer, JMS Serializer or Spatie Data
attribute or docblock tag may rename a field. `check_fixtures` also leaves alone
the missing and unknown keys of a type whose constructor is not public, since a
factory may fill it from another shape, and reads `__get` and `__set` along the
lineage as answering any key. The full rules are in the [scanner protocol](../reference/scanner-protocol-v1.md#field-lists).
