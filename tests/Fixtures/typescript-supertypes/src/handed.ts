import { Node as Block } from "absent-editor";
import * as editor from "@absent/editor";
import { define } from "./options";
import { local } from "@/missing";
import { gone } from "src/gone";
import { linked } from "absent-linked";
import { sibling } from "@absent/core";
import { unlisted } from "@mixed/unlisted";
import { build } from "absent-workspace";
import { defineComponent } from "vue";

export const callout = Block.create({
    addCommands() {
        return { setCallout() {} };
    },
    storage: { parse: { setup() {} } },
});

sibling({ alongWithEditor() {} });

export const list = editor.lists.configure({ inline: true }).extend({ render() {} });

export const own = local({ kept() {} });

export function shadowed(Block: { create(options: unknown): void }) {
    Block.create({ stray() {} });
}

// The project's own code, which may leave a function uncalled.
gone({ unresolved() {} });
linked({ linkedOwn() {} });
build({ workspaceOwn() {} });
unlisted({ mixedScope() {} });
// A component's methods are for its own template to call.
defineComponent({ methods: { method() {} } });

(Block as any)!["create"]({ cast() {} } as never);
Block.create(held ? { chosen() {} } : { ...{ spread() {} } });

const held = { alone() {} };
export const passed = Block.create(held);
export { define };
