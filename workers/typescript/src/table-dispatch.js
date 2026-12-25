import ts from "typescript";
import {
    callableKind,
    containerDeclaration,
    referenceableDeclaration,
    unalias,
} from "./declaration-kinds.js";
import {
    holderOf,
    isFunctionAssignment,
    unwrapExpression,
} from "./typescript-fact-utils.js";

/**
 * Calls that reach a function through a table or hand it an object literal.
 *
 * `handlers[data.type](step, ctx)` picks a function out of an object literal
 * by a key only the run time knows, and `run(step, { tape })` into a function
 * that destructures `{ tape }` without a type leaves `tape` untyped inside it.
 * In both cases the checker resolves nothing, so the functions in the table
 * and the methods called on `tape` read as unused.
 */
export class TableDispatch {
    /**
     * @param {import("./language-fact-collector.js").TypeScriptLanguageFactCollector} context
     *     The file's collector, whose checker, nodes and edges these are.
     */
    constructor(context) {
        this.context = context;
        // Each use of a destructured binding (a method call on it, a call of
        // it, or a read handing it on), to the edge kind it makes and, for
        // each node reference of the function it is in, the members the call
        // sites' values give the binding there.
        this.inferred = new Map();
    }

    /**
     * `handlers[data.type]` references each function the table holds, as
     * possible: the key picks one of them. A literal key, `handlers['ping']`,
     * reaches only the entry it names, certainly.
     */
    lookup(node) {
        const members = this.members(node);
        if (members === null) return;
        const source = this.context.currentSource();
        for (const { target } of members.entries) {
            if (target !== source)
                this.context.addEdge(
                    "references",
                    source,
                    target,
                    node,
                    {},
                    "ast",
                    members.computed ? "possible" : "certain",
                );
        }
    }

    /**
     * The functions `table[key]` can pick out of the object literal a
     * `const` binding (here or imported) holds, with each one's node
     * reference; null when the receiver is no such literal. A computed key
     * can pick any of them, however many the table holds.
     */
    members(node) {
        const checker = this.context.checker;
        const table = tableEntries(checker, node);
        if (table === null) return null;
        const entries = [];
        for (const { property, fn } of table.entries) {
            const target = this.context.symbolReference(
                checker.getSymbolAtLocation(property.name),
                "method",
                true,
            );
            if (target !== null) entries.push({ target, fn });
        }
        return { computed: table.computed, entries };
    }

    /**
     * `run(step, { tape })` into a function of this file that destructures
     * that argument without a type, `function run(step, { tape })`: inside it
     * `tape` is untyped, but this call says what it holds. Each method call
     * on the binding the checker cannot resolve, `tape.hold()`, is a probable
     * call of the member the argument's value has.
     */
    objectArguments(node, signature, source) {
        for (const { target, fn } of this.callees(node, signature, source))
            this.boundArguments(node, fn, target);
    }

    /**
     * The calls of other files of the program that hand a function of this
     * file an object literal to destructure, read as `objectArguments` reads
     * a call of this file. This file's facts then follow those files, so
     * each one is among its reads: an edit or a deletion there rebuilds it.
     */
    crossFileArguments() {
        const project = this.context.project;
        for (const call of project.callSitesInto?.() ?? []) {
            project.readCaller?.(call.getSourceFile());
            const signature = this.context.checker.getResolvedSignature(call);
            // Read once this file's walk is done, so a function with no node
            // of its own is known to stand for its body's container.
            for (const { target, fn } of this.callees(
                call,
                signature,
                null,
                (fn) => bodySource(this.context, fn),
            ))
                this.boundArguments(call, fn, target);
        }
    }

    /**
     * Emit the inferred calls, once every call site of the file and of the
     * other files has been read: each distinct project member a call site's
     * value gives the binding, however many call sites there are.
     */
    finish() {
        this.crossFileArguments();
        for (const [use, { kind, bySource }] of this.inferred)
            for (const [outer, targets] of bySource) {
                const source = innerSource(this.context, use, outer);
                for (const target of targets)
                    if (target !== source)
                        this.context.addEdge(
                            kind,
                            source,
                            target,
                            use,
                            { inferred_from: "call_argument" },
                            "ast",
                            "probable",
                        );
            }
        this.inferred.clear();
    }

    /** Read the object literals `node` hands `fn` of this file into its bindings. */
    boundArguments(node, fn, target) {
        if (
            fn.getSourceFile() !== this.context.sourceFile ||
            fn.body === undefined
        )
            return;
        fn.parameters.forEach((parameter, index) => {
            const argument = positionalArgument(node, index);
            if (
                !ts.isObjectBindingPattern(parameter.name) ||
                argument === undefined ||
                !ts.isObjectLiteralExpression(argument)
            )
                return;
            const untyped = untypedBinding(parameter);
            for (const element of parameter.name.elements)
                this.boundCalls(fn.body, element, argument, target, untyped);
        });
    }

    /**
     * The functions a call runs, each with its node reference; `unnamed`
     * gives the reference of a function with no node of its own.
     */
    callees(node, signature, source, unnamed = () => null) {
        const callee = unwrapExpression(node.expression);
        if (ts.isElementAccessExpression(callee))
            return this.members(callee)?.entries ?? [];
        const fn = signature?.declaration;
        if (fn === undefined || !ts.isFunctionLike(fn)) return [];
        const target = this.context.callTarget(node, signature) ?? unnamed(fn);
        return target === null || target === source ? [] : [{ target, fn }];
    }

    /**
     * The uses in `body` of the binding `element` names, whose value
     * `argument` gives: each method call on it, to the member of that value;
     * and, when no type is declared for the binding (`untyped`) and the
     * literal holds a function under that key, each call of the binding,
     * `currentPane()`, to that function, and each other read, a binding
     * handed on, as a reference of it. A function nested in `body` reads the
     * binding too, so the walk goes into it.
     */
    boundCalls(body, element, argument, source, untyped) {
        if (element.dotDotDotToken || !ts.isIdentifier(element.name)) return;
        const property = argumentProperty(element, argument);
        if (property === undefined) return;
        const type = this.argumentType(property);
        const held = untyped ? this.heldFunction(property) : null;
        const checker = this.context.checker;
        const binding = checker.getSymbolAtLocation(element.name);
        const visit = (child) => {
            if (
                type !== undefined &&
                ts.isCallExpression(child) &&
                ts.isPropertyAccessExpression(child.expression) &&
                ts.isIdentifier(child.expression.expression) &&
                checker.getSymbolAtLocation(child.expression.expression) ===
                    binding &&
                checker.getResolvedSignature(child)?.declaration === undefined
            )
                this.boundCall(child, type, source);
            else if (held !== null && readsBinding(checker, child, binding)) {
                const call = calledAt(child);
                this.note(
                    call ?? child,
                    call ? "calls" : "references",
                    source,
                    held,
                );
            }
            ts.forEachChild(child, visit);
        };
        visit(body);
    }

    /**
     * Note the probable call of `binding.method()` on a value of `type`,
     * when that member is declared in this project.
     */
    boundCall(call, type, source) {
        const member = type.getProperty(call.expression.name.text);
        const declaration = member?.declarations?.find((item) =>
            referenceableDeclaration(item),
        );
        if (!declaration) return;
        const target = this.context.symbolReference(
            member,
            callableKind(declaration),
            true,
        );
        // Only a member of this project: what a library value's method runs
        // is no question of this graph.
        if (
            target === null ||
            target === source ||
            target.startsWith("ts:external_")
        )
            return;
        this.note(call, "calls", source, target);
    }

    /** Note an inferred edge of `kind` from `source` to `target`, at `use`. */
    note(use, kind, source, target) {
        if (target === source) return;
        const entry = this.inferred.get(use) ?? { kind, bySource: new Map() };
        const targets = entry.bySource.get(source) ?? new Set();
        targets.add(target);
        entry.bySource.set(source, targets);
        this.inferred.set(use, entry);
    }

    /**
     * The node reference of the function an argument's property holds as
     * its own, `currentPane: () => id` or `close() {}`; null for a value
     * named elsewhere, `{ done }` or `{ done: finish }`, which that name
     * already references.
     */
    heldFunction(property) {
        if (
            !ts.isMethodDeclaration(property) &&
            !(
                ts.isPropertyAssignment(property) &&
                (ts.isArrowFunction(unwrapExpression(property.initializer)) ||
                    ts.isFunctionExpression(
                        unwrapExpression(property.initializer),
                    ))
            )
        )
            return null;
        const target = this.context.symbolReference(
            this.context.checker.getSymbolAtLocation(property.name),
            "method",
            true,
        );
        return target === null || target.startsWith("ts:external_")
            ? null
            : target;
    }

    /**
     * The type of the value `property` of an argument gives the binding that
     * takes it out: `{ tape }` or `{ tape: recorder() }`.
     */
    argumentType(property) {
        const checker = this.context.checker;
        if (ts.isPropertyAssignment(property))
            return checker.getTypeAtLocation(property.initializer);
        if (ts.isMethodDeclaration(property))
            return checker.getTypeAtLocation(property);
        const value = checker.getShorthandAssignmentValueSymbol(property);
        return value === undefined
            ? undefined
            : checker.getTypeOfSymbolAtLocation(value, property);
    }
}

/**
 * The property of `argument` the binding `element` takes out of it,
 * `{ tape }`, `{ tape: recorder() }` or `{ tape() {} }`; undefined when the
 * literal has none under that key.
 */
function argumentProperty(element, argument) {
    const key = element.propertyName ?? element.name;
    if (!ts.isIdentifier(key) && !ts.isStringLiteral(key)) return undefined;
    return argument.properties.find(
        (item) =>
            (ts.isShorthandPropertyAssignment(item) ||
                ts.isPropertyAssignment(item) ||
                ts.isMethodDeclaration(item)) &&
            (ts.isIdentifier(item.name) || ts.isStringLiteral(item.name)) &&
            item.name.text === key.text,
    );
}

/**
 * Whether `node` reads `binding` as a value: the name itself, outside the
 * place that declares it, or a shorthand property handing it on, `{ close }`.
 */
function readsBinding(checker, node, binding) {
    if (ts.isShorthandPropertyAssignment(node))
        return checker.getShorthandAssignmentValueSymbol(node) === binding;
    return (
        ts.isIdentifier(node) &&
        !ts.isShorthandPropertyAssignment(node.parent) &&
        !(
            ts.isPropertyAccessExpression(node.parent) &&
            node.parent.name === node
        ) &&
        !(ts.isPropertyAssignment(node.parent) && node.parent.name === node) &&
        checker.getSymbolAtLocation(node) === binding
    );
}

/** The call whose callee is this read, looking through parentheses. */
function calledAt(node) {
    let current = node;
    while (ts.isParenthesizedExpression(current.parent))
        current = current.parent;
    return ts.isCallExpression(current.parent) &&
        current.parent.expression === current
        ? current.parent
        : null;
}

/**
 * The argument a call hands the parameter at `index`, past any parentheses
 * and casts; undefined when it hands none, or when a spread comes at or
 * before it, since what the spread holds decides which parameter each later
 * argument lands in.
 */
export function positionalArgument(call, index) {
    const spread = call.arguments.findIndex((argument) =>
        ts.isSpreadElement(argument),
    );
    if (spread !== -1 && spread <= index) return undefined;
    return unwrapExpression(call.arguments[index]);
}

/**
 * Whether a parameter destructures its argument with no type declared for
 * it: no annotation, no JSDoc `@param`, and no annotation or JSDoc `@type` on
 * the binding its function is the value of (`const f: Handler = ({ a }) =>`).
 * Only such a binding is typed by what a call hands it.
 */
export function untypedBinding(parameter) {
    if (
        !ts.isObjectBindingPattern(parameter.name) ||
        parameter.type !== undefined ||
        ts.getJSDocType(parameter) !== undefined
    )
        return false;
    const holder = holderOf(parameter.parent);
    return !(
        holder !== undefined &&
        ts.isVariableDeclaration(holder) &&
        (holder.type !== undefined || ts.getJSDocType(holder) !== undefined)
    );
}

/**
 * The entries of the object literal a `const` binding (here or imported)
 * holds that `table[key]` can pick, each property with its function; null
 * when the receiver is no such literal. A literal key picks only the entry
 * it names.
 */
export function tableEntries(checker, node) {
    const symbol = unalias(
        checker,
        checker.getSymbolAtLocation(node.expression),
    );
    const binding = symbol?.declarations?.find(
        (item) => ts.isVariableDeclaration(item) && item.initializer,
    );
    const table =
        binding === undefined
            ? undefined
            : unwrapExpression(binding.initializer);
    if (table === undefined || !ts.isObjectLiteralExpression(table))
        return null;
    const key = unwrapExpression(node.argumentExpression);
    const named =
        ts.isStringLiteralLike(key) || ts.isNumericLiteral(key)
            ? key.text
            : undefined;
    const entries = [];
    for (const property of table.properties) {
        const fn = tableFunction(property);
        if (fn === undefined) continue;
        if (named !== undefined && property.name.text !== named) continue;
        entries.push({ property, fn });
    }
    return { computed: named === undefined, entries };
}

/**
 * The function a table entry holds: `ping: (message) => ...` in a module's
 * table, or a method, `async hold(step, ctx) { ... }`.
 */
function tableFunction(property) {
    if (isFunctionAssignment(property))
        return unwrapExpression(property.initializer);
    if (
        ts.isMethodDeclaration(property) &&
        (ts.isIdentifier(property.name) || ts.isStringLiteral(property.name))
    )
        return property;
    return undefined;
}

/**
 * The node the calls in `node` are attributed to once the file's walk is
 * done: its nearest enclosing container's, else the module's. A function
 * with no node of its own, `module.exports = function ({ tape }) {}`,
 * stands for that.
 */
function bodySource(context, node) {
    for (let at = node.parent; at !== undefined; at = at.parent) {
        const id = context.declaredIds.get(at);
        if (id !== undefined && containerDeclaration(at)) return id;
    }
    return context.moduleId;
}

/**
 * The node an inferred use is attributed to: the nearest enclosing container
 * with a node of its own, a function nested in the callee (`function
 * toggleSearch() { currentPane(); }`) or the callee itself; `outer`, the
 * callee's reference, when none has one.
 */
function innerSource(context, use, outer) {
    for (let at = use.parent; at !== undefined; at = at.parent) {
        const id = context.declaredIds.get(at);
        if (id !== undefined && containerDeclaration(at)) return id;
    }
    return outer;
}
