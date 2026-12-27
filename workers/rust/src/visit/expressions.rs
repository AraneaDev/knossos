//! What an expression is by its shape alone: a place, a constructor, a call
//! that opens or keeps an `Option`, and what a method call dispatches to.

use super::types::{is_tuple, pointee_of, ELEMENT_MARK, POINTER_MARK, WRAP_MARK};
use crate::resolve::ident_name;

/// The type a method call on a receiver of type `owner` resolves through:
/// the type itself, or for a smart pointer what it holds, unless the
/// pointer provides the method itself (`a.clone()` clones the `Arc`). Such
/// a call is left untyped rather than guessed, and so is a call on a
/// collection, whose methods are its own and not its element's, or on a
/// tuple.
pub(super) fn dispatch(owner: &str, method: &str) -> Option<String> {
    let held = pointee_of(owner);
    if held.starts_with(ELEMENT_MARK) || held.starts_with(WRAP_MARK) || is_tuple(held) {
        return None;
    }
    let Some(held) = owner.strip_prefix(POINTER_MARK) else {
        return Some(owner.to_owned());
    };
    let pointer_own = matches!(
        method,
        "as_mut"
            | "as_ptr"
            | "as_ref"
            | "borrow"
            | "borrow_mut"
            | "clone"
            | "deref"
            | "deref_mut"
            | "downgrade"
            | "get_mut"
            | "into_inner"
            | "into_pin"
            | "into_raw"
            | "leak"
            | "make_mut"
            | "ptr_eq"
            | "strong_count"
            | "to_owned"
            | "try_unwrap"
            | "type_id"
            | "unwrap_or_clone"
            | "weak_count"
    );

    (!pointer_own).then(|| held.to_owned())
}

/// Whether a method call opens an `Option` or a `Result` to the value it
/// holds: `.unwrap()`, `.expect(..)` and the defaulting `unwrap_or*`, or a
/// `OnceCell` or a `OnceLock` (see `types::wrapped`): `.get_or_init(..)`.
pub(super) fn opens_wrapper(call: &syn::ExprMethodCall) -> bool {
    matches!(
        ident_name(&call.method).as_str(),
        "unwrap" | "expect" | "unwrap_or" | "unwrap_or_else" | "unwrap_or_default" | "get_or_init"
    )
}

/// Whether a method call on an `Option` or a `Result` returns one holding
/// the same value, borrowed, moved out or copied: `as_ref`, `as_mut`,
/// `as_deref`, `take`, `cloned` and the like, and the conversions between
/// the two (`ok_or`, `ok`, `map_err`, anyhow's `context`).
pub(super) fn keeps_wrapper(call: &syn::ExprMethodCall) -> bool {
    matches!(
        ident_name(&call.method).as_str(),
        "as_ref"
            | "as_mut"
            | "as_deref"
            | "as_deref_mut"
            | "take"
            | "cloned"
            | "copied"
            | "clone"
            | "or"
            | "or_else"
            | "filter"
            | "inspect"
            // An `Option` turned into a `Result` or back, or a `Result`
            // whose error is changed, still holds the same value.
            | "map_err"
            | "ok_or"
            | "ok_or_else"
            | "ok"
            | "context"
            | "with_context"
    )
}

/// Whether an expression names a place whose type a receiver can carry: a
/// local, a field or an element, seen through `&` and parentheses. A path
/// of more than one segment is a constant or a variant, not a copy.
pub(super) fn is_place(expression: &syn::Expr) -> bool {
    match expression {
        syn::Expr::Paren(inner) => is_place(&inner.expr),
        syn::Expr::Reference(reference) => is_place(&reference.expr),
        syn::Expr::Field(_) | syn::Expr::Index(_) => true,
        syn::Expr::Path(path) => path.qself.is_none() && path.path.get_ident().is_some(),
        _ => false,
    }
}

/// An expression seen through `&` and parentheses.
pub(super) fn strip_place(expression: &syn::Expr) -> &syn::Expr {
    match expression {
        syn::Expr::Paren(inner) => strip_place(&inner.expr),
        syn::Expr::Reference(reference) => strip_place(&reference.expr),
        other => other,
    }
}

/// The local a method call's receiver names, seen through `&` and parentheses.
pub(super) fn receiver_name(expression: &syn::Expr) -> Option<String> {
    match expression {
        syn::Expr::Paren(inner) => receiver_name(&inner.expr),
        syn::Expr::Reference(reference) => receiver_name(&reference.expr),
        syn::Expr::Path(path) if path.qself.is_none() => path.path.get_ident().map(ident_name),
        _ => None,
    }
}

/// The type a `let` initializer constructs, when the source names it: a
/// struct literal `T { .. }`, or an associated call `T::new(..)` (taken to
/// return `Self`, as constructors do), either one behind `?`, `.unwrap()`,
/// `.expect(..)` or another of the calls that open a fallible constructor's
/// `Result<Self, _>` or `Option<Self>` to the value (`.unwrap_or_else(..)`).
pub(super) fn constructed_type(expression: &syn::Expr) -> Option<syn::Path> {
    match expression {
        syn::Expr::Try(inner) => constructed_type(&inner.expr),
        syn::Expr::Paren(inner) => constructed_type(&inner.expr),
        syn::Expr::MethodCall(call)
            if matches!(
                ident_name(&call.method).as_str(),
                "unwrap" | "expect" | "unwrap_or" | "unwrap_or_else" | "unwrap_or_default"
            ) =>
        {
            constructed_type(&call.receiver)
        }
        syn::Expr::Struct(literal) if literal.qself.is_none() => Some(literal.path.clone()),
        syn::Expr::Call(call) => match call.func.as_ref() {
            syn::Expr::Path(path) if path.qself.is_none() && path.path.segments.len() >= 2 => {
                let mut owner = path.path.clone();
                owner.segments.pop();
                owner.segments.pop_punct();
                Some(owner)
            }
            _ => None,
        },
        _ => None,
    }
}
