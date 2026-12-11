/**
 * Where an assertion's operands get their values, inside one test: from a
 * stub's configured value (`mock-config`), a double itself (`mock-call`),
 * the code under test (`production`), a literal, a row of a parameterised
 * test (`parameter`), or somewhere the source does not say (`unknown`).
 * Ported from Momus's provenance pass (`parser-typescript/src/dataflow.ts`).
 *
 * A test's scope is its body and the `beforeAll`/`beforeEach` setups that
 * run before it, in the order they run: the variables they bind and the
 * values they pin on doubles. Variables and doubles are told apart by the
 * checker's symbols, so a name reused across tests stays separate.
 */

import ts from "typescript";
import { reference } from "./typescript-fact-utils.js";
import {
    dottedName,
    factoryObject,
    isMockFactory,
    PIN_APIS,
    rootIdentifier,
    SPIES,
    staticName,
    stripCast,
} from "./test-double-syntax.js";

/** The module mocks a runner hoists above the file's imports, so the import binds the mock. */
const HOISTED_MOCKS = new Set(["vi.mock", "jest.mock"]);

const IMPLEMENTATION_APIS = new Set([
    "mockImplementation",
    "mockImplementationOnce",
]);

/**
 * One test's view of its file. `file` names the doubles bound to variables
 * (`double`, `doubleMadeBy`), the file's local helpers (`localFunction`) and
 * its production roots (`roots`).
 */
export class TestScope {
    /** @param {import('./test-cases.js').TestCaseFile} file */
    constructor(file, fn, scopeBodies) {
        this.file = file;
        this.checker = file.checker;
        this.sourceFile = file.sourceFile;
        this.roots = file.roots;
        this.fn = fn;
        this.bindings = new Map();
        this.configs = new Map();
        // Setups run before the test body: the body's own binding or pin wins.
        for (const body of scopeBodies) this.collectBindings(body);
        for (const body of scopeBodies) this.collectConfigs(body);
        this.helpersFollowed = new Set();
        // The variables whose bindings are being followed, against a cycle.
        this.followed = new Set();
    }

    double(identifier) {
        return this.file.double(identifier);
    }

    localFunction(identifier) {
        return this.file.localFunction(identifier);
    }

    /** Whether the file replaces a project module, by its relative path, wholesale with a hoisted `vi.mock` or `jest.mock`. */
    mocksModule(relative) {
        const id = reference("module", relative);
        return this.file.doubles.some(
            (double) => double.edge === id && isHoistedMock(double),
        );
    }

    /** What a variable of the test or its setup was last bound to: `{expression, mutable}`. */
    binding(identifier) {
        const symbol = this.checker.getSymbolAtLocation(identifier);
        return symbol === undefined ? undefined : this.bindings.get(symbol);
    }

    collectBindings(body) {
        const visit = (node) => {
            if (ts.isVariableStatement(node)) {
                const mutable =
                    (node.declarationList.flags & ts.NodeFlags.Const) === 0;
                for (const declaration of node.declarationList.declarations) {
                    if (
                        ts.isIdentifier(declaration.name) &&
                        declaration.initializer !== undefined
                    )
                        this.bind(declaration.name, {
                            expression: skipAwait(declaration.initializer),
                            awaited: ts.isAwaitExpression(
                                declaration.initializer,
                            ),
                            mutable,
                        });
                }
                return;
            }
            if (
                ts.isExpressionStatement(node) &&
                ts.isBinaryExpression(node.expression) &&
                node.expression.operatorToken.kind === ts.SyntaxKind.EqualsToken
            ) {
                const { left, right } = node.expression;
                if (ts.isIdentifier(left))
                    this.bind(left, { expression: right, mutable: true });
                return;
            }
            ts.forEachChild(node, visit);
        };
        visit(body);
    }

    bind(name, binding) {
        const symbol = this.checker.getSymbolAtLocation(name);
        if (symbol !== undefined) this.bindings.set(symbol, binding);
    }

    /**
     * The values pinned in scope, by the text of what they were pinned on:
     * `eachMock.getTotal` for `eachMock.getTotal.mockReturnValue(42)`, and
     * `svc.total` for a spy on `svc`'s `total`, as the test calls it.
     */
    collectConfigs(body) {
        const visit = (node) => {
            if (
                ts.isCallExpression(node) &&
                ts.isPropertyAccessExpression(node.expression) &&
                PIN_APIS.has(node.expression.name.text)
            )
                this.configure(node);
            ts.forEachChild(node, visit);
        };
        visit(body);
    }

    configure(call) {
        const base = call.expression.expression;
        const spyCall = chainStart(base);
        const owner = rootIdentifier(base);
        const double =
            (spyCall !== undefined
                ? this.file.doubleMadeBy(spyCall)
                : undefined) ??
            (owner === undefined ? undefined : this.double(owner));
        const argument = call.arguments[0];
        const api = call.expression.name.text;
        const config = {
            value:
                argument === undefined
                    ? undefined
                    : configuredValueText(argument, this.sourceFile, api),
            settles: settlesAs(api, argument),
            double,
        };
        if (spyCall === undefined) this.configs.set(this.text(base), config);
        // A spy answers for the member it replaces: `svc.total()` returns
        // what `vi.spyOn(svc, 'total').mockReturnValue(5)` pinned.
        const spied =
            spyCall ??
            (double !== undefined && SPIES.has(double.pattern)
                ? double.node
                : undefined);
        const [object, member] = spied?.arguments ?? [];
        if (
            object !== undefined &&
            member !== undefined &&
            ts.isStringLiteralLike(member)
        )
            this.configs.set(`${this.text(object)}.${member.text}`, config);
    }

    text(node) {
        return node.getText(this.sourceFile);
    }

    /** Whether a name is a parameter of the test's own function, or destructured from one. */
    isParameter(identifier) {
        let declaration =
            this.checker.getSymbolAtLocation(identifier)?.valueDeclaration;
        while (
            declaration !== undefined &&
            (ts.isBindingElement(declaration) ||
                ts.isObjectBindingPattern(declaration) ||
                ts.isArrayBindingPattern(declaration))
        )
            declaration = declaration.parent;
        return (
            declaration !== undefined &&
            ts.isParameter(declaration) &&
            declaration.parent === this.fn
        );
    }

    /**
     * GS-15 (3): whether an operand is a stand-in the test made that names no
     * double: an import a hoisted module mock's factory makes a `vi.fn()`, or
     * an object literal of `vi.fn()`s, written in place or bound to a `const`.
     */
    isFake(expression) {
        const value = unwrap(expression);
        if (ts.isObjectLiteralExpression(value)) return isFakeLiteral(value);
        if (!ts.isIdentifier(value)) return false;
        if (this.isMockedImport(value)) return true;
        const bound = this.binding(value);
        if (bound === undefined || bound.mutable) return false;
        const literal = unwrap(bound.expression);
        return ts.isObjectLiteralExpression(literal) && isFakeLiteral(literal);
    }

    /** Whether a name is a value import that a hoisted module mock of its specifier makes a `vi.fn()`. */
    isMockedImport(identifier) {
        const declaration =
            this.checker.getSymbolAtLocation(identifier)?.declarations?.[0];
        if (
            declaration === undefined ||
            !ts.isImportSpecifier(declaration) ||
            declaration.isTypeOnly
        )
            return false;
        const imported = declaration.parent.parent.parent;
        if (
            imported.importClause?.isTypeOnly ||
            !ts.isStringLiteralLike(imported.moduleSpecifier)
        )
            return false;
        const name = (declaration.propertyName ?? declaration.name).text;
        return this.file.doubles.some(
            (double) =>
                isHoistedMock(double) &&
                double.target.specifier === imported.moduleSpecifier.text &&
                factoryMakesMock(double.node.arguments[1], name),
        );
    }

    /**
     * An operand on the wire: `{source, text?, value?, double?, unconfigured_spy?, fake?}`.
     * `settles` is the `.resolves`/`.rejects` link the assertion reads the
     * operand through, if any.
     */
    operand(expression, settles) {
        const found = this.provenance(expression, { awaited: false, settles });
        const operand = { source: found.source };
        // An operand reads as written, unless evaluating it again could give
        // another value (a call, a `new`): then no text can show it equal to
        // itself. A stub's operand also carries the value it was pinned to.
        if (!reevaluates(expression)) operand.text = this.text(expression);
        if (found.source === "mock-config" && found.value !== undefined)
            operand.value = found.value;
        if (found.double !== undefined) {
            operand.double = found.double.canonical;
            if (unconfiguredSpy(found.double)) operand.unconfigured_spy = true;
        }
        if (found.source === "unknown" && this.isFake(expression))
            operand.fake = true;
        return operand;
    }

    /**
     * `read` says how the assertion reads the value: `awaited` when an
     * `await` on the way to it unwraps a promise, `settles` for the
     * `.resolves`/`.rejects` link it is read through.
     */
    provenance(expression, read = { awaited: false }) {
        const value = unwrap(expression);
        const through = awaits(expression) ? { ...read, awaited: true } : read;
        if (isLiteral(value)) return { source: "literal" };
        if (ts.isIdentifier(value)) return this.identifier(value, through);
        if (ts.isCallExpression(value)) return this.call(value, through);
        if (ts.isPropertyAccessExpression(value)) return this.member(value);
        if (ts.isNewExpression(value)) return { source: "production" };
        return { source: "unknown" };
    }

    identifier(identifier, read) {
        const double = this.double(identifier);
        if (double !== undefined) return { source: "mock-call", double };
        if (this.isParameter(identifier)) return { source: "parameter" };
        return this.throughBinding(identifier, read);
    }

    /**
     * Where a variable's value comes from, through what it was bound to.
     * A variable that can be reassigned holds no value we can prove, and one
     * bound, round a cycle, to itself holds none either.
     */
    throughBinding(identifier, read = { awaited: false }) {
        const symbol = this.checker.getSymbolAtLocation(identifier);
        const bound =
            symbol === undefined ? undefined : this.bindings.get(symbol);
        if (bound === undefined || bound.mutable || this.followed.has(symbol))
            return { source: "unknown" };
        this.followed.add(symbol);
        try {
            return this.provenance(
                bound.expression,
                bound.awaited ? { ...read, awaited: true } : read,
            );
        } finally {
            this.followed.delete(symbol);
        }
    }

    call(call, read) {
        const config = this.configs.get(this.text(call.expression));
        // A pinned value is what the assertion reads only when it unwraps
        // the call as the pin settles it: `await` or `.resolves` for a
        // resolved promise, `.rejects` for a rejected one, neither for a
        // plain value. Any other read compares a promise, or nothing, with
        // the value, and fails every run.
        if (config !== undefined)
            return {
                source: "mock-config",
                value: readsPinned(config.settles, read)
                    ? config.value
                    : undefined,
                double: config.double,
            };
        const root = rootIdentifier(call.expression);
        if (root === undefined) return { source: "unknown" };
        const double = this.double(root);
        if (double !== undefined) return { source: "mock-call", double };
        if (this.roots.isProductionRoot(root)) return { source: "production" };
        const bound = this.binding(root);
        if (
            bound !== undefined &&
            ts.isNewExpression(stripCast(bound.expression))
        )
            return { source: "production" };
        return this.throughHelper(root);
    }

    /**
     * A local helper wrapping the subject hands back what it calls. Only the
     * kind of source carries through: a literal one branch of a helper
     * returns says nothing of the value at the assertion.
     */
    throughHelper(root) {
        const body = this.localFunction(root);
        const returned = returnExpression(body);
        if (returned === undefined || this.helpersFollowed.has(body))
            return { source: "unknown" };
        this.helpersFollowed.add(body);
        try {
            const inner = this.provenance(returned);
            return inner.source === "literal" || inner.source === "unknown"
                ? { source: "unknown" }
                : { source: inner.source, double: inner.double };
        } finally {
            this.helpersFollowed.delete(body);
        }
    }

    member(access) {
        const root = rootIdentifier(access);
        const double = root === undefined ? undefined : this.double(root);
        if (double !== undefined) return { source: "mock-call", double };
        const base = unwrap(access.expression);
        if (!ts.isIdentifier(base)) return { source: "unknown" };
        if (this.isParameter(base)) return { source: "parameter" };
        // A stub's pinned value is the base's, not this member's.
        const { source, double: held } = this.throughBinding(base);
        return held === undefined ? { source } : { source, double: held };
    }
}

/** A `vi.mock`/`jest.mock` of a named module, written as a statement of the file itself, where the runner hoists it. */
function isHoistedMock(double) {
    const statement = double.node.parent;
    return (
        HOISTED_MOCKS.has(double.pattern) &&
        double.target.specifier !== undefined &&
        statement !== undefined &&
        ts.isExpressionStatement(statement) &&
        ts.isSourceFile(statement.parent)
    );
}

/** Whether a module mock's factory object, as its last word on the key, sets `name` to a `vi.fn()`. */
function factoryMakesMock(factory, name) {
    let made = false;
    for (const property of factoryObject(factory)?.properties ?? []) {
        if (ts.isSpreadAssignment(property)) made = false;
        else if (
            property.name !== undefined &&
            staticName(property.name) === name
        )
            made =
                ts.isPropertyAssignment(property) &&
                mockChain(property.initializer);
    }
    return made;
}

/** An object literal with at least one property, each a `vi.fn()` chain. */
function isFakeLiteral(literal) {
    return (
        literal.properties.length > 0 &&
        literal.properties.every(
            (property) =>
                ts.isPropertyAssignment(property) &&
                mockChain(property.initializer),
        )
    );
}

/**
 * Whether an expression is a mock: `vi.fn()`, or one with `mock*` calls
 * chained on it, each of which hands back the mock (`mockRestore` does not).
 */
function mockChain(expression) {
    let current = stripCast(expression);
    while (!isMockFactory(current)) {
        if (
            !ts.isCallExpression(current) ||
            !ts.isPropertyAccessExpression(current.expression)
        )
            return false;
        const link = current.expression.name.text;
        if (!link.startsWith("mock") || link === "mockRestore") return false;
        current = stripCast(current.expression.expression);
    }
    return true;
}

/** A spy that replaces a named member and that nothing pins. */
function unconfiguredSpy(double) {
    return (
        SPIES.has(double.pattern) &&
        double.members.length > 0 &&
        double.members.every((member) => member.pins.length === 0)
    );
}

/** The spy call a chain of pins starts from: `vi.spyOn(a, 'm')` in `vi.spyOn(a, 'm').mockReturnValueOnce(1)`. */
function chainStart(expression) {
    let current = stripCast(expression);
    for (;;) {
        if (
            ts.isCallExpression(current) &&
            SPIES.has(dottedName(current.expression))
        )
            return current;
        if (
            ts.isCallExpression(current) ||
            ts.isPropertyAccessExpression(current)
        )
            current = current.expression;
        else return undefined;
    }
}

/** An expression past `await`, parentheses, casts and `!`. */
function unwrap(expression) {
    let current = expression;
    while (
        ts.isAwaitExpression(current) ||
        ts.isParenthesizedExpression(current) ||
        ts.isAsExpression(current) ||
        ts.isSatisfiesExpression(current) ||
        ts.isNonNullExpression(current)
    )
        current = current.expression;
    return current;
}

/** Whether an `await` stands between an expression and its value, past parentheses, casts and `!`. */
function awaits(expression) {
    let current = expression;
    for (;;) {
        if (ts.isAwaitExpression(current)) return true;
        if (
            ts.isParenthesizedExpression(current) ||
            ts.isAsExpression(current) ||
            ts.isSatisfiesExpression(current) ||
            ts.isNonNullExpression(current)
        )
            current = current.expression;
        else return false;
    }
}

/**
 * How the member a pin stands in for hands back its value: `"resolves"` for a
 * resolved value or an `async` implementation, `"rejects"` for a rejected
 * one, undefined for a value returned as it is.
 */
function settlesAs(api, argument) {
    if (api.startsWith("mockResolvedValue")) return "resolves";
    if (api.startsWith("mockRejectedValue")) return "rejects";
    if (!IMPLEMENTATION_APIS.has(api) || argument === undefined)
        return undefined;
    const callback = unwrap(argument);
    return (ts.isArrowFunction(callback) ||
        ts.isFunctionExpression(callback)) &&
        (ts.getCombinedModifierFlags(callback) & ts.ModifierFlags.Async) !== 0
        ? "resolves"
        : undefined;
}

/** Whether a read of a pinned call sees the value pinned, as `settles` hands it back. */
function readsPinned(settles, read) {
    if (settles === "resolves")
        return read.settles === undefined
            ? read.awaited
            : read.settles === "resolves" && !read.awaited;
    if (settles === "rejects")
        return read.settles === "rejects" && !read.awaited;
    return read.settles === undefined;
}

function skipAwait(expression) {
    return ts.isAwaitExpression(expression)
        ? expression.expression
        : expression;
}

/**
 * Whether evaluating an expression again may give another value: any part of
 * it calls something, `make().id`, `` `${gen()}` ``, `arr[next()]`.
 */
function reevaluates(expression) {
    const calls = (node) =>
        ts.isCallExpression(node) ||
        ts.isNewExpression(node) ||
        ts.isTaggedTemplateExpression(node) ||
        ts.forEachChild(node, calls) === true;
    return calls(expression);
}

/** A literal whose value its text states: a string, number, boolean or null. */
function isLiteral(node) {
    if (
        ts.isPrefixUnaryExpression(node) &&
        (node.operator === ts.SyntaxKind.MinusToken ||
            node.operator === ts.SyntaxKind.PlusToken)
    )
        return (
            ts.isNumericLiteral(node.operand) ||
            ts.isBigIntLiteral(node.operand)
        );
    return (
        ts.isStringLiteral(node) ||
        ts.isNoSubstitutionTemplateLiteral(node) ||
        ts.isNumericLiteral(node) ||
        ts.isBigIntLiteral(node) ||
        node.kind === ts.SyntaxKind.TrueKeyword ||
        node.kind === ts.SyntaxKind.FalseKeyword ||
        node.kind === ts.SyntaxKind.NullKeyword
    );
}

/**
 * The text of the value a pin makes a stub return: the argument as written,
 * or for an implementation the expression it returns, when that is a single
 * expression body or the one literal every `return` of its own body hands
 * back. A `return` inside a nested function (`xs.map(() => { return 1; })`)
 * is that function's, and a body that returns two values, or anything but a
 * literal, pins no one value: then the implementation's own text stands,
 * which no literal equals.
 */
function configuredValueText(value, sourceFile, api) {
    if (!IMPLEMENTATION_APIS.has(api)) return value.getText(sourceFile);
    const callback = ts.isParenthesizedExpression(value)
        ? value.expression
        : value;
    if (ts.isArrowFunction(callback) && !ts.isBlock(callback.body))
        return callback.body.getText(sourceFile);
    if (ts.isFunctionExpression(callback) || ts.isArrowFunction(callback)) {
        const returned = new Set(
            ownReturns(callback.body).map((expression) =>
                expression !== undefined && isLiteral(expression)
                    ? expression.getText(sourceFile)
                    : null,
            ),
        );
        if (returned.size === 1 && !returned.has(null)) return [...returned][0];
    }
    return value.getText(sourceFile);
}

/** The value of every `return` a function body makes itself, nested functions aside; undefined for a bare `return`. */
function ownReturns(body) {
    const returns = [];
    const walk = (node) => {
        if (ts.isFunctionLike(node)) return;
        if (ts.isReturnStatement(node)) returns.push(node.expression);
        ts.forEachChild(node, walk);
    };
    ts.forEachChild(body, walk);
    return returns;
}

/**
 * The one expression a local helper hands back: an arrow's expression body,
 * or the value of the only `return` that carries one. A helper with several
 * has no single source.
 */
function returnExpression(body) {
    if (body === undefined) return undefined;
    if (!ts.isBlock(body)) return body;
    const returns = ownReturns(body).filter(
        (expression) => expression !== undefined,
    );
    return returns.length === 1 ? returns[0] : undefined;
}
