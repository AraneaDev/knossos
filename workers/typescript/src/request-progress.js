import { OWNER_KEY_PREFIX } from "./file-facts.js";
import { normalize } from "./project-paths.js";

/** The shortest gap between two reports, so a large request does not flood the core. */
export const PROGRESS_INTERVAL_MS = 250;

/**
 * How far one scan request got, for the core's parse count: how many of the
 * requested files have been type-checked, and how many have had their facts
 * collected. The worker answers a request only once all of it is done, since a
 * contribution's reads are final only then, so for a large program these
 * reports are all the core hears between the request and its answers.
 *
 * A file checked or collected by two programs counts once. Reports go out at
 * most every {@link PROGRESS_INTERVAL_MS}, and always when the last requested
 * file is checked or collected.
 */
export class RequestProgress {
    #requested;
    #checked = new Set();
    #collected = new Set();
    #report;
    #now;
    #last = -Infinity;

    /**
     * @param {unknown} files the request's `files`
     * @param {((counts: {checked: number, collected: number}) => void) | undefined} report
     * @param {() => number} [now] milliseconds; a test stands in
     */
    constructor(files, report, now = Date.now) {
        this.#requested = new Set(
            (Array.isArray(files) ? files : [])
                .filter((file) => typeof file === "string")
                .map((file) => normalize(file)),
        );
        this.#report = report;
        this.#now = now;
    }

    /**
     * Notes that the file at `relative` (null for one outside the root) is type-checked.
     *
     * @param {string | null} relative
     */
    checked(relative) {
        this.#note(this.#checked, relative);
    }

    /**
     * Notes that a contribution's facts are collected, and hands it back.
     *
     * @template {{owner_key: string}} T
     * @param {T} contribution
     * @returns {T}
     */
    collected(contribution) {
        this.#note(
            this.#collected,
            contribution.owner_key.slice(OWNER_KEY_PREFIX.length),
        );
        return contribution;
    }

    /**
     * @param {Set<string>} seen
     * @param {string | null} relative
     */
    #note(seen, relative) {
        if (relative === null || seen.has(relative)) return;
        if (!this.#requested.has(relative)) return;
        seen.add(relative);
        const now = this.#now();
        const last = seen.size === this.#requested.size;
        if (this.#report === undefined) return;
        if (!last && now - this.#last < PROGRESS_INTERVAL_MS) return;
        this.#last = now;
        this.#report({
            checked: this.#checked.size,
            collected: this.#collected.size,
        });
    }
}
