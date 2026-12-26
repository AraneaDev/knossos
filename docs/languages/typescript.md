# TypeScript and JavaScript

Knossos scans `.ts`, `.tsx`, `.mts`, `.cts`, `.js`, `.jsx`, `.mjs` and `.cjs`
files, plus `.vue`, `.svelte` and `.astro` components, with the TypeScript
compiler's own symbol resolution. Imports, calls, types, inheritance and project
references come from the compiler and are the primary facts. On top of them the
worker layers a bounded set of application conventions. Their facts carry
`framework_convention` provenance. An edge is `certain` unless the worker had to
infer which declaration code reaches (see [Dispatch the checker cannot
resolve](#dispatch-the-checker-cannot-resolve)); the framework roles Knossos
derives from them are probable, and certain for NestJS.

No framework module is imported and no bundler or application is started.

## Framework and application conventions

- Next.js App Router `page` and `layout` exports, HTTP exports in `route` files,
  route-group path removal, and function-level `"use server"` actions.
- React function/class components in JSX files, `useX` hooks, and compiler-
  resolved `uses_hook` edges.
- Vue `defineComponent` variables and `useX` composables in Vue-oriented
  TypeScript modules.
- A `uses_hook` edge names its framework, `react` or `vue`, by what the file
  declaring the hook imports, or failing that what the calling file imports. A
  `useX()` call with neither in scope is an ordinary call.
- Pinia/Redux/Zustand-style `defineStore`, `createStore`, `configureStore`, and
  `create` factory declarations.
- `fetch` and `axios.get`, `post`, `put`, `patch`, `delete`, `head` and
  `request` calls with a literal URL or a template literal as `endpoint` nodes
  and `calls_endpoint` edges, including a static `method` option on `fetch`.
  Each substitution in a template literal becomes `{}`, and the core joins the
  endpoint to the route that serves it, as
  [from request to handler](../concepts/request-to-handler.md) describes.
- Requests through an axios instance. An instance is recognised only from
  `axios.create` on a binding imported from `"axios"`, in the same module or
  an imported one. A relative literal `baseURL` is joined to the request URL
  with exactly one slash, and an absolute request URL ignores it. A missing,
  absolute or computed `baseURL` gives an endpoint with an unknown prefix.
  `request({ url })` without a `method` is a `GET`, and a method that is not a
  literal gives an endpoint with method `ANY`, as it does on `fetch`. The
  direct `axios` import reads `get`, `post`, `put`, `patch`, `delete`, `head`
  and `request` the same way, and an instance exported as the default is
  recognised too.
- NestJS, described below.
- A leading shebang marks the module `executable`, which keeps a script a shell
  runs (and that nothing therefore imports) off the dead-code report.
- So does a main guard at file scope: `import.meta.main`, `require.main ===
module`, or `import.meta.url` compared with `process.argv[1]`. The guard may
  stand behind a conjunct (`process.argv[1] && ...`) or in a `const` the `if`
  names (`const isMain = ...; if (isMain)`). A `let`, a negated guard and an
  `||` do not count.
- A method or arrow property of an object literal handed to a typed parameter
  is marked `overrides` when that parameter's type declares a member of the
  same name, as a library's options type does (`express.static(root, {
setHeaders })`). The library calls it, so nothing in the project does. Each
  part of a union counts on its own, so an optional parameter (`Options |
undefined`) and a loader-or-options one (`defineAsyncComponent`) are read
  too.
- An object literal passed to a package that is not installed (`Node.create({
addCommands() {} })`, with `Node` from `@tiptap/core`) gives no type to read,
  but the import says where it goes. Its functions count as the package's to
  call, so they are no dead-code candidates. This includes nested literals and
  what such a function returns. The package has to be a dependency in a `package.json` at or above the
  file, or share its scope with one (`@tiptap/core` beside `@tiptap/react`). A
  package of the project's own workspaces does not count. Vue, Pinia and Vuex are left out, since the project's own
  templates and components call those functions. A literal held by a binding
  first is not covered.
- A function handed on through a cast (`handler as never`, `handler satisfies
Fn`, `handler!`) counts as used, as it does without one.
- An object literal returned from a function that declares its return type, or
  passed at a parameter that declares its type, is a value of that type. When
  the type is a project interface or type alias, or a type from outside the
  project such as lib's `ProxyHandler` or a host's options type, the literal's
  `implements` edge to it carries `declared_as` (`return` or `parameter`) and
  `members`, the names of the literal's methods the type declares or inherits
  through `extends`. When the type is an inline type literal
  (`(): { enter(): void }`), the literal's own node carries the two.
  `untested_code` and the test-impact tools read them (see
  [untested code](../guides/structure-analysis.md#untested-code)). An untyped
  function, `any`, a type parameter, an async function's promise, a binding's
  annotation and a literal nested in another leave them out.
- A `.js` or `.cjs` file with no import, export, `require` or `module.exports`
  is a classic script, loaded by a `<script>` tag or run by Node, and is
  `executable` too: nothing can import anything from it.
- A module that exports nothing and calls something at its top level
  (`seed();`, `main().catch(...)`, `await start()`) is run rather than
  imported, by `node scripts/seed.js` or as a bundler's entry, and is
  `executable` too. Any `export`, or `module.exports` or `exports` named
  anywhere in the file, rules it out.
- A `jsconfig.json` is read as a tsconfig is, with the defaults TypeScript
  gives a jsconfig (JavaScript allowed): its `baseUrl` and `paths` resolve a
  JavaScript project's bare imports, such as `checkout/components/Search` under
  `"baseUrl": "src"`, extensionless Vue components included. A
  `jsconfig.*.json` variant is read as a plain tsconfig. A jsconfig beside a
  `tsconfig.json` is left out, as TypeScript's own tools leave it out, and the
  JavaScript of dependencies is never read.
- A file no tsconfig includes is read under fallback options: the module
  resolution options of the config nearest to it, without its `strict`, `lib`
  or `types`. Which globals and type libraries the project loads is unknown
  there, so an error that a name or type library is missing (`Cannot find
name '__dirname'`, the hint to install `@types/node`, a `/// <reference
types>` that is not installed) is left out. A missing module, a type error
  and a grammar error are still reported. An option error that names no file is
  not reported for these files: the fallback options are partly made up by the
  scanner, so the error would not be about your config. The config's
  `ignoreDeprecations` comes along with its resolution options, so a deprecation
  you silenced stays silent here too. When the project has a tsconfig and
  none of them includes the file, the file is part of no TypeScript project:
  every diagnostic on it is reported as `info`, marked "not part of any
  TypeScript project", so it does not count toward the project's errors. A
  config mounted into a container is one such file: what it imports exists
  only where it is compiled. A file with errors also gets an `info`
  diagnostic, `TS_OUTSIDE_EVERY_PROGRAM`: the project's own typecheck (`tsc
-p`, `vue-tsc`) never sees those errors. An `include` of `**/*.mts` skips
  dot-directories such as `.vitepress/`, another usual cause. In a project
  with no tsconfig at all, errors stay errors.
- A config that sets no `typeRoots` loads its implicit type libraries from
  every `node_modules/@types` from the config's directory up to the scanned
  root, as `tsc` does. An `@types` directory above the root is not read.
- A module importing `k6` or `k6/*` is a k6 load-test script: it is
  `executable`, and its default export, `setup`, `teardown`, `handleSummary` and
  every function a scenario names as its `exec` are marked `runtime_invoked`,
  since k6 calls them and nothing imports them.

### NestJS

Imports from `@nestjs/*` switch the NestJS collector on for a file. Its roles
are certain. Decorators count whether they are imported by name, renamed, or
through a namespace import (`@nest.Get()` after `import * as nest`); one
re-exported from a module of the project does not.

- `@Controller`, `@Injectable` and `@Module` classes get the
  `nestjs.controller`, `nestjs.provider` and `nestjs.module` roles.
- `@Get`, `@Post`, `@Put`, `@Patch`, `@Delete`, `@Head`, `@Options` and `@All`
  methods on a controller become `route` nodes, with the controller's literal
  prefix joined to the method's path.
- `app.setGlobalPrefix("api", { exclude: [...] })` becomes a `setting` node
  with the prefix and the literal excluded paths. The core puts the prefix in
  front of every NestJS route whose path is not excluded. A prefix that is not
  a literal, or two applications in one project with different prefixes,
  leave the routes' prefix unknown.
- The `imports`, `controllers`, `providers` and `exports` arrays of `@Module`
  become `depends_on`, `contains` and `exports` edges to the classes they name.
- Methods that Nest calls itself get the `nestjs.framework_handler` role: the
  lifecycle hooks (`onModuleInit`, `onApplicationBootstrap` and the other
  three), `canActivate`, `intercept`, `transform`, `catch`, `use`, the gateway
  methods (`handleConnection`, `handleDisconnect`, `afterInit`), a Passport
  strategy's `validate`, and methods decorated with `@Cron`, `@Interval`,
  `@Timeout`, `@OnEvent`, `@EventPattern`, `@MessagePattern`, `@Process`, the
  queue event decorators, `@OnWorkerEvent` or `@SubscribeMessage`.

### Edges

The worker reports every site; the core collapses repeated edges (see
[Repeated edges](../reference/scanner-protocol-v1.md#repeated-edges)). Mixed
type/value imports or re-exports retain `type_only_variants` so the collapse does
not erase that distinction.

An import of something outside the project targets a `package` node named after
the package: `lodash` for `lodash/fp`, `@scope/pkg` for `@scope/pkg/sub`. A Node
built-in is one package with or without its `node:` prefix (`node:fs` and `fs`
are both `fs`, and `_http_agent` too, though npm would not publish that name);
one Node only offers under the prefix, such as `node:test`, keeps it. Which
names are built-ins is Node 24's list, whatever Node runs the scan. A specifier
that resolves to nothing gets no edge when a tsconfig `paths` key or a bundler
alias covers it (`@app/missing` under `@app/*`; a catch-all `"*"` key does not
count, since it covers every name; an alias that resolves into a dependency,
such as `vue` aliased to `vue/dist/vue.esm-bundler.js`, is still that package),
or when it could not be an npm package name, such as an alias your tsconfig does
not know (`@/components`, `~/stores`): it names your own code, not a dependency,
and in a file it type-checks the compiler reports it as a missing module.

### Dispatch the checker cannot resolve

Two call shapes reach project code that the compiler resolves to nothing.

- **Lookup tables.** `STEP_HANDLERS[step.do](step, ctx)` picks a function out of
  an object literal that a `const` binding holds, in the same module or
  imported. With a key only the run time knows, the lookup references every
  function or method the literal holds, as `possible`. A literal key,
  `STEP_HANDLERS['wait']`, references only the entry it names, as `certain`.
  The fan-out is not capped: a computed key into a table of any size
  references every entry, since dropping the edges would leave each entry
  looking unused.
- **Destructured parameters.** `async hold(step, { tape }) { await tape.hold() }`
  in plain JavaScript leaves `tape` untyped, so `tape.hold()` resolves to
  nothing. When a call hands that function an object literal, `{ tape }` or
  `{ tape: recorder() }`, the value's type stands in for the binding's: each
  method call on the binding the checker could not resolve becomes a
  `probable` `calls` edge (attribute `inferred_from: call_argument`) to that
  member, when the member is declared in your project. The call can be in the
  same file or in any other file of the same program, and reach the function
  directly, through a named or default export, through a re-export (an
  `index.js` that does `export { hold } from './steps.js'`), or through a
  lookup table, imported or not. A parameter with a declared type, a
  TypeScript annotation (`({ tape }: Context)`), a JSDoc `@param`, or an
  annotation on the binding the function is the value of
  (`const hold: Step = ({ tape }) => ...`), already types the binding: its
  calls stay `certain`, with no inferred edge beside them, and a call into it
  from another file is not followed at all. An argument that comes after a
  spread, `hold(...steps, { tape })`, is not read, since the spread decides
  which parameter it lands in.

    A factory that takes its functions this way,
    `createFind({ currentPane: () => id })` into
    `function createFind({ currentPane }) { ... currentPane() ... }`, calls the
    function the literal holds under that key: each call of the binding,
    `currentPane()`, is a `probable` `calls` edge to the literal's member, and
    each other read, a binding handed on (`on('click', close)`, `{ close }`), a
    `probable` `references` edge. A call or read inside a function nested in the
    factory is attributed to that function. Only a function the literal holds
    as its own, an arrow, a function expression or a method, is followed: a
    shorthand `{ close }` already references the function it names. The
    binding must have no declared type, as above. Without these edges, every
    member of such a literal read as an unused `uncontracted_literal` candidate.

    When several call sites hand the function different values, the method call
    reaches the member of each one, however many there are: the count is bounded
    by the call sites in your source.

    A call in another file is followed when its callee's name can reach such a
    function: a name it is declared under, or one an import, export or
    `require` renames it to (`import { hold as h }`, a default import,
    `export { hold as keep } from`, `module.exports = hold` or
    `exports.hold = hold` bound by `const h = require('./steps')` or
    `const { hold } = require('./steps')`). Only files the same program
    describes take part: a file another `tsconfig.json` lists is described by
    that config's program, so its calls give a function of this program
    nothing. A CommonJS function expression, `module.exports = function ({ tape }) {}`
    or `exports.hold = function ({ tape }) {}`, has no node of its own, so its
    inferred calls come from the node its body's other calls come from: its
    module, or the declaration it sits in.

    The edges belong to the function's own file, so that file's facts follow the
    files whose calls typed the binding: its contribution lists each of them
    among its reads. Editing such a caller rescans the function's file, and
    deleting it rescans every TypeScript file, so the edge follows the new
    argument or disappears. A file that starts handing a function of another
    file a literal is named by none of those reads yet, so which file hands
    which a literal is part of the program's environment: when that set changes,
    every file of the program is rescanned, as when a global script changes. A
    call into a typed function is no such pair and rescans nothing beyond its
    own file.

When the same edge is found more than once, the surer confidence wins:
`handlers[key]` and `handlers['ping']` in one function make the reference to
`ping` certain.

## Declarations

Besides classes, interfaces, enums, type aliases, namespaces, functions and
methods, a module-level binding whose value is an arrow or function expression
is a `function` node: `const f = () => {}`, `let f = function () {}`, through
parentheses, `as` and `satisfies`. It carries `binding` (`const`, `let`, `var`,
`using` or `await using`), is the source of the calls in its body, and is the
target of calls and references to it. A binding inside a function or block, or
one whose initializer wraps the function in a call (`memo(() => ...)`), is not a
node.

`exported` and `default` on any variable binding are read from its statement, so
`export const api = { ... }` is exported.

## Components

`.vue`, `.svelte` and `.astro` files are scanned as TypeScript. The worker reads
each one into position-preserving virtual source: script blocks (and Astro's
frontmatter and bundled `<script>` elements) keep their bytes, template
expressions and component tags are written back where they stand, and everything
else is blank. Line and column numbers are therefore the component's own, and an
import of `./Card.vue` resolves through relative paths, `paths` and `baseUrl`
like any other module.

- A helper, store or child component used only from a template has its edge.
- In an `.astro` file, `Astro.props` has the component's `Props` type, as
  Astro's own tooling gives it, so fields read from it are not typed from their
  destructuring defaults.
- In a `.svelte` file, the runes (`$state`, `$derived`, `$props`) are typed by
  the installed `svelte` package, as svelte-check types them, and in a SvelteKit
  `+page.svelte` or `+layout.svelte`, `$props()` gives `data` the type the
  route's generated `./$types` declares.
- A generic component's type parameters
  (`<script lang="ts" generics="T extends …">` in Svelte, `generic="T"` in Vue)
  are declared, each standing for its constraint.
- These declarations (the route's `$props`, the type parameters, Astro's
  `Astro`) are written nowhere in your file, so they are no nodes and nothing
  refers to them, and no fact of a component stands past its last line. What
  they imply stays: Astro reads `Props` by name, so the component still
  references it.
- A component's default export is the component its bundler compiles, which its
  source never writes (`<script setup>`, Svelte, Astro): importing it,
  re-exporting it or destructuring `default` from `await import('./X.vue')` is
  not reported as an error.
- A file no tsconfig `include` covers (a package's tests, a nested tools
  package) is read with its package's paths, aliases and project references,
  under the TypeScript and installed types of the package it sits in, and with a
  bundler's resolution as its test runner uses. Every such file of the package
  is in that program, whichever of them a scan or a batch happens to read, so
  an ambient `declare module 'x'` in the package's declaration files satisfies
  the import, a test sees the globals its setup file declares, and an
  incremental scan of one such file reads it as a full scan did.
- A template name that resolves to nothing (an Options API method reached
  through the component instance) is listed in the module's
  `unresolved_member_calls`, so a method by that name is only possibly dead.
- A Vue Options API component (`export default { … }`,
  `defineComponent({ … })`): the hooks Vue, vue-router, vue-meta and Nuxt call
  (`mounted`, `data`, `beforeRouteEnter`, `metaInfo`...), watchers and prop
  `default`/`validator` factories are marked as called by the runtime, and a
  method or computed property the component names through `this.x`, its template
  or a watcher string gets a reference.
- Under a `package.json` that depends on `vue`, an extensionless import
  (`./components/Card`) that resolves to nothing else resolves to `Card.vue`, as
  webpack and Vue CLI do.
- `require('./x')` in a component script without `lang="ts"` imports what it
  names, as it does in a `.js` file.
- Module aliases a bundler declares in `vite.config.*`, `webpack.config.*`,
  `webpack.mix.js`, `vue.config.js` or `svelte.config.*` (including SvelteKit's
  `$lib`) apply when no tsconfig `paths` maps the same name. Only targets that
  can be read without running the config count: a string,
  `path.join|resolve(__dirname, …)`, or
  `fileURLToPath(new URL('./x', import.meta.url))`.
- The module roots a webpack config lists in `resolve.modules`, or Vue CLI's
  `chainWebpack` adds with `config.resolve.modules.add(…)`, resolve bare
  imports such as `checkout/components/Search` under `src`. As webpack does, a
  root listed before `node_modules` (or added with `.prepend`) is tried before
  packages, unless a tsconfig maps `*` itself, and a root after it (or added
  with `.add`, after Vue CLI's defaults) only once no package answers. A root is
  a directory name or `path.join|resolve(…)`, read against the config's
  directory; webpack looks a directory name up in every parent directory, as it
  does `node_modules`, so a nested `src` elsewhere is not a root here. Any other
  value is not run, and a `BUNDLER_CONFIG_UNREAD` warning names the config and
  the key. A component extension in `resolve.extensions` (`.vue`, `.svelte`)
  resolves extensionless imports of that kind; an extension that cannot be
  read is skipped.
- A webpack config under another name is read when the project says where it
  is: the file a `package.json` script passes webpack with `--config` or `-c`
  (`webpack-dev-server --config build/webpack.dev.conf.js`), and every config
  one of those requires or imports by a relative path whose file name contains
  `webpack` (a base config it merges, `require('./webpack.base.conf')`). Such a
  config is read even under a directory discovery leaves out, such as `build/`,
  and an edit to it marks the graph stale. In a config outside the program's
  directory, `__dirname` names that config's own directory, and a path without
  it is read against the directory the script runs from. A helper module a
  config requires (`require('./utils')`) is not read as a config.
- webpack's `require.context('./dir', recursive, /pattern/)` imports every
  module in the graph it matches. The match happens when the graph is assembled,
  so an incremental scan that re-reads only the loading file keeps every edge.
- Vite's `import.meta.glob('./Pages/**/*.vue')`, a single pattern or an array,
  imports every module its patterns match, the same way, reading a relative
  pattern from a literal `base` option and matching `*`, `**`, `?`, `{a,b}` and
  `[ab]`. A negated pattern (`'!./x.vue'`) is ignored, so it can keep a module
  it excludes live but never drops one.
- SvelteKit route components (`+page.svelte`, `+layout.svelte`, `+error.svelte`)
  and Astro pages (`src/pages/**/*.astro`) are entry points.
- A component that cannot be delimited, or whose script is `lang="tsx"` or
  `lang="jsx"`, keeps its module node and reports `COMPONENT_UNPARSED`.
- Every component is a module, with its compiled component as the default
  export, whatever its script declares.

Not handled: Nuxt auto-imported components and file-based routing, globally
registered components, Vue template type semantics (slot props, `$emit` names,
`v-model` modifiers), `.mdx` and Markdown pages.

## Field facts

A class, interface or object-literal type alias sends the fields its type
checker reads, inherited ones and those of a resolved intersection included,
and an enum sends its cases. `check_fixtures` holds a JSON or YAML fixture
against them, and `synthesize_mock` builds an example value from them. A field
is optional when it is written `?`, its type admits `undefined`, or it has an
initializer. Enum values are sent for every member or for none.

The test-fidelity `ARITY_MISMATCH/enum_case` check, which holds a matcher's
literal against an enum parameter's cases (G3-19), judges PHP only.
`toHaveBeenCalledWith('rail')` for a parameter typed by an enum with no such
member reports nothing in TypeScript, so silence is not a pass.

A call matcher (`toHaveBeenCalledWith`, `toHaveBeenNthCalledWith`,
`toHaveBeenLastCalledWith` and their aliases) that lists a literal the
member's declared parameter type refuses is `ARITY_MISMATCH/argument_type`,
definite: `toHaveBeenCalledWith('eur', 10)` for `post(amount: number,
currency: string)`. Only a plain literal is judged (a string, number, boolean
or bigint, a template literal with no substitution), against a written
parameter type whose every part is a primitive and none of the literal's own
kind, of a member the project declares with one signature and no type
parameter. `null` and `undefined` are never judged, since production may hand
on one typed `any`, and neither is a parameter whose type names an alias a
dependency or the standard library declares (`Locale` from a package,
`Capitalize<string>`); a keyword type such as `number` is the project's own.
An asymmetric matcher (`expect.any(Number)`, `expect.objectContaining({})`),
a cast, a spread, a negated matcher, an argument past a rest parameter, an
enum, branded or literal-union parameter, `any`, `unknown`, a type parameter
and an overloaded member are never judged either.

A string, number or boolean literal cast away (`'A-1' as any`, `'A-1' as
unknown as Item`) and pinned with `mockReturnValue` or `mockResolvedValue`
for a member whose declared return is one class or interface of the project
is `RETURN_DRIFT`, definite: the cast hides the scalar from the checker, not
from the member's callers. `null` and `undefined` cast away, an object or array
cast away (held to the type as written, as before), and a return that is a
union, a primitive, generic, a weak type (every property optional), `any`,
`unknown` or a type from a dependency are not judged by this check.

A value pinned for a return type that still holds a type parameter of the
member (`query<T>(): Promise<T>`, constrained or not) is held to no type, since
the caller picks `T`, so `RETURN_DRIFT` is silent there. A resolved or rejected
pin is `TAUTOLOGY/mock_echo` only when the assertion reads what the promise
settles to: `expect(await svc.load())` or `.resolves` for a resolved value,
`.rejects` for a rejected one. `expect(svc.load()).toBe('x')` without either
compares the promise itself and fails every run, so it is no echo.

A pin can also hand back the wrong shape, whatever it settles to, and that is
`RETURN_DRIFT` too: `mockResolvedValue` or `mockRejectedValue` on a member whose
declared return holds no promise (`latest(): string`), and `mockReturnThis()` on
one that does not return the object it is called on (`next(): string`). Only a
return type that surely refuses the shape is judged. A promise, a union with
one, any type with a `then` (a custom thenable among them), `object`, `{}`, a
weak type, `any`, `unknown` and a type parameter are never held to it, and
neither is a fluent method typed `this` or its own class. On a `void` member
either pin breaks nothing at run time, so it is a warning, as PHP's
`willReturnSelf()` on `void` is.

A manual mock, a file directly under `__mocks__/`, is a double of the project
module of the same name beside that directory (`src/__mocks__/registry.ts` for
`src/registry.ts`), each value it exports a member. An export the module lacks
is `GHOST_MEMBER/missing_export`. A `__`-prefixed export (a test-only helper such
as Jest's `__setMockFiles`), a type, and a name the mock hands on from another
module (`export { d as leaf } from '../leaf'`, `export * as tree from
'../leaf'`, or an imported name exported again) are never judged. A manual mock
is no test file, so `OVER_MOCKING` never reads it. A mock stands for
nothing when there is no such module beside it (a package's mock, a helper), it
is nested deeper under `__mocks__/`, it is CommonJS or uses `export =`, or the
module re-exports (`export *`), directly or through another project module, a
module outside the project or one nothing resolves. A JavaScript module that
writes CommonJS exports (`module.exports`, `exports.x`) lists its names as open,
so no double of it is judged against them.

A test that only checks a double exists and runs no production code is
`TAUTOLOGY/mock_only`, a warning, as PHP's `assertNotNull($double)` is:
`expect(x).toBeDefined()`, `.toBeTruthy()`, `.not.toBeNull()`,
`.not.toBeUndefined()` or `.not.toBeFalsy()` on a double, on an import a
hoisted `vi.mock`/`jest.mock` factory makes a `vi.fn()`, or on an object literal
of `vi.fn()`s, when every assertion of the test targets a double. A test that
also runs production code, a real object checked for existence, and a call
record such as `expect(sendSms).not.toHaveBeenCalled()` on a module mock are
silent.

The list is open, so neither tool judges it, when a wire name may differ or a
field may come from elsewhere: a base, heritage clause or intersection part the
checker cannot read or that is a type parameter, an index signature, or a
decorator on the class, on any member or on a class it extends (judged property
by property, and on a mapped type's source class). A type that resolves to a
union sends no list. The full rules are in the [scanner protocol](../reference/scanner-protocol-v1.md#field-lists).

## Limits

Dynamic route segments stay in their source spelling, a request URL that is
only substitutions is omitted, a URL starting with a substitution keeps an
unknown prefix, and framework roles never override a language symbol kind. A NestJS
route whose decorator argument is not a literal gets an empty segment rather
than a guessed one.

## Compiler diagnostics

Compiler errors that name a file are attached to that file. A scan builds only
the programs whose files it reads, and type-checks each of them whole, in
program order, before reading any facts, so for the same bytes a file's facts
and diagnostics are the same whether a scan reads it alone or with the rest of
its program. An
option error that names no file, such as a deprecated
`moduleResolution` value, or a global type your `lib` lacks, appears once per
program, on the program's first file in path order, and its message says it
applies to the whole program. That file is the same however your files are
batched, so an incremental scan that does not touch it neither repeats nor
drops the diagnostic. An option error says which config sets the option
(`(set in tsconfig.json)`), and a program whose config only inherits it
through `extends` from another config this scan builds leaves it to that
config's program, so it is reported once. Knossos checks with the TypeScript it
bundles, which may be newer than your project's: a deprecation is reported as a
warning, and says which version deprecated it, since your own compiler may
not. If a deprecation is not worth acting on yet, you can silence it with
`"ignoreDeprecations"` in your `tsconfig.json`. A global type the compiler only
looks for while checking one file's code (`IterableIterator` for a generator
under an ES5 `lib`) is not reported: an edit to that file would not rebuild
the file the diagnostic sits on. A compiler budget running out (TS2589,
TS2590, TS2321, TS7056) is reported where the whole program's check runs out.

One limit follows from the compiler's instantiation cache, which the whole
program shares: an edit to one file can change whether a budget runs out in a
file that does not import it. Removing an instantiation from `a.ts` that warmed
the cache can make `b.ts` report TS2589 and resolve a type differently (a
`references` edge to `Array`, say). An incremental scan rescans `a.ts` but not
`b.ts`, so `b.ts` keeps its earlier facts and diagnostics until a full scan
(`--mode=full`) settles them. Rescanning every file on every edit would be a
full rebuild.

Each program is type-checked once per scan. A large project reaches the
worker in several batches, and every batch builds the programs its files
belong to; the first batch's check also collects the facts of the files a
later batch names, and a later batch whose program is unchanged answers from
those instead of checking the program again. A file that changed between
batches makes its program's next batch check it again. A program the compiler
cannot build or check at all reports `TS_PROGRAM_FAILED` for its files and costs
no other program's facts. A test file whose test doubles or test cases cannot be
read reports the warning `TS_TEST_FACTS_FAILED` and keeps every other fact.

## Processes it starts

`spawn`, `spawnSync`, `execFile` and `execFileSync` with an interpreter
(`"node"`, `"python3"`, `process.execPath`) and an argument array, `fork(path)`,
and an array that reads as an argv link the code to the file the process runs,
with a probable `launches` edge to that file's module. A path is a string
literal or the literal it is joined from (a template literal, `+`,
`path.join`/`path.resolve`, `new URL("./a.js", import.meta.url)`); a name with no
directory counts only with a script's extension. A starter held in a
module-scope `const run = promisify(execFile)` starts a process as `execFile`
does, and a module-scope `const` stands for its value as a starter's program
or argv element, or inside an array passed to a starter, so a program or path
held in one is read. At the head of any other array a const does not resolve,
though later elements (`["node", SCRIPT]`) still do. A leading `env`, `nice`,
`timeout`, `exec` or `nohup` runs the command after it. A program in first place that is a path joined to a root
(`path.join(root, "target/release/tool")`) is launched as well. A path joined
to something unknown (`path.join(root, "x.php")`) is known only by its tail.
The core resolves the path to the module of the project file at that path. A
tail with a `/` binds first to the file at exactly that path; failing that, a
tail binds to the one project file whose path ends with it, and when none or
two files do, there is no edge.
