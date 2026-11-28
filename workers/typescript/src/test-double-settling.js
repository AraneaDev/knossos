/**
 * Whether what a pin hands back has the shape the member's declared return
 * can hold, whatever value it settles to: a promise, from `mockResolvedValue`
 * or `mockRejectedValue`, for a member that returns none (GS-15 (5)), or the
 * object the member is called on, from `mockReturnThis()`, for one that does
 * not return it (GS-15 (6)).
 *
 * Only a return type that surely refuses the shape is judged. A type that is
 * or may be a thenable (one with a `then`, a custom thenable among them),
 * `object`, `{}`, a weak type, `any`, `unknown`, and one that still holds a
 * type parameter (`this` among them) are never held to it. A `void` member
 * ignores what it is handed, so a pin there breaks nothing at run time and
 * rests on no declared side, as PHP's `willReturnSelf()` on `void` does.
 */

import ts from "typescript";

/** Pinning APIs that hand back a promise, whatever it settles to. */
export const PROMISE_APIS = new Set([
    "mockResolvedValue",
    "mockResolvedValueOnce",
    "mockRejectedValue",
    "mockRejectedValueOnce",
]);

/** The pinning API that hands back the object the member is called on. */
export const SELF_API = "mockReturnThis";

/** What a promise offers that a plain object may also declare. */
const PROMISE_NAMES = new Set(["then", "catch", "finally"]);

/** Types that hold no promise and hand back none of their own. */
const PLAIN_FLAGS =
    ts.TypeFlags.StringLike |
    ts.TypeFlags.NumberLike |
    ts.TypeFlags.BooleanLike |
    ts.TypeFlags.BigIntLike |
    ts.TypeFlags.ESSymbolLike |
    ts.TypeFlags.Null;

/** Types whose member ignores what it hands back. */
const VOID_FLAGS = ts.TypeFlags.Void | ts.TypeFlags.Undefined;

/**
 * The verdict on a pin whose shape the declared return refuses, or null
 * when the shape is not this module's to judge: `{assignable: false, typed,
 * promise_on_sync?}`, `typed` false for a `void` member or an undeclared
 * return. `declared` is `{type, typed}` as `declaredReturn` reads it, `owner`
 * the named type of the object the member is called on.
 */
export function shapeVerdict(checker, api, declared, owner, generic) {
    if (PROMISE_APIS.has(api)) {
        const refusal = refusesPromise(checker, declared.type, generic);
        return refusal === null
            ? null
            : {
                  assignable: false,
                  typed: declared.typed && refusal === "refuses",
                  promise_on_sync: true,
              };
    }
    if (api !== SELF_API) return null;
    if (
        unjudged(declared.type) ||
        generic(declared.type) ||
        thenable(checker, declared.type)
    )
        return { assignable: "unknown", typed: false };
    if (checker.isTypeAssignableTo(owner.type, declared.type))
        return { assignable: true, typed: declared.typed };
    return {
        assignable: false,
        typed: declared.typed && !onlyVoid(declared.type),
    };
}

/**
 * Whether a return type refuses every promise: "refuses", "void" when each
 * of its parts is `void` or `undefined`, or null when it may hold one or
 * cannot be told.
 */
function refusesPromise(checker, type, generic) {
    const parts = type.isUnion() ? type.types : [type];
    if (generic(type)) return null;
    for (const part of parts) {
        if (!refuses(checker, part)) return null;
    }
    return onlyVoid(type) ? "void" : "refuses";
}

/** Whether one part of a return type surely holds no promise. */
function refuses(checker, part) {
    if (unjudged(part)) return false;
    if (part.flags & (PLAIN_FLAGS | VOID_FLAGS)) return true;
    if (!(part.flags & (ts.TypeFlags.Object | ts.TypeFlags.Intersection)))
        return false;
    if (checker.getPropertyOfType(part, "then") !== undefined) return false;
    if (
        part.getCallSignatures().length > 0 ||
        part.getConstructSignatures().length > 0
    )
        return true;
    // A promise has every name it does not declare optional; one required
    // name a promise lacks is what it cannot offer.
    return checker.getPropertiesOfType(part).some(
        (property) =>
            !(property.flags & ts.SymbolFlags.Optional) &&
            !PROMISE_NAMES.has(property.getName()) &&
            // A well-known symbol (`Symbol.toStringTag`) a promise may have.
            !property.getName().startsWith("__@"),
    );
}

/** Whether any part of a type has a `then`: a promise or a custom thenable, never judged. */
function thenable(checker, type) {
    const parts = type.isUnion() ? type.types : [type];
    return parts.some(
        (part) =>
            (part.flags & (ts.TypeFlags.Object | ts.TypeFlags.Intersection)) !==
                0 && checker.getPropertyOfType(part, "then") !== undefined,
    );
}

/** `any`, `unknown`, `never` and `object` say nothing about what a member hands back. */
function unjudged(type) {
    return (
        (type.flags &
            (ts.TypeFlags.AnyOrUnknown |
                ts.TypeFlags.Never |
                ts.TypeFlags.NonPrimitive)) !==
        0
    );
}

/** Whether every part of a type is `void` or `undefined`. */
function onlyVoid(type) {
    const parts = type.isUnion() ? type.types : [type];
    return parts.every((part) => (part.flags & VOID_FLAGS) !== 0);
}
