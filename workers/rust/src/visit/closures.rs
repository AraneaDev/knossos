//! The types a closure handed to a call is called with, when the callee's
//! declaration states them: `walk.annotate(|this, name| this.record(name))`
//! beside `fn annotate(&mut self, f: impl FnOnce(&mut Self, &str))` types
//! `this` as the impl's type.

use std::collections::BTreeMap;

use syn::visit::Visit;
use syn::Type;

use super::declarations::ClosureInputs;
use super::receivers::strip_place;
use super::state::{Calls, Walk};
use super::types::{pointee, ALTERNATIVE_MARK};
use crate::resolve::ident_name;

impl Walk<'_> {
    /// Record the closure parameters of the function or method at
    /// `canonical` (see [`ClosureInputs`]), read under the signature's type
    /// parameters and with `Self` as the impl's type. One that states none
    /// is recorded too, empty, so that another declaration of the path (a
    /// `cfg` variant, here or in another file) that states some is seen to
    /// disagree. A second declaration at the same path, `declared` already,
    /// with other ones leaves the path taking no one closure.
    pub(super) fn record_closures(
        &mut self,
        container: &str,
        canonical: &str,
        signature: &syn::Signature,
        declared: bool,
    ) {
        let closures: ClosureInputs = signature
            .inputs
            .iter()
            .enumerate()
            .filter_map(|(position, input)| match input {
                syn::FnArg::Typed(typed) => {
                    Some((position, self.closure_bound(container, &typed.ty)?))
                }
                syn::FnArg::Receiver(_) => None,
            })
            .collect();
        let earlier = declared
            .then(|| self.function_closures.get(canonical).cloned())
            .flatten();
        let recorded = match earlier {
            Some(earlier) if earlier.as_ref() != Some(&closures) => None,
            _ => Some(closures),
        };
        self.function_closures
            .insert(canonical.to_owned(), recorded);
    }

    /// The inputs of the `Fn`, `FnMut` or `FnOnce` bound a parameter's type
    /// states, seen through `&` and `Box`: `impl Fn(..)`, `dyn Fn(..)`, or a
    /// type parameter bounded by one (`F: Fn(..)`, inline or in a `where`
    /// clause). None when none of its inputs names a type the walk can state.
    fn closure_bound(&self, container: &str, ty: &Type) -> Option<Vec<Option<String>>> {
        let bounds: Vec<&syn::Path> = match ty {
            Type::Reference(reference) => return self.closure_bound(container, &reference.elem),
            Type::Paren(inner) => return self.closure_bound(container, &inner.elem),
            Type::ImplTrait(implemented) => trait_bounds(&implemented.bounds),
            Type::TraitObject(object) => trait_bounds(&object.bounds),
            Type::Path(path) if path.qself.is_none() => {
                if let Some(inner) = pointee(&path.path) {
                    return self.closure_bound(container, inner);
                }
                let name = path.path.get_ident().map(ident_name)?;
                self.type_params.get(&name)?.iter().collect()
            }
            _ => return None,
        };
        let inputs = bounds.into_iter().find_map(|bound| {
            let last = bound.segments.last()?;
            let syn::PathArguments::Parenthesized(arguments) = &last.arguments else {
                return None;
            };
            matches!(ident_name(&last.ident).as_str(), "Fn" | "FnMut" | "FnOnce")
                .then_some(arguments)
        })?;
        let stated: Vec<Option<String>> = inputs
            .inputs
            .iter()
            .map(|input| self.receiver_type(container, &input.ty))
            .collect();

        stated.iter().any(Option::is_some).then_some(stated)
    }

    /// The closure parameters of the function or method at `callee`: from
    /// this file when it declares it, else from the declaration index, each
    /// type placed as this file names it (see [`Walk::placed`]). A path a
    /// `use` re-exports is looked up where the item is declared.
    pub(super) fn closure_inputs(&self, callee: &str) -> Option<ClosureInputs> {
        // A path this file declares answers for itself, closures or none.
        if self.function_returns.contains_key(callee) {
            return self.function_closures.get(callee)?.clone();
        }
        let placed = self.names.project.exported(callee.to_owned());
        let declared = match self.names.project.declarations.closures_of(callee) {
            Some(declared) => declared,
            None if placed == callee => return None,
            None if self.function_returns.contains_key(&placed) => {
                return self.function_closures.get(&placed)?.clone();
            }
            None => self.names.project.declarations.closures_of(&placed)?,
        };

        Some(
            declared
                .into_iter()
                .map(|(position, inputs)| {
                    let inputs = inputs
                        .iter()
                        .map(|input| input.as_deref().and_then(|input| self.placed(input)))
                        .collect();
                    (position, inputs)
                })
                .collect(),
        )
    }
}

impl Calls<'_, '_> {
    /// The closures a method call hands on, by argument position, each with
    /// the types it is called with: what an iterator or `Option` adapter
    /// yields (see [`Calls::closure_argument`]), or what the method's
    /// declaration states, on a receiver of type `owner`. The receiver is
    /// the method's first input, so argument `i` is input `i + 1`.
    pub(super) fn method_closures(
        &self,
        call: &syn::ExprMethodCall,
        owner: Option<&str>,
    ) -> ClosureInputs {
        if let Some((position, element)) = self.closure_argument(call) {
            return BTreeMap::from([(position, vec![Some(element)])]);
        }
        // Of `cfg` alternatives, no one method's declaration is the callee's.
        let Some(owner) = owner.filter(|owner| !owner.contains(ALTERNATIVE_MARK)) else {
            return BTreeMap::new();
        };
        let callee = format!("{owner}::{}", ident_name(&call.method));
        self.walk
            .closure_inputs(&callee)
            .unwrap_or_default()
            .into_iter()
            .filter_map(|(position, inputs)| Some((position.checked_sub(1)?, inputs)))
            .collect()
    }

    /// The closures a call through a path (`over(|w, i| ..)`,
    /// `Walk::each(walk, |this, _| ..)`) hands on, by argument position, as
    /// the callee's declaration states them.
    pub(super) fn call_closures(&self, path: &syn::ExprPath) -> ClosureInputs {
        self.called_function(path)
            .and_then(|callee| self.walk.closure_inputs(&callee))
            .unwrap_or_default()
    }

    /// Walk a call's arguments, each closure among them (seen through `&`)
    /// with the types `closures` gives its parameters.
    pub(super) fn visit_arguments<'e>(
        &mut self,
        arguments: impl IntoIterator<Item = &'e syn::Expr>,
        closures: &ClosureInputs,
    ) {
        for (position, argument) in arguments.into_iter().enumerate() {
            if matches!(strip_place(argument), syn::Expr::Closure(_)) {
                self.closure_inputs = closures.get(&position).cloned();
            }
            self.visit_expr(argument);
            self.closure_inputs = None;
        }
    }
}

/// The trait each bound of a `dyn` or `impl` type names.
fn trait_bounds(
    bounds: &syn::punctuated::Punctuated<syn::TypeParamBound, syn::Token![+]>,
) -> Vec<&syn::Path> {
    bounds
        .iter()
        .filter_map(|bound| match bound {
            syn::TypeParamBound::Trait(bound) => Some(&bound.path),
            _ => None,
        })
        .collect()
}
