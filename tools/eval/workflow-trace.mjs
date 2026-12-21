import { createHash } from "node:crypto";
export function quota(output) {
    if (
        /rate.?limit|quota|usage limit|hit (?:your|the) limit|out of extra usage|\b429\b/i.test(
            output.stderr ?? "",
        )
    )
        return true;
    return output.lines.some((line) => {
        let event;
        try {
            event = JSON.parse(line);
        } catch {
            return false;
        }
        return (
            (event.type === "rate_limit_event" &&
                event.rate_limit_info?.status === "rejected") ||
            (event.type === "result" &&
                (event.api_error_status === 429 ||
                    /rate.?limit|quota|usage limit|hit (?:your|the) limit|out of extra usage|\b429\b/i.test(
                        [
                            event.result,
                            event.terminal_reason,
                            event.subtype,
                            event.errors,
                        ].join(" "),
                    ))) ||
            (event.type === "assistant" &&
                /rate.?limit|quota/.test(event.error))
        );
    });
}

// Check the entire stream, including late or asynchronous calls. A server
// registration alone and list_projects alone cannot prove graph use.
export function checkedTrace(
    events,
    init,
    { model, project, subscription, effort },
) {
    const requests = new Map();
    let used = false;
    const session = init.session_id;
    if (
        !session ||
        typeof session !== "string" ||
        events.at(-1)?.type !== "result" ||
        init.plugins.length ||
        (init.tools && new Set(init.tools).size !== init.tools.length) ||
        init.skills?.length ||
        (init.effort && init.effort !== effort) ||
        (subscription && init.apiKeySource !== "none")
    )
        return null;
    let started = false;
    for (const e of events) {
        if (
            (e.session_id && e.session_id !== session) ||
            e.parent_tool_use_id ||
            (e.type === "system" && /task|hook|async/.test(e.subtype)) ||
            e.type === "task_started" ||
            e.type === "tool_use_summary" ||
            (e.type === "tool_progress" && !requests.has(e.tool_use_id)) ||
            e.type === "stream_event" ||
            e.type === "tool_use"
        )
            return null;
        if (e === init) started = true;
        if (e.type === "assistant" && e.message?.model !== model) return null;
        if (
            e.type === "result" &&
            e.modelUsage &&
            Object.keys(e.modelUsage).some((m) => m !== model)
        )
            return null;
        for (const block of e.message?.content ?? []) {
            if (block.type === "tool_use") {
                if (
                    !started ||
                    e.type !== "assistant" ||
                    !block.id ||
                    requests.has(block.id) ||
                    !block.input ||
                    block.input.run_in_background
                )
                    return null;
                const graph = block.name.startsWith("mcp__knossos__");
                const scoped =
                    graph && block.name !== "mcp__knossos__list_projects";
                if (
                    graph &&
                    (!project || (scoped && block.input.project_id !== project))
                )
                    return null;
                requests.set(block.id, {
                    done: false,
                    relevant: project ? scoped : !graph,
                });
            } else if (block.type === "tool_result") {
                const request = requests.get(block.tool_use_id);
                if (e.type !== "user" || !request || request.done) return null;
                request.done = true;
                if (
                    request.relevant &&
                    !block.is_error &&
                    block.content?.length
                )
                    used = true;
            } else if (
                !["text", "thinking", "redacted_thinking", "image"].includes(
                    block.type,
                )
            )
                return null;
        }
    }
    if (!used || [...requests.values()].some((r) => !r.done)) return null;
    return createHash("sha256").update(session).digest("hex");
}
