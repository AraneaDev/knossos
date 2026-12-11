/** What SvelteKit implies about a route component, for its virtual source. */

/**
 * A SvelteKit route component's `$props()`, as svelte-check types it: its
 * `data` is what the route's load returns, from the `./$types` that
 * `svelte-kit sync` generates beside it. Without it `data` was untyped, and
 * every callback on what it holds reported an implicitly `any` parameter.
 * A module-scoped `$props` shadows the global rune; where `./$types` was
 * never generated it resolves to nothing and `data` stays untyped.
 */
export function routeProps(fileName) {
    const route = /(?:^|[\\/])\+(page|layout)(?:@[^\\/]*)?\.svelte$/.exec(
        fileName,
    );
    if (route === null) return "";
    const props =
        route[1] === "page"
            ? '{ data: import("./$types").PageData; form: import("./$types").ActionData; [prop: string]: any }'
            : '{ data: import("./$types").LayoutData; [prop: string]: any }';
    // `$props.id()` is the rune's too, and the global's namespace is shadowed
    // along with its function.
    return `\nexport {};\ndeclare function $props(): ${props};\ndeclare namespace $props {\n    function id(): string;\n}\n`;
}
