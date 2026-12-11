/**
 * The syntax test doubles are written in, read without the checker: the
 * dotted name a call is made through, the `vi.fn()` a chain starts from, and
 * the calls that pin a double's behaviour.
 */

import ts from "typescript";

/** The calls that make a bare mock function. */
export const MOCK_FACTORIES = new Set(["vi.fn", "jest.fn"]);

/** The calls that replace one member of an object with a spy. */
export const SPIES = new Set(["vi.spyOn", "jest.spyOn"]);

/** The calls that type a value as a mock of what it holds. */
export const MOCKED = new Set(["vi.mocked", "jest.mocked"]);

/** The calls that replace a whole module, with a factory or as an automock. */
export const MODULE_MOCKS = new Set(["vi.mock", "jest.mock", "jest.doMock"]);

/** The calls that hand back an automock of a module. */
export const MODULE_AUTOMOCKS = new Set([
    "vi.importMock",
    "jest.requireMock",
    "jest.createMockFromModule",
    "jest.genMockFromModule",
]);

/** The calls that pin what a double's member does, by the name they are called through. */
export const PIN_APIS = new Set([
    "mockReturnValue",
    "mockReturnValueOnce",
    "mockResolvedValue",
    "mockResolvedValueOnce",
    "mockRejectedValue",
    "mockRejectedValueOnce",
    "mockImplementation",
    "mockImplementationOnce",
]);

/**
 * The calls that pin what a double's member returns, `PIN_APIS` and
 * `mockReturnThis()`, which hands back the object the member is called on:
 * a value only a member's declared return can be held to, never one an
 * assertion reads back.
 */
export const RETURN_PIN_APIS = new Set([...PIN_APIS, "mockReturnThis"]);

/** `vi.spyOn` for `vi.spyOn(...)`; null when any link is not a plain name. */
export function dottedName(expression) {
    if (ts.isIdentifier(expression)) return expression.text;
    if (!ts.isPropertyAccessExpression(expression)) return null;
    const owner = dottedName(expression.expression);
    return owner === null ? null : `${owner}.${expression.name.text}`;
}

/** The identifier a member or call chain starts from: `svc` in `svc.a().b`. */
export function rootIdentifier(expression) {
    if (ts.isIdentifier(expression)) return expression;
    if (
        ts.isPropertyAccessExpression(expression) ||
        ts.isCallExpression(expression)
    )
        return rootIdentifier(expression.expression);
    return undefined;
}

/** An expression past the parentheses and `as` casts around it. */
export function stripCast(expression) {
    let current = expression;
    while (ts.isAsExpression(current) || ts.isParenthesizedExpression(current))
        current = current.expression;
    return current;
}

/**
 * What names an object: its variable's symbol, else its text. Two
 * expressions with the same key are the same object to a test.
 */
export function objectKey(checker, sourceFile, expression) {
    const value = stripCast(expression);
    return (
        (ts.isIdentifier(value) && checker.getSymbolAtLocation(value)) ||
        value.getText(sourceFile)
    );
}

/** Whether a call makes a bare mock function. */
export function isMockFactory(node) {
    return (
        ts.isCallExpression(node) &&
        MOCK_FACTORIES.has(dottedName(node.expression))
    );
}

/**
 * The `vi.fn()` call a chain starts from: the call itself, or the start of
 * `vi.fn().mockReturnValue(1)`.
 */
export function findMockFactory(expression) {
    let current = stripCast(expression);
    for (;;) {
        if (isMockFactory(current)) return current;
        if (
            ts.isCallExpression(current) ||
            ts.isPropertyAccessExpression(current)
        )
            current = current.expression;
        else return undefined;
    }
}

/**
 * The pinning calls chained on `node`: `.mockReturnValue(1)` in
 * `vi.spyOn(a, 'm').mockReturnValue(1)`, each as `{api, call}`.
 */
export function chainedPins(node) {
    const pins = [];
    let parent = node.parent;
    while (
        parent !== undefined &&
        ts.isPropertyAccessExpression(parent) &&
        ts.isCallExpression(parent.parent) &&
        parent.parent.expression === parent
    ) {
        if (RETURN_PIN_APIS.has(parent.name.text))
            pins.push({ api: parent.name.text, call: parent.parent });
        parent = parent.parent.parent;
    }
    return pins;
}

/** The function a chained `.mockImplementation(fn)` hands a spy, if any. */
export function chainedImplementation(node) {
    const pin = chainedPins(node).find(({ api }) =>
        api.startsWith("mockImplementation"),
    );
    return functionArgument(pin?.call.arguments[0]);
}

/**
 * Whether an implementation only throws: a tripwire proving the member it
 * replaces is never called, so it stubs nothing.
 */
export function onlyThrows(implementation) {
    const body = implementation?.body;
    return (
        body !== undefined &&
        ts.isBlock(body) &&
        body.statements.length > 0 &&
        body.statements.every((statement) => ts.isThrowStatement(statement))
    );
}

/** An arrow or function expression, past its parentheses; undefined for anything else. */
export function functionArgument(expression) {
    if (expression === undefined) return undefined;
    const value = stripCast(expression);
    return ts.isArrowFunction(value) || ts.isFunctionExpression(value)
        ? value
        : undefined;
}

/**
 * The name of the variable a call's value is bound to: `spy` in `const spy =
 * vi.spyOn(a, 'm').mockReturnValue(1)`, as the chain returns the spy.
 */
export function bindingOf(node) {
    let current = node;
    for (;;) {
        const parent = current.parent;
        if (parent === undefined) return undefined;
        if (
            (ts.isPropertyAccessExpression(parent) &&
                parent.expression === current) ||
            (ts.isCallExpression(parent) && parent.expression === current) ||
            ts.isParenthesizedExpression(parent) ||
            ts.isAsExpression(parent)
        ) {
            current = parent;
            continue;
        }
        return ts.isVariableDeclaration(parent) &&
            parent.initializer === current &&
            ts.isIdentifier(parent.name)
            ? parent.name
            : undefined;
    }
}

/** The name a type cast or annotation gives a binding: `Db` for `x as unknown as Db`. */
export function writtenTypeReference(declaration) {
    if (
        declaration.type !== undefined &&
        ts.isTypeReferenceNode(declaration.type)
    )
        return declaration.type;
    const value = declaration.initializer;
    if (
        value !== undefined &&
        ts.isAsExpression(value) &&
        ts.isTypeReferenceNode(value.type)
    )
        return value.type;
    return undefined;
}

/** A property's name as written: an identifier or string; null for a computed one. */
export function staticName(name) {
    return ts.isIdentifier(name) || ts.isStringLiteralLike(name)
        ? name.text
        : null;
}

/**
 * The object literal a module mock's factory returns: the arrow's
 * expression body, or the first `return` of a block body.
 */
export function factoryObject(factory) {
    const fn = functionArgument(factory);
    if (fn === undefined) return undefined;
    if (!ts.isBlock(fn.body)) {
        const body = stripCast(fn.body);
        return ts.isObjectLiteralExpression(body) ? body : undefined;
    }
    let found;
    const visit = (node) => {
        if (found !== undefined || ts.isFunctionLike(node)) return;
        if (ts.isReturnStatement(node)) {
            const value =
                node.expression === undefined
                    ? undefined
                    : stripCast(node.expression);
            found =
                value !== undefined && ts.isObjectLiteralExpression(value)
                    ? value
                    : null;
            return;
        }
        ts.forEachChild(node, visit);
    };
    ts.forEachChild(fn.body, visit);
    return found ?? undefined;
}

/** The module mocks a runner hoists above the file's imports, so the import binds the mock. */
const HOISTED_MOCKS = new Set(["vi.mock", "jest.mock"]);

/** A `vi.mock`/`jest.mock` of a named module, written as a statement of the file itself, where the runner hoists it. */
export function isHoistedMock(double) {
    const statement = double.node.parent;
    return (
        HOISTED_MOCKS.has(double.pattern) &&
        double.target.specifier !== undefined &&
        statement !== undefined &&
        ts.isExpressionStatement(statement) &&
        ts.isSourceFile(statement.parent)
    );
}
