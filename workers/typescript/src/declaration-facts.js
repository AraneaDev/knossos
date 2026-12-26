/**
 * The node of each declaration in a file, and the edges it declares.
 *
 * The collector hands it each declaration it enters. It names the
 * declaration and adds its node, its `contains` edge and its `extends`,
 * `implements` and `returns` edges through its context, the file's
 * collector.
 */

import ts from "typescript";
import {
    ambientAttributes,
    containerDeclaration,
    declarationDescriptor,
    isContextualObjectLiteral,
    isObjectLiteralBinding,
    memberDeclaration,
    objectLiteralContract,
} from "./declaration-kinds.js";
import { isHandedToAbsentPackage } from "./handed-literals.js";
import { declaredContract, inlineContract } from "./literal-contracts.js";
import {
    builderOf,
    isFunctionBinding,
    isFunctionAssignment,
    reference,
    unwrapExpression,
} from "./typescript-fact-utils.js";

export class DeclarationFacts {
    /**
     * @param {import("./language-fact-collector.js").TypeScriptLanguageFactCollector} context
     *     The file's collector, whose checker, nodes and edges these are.
     */
    constructor(context) {
        this.context = context;
    }

    /**
     * Whether a method fulfils a member of a type its class extends or
     * implements, or of the type its object literal is handed to: the source
     * says so with `override`, or the checker finds a member of that name on
     * a heritage or contextual type. The type may be a dependency's
     * or a built-in one (`Iterator`), whose members are not in the graph, so
     * the dispatch through it leaves no edge to this method.
     */
    overridesSupertypeMember(node) {
        if (!ts.isMethodDeclaration(node) && !isFunctionAssignment(node))
            return false;
        // An object literal's method fulfils the member of the type the
        // literal is handed to (`registerHooks({ resolve() {} })`), which
        // calls it unseen.
        if (ts.isObjectLiteralExpression(node.parent)) {
            const name = this.context.checker.getSymbolAtLocation(
                node.name,
            )?.escapedName;
            if (name === undefined) return false;
            const contract = this.context.checker.getContextualType(
                node.parent,
            );
            // A union names a member only when every part has it, so an
            // optional parameter (`Options | undefined`) or a loader-or-options
            // one (`Loader | AsyncOptions`) hid the contract: each part is
            // asked on its own, as `objectLiteralContracts` reads them.
            const parts = contract?.isUnion()
                ? contract.types
                : contract
                  ? [contract]
                  : [];
            // A contextual type inferred from the literal itself
            // (`define<T>(options: T)`) holds this very method: that names
            // no contract, so only a member declared elsewhere counts.
            return (
                parts.some((part) =>
                    (
                        part.getProperty(ts.unescapeLeadingUnderscores(name))
                            ?.declarations ?? []
                    ).some((declaration) => declaration !== node),
                ) || isHandedToAbsentPackage(this.context.checker, node.parent)
            );
        }
        if (
            !ts.isClassDeclaration(node.parent) &&
            !ts.isClassExpression(node.parent)
        )
            return false;
        const flags = ts.getCombinedModifierFlags(node);
        if (flags & ts.ModifierFlags.Override) return true;
        // A heritage type describes instances; a static method sharing an
        // instance member's name fulfils nothing of it.
        if (flags & ts.ModifierFlags.Static) return false;
        const name = this.context.checker.getSymbolAtLocation(
            node.name,
        )?.escapedName;
        if (name === undefined) return false;
        const member = ts.unescapeLeadingUnderscores(name);
        return (
            (node.parent.heritageClauses ?? []).some((clause) =>
                clause.types.some(
                    (type) =>
                        this.context.checker
                            .getTypeAtLocation(type)
                            .getProperty(member) !== undefined,
                ),
            ) || callsOwnSuperMember(node, member)
        );
    }

    /** `extends` / `implements` edges and constructor `injects` edges of a class or interface. */
    heritageEdges(node, id) {
        if (
            !ts.isClassDeclaration(node) &&
            !ts.isClassExpression(node) &&
            !ts.isInterfaceDeclaration(node)
        )
            return;
        for (const clause of node.heritageClauses ?? []) {
            for (const type of clause.types) {
                const target = this.context.symbolReference(
                    this.context.checker.getSymbolAtLocation(type.expression),
                    "class",
                );
                if (target !== null) {
                    this.context.addEdge(
                        clause.token === ts.SyntaxKind.ImplementsKeyword
                            ? "implements"
                            : "extends",
                        id,
                        target,
                        type,
                    );
                }
            }
        }
        this.context.frameworks.injections(node, id);
    }

    /** The contract an object literal implements, from its context or its binding's annotation. */
    objectLiteralContracts(node, id) {
        if (isContextualObjectLiteral(node)) {
            const contextual = this.context.checker.getContextualType(node);
            const parts = contextual?.isUnion()
                ? contextual.types
                : contextual
                  ? [contextual]
                  : [];
            for (const part of parts) {
                const symbol = part.aliasSymbol ?? part.symbol;
                if (!symbol || symbol.getName().startsWith("__")) continue;
                const target = this.context.symbolReference(symbol, "class");
                if (target !== null && target !== id)
                    this.context.addEdge(
                        "implements",
                        id,
                        target,
                        node,
                        declaredContract(this.context, node, part, target),
                    );
            }
            const inline = inlineContract(this.context.checker, node);
            const fact = this.context.accumulator.nodesById.get(id);
            if (fact !== undefined && Object.keys(inline).length > 0)
                fact.attributes = { ...fact.attributes, ...inline };
        }

        if (isObjectLiteralBinding(node)) {
            const contract = objectLiteralContract(node);
            const target =
                contract !== undefined && ts.isTypeReferenceNode(contract)
                    ? this.context.typeNodeReference(contract)
                    : null;
            if (target !== null && target !== id)
                this.context.addEdge("implements", id, target, contract);
        }
    }

    /** A `returns` edge per named type a function or method declares it returns. */
    returnEdges(node, id) {
        // A function binding declares its return type on the arrow or
        // function expression; a type on the binding itself is a function
        // type, not a return type.
        const returnType = isFunctionBinding(node)
            ? unwrapExpression(node.initializer).type
            : ts.isFunctionDeclaration(node) ||
                ts.isMethodDeclaration(node) ||
                ts.isMethodSignature(node)
              ? node.type
              : undefined;
        if (returnType === undefined) return;
        // `Clipboard | null` has no symbol of its own: each named member
        // of a union is a type the function may return.
        const returned = ts.isUnionTypeNode(returnType)
            ? returnType.types.filter((member) =>
                  ts.isTypeReferenceNode(member),
              )
            : [returnType];
        for (const typeNode of returned) {
            const target = this.context.typeNodeReference(typeNode);
            if (target !== null)
                this.context.addEdge("returns", id, target, typeNode);
        }
    }

    declaration(node) {
        const descriptor = declarationDescriptor(node, this.context);
        if (descriptor === null) return false;
        const parent = this.context.container.at(-1) ?? {
            id: this.context.moduleId,
            canonical: this.context.relative,
        };
        const canonical = memberDeclaration(node)
            ? `${parent.canonical}::${descriptor.name}`
            : `${this.context.relative}#${this.context.container.length > 0 ? `${this.context.container.map((item) => item.name).join(".")}.` : ""}${descriptor.name}`;
        const id = reference(descriptor.kind, canonical);
        this.context.declaredIds.set(node, id);
        // False for a declaration a component's framework implies, which is
        // no node, so it takes no roles or attributes either.
        const kept = this.context.addNode(
            id,
            descriptor.kind,
            canonical,
            descriptor.name,
            node,
            // Carried down from the module node onto every declaration it
            // holds. A `.d.ts` describes code rather than being it, so its
            // symbols are not their own reachability question: the graph should
            // ask whether the `.mjs` behind `color-debt.d.mts` is used, not
            // whether anyone imports the declaration of it.
            this.context.sourceFile.isDeclarationFile
                ? { ...descriptor.attributes, declaration_file: true }
                : ambientAttributes(node, descriptor.attributes),
        );
        this.context.addEdge("contains", parent.id, id, node);
        // `const select = (() => { function inner() {} return inner; })()`:
        // a caller of `select` runs `inner`, which owns the calls in its body.
        const builder = ts.isFunctionDeclaration(node) ? builderOf(node) : null;
        const builderId =
            builder === null
                ? undefined
                : this.context.declaredIds.get(builder);
        if (builderId !== undefined)
            this.context.addEdge("calls", builderId, id, node, {
                _call_inferred: true,
            });
        if (kept && this.overridesSupertypeMember(node)) {
            const fact = this.context.accumulator.nodesById.get(id);
            fact.attributes = { ...fact.attributes, overrides: true };
        }
        const nest = kept
            ? this.context.nest.declaration(node, id, canonical)
            : { roles: [], controllerPrefix: null };
        const applicationRoles = kept
            ? this.context.application.declaration(
                  node,
                  id,
                  canonical,
                  descriptor.name,
              )
            : [];
        if (applicationRoles.length > 0) {
            const fact = this.context.accumulator.nodesById.get(id);
            fact.attributes = {
                ...fact.attributes,
                typescript_framework_roles: applicationRoles,
            };
        }
        if (nest.roles.length > 0) {
            const fact = this.context.accumulator.nodesById.get(id);
            fact.attributes = { ...fact.attributes, nestjs_roles: nest.roles };
        }

        this.heritageEdges(node, id);
        this.objectLiteralContracts(node, id);
        this.returnEdges(node, id);

        if (containerDeclaration(node)) {
            this.context.container.push({
                id,
                canonical,
                name: descriptor.name,
                nestControllerPrefix: nest.controllerPrefix,
            });
            return true;
        }
        return false;
    }
}

/**
 * Whether a method's own body calls `super.<member>()`, which fails unless the
 * base has that member: the one sign of it when the base is a dependency
 * that ships no types. A nested function or class is code of its own, which
 * may never run, so its calls are not counted.
 */
function callsOwnSuperMember(node, member) {
    const pending = node.body === undefined ? [] : [node.body];
    while (pending.length > 0) {
        const child = pending.pop();
        if (
            ts.isCallExpression(child) &&
            ts.isPropertyAccessExpression(child.expression) &&
            child.expression.expression.kind === ts.SyntaxKind.SuperKeyword &&
            child.expression.name.text === member
        )
            return true;
        if (ts.isFunctionLike(child) || ts.isClassLike(child)) continue;
        ts.forEachChild(child, (grandchild) => {
            pending.push(grandchild);
        });
    }
    return false;
}
