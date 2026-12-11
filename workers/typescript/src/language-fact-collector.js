/**
 * The facts of one TypeScript or JavaScript source file.
 *
 * `TypeScriptLanguageFactCollector` is told about every node of the file
 * in order (`enter`, `handle`, `leave`) and turns declarations,
 * imports, calls and references into nodes and edges, resolved through the
 * program's checker. Framework conventions are added by the enrichers it
 * creates, each handed the collector as its context.
 */

import ts from "typescript";
import { CallReferences } from "./call-references.js";
import { ComponentFrameworkEnricher } from "./component-framework-enricher.js";
import { DeclarationFacts } from "./declaration-facts.js";
import {
    importedImplementation,
    implementationOf,
    implementationSymbol,
} from "./declaration-implementations.js";
import {
    externalName,
    canonicalForDeclaration,
    declarationKind,
    isDeclaration,
    isTypeOnlyDeclaration,
    unalias,
} from "./declaration-kinds.js";
import { DynamicImportCollector } from "./dynamic-import-collector.js";
import { FactAccumulator } from "./fact-accumulator.js";
import { LaunchFacts } from "./launch-facts.js";
import { ModuleTargets } from "./module-targets.js";
import { NestJsFactEnricher } from "./nestjs-fact-enricher.js";
import { belowNodeModules, relativeInside } from "./project-paths.js";
import { TableDispatch } from "./table-dispatch.js";
import { TypeScriptApplicationEnricher } from "./typescript-application-enricher.js";
import { functionBindingOf, reference } from "./typescript-fact-utils.js";

export class TypeScriptLanguageFactCollector {
    constructor(root, sourceFile, checker, project = {}) {
        this.root = root;
        // The program's compiler options, how to look up its files, and the
        // request's exclusions.
        this.project = project;
        this.sourceFile = sourceFile;
        this.checker = checker;
        this.relative = relativeInside(root, sourceFile.fileName);
        this.container = [];
        this.moduleId = reference("module", this.relative);
        this.accumulator = FactAccumulator.forSource(
            sourceFile,
            this.relative,
            evidence,
            this.moduleId,
        );
        this.application = new TypeScriptApplicationEnricher(this);
        this.nest = new NestJsFactEnricher(this);
        this.launches = new LaunchFacts(this);
        this.tables = new TableDispatch(this);
        this.frameworks = new ComponentFrameworkEnricher(this);
        this.dynamicImports = new DynamicImportCollector(this);
        this.createConcerns();
        this.untypedCalls = new Set();
        // Each declaration's node id, by the syntax node it was read from.
        this.declaredIds = new Map();
    }

    /**
     * Creates the collector's own concerns, each handed the collector as its
     * context: the modules its file names, the calls and references its code
     * makes, and its declarations.
     */
    createConcerns() {
        this.modules = new ModuleTargets(this);
        this.references = new CallReferences(this);
        this.declarations = new DeclarationFacts(this);
    }

    get nodes() {
        return this.accumulator.nodes;
    }
    get edges() {
        return this.accumulator.edges;
    }

    initialize() {
        this.modules.initialize();
    }

    /**
     * Emits the calls inferred from object literals handed to this file's
     * functions, here and in other files of the program, and records on the
     * module node the member names called on a receiver the
     * checker could not type (`any`, an untyped parameter in JavaScript).
     * Such a call has no edge, and a method by one of these names may be what
     * it reaches, so the core reports that method as only possibly dead.
     */
    finish() {
        this.tables.finish();
        this.frameworks.finish();
        if (this.untypedCalls.size === 0) return;
        this.accumulator.nodesById.get(
            this.moduleId,
        ).attributes.unresolved_member_calls = [...this.untypedCalls].sort();
    }

    enter(node) {
        return isDeclaration(node)
            ? this.declarations.declaration(node)
            : false;
    }

    handle(node) {
        if (ts.isImportDeclaration(node)) this.modules.importDeclaration(node);
        if (ts.isExportDeclaration(node)) this.modules.exportDeclaration(node);
        if (ts.isImportEqualsDeclaration(node)) this.modules.importEquals(node);
        if (ts.isPropertyAssignment(node))
            this.dynamicImports.entryPointsProperty(node);
        if (ts.isVariableDeclaration(node)) {
            this.application.variable(node);
            this.dynamicImports.dynamicImportBindings(node);
        }
        if (ts.isNewExpression(node)) this.references.newExpression(node);
        if (ts.isCallExpression(node)) this.references.callExpression(node);
        if (ts.isArrayLiteralExpression(node)) this.launches.array(node);
        if (ts.isTypeReferenceNode(node)) this.references.typeReference(node);
        if (ts.isIdentifier(node)) this.references.valueReference(node);
        if (ts.isElementAccessExpression(node)) this.tables.lookup(node);
        if (ts.isBindingElement(node) && ts.isObjectBindingPattern(node.parent))
            this.references.destructuredMember(node);
    }

    leave(pushed) {
        if (pushed) this.container.pop();
    }

    /** The module a specifier names; see {@link ModuleTargets#moduleTarget}. */
    moduleTarget(specifier, location) {
        return this.modules.moduleTarget(specifier, location);
    }

    /** The file a path names; see {@link ModuleTargets#sourceFileNamed}. */
    sourceFileNamed(specifier, suffixes) {
        return this.modules.sourceFileNamed(specifier, suffixes);
    }

    /** The project module a specifier names; see {@link ModuleTargets#internalModuleTarget}. */
    internalModuleTarget(location) {
        return this.modules.internalModuleTarget(location);
    }

    /** The declaration a call reaches; see {@link CallReferences#callTarget}. */
    callTarget(node, signature) {
        return this.references.callTarget(node, signature);
    }

    typeNodeReference(node) {
        const type = this.checker.getTypeFromTypeNode(node);
        return this.symbolReference(type.aliasSymbol ?? type.symbol, "class");
    }

    symbolReference(input, hint = "class", value = false) {
        const symbol = unalias(this.checker, input);
        const inProject = (item) =>
            relativeInside(this.root, item.getSourceFile().fileName) !== null;
        // A type and a value may share a name and so one symbol. Read as a
        // value (called, constructed, referenced), it is the value's
        // declaration, whichever of the two came first.
        const declaration =
            (value
                ? symbol?.declarations?.find(
                      (item) => inProject(item) && !isTypeOnlyDeclaration(item),
                  )
                : undefined) ?? symbol?.declarations?.find(inProject);
        if (!declaration) {
            const name = externalName(this.checker, input, symbol);
            return name === null ? null : reference(`external_${hint}`, name);
        }
        const relative = relativeInside(
            this.root,
            declaration.getSourceFile().fileName,
        );
        if (relative === null || belowNodeModules(relative)) {
            const name = externalName(this.checker, input, symbol);
            return name === null ? null : reference(`external_${hint}`, name);
        }
        // Declared by a `.d.ts` beside the `.js` that runs: the use is the
        // implementation's (see declaration-implementations.js).
        const implementation = implementationOf(
            declaration.getSourceFile(),
            this.project.sourceFileAt,
        );
        const implemented =
            implementation === null
                ? null
                : implementationSymbol(
                      this.checker,
                      declaration,
                      implementation,
                  );
        if (implemented) return this.symbolReference(implemented, hint, value);
        // A call resolves to the arrow or function expression itself; the
        // node is the module-level binding it initialises.
        const binding = functionBindingOf(declaration);
        if (binding !== null)
            return reference(
                "function",
                canonicalForDeclaration(binding, relative),
            );
        // Declared in this project, but not as anything `declaration()` emits:
        // a type parameter, an inline `{ ... }` type, an arrow bound inside a
        // function. The name built for it would match no node, and the core
        // turns a dangling edge into an external component that is neither
        // external nor a component.
        if (!isDeclaration(declaration)) return null;
        const kind = declarationKind(declaration, hint);
        const canonical = canonicalForDeclaration(declaration, relative);
        return reference(kind, canonical);
    }

    /**
     * What an imported name reaches when its import resolved to a
     * declaration file that leaves it out, but the JavaScript beside that
     * file declares it; null otherwise (see importedImplementation).
     */
    implementationReference(location, hint) {
        const symbol = importedImplementation(
            this.checker,
            location,
            this.project.sourceFileAt,
        );
        return symbol === null
            ? null
            : this.symbolReference(symbol, hint, true);
    }

    currentSource() {
        return this.container.at(-1)?.id ?? this.moduleId;
    }

    /** Add a node; false when it is a declaration past the file's own text. */
    addNode(
        id,
        kind,
        canonicalName,
        displayName,
        node,
        attributes = {},
        origin = "ast",
    ) {
        return this.accumulator.addNode(
            id,
            kind,
            canonicalName,
            displayName,
            node,
            attributes,
            origin,
        );
    }

    addEdge(
        kind,
        source,
        target,
        node,
        attributes = {},
        origin = "ast",
        confidence = "certain",
    ) {
        this.accumulator.addEdge(
            kind,
            source,
            target,
            node,
            attributes,
            origin,
            confidence,
        );
    }
}
function evidence(sourceFile, relative, node) {
    const start =
        sourceFile.getLineAndCharacterOfPosition(node.getStart(sourceFile))
            .line + 1;
    const end =
        sourceFile.getLineAndCharacterOfPosition(node.getEnd()).line + 1;
    return {
        path: relative,
        start_line: start,
        end_line: Math.max(start, end),
    };
}
