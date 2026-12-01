/**
 * The argument-list assertions on a double's members, as `called_with` on
 * the member's fact: how many arguments `toHaveBeenCalledWith(a, b)` lists,
 * for the core to hold against what the member takes.
 *
 * A matcher is read where it is called on `expect(x)`, through `.not`,
 * `.resolves` and `.rejects`, or on `x` itself, as `(spy as any)
 * .toHaveBeenCalledWith(...)` is. It is about a member when `x` is the
 * spy that replaces it, `obj.member` for an object whose member a spy
 * replaces, `double.member` for a double that stubs that member, or an
 * import of a member a `vi.mock` factory replaces: `name` imported from the
 * mocked module, under any alias, or `ns.name` on its namespace import.
 * `vi.mocked(x)` is read as `x`. Where
 * the source stops saying which member, no matcher is recorded. The
 * literals a matcher lists that the member's parameter types refuse are
 * recorded with it (`refused_arguments`, `test-call-argument-types.js`).
 */

import ts from "typescript";
import { refusedArguments } from "./test-call-argument-types.js";
import {
    dottedName,
    MOCKED,
    MODULE_MOCKS,
    objectKey,
    rootIdentifier,
    SPIES,
    stripCast,
} from "./test-double-syntax.js";

export const EXPECTS = new Set(["expect", "expect.soft", "vi.expect"]);

/** Matchers that list every argument of the call, then those that list the call number first. */
const WHOLE = new Set([
    "toHaveBeenCalledWith",
    "toBeCalledWith",
    "toHaveBeenLastCalledWith",
    "lastCalledWith",
]);
const AFTER_CALL_NUMBER = new Set(["toHaveBeenNthCalledWith", "nthCalledWith"]);
const MODIFIERS = new Set(["not", "resolves", "rejects"]);

/**
 * Add `called_with` to the member facts of `file`'s doubles. `file` names
 * its doubles (`doubles`, `double(identifier)`), its checker, source file and
 * `line(node)`, and the collector that holds their facts (`context`).
 *
 * @param {import('./test-cases.js').TestCaseFile} file
 */
export function recordCallMatchers(file) {
    const found = new Map();
    const visit = (node) => {
        if (
            ts.isCallExpression(node) &&
            ts.isPropertyAccessExpression(node.expression)
        ) {
            const api = node.expression.name.text;
            const member =
                WHOLE.has(api) || AFTER_CALL_NUMBER.has(api)
                    ? memberOf(file, receiver(node.expression.expression))
                    : undefined;
            if (member !== undefined)
                found.set(member, [
                    ...(found.get(member) ?? []),
                    { call: node, api },
                ]);
        }
        ts.forEachChild(node, visit);
    };
    visit(file.sourceFile);
    const accumulator = file.context.accumulator;
    for (const double of file.doubles) {
        // A double whose node was not kept (one past a component's own text) has no member facts to add to.
        const members = accumulator.attribute(double.id, "members");
        if (
            members === undefined ||
            !double.members.some((member) => found.has(member))
        )
            continue;
        accumulator.setAttribute(
            double.id,
            "members",
            members.map((fact, index) => {
                const member = double.members[index];
                return found.has(member)
                    ? {
                          ...fact,
                          called_with: found
                              .get(member)
                              .map(({ call, api }) =>
                                  matcher(file, call, api, double, member),
                              ),
                      }
                    : fact;
            }),
        );
    }
}

/**
 * One matcher call: its api, line, the arguments it lists, `negated` when
 * it is read through `.not`, where a count no call can meet makes the
 * assertion pass whatever the member is called with, and the literals it
 * lists that `member`'s parameter types refuse (`refused_arguments`), on a
 * matcher not read through `.not`.
 */
function matcher(file, call, api, double, member) {
    const listed = call.arguments.length;
    const skip = AFTER_CALL_NUMBER.has(api) ? 1 : 0;
    const negated = modifiersOf(call.expression.expression).includes("not");
    const refused = negated
        ? []
        : refusedArguments(file, call, skip, double.owner, member.name);
    return {
        api,
        line: file.line(call),
        count: Math.max(listed - skip, 0),
        spread: call.arguments.some(ts.isSpreadElement),
        ...(negated ? { negated: true } : {}),
        ...(refused.length > 0 ? { refused_arguments: refused } : {}),
    };
}

/** The `.not`, `.resolves` and `.rejects` links a matcher is called through, nearest first. */
function modifiersOf(base) {
    const links = [];
    for (
        let value = stripCast(base);
        ts.isPropertyAccessExpression(value) && MODIFIERS.has(value.name.text);
        value = stripCast(value.expression)
    )
        links.push(value.name.text);
    return links;
}

/**
 * What a matcher is called on: the operand of the `expect(...)` it follows,
 * else the operand itself, read through `vi.mocked(...)`.
 */
function receiver(base) {
    let value = stripCast(base);
    while (
        ts.isPropertyAccessExpression(value) &&
        MODIFIERS.has(value.name.text)
    )
        value = stripCast(value.expression);
    if (ts.isCallExpression(value) && EXPECTS.has(dottedName(value.expression)))
        value = value.arguments[0] && stripCast(value.arguments[0]);
    if (
        value !== undefined &&
        ts.isCallExpression(value) &&
        MOCKED.has(dottedName(value.expression))
    )
        value = value.arguments[0] && stripCast(value.arguments[0]);
    return value;
}

/** The member of a double that an expression names, if it names one. */
function memberOf(file, expression) {
    if (expression === undefined) return undefined;
    if (ts.isIdentifier(expression)) {
        const double = file.double(expression);
        if (double === undefined) return importedMember(file, expression);
        return SPIES.has(double.pattern) && double.members.length === 1
            ? double.members[0]
            : undefined;
    }
    if (!ts.isPropertyAccessExpression(expression)) return undefined;
    const name = expression.name.text;
    const holder = stripCast(expression.expression);
    const held =
        rootIdentifier(holder) === holder ? file.double(holder) : undefined;
    const stubbed = held?.members.find((member) => member.name === name);
    if (stubbed !== undefined) return stubbed;
    if (ts.isIdentifier(holder) && held === undefined) {
        const namespaced = namespaceMember(file, holder, name);
        if (namespaced !== undefined) return namespaced;
    }
    const key = objectKey(file.checker, file.sourceFile, holder);
    return file.doubles.find(
        (double) =>
            SPIES.has(double.pattern) &&
            double.spiedKey === key &&
            double.target.member === name,
    )?.members[0];
}

/** The member a `vi.mock` factory gives an identifier imported by name from the mocked module. */
function importedMember(file, identifier) {
    const specifier = importDeclarationOf(
        file,
        identifier,
        ts.isImportSpecifier,
    );
    if (specifier === undefined) return undefined;
    const name = (specifier.propertyName ?? specifier.name).text;
    return mockedMember(file, specifier.parent.parent.parent, name);
}

/** The member a `vi.mock` factory gives `ns.name`, for `ns` a namespace import of the mocked module. */
function namespaceMember(file, holder, name) {
    const namespace = importDeclarationOf(file, holder, ts.isNamespaceImport);
    return namespace === undefined
        ? undefined
        : mockedMember(file, namespace.parent.parent, name);
}

/** The declaration of `identifier`'s symbol that `is` accepts: its import specifier or namespace import. */
function importDeclarationOf(file, identifier, is) {
    return file.checker
        .getSymbolAtLocation(identifier)
        ?.declarations?.find((declaration) => is(declaration));
}

/**
 * The member `name` of a module mock of the module an import declaration
 * imports, compared by resolved module: none where either side is unresolved.
 */
function mockedMember(file, declaration, name) {
    const specifier = declaration.moduleSpecifier;
    if (!ts.isStringLiteralLike(specifier)) return undefined;
    const mocks = file.doubles.filter(
        (double) => MODULE_MOCKS.has(double.pattern) && double.edge !== null,
    );
    if (mocks.length === 0) return undefined;
    const target = file.context.moduleTarget(specifier.text, specifier);
    if (target === null) return undefined;
    for (const double of mocks) {
        if (double.edge !== target) continue;
        const member = double.members.find((item) => item.name === name);
        if (member !== undefined) return member;
    }
    return undefined;
}
