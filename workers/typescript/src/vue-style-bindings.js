/**
 * Vue `<style>` blocks' `v-bind()` calls. Vue compiles
 * `height: v-bind(svgHeightPx)` into a CSS variable the component sets from
 * `svgHeightPx`, so a script binding is read there: the virtual source
 * writes each expression back where it stands, framed as `;(expression)`,
 * and the blocks count as template ranges whose names are used.
 */

const STYLE_OPEN = /<style\b[^>]*>/gi;
const STYLE_CLOSE = /<\/style\s*>/gi;
const BINDING = /\bv-bind\(\s*(?:(["'])([^"'\r\n]*)\1|([^)"'\r\n]*))\s*\)/g;

/**
 * The content range of each top-level `<style>` block of a Vue component,
 * or none for another dialect. A block that is never closed is no block.
 *
 * @returns {Array<[number, number]>}
 */
export function styleRanges(text, dialect) {
    if (dialect !== "vue") return [];
    const ranges = [];
    STYLE_OPEN.lastIndex = 0;
    let open;
    while ((open = STYLE_OPEN.exec(text)) !== null) {
        const start = open.index + open[0].length;
        STYLE_CLOSE.lastIndex = start;
        const close = STYLE_CLOSE.exec(text);
        if (close === null) break;
        ranges.push([start, close.index]);
        STYLE_OPEN.lastIndex = close.index + close[0].length;
    }
    return ranges;
}

/**
 * Where each `v-bind()` expression of a Vue component's styles is written
 * back: the arguments placeFramed takes after its writer. The frame is `;(`
 * over `d(` and `)` over the closing parenthesis, or over the closing quote
 * of a quoted argument (`v-bind('theme.color')`), whose expression is what
 * the quotes hold.
 *
 * @returns {Array<[number, number, number, string, number, string]>}
 */
export function styleBindings(text, dialect) {
    const frames = [];
    for (const [start, end] of styleRanges(text, dialect)) {
        BINDING.lastIndex = start;
        let match;
        while ((match = BINDING.exec(text)) !== null) {
            const callEnd = match.index + match[0].length;
            if (callEnd > end) break;
            const paren = match.index + "v-bind".length;
            const quote = match[1];
            const expression = quote === undefined ? match[3] : match[2];
            const exprStart = text.indexOf(expression, paren + 1);
            const exprEnd = exprStart + expression.length;
            const closeAt =
                quote === undefined
                    ? callEnd - 1
                    : text.indexOf(quote, exprEnd);
            frames.push([exprStart, exprEnd, paren - 1, ";(", closeAt, ")"]);
        }
    }
    return frames;
}
