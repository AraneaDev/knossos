import { createHash } from "node:crypto";
const limit =
    /rate.?limit|quota|usage limit|hit (?:your|the) limit|out of extra usage|\b429\b/i;
export function quota(output) {
    let failed = output.exitCode > 0,
        success = false;
    for (const line of output.lines) {
        let event;
        try {
            event = JSON.parse(line);
        } catch {
            continue;
        }
        if (
            (event?.type === "rate_limit_event" &&
                event.rate_limit_info?.status === "rejected") ||
            (event?.type === "result" && event.api_error_status === 429) ||
            (event?.type === "assistant" &&
                ["rate_limit", "rate_limit_error", "quota_exceeded"].includes(
                    event.error,
                ))
        )
            return true;
        if (event?.type !== "result") continue;
        if (event.subtype === "success" && !event.is_error) {
            success = true;
            continue;
        }
        if (failed || event.is_error || /^error/.test(event.subtype)) {
            failed = true;
            if (
                limit.test(
                    [
                        event.result,
                        event.terminal_reason,
                        event.subtype,
                        event.errors,
                    ].join(" "),
                )
            )
                return true;
        }
    }
    return !success && failed && limit.test(output.stderr ?? "");
}

function errorResult(result) {
    return (
        result?.is_error ||
        result?.isError ||
        result?.error ||
        result?.success === false ||
        result?.ok === false ||
        ["error", "failed", "failure"].includes(result?.status)
    );
}
function usefulText(value) {
    if (
        typeof value !== "string" ||
        !value.trim() ||
        /^\s*(?:(?:mcp |tool )?error\b|failed\b|permission denied\b|<tool_use_error>)/i.test(
            value,
        )
    )
        return false;
    let data;
    try {
        data = JSON.parse(value);
    } catch {
        return true;
    }
    if (typeof data === "string") return !!data.trim();
    return (
        !!data &&
        typeof data === "object" &&
        Object.keys(data).length > 0 &&
        !errorResult(data) &&
        (!Array.isArray(data) ||
            data.every(
                (item) =>
                    item &&
                    typeof item === "object" &&
                    Object.keys(item).length &&
                    !errorResult(item),
            ))
    );
}
function evidence(block) {
    if (errorResult(block)) return false;
    const { content } = block;
    return Array.isArray(content)
        ? content.length > 0 &&
              content.every(
                  (part) =>
                      part?.type === "text" &&
                      !errorResult(part) &&
                      usefulText(part.text),
              )
        : usefulText(content);
}

// Check the entire stream, including late or asynchronous calls. A server
// registration alone and list_projects alone cannot prove graph use.
export function checkedTrace(
    events,
    init,
    {
        model,
        project,
        subscription,
        effort,
        boundSnapshot,
        optionalBound = false,
        traceOnly = false,
    },
) {
    const expectedTool = traceOnly
        ? "mcp__knossos__trace_callers"
        : "mcp__knossos__inspect_change";
    if (
        optionalBound &&
        (!project ||
            !boundSnapshot ||
            init.mcp_servers?.length !== 1 ||
            init.mcp_servers[0]?.name !== "knossos" ||
            init.mcp_servers[0].status !== "connected" ||
            !init.tools?.includes(expectedTool))
    )
        return null;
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
                const bound = graph && boundSnapshot !== undefined;
                if (
                    graph &&
                    (!project ||
                        (bound
                            ? !boundSnapshot ||
                              block.name !== expectedTool ||
                              Object.hasOwn(block.input, "project_id")
                            : scoped && block.input.project_id !== project))
                )
                    return null;
                requests.set(block.id, {
                    done: false,
                    bound,
                    relevant: project
                        ? scoped || (optionalBound && !graph)
                        : !graph,
                });
            } else if (block.type === "tool_result") {
                const request = requests.get(block.tool_use_id);
                if (e.type !== "user" || !request || request.done) return null;
                request.done = true;
                if (request.bound) {
                    if (
                        optionalBound &&
                        (errorResult(e.tool_use_result) || !evidence(block))
                    )
                        return null;
                    const raw = Array.isArray(block.content)
                        ? block.content[0]?.text
                        : block.content;
                    try {
                        const body = JSON.parse(raw);
                        if (
                            body?.project_id !== project ||
                            body.snapshot_id !== boundSnapshot ||
                            !(
                                body.callers?.state ||
                                (!traceOnly && body.tests?.state)
                            )
                        )
                            return null;
                    } catch {
                        return null;
                    }
                }
                if (
                    request.relevant &&
                    !errorResult(e.tool_use_result) &&
                    evidence(block)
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
