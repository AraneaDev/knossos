//! A `Vec` bound with no stated type (`let mut v = Vec::new();`), typed by
//! the one `push` that fills it. Rust gives a `Vec` one element type, so
//! when the source states the type of the value pushed, that is the type
//! of every element: what iterating or indexing the `Vec` gives after it.

use syn::visit::Visit;

use super::receivers::receiver_name;
use super::state::Calls;
use super::types::{tuple_type, ELEMENT_MARK};
use crate::resolve::ident_name;

/// Leads the placeholder that stands among the receivers for a binding
/// awaiting its `push`; no receiver type starts with it.
const PUSH_MARK: char = '~';

/// What the `push` a binding awaits has told of its element so far.
pub(super) enum Pushed {
    /// The `push` has not been walked yet.
    Awaiting,
    /// The `Vec`'s type, its element as the `push` states it.
    Holds(String),
    /// The `push` states no type, or a replay of it another.
    Unknown,
}

impl Calls<'_, '_> {
    /// After `statement`, a `let` binding one name, with no type, to an
    /// empty `Vec::new()`, `Vec::with_capacity(..)` or `vec![]`: when the
    /// statements after it in its block `push` to that name exactly once,
    /// and bind no other value to it, the binding awaits that `push`.
    pub(super) fn await_push(&mut self, statement: &syn::Stmt, rest: &[syn::Stmt]) {
        let syn::Stmt::Local(local) = statement else {
            return;
        };
        let syn::Pat::Ident(ident) = &local.pat else {
            return;
        };
        let Some(init) = &local.init else {
            return;
        };
        if ident.subpat.is_some() || ident.by_ref.is_some() || !is_empty_vec(&init.expr) {
            return;
        }
        let name = ident_name(&ident.ident);
        if self.receivers.contains_key(&name) || !pushed_once(rest, &name) {
            return;
        }
        let marker = format!("{PUSH_MARK}{}", self.pushed.len());
        self.pushed.insert(marker.clone(), Pushed::Awaiting);
        self.receivers.insert(name, marker);
    }

    /// At `v.push(value)` where `v` awaits it: the `Vec` holds what the
    /// source states `value` to be, from here on in every scope `v` is
    /// seen in, or stays untyped when it states nothing.
    pub(super) fn note_push(&mut self, call: &syn::ExprMethodCall) {
        if call.method != "push" || call.args.len() != 1 || call.turbofish.is_some() {
            return;
        }
        let Some(marker) = receiver_name(&call.receiver)
            .and_then(|name| self.receivers.get(&name))
            .filter(|bound| bound.starts_with(PUSH_MARK))
            .cloned()
        else {
            return;
        };
        let held = self
            .pushed_type(&call.args[0])
            .map(|element| format!("{ELEMENT_MARK}{element}"));
        let next = match (self.pushed.get(&marker), held) {
            (Some(Pushed::Awaiting), Some(held)) => Pushed::Holds(held),
            (Some(Pushed::Holds(known)), Some(held)) if *known == held => Pushed::Holds(held),
            _ => Pushed::Unknown,
        };
        self.pushed.insert(marker, next);
    }

    /// The type a local's binding holds: what the source states, or for a
    /// `Vec` awaiting its `push`, what that `push` gave it, once walked.
    pub(super) fn bound_type(&self, name: &str) -> Option<String> {
        let bound = self.receivers.get(name)?;
        if !bound.starts_with(PUSH_MARK) {
            return Some(bound.clone());
        }
        match self.pushed.get(bound)? {
            Pushed::Holds(held) => Some(held.clone()),
            Pushed::Awaiting | Pushed::Unknown => None,
        }
    }

    /// The stated type of a pushed value, a tuple's element by element.
    fn pushed_type(&self, value: &syn::Expr) -> Option<String> {
        match value {
            syn::Expr::Tuple(tuple) => {
                let elements: Vec<Option<String>> = tuple
                    .elems
                    .iter()
                    .map(|element| self.value_type(element))
                    .collect();
                tuple_type(&elements)
            }
            other => self.value_type(other),
        }
    }
}

/// Whether an initializer is an empty `Vec` whose type is not written:
/// `Vec::new()`, `Vec::with_capacity(n)` or `vec![]`, however `Vec` is
/// qualified.
fn is_empty_vec(expression: &syn::Expr) -> bool {
    match expression {
        syn::Expr::Call(call) => {
            let syn::Expr::Path(path) = call.func.as_ref() else {
                return false;
            };
            let segments: Vec<&syn::PathSegment> = path.path.segments.iter().collect();
            let [.., owner, function] = segments.as_slice() else {
                return false;
            };
            let arity = match ident_name(&function.ident).as_str() {
                "new" => 0,
                "with_capacity" => 1,
                _ => return false,
            };
            path.qself.is_none()
                && owner.ident == "Vec"
                && owner.arguments.is_none()
                && function.arguments.is_none()
                && call.args.len() == arity
        }
        syn::Expr::Macro(invocation) => {
            invocation.mac.path.is_ident("vec") && invocation.mac.tokens.is_empty()
        }
        _ => false,
    }
}

/// Whether `statements` call `name.push(..)` exactly once and bind nothing
/// else to `name`: no `let`, parameter or pattern of that name, nor a macro
/// whose tokens name it and might. A nested item cannot see the binding.
fn pushed_once(statements: &[syn::Stmt], name: &str) -> bool {
    let mut search = PushSearch {
        name,
        pushes: 0,
        rebound: false,
    };
    for statement in statements {
        search.visit_stmt(statement);
    }

    search.pushes == 1 && !search.rebound
}

/// Counts the `push` calls on one name, and notes any other binding of it.
struct PushSearch<'n> {
    /// The binding's name.
    name: &'n str,
    /// How many `name.push(..)` calls were met.
    pushes: usize,
    /// Whether a pattern or a macro may bind the name anew.
    rebound: bool,
}

impl Visit<'_> for PushSearch<'_> {
    fn visit_expr_method_call(&mut self, node: &syn::ExprMethodCall) {
        if node.method == "push" && receiver_name(&node.receiver).as_deref() == Some(self.name) {
            self.pushes += 1;
        }
        syn::visit::visit_expr_method_call(self, node);
    }

    fn visit_pat_ident(&mut self, node: &syn::PatIdent) {
        if node.ident == self.name {
            self.rebound = true;
        }
        syn::visit::visit_pat_ident(self, node);
    }

    fn visit_macro(&mut self, node: &syn::Macro) {
        if names(node.tokens.clone(), self.name) {
            self.rebound = true;
        }
    }

    fn visit_item(&mut self, _: &syn::Item) {}
}

/// Whether a token stream, its groups included, holds the identifier `name`.
fn names(tokens: proc_macro2::TokenStream, name: &str) -> bool {
    tokens.into_iter().any(|token| match token {
        proc_macro2::TokenTree::Ident(ident) => ident == name,
        proc_macro2::TokenTree::Group(group) => names(group.stream(), name),
        _ => false,
    })
}
