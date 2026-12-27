//! The types a closure handed to a call is called with, when the callee's
//! declaration states them: `walk.annotate(|this, name| this.record(name))`
//! beside `fn annotate(&mut self, f: impl FnOnce(&mut Self, &str))` types
//! `this` as the impl's type.

use std::collections::BTreeMap;

use syn::visit::Visit;

use super::declarations::ClosureInputs;
use super::receivers::strip_place;
use super::state::Calls;
use super::types::ALTERNATIVE_MARK;
use crate::resolve::ident_name;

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
            .members
            .closure_inputs(&self.walk.types, &callee)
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
            .and_then(|callee| self.walk.members.closure_inputs(&self.walk.types, &callee))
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
