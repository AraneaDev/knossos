import ts from "typescript";
import { reference } from "./typescript-fact-utils.js";

/** Programs that run the script named after them, by basename: an argv starting with one launches that script. */
// BEGIN GENERATED worker-constants:launch_interpreters
const INTERPRETERS = new Set([
    "php",
    "node",
    "nodejs",
    "bun",
    "deno",
    "python",
    "python3",
    "ruby",
    "perl",
    "bash",
    "sh",
    "zsh",
]);
// END GENERATED worker-constants:launch_interpreters

/** Programs that run the command after them, by basename: `env A=1 node x.js` launches what `node x.js` does. */
// BEGIN GENERATED worker-constants:launch_prefixes
const PREFIXES = new Set(["env", "nice", "timeout", "exec", "nohup"]);
// END GENERATED worker-constants:launch_prefixes

/** A file name a script is run by, so a path without a directory still names a file. */
const SCRIPT = /\.(?:py|js|mjs|cjs|ts|php|rb|pl|sh)$/;

/** The child_process functions that take a program and its arguments. */
const STARTERS = new Set(["spawn", "spawnSync", "execFile", "execFileSync"]);

/** The child_process functions whose `promisify(...)` starts a process: `const run = promisify(execFile)`. */
const PROMISIFIED = new Set([...STARTERS, "exec", "execSync"]);

/** An argv word a prefix takes before the command: an option (`-i`) or an assignment (`A=1`). */
const PREFIX_WORD = /^(?:-|[A-Za-z_][A-Za-z0-9_]*=)/;

/**
 * The files the processes a file starts run: an argv array starting with an
 * interpreter (`["node", path]`) or with a path joined to a root, a
 * `spawn`/`execFile` call (or a module-scope `const` holding its
 * `promisify(...)`) whose program is an interpreter or such a path, and
 * `fork(path)`. A leading `env`, `nice`, `timeout`, `exec` or `nohup` runs
 * the command after it, and a module-scope `const` stands for its
 * initializer. Each is a speculative `launches` edge naming the file by
 * path, which the core resolves to that file's module and drops when the
 * project holds no such file; a path joined to something unknown
 * (`path.join(root, "x.php")`) is known only by its tail (`suffix`). Where
 * the process is started does not matter: the code naming what runs is what
 * a change to that file affects.
 */
export class LaunchFacts {
    /**
     * @param {import("./language-fact-collector.js").TypeScriptLanguageFactCollector} context
     *     The file's collector, whose checker, nodes and edges these are.
     */
    constructor(context) {
        this.context = context;
        // The argv arrays a starter call launched from, so the array adds no second edge.
        this.read = new WeakSet();
    }

    array(node) {
        if (this.read.has(node)) return;
        this.emit(this.launched(node.elements, false), node);
    }

    call(node) {
        const name = calleeName(node.expression);
        if (name === "fork" && node.arguments.length > 0) {
            this.emit(argvPath(this.resolved(node.arguments[0]), false), node);
            return;
        }
        const [program, args] = node.arguments;
        if (
            !this.isStarter(node.expression, name) ||
            program === undefined ||
            args === undefined ||
            !ts.isArrayLiteralExpression(args)
        )
            return;
        const launch = this.launched([program, ...args.elements], true);
        if (launch !== null) this.read.add(args);
        this.emit(launch, node);
    }

    /**
     * What an argv runs once its leading prefixes are skipped: the first path
     * after an interpreter, or the program itself when it is a path. A const
     * resolves only as a starter's argument: at the head of any other array
     * it stays unresolved, so a plain list of paths is no launch.
     */
    launched(elements, starter) {
        const values = elements.map((value, at) =>
            at === 0 && !starter ? value : this.resolved(value),
        );
        const start = afterPrefixes(values);
        const first = values[start];
        if (first === undefined) return null;
        if (!isInterpreter(first)) return argvPath(first, true);
        for (const value of values.slice(start + 1)) {
            const path = argvPath(value, false);
            if (path !== null) return path;
        }
        return null;
    }

    /** A starter by name, or a module-scope `const` holding a starter's `promisify(...)`. */
    isStarter(callee, name) {
        if (STARTERS.has(name)) return true;
        const initializer = ts.isIdentifier(callee)
            ? this.constInitializer(callee)
            : null;
        return (
            initializer !== null &&
            ts.isCallExpression(initializer) &&
            calleeName(initializer.expression) === "promisify" &&
            initializer.arguments.length === 1 &&
            PROMISIFIED.has(calleeName(initializer.arguments[0]))
        );
    }

    /** A value, or the initializer of the module-scope `const` it names. */
    resolved(value) {
        return (
            (ts.isIdentifier(value) ? this.constInitializer(value) : null) ??
            value
        );
    }

    /** The initializer of the module-scope `const` an identifier names, else null. */
    constInitializer(identifier) {
        const declarations =
            this.context.checker?.getSymbolAtLocation(identifier)
                ?.declarations ?? [];
        if (declarations.length !== 1) return null;
        const [declaration] = declarations;
        const list = declaration.parent;
        return ts.isVariableDeclaration(declaration) &&
            ts.isIdentifier(declaration.name) &&
            declaration.initializer !== undefined &&
            ts.isVariableDeclarationList(list) &&
            (list.flags & ts.NodeFlags.Const) !== 0 &&
            ts.isVariableStatement(list.parent) &&
            ts.isSourceFile(list.parent.parent)
            ? declaration.initializer
            : null;
    }

    emit(launch, node) {
        if (launch === null) return;
        this.context.addEdge(
            "launches",
            this.context.currentSource() ?? this.context.moduleId,
            reference("launched_file", launch.path),
            node,
            launch.suffix
                ? { speculative: true, suffix: true }
                : { speculative: true },
            "ast",
            "probable",
        );
    }
}

/**
 * Where the command starts once the leading prefixes are skipped: each prefix,
 * then its options and `NAME=value` words, and the duration `timeout` takes.
 */
function afterPrefixes(values) {
    let at = 0;
    for (;;) {
        const prefix = (literal(values[at]) ?? "").split("/").at(-1);
        if (!PREFIXES.has(prefix)) return at;
        at++;
        while (PREFIX_WORD.test(leading(values[at]) ?? "")) at++;
        if (prefix === "timeout") at++;
    }
}

/** A string literal's text. */
function literal(value) {
    return value !== undefined &&
        (ts.isStringLiteral(value) || ts.isNoSubstitutionTemplateLiteral(value))
        ? value.text
        : null;
}

/** The literal a value starts with: itself, or the leftmost of a concatenation. */
function leading(value) {
    while (
        value !== undefined &&
        ts.isBinaryExpression(value) &&
        value.operatorToken.kind === ts.SyntaxKind.PlusToken
    )
        value = value.left;
    return literal(value);
}

/** The name a call's callee ends with: `spawn` in `spawn(...)` and `cp.spawn(...)`. */
function calleeName(expression) {
    if (ts.isIdentifier(expression)) return expression.text;
    if (ts.isPropertyAccessExpression(expression)) return expression.name.text;
    return null;
}

/** An interpreter literal (`"node"`, `"/usr/bin/python3"`) or `process.execPath`. */
function isInterpreter(expression) {
    if (
        ts.isStringLiteral(expression) ||
        ts.isNoSubstitutionTemplateLiteral(expression)
    )
        return INTERPRETERS.has(expression.text.split("/").at(-1));
    return (
        ts.isPropertyAccessExpression(expression) &&
        ts.isIdentifier(expression.expression) &&
        expression.expression.text === "process" &&
        expression.name.text === "execPath"
    );
}

/**
 * The project-relative path an argv element names, when it reads as a path
 * to a file, and whether only its tail is known: a string literal, or the
 * literal a path is joined from (`` `${root}/bin/tool` ``, `root + "/bin/tool"`,
 * `new URL("./a.js", import.meta.url)`), or the literals a `path.join(root,
 * "a.js")` ends with, its tail when what they are joined to is unknown. A
 * program in first place must be joined to something, since a bare literal
 * there is a command looked up on PATH; an option (`--flag`) is never a path.
 */
function argvPath(value, program) {
    let text = null;
    let suffix = false;
    if (
        ts.isStringLiteral(value) ||
        ts.isNoSubstitutionTemplateLiteral(value)
    ) {
        text = program ? null : value.text;
    } else if (ts.isTemplateExpression(value)) {
        text = value.templateSpans.at(-1)?.literal.text || null;
    } else if (
        ts.isBinaryExpression(value) &&
        value.operatorToken.kind === ts.SyntaxKind.PlusToken &&
        ts.isStringLiteral(value.right)
    ) {
        text = value.right.text;
    } else if (
        ts.isCallExpression(value) &&
        ["join", "resolve"].includes(calleeName(value.expression))
    ) {
        const tail = [];
        for (const argument of [...value.arguments].reverse()) {
            if (!ts.isStringLiteral(argument)) break;
            tail.unshift(argument.text);
        }
        suffix = tail.length < value.arguments.length;
        text = tail.length > 0 && (!program || suffix) ? tail.join("/") : null;
    } else if (
        ts.isNewExpression(value) &&
        ts.isIdentifier(value.expression) &&
        value.expression.text === "URL" &&
        value.arguments?.[0] &&
        ts.isStringLiteral(value.arguments[0])
    ) {
        text = value.arguments[0].text;
    }
    if (text === null) return null;
    const path = text.replace(/^\.\//, "").replace(/^\/+/, "");
    if (
        path.startsWith("-") ||
        path.endsWith("/") ||
        /[\s=:]/.test(path) ||
        (!path.includes("/") && !SCRIPT.test(path))
    )
        return null;
    return { path, suffix };
}
