//! The names a `let` or a pattern binds, typed against the value it matches.

use std::collections::{BTreeMap, BTreeSet};

use syn::visit::Visit;

use super::cfg::cfg_predicate;
use super::locals::Bindings;
use super::receivers::{Scope, Values};
use super::types::{element_of, tuple_elements, unwrapped};
use crate::resolve::ident_name;

impl Bindings {
    /// The types of expressions, as the names are bound now.
    pub(super) fn values<'v, 'a>(&'v self, scope: Scope<'v, 'a>) -> Values<'v, 'a> {
        Values {
            scope,
            bindings: self,
        }
    }

    /// Bind what a `let` binds, its initializer walked already: it runs
    /// before the binding exists, so `let p = p.clone()` resolves its
    /// receiver through the old `p`.
    pub(super) fn bind_local(&mut self, scope: Scope<'_, '_>, node: &syn::Local) {
        let (ident, annotation) = match &node.pat {
            syn::Pat::Ident(ident) if ident.subpat.is_none() => (ident_name(&ident.ident), None),
            syn::Pat::Type(typed) => match typed.pat.as_ref() {
                syn::Pat::Ident(ident) if ident.subpat.is_none() => {
                    (ident_name(&ident.ident), Some(typed.ty.as_ref()))
                }
                _ => {
                    self.bind_pattern(scope, &node.pat);
                    return;
                }
            },
            // `let Some(store) = open(root) else { .. };`, `let Index { store, .. } = x;`
            pattern => {
                let held = node
                    .init
                    .as_ref()
                    .and_then(|init| self.values(scope).receiver_owner(&init.expr));
                self.bind_against(scope, pattern, held);
                if let (syn::Pat::Tuple(names), Some(init)) = (pattern, &node.init) {
                    self.bind_tuple(scope, names, &init.expr);
                }
                return;
            }
        };
        let stated = match annotation {
            Some(ty) => scope.types.receiver_type(scope.container, ty),
            None => node
                .init
                .as_ref()
                .and_then(|init| self.values(scope).value_type(&init.expr)),
        };
        // A rebinding of unknown type shadows the old one, so its type is forgotten.
        match stated {
            Some(target) => {
                self.receivers.insert(ident, target);
            }
            None => {
                self.receivers.remove(&ident);
            }
        }
    }

    /// Bind each name of a tuple pattern to the type of the matching
    /// element of a tuple initializer: `let (grid, trie) = (self.grid, t);`.
    pub(super) fn bind_tuple(
        &mut self,
        scope: Scope<'_, '_>,
        names: &syn::PatTuple,
        init: &syn::Expr,
    ) {
        let syn::Expr::Tuple(values) = init else {
            return;
        };
        if names.elems.len() != values.elems.len() {
            return;
        }
        for (name, value) in names.elems.iter().zip(&values.elems) {
            let syn::Pat::Ident(ident) = name else {
                continue;
            };
            if ident.subpat.is_some() {
                continue;
            }
            if let Some(target) = self.values(scope).value_type(value) {
                self.receivers.insert(ident_name(&ident.ident), target);
            }
        }
    }

    /// The bindings a struct pattern makes (`let Index { store, .. } = x;`,
    /// `Shape::Circle { radius }`), each field's pattern bound against the
    /// type the struct's or variant's declaration states for it.
    pub(super) fn bind_struct(&mut self, scope: Scope<'_, '_>, pattern: &syn::PatStruct) {
        let owner = self.pattern_owner(scope, pattern.qself.as_ref(), &pattern.path);
        for field in &pattern.fields {
            let stated = match (&owner, &field.member) {
                (Some(owner), syn::Member::Named(member)) => {
                    scope
                        .members
                        .field_type(scope.types, owner, &ident_name(member))
                }
                (Some(owner), syn::Member::Unnamed(index)) => {
                    scope
                        .members
                        .field_type(scope.types, owner, &index.index.to_string())
                }
                _ => None,
            };
            self.bind_against(scope, &field.pat, stated);
        }
    }

    /// The bindings a tuple struct or tuple variant pattern makes: `Some(x)`
    /// or `Ok(x)` against an `Option` or a `Result` of known type binds what
    /// it holds, and any other path its declared fields, by position.
    pub(super) fn bind_tuple_struct(
        &mut self,
        scope: Scope<'_, '_>,
        pattern: &syn::PatTupleStruct,
        held: Option<String>,
    ) {
        let last = pattern
            .path
            .segments
            .last()
            .map(|segment| ident_name(&segment.ident))
            .unwrap_or_default();
        if pattern.qself.is_none() && matches!(last.as_str(), "Some" | "Ok" | "Err" | "None") {
            let value = match last.as_str() {
                "Some" | "Ok" => held.as_deref().and_then(unwrapped).map(str::to_owned),
                _ => None,
            };
            for (position, element) in pattern.elems.iter().enumerate() {
                self.bind_against(
                    scope,
                    element,
                    if position == 0 { value.clone() } else { None },
                );
            }
            return;
        }
        let owner = self.pattern_owner(scope, pattern.qself.as_ref(), &pattern.path);
        for (position, element) in pattern.elems.iter().enumerate() {
            let stated = owner.as_ref().and_then(|owner| {
                scope
                    .members
                    .field_type(scope.types, owner, &position.to_string())
            });
            self.bind_against(scope, element, stated);
        }
    }

    /// The struct or variant a pattern's path names, when it resolves.
    pub(super) fn pattern_owner(
        &self,
        scope: Scope<'_, '_>,
        qself: Option<&syn::QSelf>,
        path: &syn::Path,
    ) -> Option<String> {
        if qself.is_some() {
            return None;
        }
        scope
            .types
            .names
            .resolve_path(scope.container, path)
            .map(|(target, _)| target)
    }

    /// Every name a pattern binds, as a new binding: typed where the pattern
    /// states its type (a struct pattern's fields, `name: Type`), forgotten
    /// otherwise, so an outer binding of the same name lends it no type.
    /// The alternatives of an or-pattern keep only the types they agree on.
    pub(super) fn bind_pattern(&mut self, scope: Scope<'_, '_>, pattern: &syn::Pat) {
        self.bind_against(scope, pattern, None);
    }

    /// Bind a pattern matched against a value of type `held`, when that is
    /// known: a plain name takes it, `Some(x)` or `Ok(x)` what an `Option`
    /// or a `Result` holds, a slice pattern the element, a tuple pattern
    /// each element of a tuple. What the pattern
    /// itself states (a struct's fields, `name: Type`) is taken over it.
    pub(super) fn bind_against(
        &mut self,
        scope: Scope<'_, '_>,
        pattern: &syn::Pat,
        held: Option<String>,
    ) {
        match pattern {
            syn::Pat::Ident(ident) => {
                let name = ident_name(&ident.ident);
                match &held {
                    Some(target) => {
                        self.receivers.insert(name, target.clone());
                    }
                    None => {
                        self.receivers.remove(&name);
                    }
                }
                if let Some((_, inner)) = &ident.subpat {
                    self.bind_against(scope, inner, held);
                }
            }
            syn::Pat::Type(typed) => {
                let stated = scope.types.receiver_type(scope.container, &typed.ty);
                self.bind_against(scope, &typed.pat, stated);
            }
            syn::Pat::Struct(inner) => self.bind_struct(scope, inner),
            // `(key, shadows)` against a tuple of known types binds each
            // element, when the pattern has as many as the tuple.
            syn::Pat::Tuple(inner) => {
                let elements = held
                    .as_deref()
                    .and_then(tuple_elements)
                    .filter(|elements| elements.len() == inner.elems.len())
                    .unwrap_or_default();
                for (position, element) in inner.elems.iter().enumerate() {
                    self.bind_against(scope, element, elements.get(position).cloned().flatten());
                }
            }
            syn::Pat::TupleStruct(inner) => self.bind_tuple_struct(scope, inner, held),
            syn::Pat::Slice(inner) => {
                let element = held.as_deref().and_then(element_of).map(str::to_owned);
                for item in &inner.elems {
                    // `rest @ ..` is the rest of the slice, not one element.
                    let rest = matches!(
                        item,
                        syn::Pat::Ident(ident)
                            if matches!(ident.subpat.as_ref().map(|(_, p)| p.as_ref()), Some(syn::Pat::Rest(_)))
                    );
                    let bound = if rest { held.clone() } else { element.clone() };
                    self.bind_against(scope, item, bound);
                }
            }
            syn::Pat::Reference(inner) => self.bind_against(scope, &inner.pat, held),
            syn::Pat::Paren(inner) => self.bind_against(scope, &inner.pat, held),
            // A match arm's guard wraps the arm's pattern; the guard binds nothing.
            syn::Pat::Guard(inner) => self.bind_against(scope, &inner.pat, held),
            syn::Pat::Or(inner) => {
                let before = self.receivers.clone();
                let mut agreed: Option<BTreeMap<String, String>> = None;
                for case in &inner.cases {
                    self.receivers = before.clone();
                    self.bind_against(scope, case, held.clone());
                    agreed = Some(match agreed {
                        None => self.receivers.clone(),
                        Some(known) => known
                            .into_iter()
                            .filter(|(name, target)| self.receivers.get(name) == Some(target))
                            .collect(),
                    });
                }
                if let Some(agreed) = agreed {
                    self.receivers = agreed;
                }
            }
            _ => {}
        }
    }
}

/// How many statements from the first are `let`s binding the same name,
/// each under a `cfg` of its own and no two under the same one: the `cfg`
/// alternatives of one binding, of which one is compiled. Fewer than two is
/// no alternative.
pub(super) fn cfg_alternatives(statements: &[syn::Stmt]) -> usize {
    let binding = |statement: &syn::Stmt| -> Option<(String, String)> {
        let syn::Stmt::Local(local) = statement else {
            return None;
        };
        let name = match &local.pat {
            syn::Pat::Ident(ident) if ident.subpat.is_none() => ident_name(&ident.ident),
            syn::Pat::Type(typed) => match typed.pat.as_ref() {
                syn::Pat::Ident(ident) if ident.subpat.is_none() => ident_name(&ident.ident),
                _ => return None,
            },
            _ => return None,
        };
        Some((name, cfg_predicate(&local.attrs)?))
    };
    let Some((name, first)) = statements.first().and_then(binding) else {
        return 0;
    };
    let mut seen = vec![first];
    for statement in &statements[1..] {
        match binding(statement) {
            Some((next, predicate)) if next == name && !seen.contains(&predicate) => {
                seen.push(predicate);
            }
            _ => break,
        }
    }
    seen.len()
}

/// Every name `signature` and `block` bind, whatever the pattern it is in,
/// those of a function inside the block included: the same walk reads it.
pub(super) fn bound_names(signature: &syn::Signature, block: &syn::Block) -> BTreeSet<String> {
    struct Bound(BTreeSet<String>);
    impl<'ast> Visit<'ast> for Bound {
        fn visit_pat_ident(&mut self, node: &'ast syn::PatIdent) {
            self.0.insert(ident_name(&node.ident));
            syn::visit::visit_pat_ident(self, node);
        }
    }
    let mut bound = Bound(BTreeSet::new());
    bound.visit_signature(signature);
    bound.visit_block(block);
    bound.0
}
