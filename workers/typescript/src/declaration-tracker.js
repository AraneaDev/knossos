/**
 * The checker, noting the source file of every declaration behind a symbol,
 * type or signature it answers with, so a requested file is attributed the
 * files its facts were resolved against. `files` is replaced per file.
 */
export function declarationTracker(checker) {
    const tracker = { files: new Set() };
    const wrapped = new Map();
    tracker.checker = new Proxy(checker, {
        get(target, property) {
            const value = target[property];
            if (typeof value !== "function") return value;
            let wrapper = wrapped.get(property);
            if (wrapper === undefined) {
                wrapper = (...args) => {
                    const answer = value.apply(target, args);
                    noteDeclarationFiles(answer, tracker.files);
                    return answer;
                };
                wrapped.set(property, wrapper);
            }
            return wrapper;
        },
    });
    return tracker;
}

/** Add the files declaring what a checker answer names. */
function noteDeclarationFiles(answer, files) {
    if (answer === null || typeof answer !== "object") return;
    if (Array.isArray(answer)) {
        for (const item of answer) noteDeclarationFiles(item, files);
        return;
    }
    const symbols = [
        answer.escapedName === undefined ? undefined : answer,
        answer.symbol,
        answer.aliasSymbol,
    ];
    const declarations = symbols.flatMap(
        (symbol) => symbol?.declarations ?? [],
    );
    if (answer.declaration !== undefined) declarations.push(answer.declaration);
    for (const declaration of declarations) {
        // A synthesized declaration hangs off no file.
        const file = declaration?.getSourceFile?.();
        if (file !== undefined) files.add(file);
    }
}
