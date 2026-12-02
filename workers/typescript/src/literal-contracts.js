/**
 * Where an object literal meets the type it implements as a declared type.
 *
 * A literal returned from a function that declares its return type, or
 * passed at a parameter that declares its type, is a value of that type:
 * whoever holds it calls its methods through the type, and that dispatch
 * leaves no edge to them. The `implements` edge from such a literal to a
 * project interface or type alias, or to a type from outside the project
 * (a library's `ProxyHandler`, a host's options type), carries `declared_as`
 * (`return` or `parameter`) and `members`, the names of the literal's
 * methods the type declares, so the core can credit those methods when the
 * literal is built. An inline type literal (`(): { enter(): void }`) is no
 * node for an edge to name, so the literal's own node carries the two.
 *
 * Anything less certain says nothing: an untyped function, an `any`, a type
 * parameter, an async function's promise, a binding's annotation, a literal
 * nested in another and an argument past a spread.
 */

import ts from "typescript";
import { isFunctionAssignment } from "./typescript-fact-utils.js";

/** The contract kinds a declared type may name: a project interface or type alias, or a type from outside the project. */
const CONTRACT = /^ts:(?:interface|type_alias|external_class):/;

/**
 * The `declared_as` and `members` attributes of the `implements` edge from
 * `literal` to `target`, the reference `contract` resolved to, or none.
 *
 * @param {import("./language-fact-collector.js").TypeScriptLanguageFactCollector} context
 *     The file's collector, whose checker resolves the types.
 * @param {ts.ObjectLiteralExpression} literal
 * @param {ts.Type} contract the part of the literal's contextual type the edge names
 * @param {string} target the edge's target reference
 * @returns {{ declared_as: "return" | "parameter", members: string[] } | {}}
 */
export function declaredContract(context, literal, contract, target) {
    if (!CONTRACT.test(target)) return {};
    const declared = declaredTypeOf(context.checker, literal);
    if (
        declared === null ||
        !namedTypes(declared.type).some(
            (node) => context.typeNodeReference(node) === target,
        )
    )
        return {};
    return marked(
        declared.position,
        methodNames(literal).filter((name) =>
            (contract.getProperty(name)?.declarations ?? []).some(
                (declaration) => !isWithin(declaration, literal),
            ),
        ),
    );
}

/**
 * The `declared_as` and `members` attributes of `literal`'s own node, when
 * the type declared where it is used is an inline type literal, or a union
 * naming some: the literal's methods those type literals declare. None
 * anywhere else.
 *
 * @param {ts.TypeChecker} checker
 * @param {ts.ObjectLiteralExpression} literal
 * @returns {{ declared_as: "return" | "parameter", members: string[] } | {}}
 */
export function inlineContract(checker, literal) {
    const declared = declaredTypeOf(checker, literal);
    if (declared === null) return {};
    const declaredNames = new Set(
        (ts.isUnionTypeNode(declared.type)
            ? declared.type.types
            : [declared.type]
        )
            .filter((node) => ts.isTypeLiteralNode(node))
            .flatMap((node) => node.members)
            .map((member) => member.name)
            .filter((name) => name !== undefined && ts.isIdentifier(name))
            .map((name) => name.text),
    );
    return marked(
        declared.position,
        methodNames(literal).filter((name) => declaredNames.has(name)),
    );
}

/** The names of a literal's methods, written as methods or as properties holding a function. */
function methodNames(literal) {
    return literal.properties
        .filter(
            (member) =>
                ts.isMethodDeclaration(member) || isFunctionAssignment(member),
        )
        .map((member) => member.name)
        .filter((name) => ts.isIdentifier(name))
        .map((name) => name.text);
}

/** The attributes naming `members` at `position`, or none when no member is named. */
function marked(position, members) {
    return members.length === 0
        ? {}
        : { declared_as: position, members: [...new Set(members)].sort() };
}

/**
 * The type node declared where `literal` is used, and which kind of place:
 * the return type of the function it is returned from, or the parameter
 * type at the argument it is. Null anywhere else, or with no type written.
 */
function declaredTypeOf(checker, literal) {
    let current = literal;
    while (ts.isParenthesizedExpression(current.parent))
        current = current.parent;
    const parent = current.parent;
    if (
        (ts.isReturnStatement(parent) && parent.expression === current) ||
        (ts.isArrowFunction(parent) && parent.body === current)
    ) {
        const fn = ts.isArrowFunction(parent)
            ? parent
            : ts.findAncestor(parent, ts.isFunctionLike);
        return fn?.type === undefined
            ? null
            : { position: "return", type: fn.type };
    }
    if (
        (ts.isCallExpression(parent) || ts.isNewExpression(parent)) &&
        (parent.arguments ?? []).includes(current)
    ) {
        const index = parent.arguments.indexOf(current);
        // Past a spread, which parameter an argument meets is not known.
        if (parent.arguments.slice(0, index).some(ts.isSpreadElement))
            return null;
        // A `this` parameter takes no argument.
        const parameters = (
            checker.getResolvedSignature(parent)?.declaration?.parameters ?? []
        ).filter(
            (item) =>
                !(ts.isIdentifier(item.name) && item.name.text === "this"),
        );
        const parameter = parameters[index];
        return parameter?.type === undefined ||
            parameter.dotDotDotToken !== undefined
            ? null
            : { position: "parameter", type: parameter.type };
    }
    return null;
}

/** The type references a declared type names: itself, or each named part of a union. */
function namedTypes(type) {
    return (ts.isUnionTypeNode(type) ? type.types : [type]).filter((node) =>
        ts.isTypeReferenceNode(node),
    );
}

/** Whether `node` lies inside `container`. */
function isWithin(node, container) {
    return (
        node.pos >= container.pos &&
        node.end <= container.end &&
        node.getSourceFile() === container.getSourceFile()
    );
}
