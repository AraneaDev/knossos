import { Node as Block } from "absent-editor";
import * as editor from "@absent/editor";
import { define } from "./options";
import { local } from "@/missing";

export const callout = Block.create({
    addCommands() {
        return { setCallout() {} };
    },
    storage: { parse: { setup() {} } },
});

export const list = editor.lists.configure({ inline: true }).extend({ render() {} });

export const own = local({ kept() {} });

export function shadowed(Block: { create(options: unknown): void }) {
    Block.create({ stray() {} });
}

const held = { alone() {} };
export const passed = Block.create(held);
export { define };
