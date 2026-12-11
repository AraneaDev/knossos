/**
 * The calls, constructions and references a file's code makes.
 *
 * The collector hands it each call, `new`, type reference and identifier
 * of its file. It resolves what each names and emits the `calls`,
 * `constructs`, `uses_hook` and `references` edges through its context, the
 * file's collector.
 */

import ts from "typescript";
import {
    boundFunction,
    callableKind,
    referenceableDeclaration,
    unalias,
    valueReferencePosition,
} from "./declaration-kinds.js";
import { importMetaUrlModule } from "./module-entry.js";
import { relativeInside } from "./project-paths.js";
import { storeMemberNames } from "./syntax-predicates.js";
import { importsModule } from "./typescript-application-enricher.js";
import {
    callName,
    isFunctionBinding,
    isFunctionAssignment,
    isFunctionProperty,
    isHookCallee,
    reference,
    unwrapExpression,
} from "./typescript-fact-utils.js";

export class CallReferences {
    /**
     * @param {import("./language-fact-collector.js").TypeScriptLanguageFactCollector} context
     *     The file's collector, whose checker, nodes and edges these are.
     */
    constructor(context) {
        this.context = context;
    }

    newExpression(node) {
        const url = importMetaUrlModule(
            node,
            this.context.sourceFile,
            this.context.root,
            this.context.project.exclusions,
        );
        if (url !== null)
            this.context.addEdge(
                "imports",
                this.context.currentSource() ?? this.context.moduleId,
                reference("module", url),
                node,
                {
                    dynamic: true,
                    url: true,
                    type_only: false,
                    speculative: true,
                },
            );
        const source = this.context.currentSource();
        const target =
            this.context.symbolReference(
                this.context.checker.getSymbolAtLocation(node.expression),
                "class",
                true,
            ) ?? this.constructedClass(node.expression);
        if (source !== null && target !== null)
            this.context.addEdge("constructs", source, target, node);
    }

    /**
     * The class a binding holds when `new` names the binding rather than the
     * class. A binding assigned a class (`const B: typeof A = Actual`, or a
     * class expression) holds that class, whatever its annotation says. A
     * binding with no initializer to read (`const { Backend } =
     * require('./local') as typeof import('./local')`) holds what its type
     * says: the constructor type's symbol is the class. An annotated binding
     * assigned anything else proves nothing.
     */
    constructedClass(expression) {
        const binding = unalias(
            this.context.checker,
            this.context.checker.getSymbolAtLocation(expression),
        )?.valueDeclaration;
        if (
            binding !== undefined &&
            ts.isVariableDeclaration(binding) &&
            binding.initializer !== undefined
        ) {
            const value = unwrapExpression(binding.initializer);
            const assigned =
                value !== undefined &&
                (ts.isClassExpression(value) || ts.isIdentifier(value))
                    ? this.classSymbolReference(
                          ts.isClassExpression(value)
                              ? this.context.checker
                                    .getTypeAtLocation(value)
                                    .getSymbol()
                              : unalias(
                                    this.context.checker,
                                    this.context.checker.getSymbolAtLocation(
                                        value,
                                    ),
                                ),
                      )
                    : null;
            if (assigned !== null || binding.type !== undefined)
                return assigned;
        }
        return this.classSymbolReference(
            this.context.checker.getTypeAtLocation(expression).getSymbol(),
        );
    }

    /** The node a class symbol names, declared or a class expression, or null. */
    classSymbolReference(symbol) {
        return symbol?.declarations?.some(
            (item) => ts.isClassDeclaration(item) || ts.isClassExpression(item),
        )
            ? this.context.symbolReference(symbol, "class", true)
            : null;
    }

    callExpression(node) {
        this.context.nest.callExpression(node);
        this.context.launches.call(node);
        const literal =
            node.arguments.length === 1 &&
            ts.isStringLiteral(node.arguments[0]);
        if (node.expression.kind === ts.SyntaxKind.ImportKeyword && literal) {
            this.context.modules.literalModuleImport(node, {
                dynamic: true,
                type_only: false,
            });
            // Only when the import resolved to a module INSIDE the project.
            // The edge above is added for an external package too —
            // moduleTarget() falls back to minting a `package` node for
            // anything that isn't internal — so gating on it here would still
            // let dynamicDefaultImport resolve a real default export an npm
            // package happens to have, minting an external_function node and
            // a references edge for what is, from this project, just an
            // ordinary dependency.
            if (
                this.context.modules.internalModuleTarget(node.arguments[0]) !==
                null
            )
                this.context.dynamicImports.dynamicDefaultImport(
                    node.arguments[0],
                );
            return;
        }
        this.context.dynamicImports.templateImport(node);
        if (
            ts.isIdentifier(node.expression) &&
            node.expression.text === "require" &&
            literal
        ) {
            this.context.modules.literalModuleImport(node, {
                commonjs: true,
                type_only: false,
            });
            return;
        }

        this.context.dynamicImports.pathLiteralImports(node);
        for (const name of storeMemberNames(node))
            this.context.untypedCalls.add(name);
        const signature = this.context.checker.getResolvedSignature(node);
        if (
            signature?.declaration === undefined &&
            ts.isPropertyAccessExpression(node.expression)
        ) {
            // `x.m.bind(...)` on an untyped `x` may reach any `m`; the name
            // `bind` says nothing about which.
            const bound = boundFunction(node.expression);
            this.context.untypedCalls.add(
                bound !== undefined && ts.isPropertyAccessExpression(bound)
                    ? bound.name.text
                    : node.expression.name.text,
            );
        } else if (
            ts.isPropertyAccessExpression(node.expression) &&
            declaredOnlyInObjectTypes(
                this.context.checker.getSymbolAtLocation(node.expression.name),
            )
        ) {
            // A cast to `{ m(): void }`, or a type alias of one, types the
            // receiver with members no node stands for, so the call has no
            // edge either: the value behind it may be any class with an `m`.
            this.context.untypedCalls.add(node.expression.name.text);
        }
        const source = this.context.currentSource();
        const target = this.callEdge(node, signature, source);
        this.context.tables.objectArguments(node, signature, source);

        const calledName = callName(node.expression);
        const framework =
            source !== null && target !== null && isHookCallee(node.expression)
                ? hookFramework(signature?.declaration, node)
                : null;
        if (framework !== null)
            this.context.addEdge(
                "uses_hook",
                source,
                target,
                node,
                { framework },
                "framework_convention",
            );
        this.context.application.call(node, source, calledName);
    }

    /**
     * The function binding or function-valued class property a call names,
     * or null. Its signature's declaration is the arrow, or the type of an
     * annotation or cast, rather than the binding or property, so the
     * callee's own symbol is what names the node.
     */
    bindingCallee(node) {
        const callee = ts.isPropertyAccessExpression(node.expression)
            ? node.expression.name
            : node.expression;
        const typed = unalias(
            this.context.checker,
            this.context.checker.getSymbolAtLocation(callee),
        );
        // Typed by an interface, the member is the interface's signature:
        // the literal behind the binding holds the function that runs.
        const symbol = typed?.declarations?.some(isValueMember)
            ? typed
            : (this.literalMember(node.expression) ?? typed);
        const declarations = symbol?.declarations ?? [];
        if (declarations.some((declaration) => isFunctionBinding(declaration)))
            return this.context.symbolReference(symbol, "function", true);
        if (
            declarations.some(
                (declaration) =>
                    isFunctionProperty(declaration) ||
                    isFunctionAssignment(declaration),
            )
        )
            return this.context.symbolReference(symbol, "method", true);
        if (symbol !== typed && declarations.some(ts.isMethodDeclaration))
            return this.context.symbolReference(symbol, "method", true);
        return null;
    }

    /**
     * The member of the object literal a `const` binding holds that
     * `receiver.name` reads, when the receiver is that binding:
     * `validators.port` with `export const validators: Validators = { port }`.
     * Undefined for anything else.
     */
    literalMember(expression) {
        if (!ts.isPropertyAccessExpression(expression)) return undefined;
        const checker = this.context.checker;
        const binding = unalias(
            checker,
            checker.getSymbolAtLocation(expression.expression),
        )?.valueDeclaration;
        if (
            binding === undefined ||
            !ts.isVariableDeclaration(binding) ||
            !(ts.getCombinedNodeFlags(binding) & ts.NodeFlags.Const)
        )
            return undefined;
        const literal = unwrapExpression(binding.initializer);
        if (literal === undefined || !ts.isObjectLiteralExpression(literal))
            return undefined;
        const name = expression.name.text;
        const member = literal.properties.find(
            (property) =>
                (ts.isPropertyAssignment(property) ||
                    ts.isMethodDeclaration(property)) &&
                (ts.isIdentifier(property.name) ||
                    ts.isStringLiteral(property.name)) &&
                property.name.text === name,
        );
        return member === undefined
            ? undefined
            : checker.getSymbolAtLocation(member.name);
    }

    typeReference(node) {
        const source = this.context.currentSource();
        const target = this.context.typeNodeReference(node);
        if (source !== null && target !== null && source !== target)
            this.context.addEdge("references", source, target, node);
    }

    /**
     * A callable or type used as a VALUE rather than invoked — pushed into an
     * array or object literal, passed as a callback, assigned to a const,
     * exported through a registry.
     *
     * Without this, the only edges into a function were `calls` / `constructs`
     * (from call and new expressions) and `references` (from type positions), so
     * every dispatch-table entry looked unreferenced and dead-code analysis
     * reported it as a "probable" dead candidate — e.g. the members of a
     * `const VALIDATORS = [validateA, validateB]` array, which are demonstrably
     * live. The edge kind is `references`, matching the type-position case.
     *
     * Scope is deliberately narrow: only identifiers resolving to a callable or
     * type DECLARATION in this repository, and only in positions no other
     * handler already covers. Emitting an edge for every identifier (locals,
     * parameters, property reads) would multiply graph size and swamp the
     * in-degree signal that hub and hotspot ranking depends on.
     */
    valueReference(node) {
        if (this.enumMemberRead(node)) return;
        if (!valueReferencePosition(node)) return;
        const exported =
            ts.isPropertyAccessExpression(node.parent) &&
            node.parent.name === node
                ? this.requiredExport(node.parent)
                : null;
        if (exported !== null) {
            const source = this.context.currentSource();
            if (source !== null && source !== exported.target)
                this.context.addEdge(
                    "references",
                    source,
                    exported.target,
                    node,
                    exported.speculative ? { speculative: true } : {},
                );
            return;
        }

        // A shorthand `{ discover }` names the object's property; the value it
        // copies is the function, which only this lookup returns.
        const symbol = unalias(
            this.context.checker,
            ts.isShorthandPropertyAssignment(node.parent)
                ? this.context.checker.getShorthandAssignmentValueSymbol(
                      node.parent,
                  )
                : this.context.checker.getSymbolAtLocation(node),
        );
        const declaration = symbol?.declarations?.find((item) =>
            referenceableDeclaration(item),
        );
        if (!declaration) return;

        const target = this.context.symbolReference(
            symbol,
            callableKind(declaration),
            true,
        );
        const source = this.context.currentSource();
        if (source !== null && target !== null && source !== target)
            this.context.addEdge("references", source, target, node);
    }

    /**
     * Emit the `calls` edge a call makes and return its target: the resolved
     * declaration, or a loaded module's export read behind an inline type,
     * which is speculative when the module is outside the program.
     */
    callEdge(node, signature, source) {
        const required =
            ts.isPropertyAccessExpression(node.expression) &&
            signature?.declaration === undefined
                ? this.requiredExport(node.expression)
                : null;
        const target =
            this.callTarget(node, signature) ?? required?.target ?? null;
        if (source !== null && target !== null)
            this.context.addEdge(
                "calls",
                source,
                target,
                node,
                required?.speculative ? { speculative: true } : {},
            );
        return target;
    }

    /**
     * The declaration a call reaches: a local binding's function, the
     * signature the checker resolved, or a loaded module's export read
     * behind an inline type.
     */
    callTarget(node, signature) {
        return (
            this.bindingCallee(node) ??
            this.context.symbolReference(
                signature?.declaration?.symbol,
                callableKind(signature?.declaration),
                true,
            ) ??
            this.context.implementationReference(node.expression, "function")
        );
    }

    /**
     * `const { getSpiderResponse: fn } = await import('./service')`: a name
     * taken out of an object is the declaration the object's property is, so
     * a module's export destructured from a loaded module is referenced.
     */
    destructuredMember(element) {
        const key = element.propertyName ?? element.name;
        const name =
            ts.isIdentifier(key) || ts.isStringLiteral(key) ? key.text : null;
        if (name === null) return;
        const property = this.context.checker
            .getTypeAtLocation(element.parent)
            .getProperty(name);
        const symbol = unalias(this.context.checker, property);
        const declaration = symbol?.declarations?.find((item) =>
            referenceableDeclaration(item),
        );
        if (!declaration) return;
        const target = this.context.symbolReference(
            symbol,
            callableKind(declaration),
            true,
        );
        const source = this.context.currentSource();
        if (source !== null && target !== null && source !== target)
            this.context.addEdge("references", source, target, element);
    }

    /**
     * The export a member read names when its object is a module loaded by
     * `require('./x')` behind an inline type (`as { handle: ... }`) that
     * hides the module's own: `service.handle` is the module's `handle`. For
     * a module the program leaves out, the reference is speculative.
     */
    requiredExport(access) {
        if (!ts.isIdentifier(access.expression)) return null;
        const binding = unalias(
            this.context.checker,
            this.context.checker.getSymbolAtLocation(access.expression),
        )?.valueDeclaration;
        const call =
            binding !== undefined &&
            ts.isVariableDeclaration(binding) &&
            binding.initializer !== undefined
                ? unwrapExpression(binding.initializer)
                : undefined;
        if (
            call === undefined ||
            !ts.isCallExpression(call) ||
            !ts.isIdentifier(call.expression) ||
            call.expression.text !== "require" ||
            call.arguments.length !== 1 ||
            !ts.isStringLiteralLike(call.arguments[0])
        )
            return null;
        const file =
            unalias(
                this.context.checker,
                this.context.checker.getSymbolAtLocation(call.arguments[0]),
            )?.declarations?.find((item) => ts.isSourceFile(item)) ??
            this.context.modules.requiredSourceFile(call.arguments[0]);
        if (file === undefined) return null;
        if (!ts.isSourceFile(file)) {
            // A file the program leaves out: its exports are unknown, so the
            // function the name would be is named, and kept only if it exists.
            const relative = relativeInside(this.context.root, file.fileName);
            return relative === null
                ? null
                : {
                      target: reference(
                          "function",
                          `${relative}#${access.name.text}`,
                      ),
                      speculative: true,
                  };
        }
        const symbol = unalias(
            this.context.checker,
            this.context.checker
                .getSymbolAtLocation(file)
                ?.exports?.get(access.name.text),
        );
        const declaration = symbol?.declarations?.find((item) =>
            referenceableDeclaration(item),
        );
        const target = declaration
            ? this.context.symbolReference(
                  symbol,
                  callableKind(declaration),
                  true,
              )
            : null;
        return target === null ? null : { target, speculative: false };
    }

    /**
     * `TokenType.And`: an enum read through its members, which are not nodes
     * of their own, so the read is a reference to the enum.
     */
    enumMemberRead(node) {
        const parent = node.parent;
        if (
            parent === undefined ||
            !ts.isPropertyAccessExpression(parent) ||
            parent.expression !== node
        )
            return false;
        const symbol = unalias(
            this.context.checker,
            this.context.checker.getSymbolAtLocation(node),
        );
        if (!symbol?.declarations?.some((item) => ts.isEnumDeclaration(item)))
            return false;
        const source = this.context.currentSource();
        const target = this.context.symbolReference(symbol, "enum", true);
        if (source !== null && target !== null && source !== target)
            this.context.addEdge("references", source, target, node);
        return true;
    }
}

/**
 * Whether a member is declared only in object types (`{ m(): void }`, inline
 * or named by a type alias), whose members no node of the graph stands for.
 * A member of an interface or a class has a node, and a call to it an edge.
 */
function declaredOnlyInObjectTypes(symbol) {
    const declarations = symbol?.declarations ?? [];
    return (
        declarations.length > 0 &&
        declarations.every((declaration) =>
            ts.isTypeLiteralNode(declaration.parent),
        )
    );
}

/**
 * Which framework a `use`-named call is a hook of, or null for none. The
 * file declaring the callee says first, as it does for the declaration's own
 * react.hook or vue.composable role; a callee declared with neither import,
 * or one the checker cannot see, takes the calling file's. A `useFormatter()`
 * with neither in scope is an ordinary call.
 */
function hookFramework(declaration, call) {
    for (const file of [declaration?.getSourceFile(), call.getSourceFile()]) {
        if (file === undefined) continue;
        if (importsModule(file, "react")) return "react";
        if (importsModule(file, "vue")) return "vue";
    }
    return null;
}

/** A declaration that holds a value: anything but a signature in a type. */
function isValueMember(declaration) {
    return !(
        ts.isPropertySignature(declaration) || ts.isMethodSignature(declaration)
    );
}
