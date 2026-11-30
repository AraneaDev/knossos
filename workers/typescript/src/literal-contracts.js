/**
 * Where an object literal meets the type it implements as a declared type.
 *
 * A literal returned from a function that declares its return type, or
 * passed at a parameter that declares its type, is a value of that type:
 * whoever holds it calls its methods through the type, and that dispatch
 * leaves no edge to them. The `implements` edge from such a literal to a
 * project interface or type alias carries `declared_as` (`return` or
 * `parameter`) and `members`, the names of the literal's methods the type
 * declares, so the core can credit those methods when the literal is built.
 *
 * Anything less certain says nothing: an untyped function, an `any`, a type
 * parameter, a type from outside the project, an async function's promise,
 * a binding's annotation, a literal nested in another and an argument past
 * a spread.
 */

import ts from "typescript";
import { isFunctionAssignment } from "./typescript-fact-utils.js";

/** The contract kinds a declared type may name: a project interface or type alias. */
const CONTRACT = /^ts:(?:interface|type_alias):/;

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
    const members = literal.properties
        .filter(
            (member) =>
                ts.isMethodDeclaration(member) || isFunctionAssignment(member),
        )
        .map((member) => member.name)
        .filter((name) => ts.isIdentifier(name))
        .map((name) => name.text)
        .filter((name) =>
            (contract.getProperty(name)?.declarations ?? []).some(
                (declaration) => !isWithin(declaration, literal),
            ),
        );
    return members.length === 0
        ? {}
        : {
              declared_as: declared.position,
              members: [...new Set(members)].sort(),
          };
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
