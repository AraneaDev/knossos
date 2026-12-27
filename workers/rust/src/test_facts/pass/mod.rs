//! One function's doubles and what it does with them (Decisions 3, 4 and
//! 9): every framework's, in one walk of the body, so each handle's
//! defeats are read the same way whatever made it.
//!
//! A double is made by a constructor ([`super::mockall`],
//! [`super::frameworks`]) or, for a function a test mocks, by its
//! configuration; a hand-written fake's doubles are the file's, and a local
//! bound to a value of the fake is a handle of them ([`super::fakes`]).
//! The pass reads each configuration chain on a handle, the calls on it and
//! the hand-ons of it, and the writes the code may not show
//! ([`Handles`]).

use std::collections::BTreeMap;

use syn::spanned::Spanned;
use syn::visit::Visit;

use super::doubles::DoubleFact;
use super::fakes::Fake;
use super::frameworks::{mock_derive, mocktopus, mry, FrameworkContext};
use super::generated::MockResolver;
use super::handles::{handle_name, receiver_handle, start, Handles};
use super::macros::Frozen;
use super::syntax::{strip_parens, BodyNames};
use super::trait_rivals::TraitRivals;
use crate::resolve::ident_name;

mod body;
mod chains;
mod constructors;
mod fake_handles;
mod found;
mod visit;

use body::Body;
use fake_handles::Fakes;
use found::Doubles;

/// What one function's pass found.
#[derive(Debug, Default)]
pub(super) struct FunctionDoubles {
    /// Its doubles, in source order.
    pub(super) doubles: Vec<DoubleFact>,
    /// What it does with them.
    pub(super) handles: Handles,
    /// Each `times` assertion: its line and its double.
    pub(super) times: Vec<(usize, String)>,
    /// The calls on and hand-ons of each fake's handles, by the fake's
    /// canonical path.
    pub(super) fake_invocations: BTreeMap<String, usize>,
}

/// Where one function sits and what it is.
pub(super) struct Site<'s> {
    /// The file's project-relative path.
    pub(super) relative: &'s str,
    /// The module the function is declared in.
    pub(super) container: &'s str,
    /// The case's canonical name, none for a helper.
    pub(super) test_case: Option<String>,
    /// Which macros are the standard ones.
    pub(super) frozen: &'s Frozen<'s>,
    /// The file's framework names.
    pub(super) frameworks: &'s FrameworkContext<'s>,
    /// The file's fakes.
    pub(super) fakes: &'s [Fake],
    /// What else may take a call on the file's mocks.
    pub(super) trait_rivals: &'s TraitRivals<'s>,
}

/// The doubles of one function, with its signature and body.
pub(super) fn function_doubles(
    signature: &syn::Signature,
    block: &syn::Block,
    site: &Site<'_>,
    resolver: &MockResolver<'_>,
) -> FunctionDoubles {
    let top_level = block
        .stmts
        .iter()
        .filter_map(|statement| match statement {
            syn::Stmt::Expr(expr, _) => chain_start(expr),
            _ => None,
        })
        .collect();
    let mut hidden = BodyNames::default();
    hidden.visit_block(block);
    let body = Body {
        site,
        resolver,
        hidden: hidden.0,
    };
    let mut doubles = Doubles::new(top_level);
    let fakes = Fakes::bind(&body, &mut doubles);
    let mut pass = Pass {
        body,
        doubles,
        fakes,
        statics: Vec::new(),
        path_calls: Vec::new(),
        static_made: BTreeMap::new(),
    };
    pass.visit_signature(signature);
    pass.visit_block(block);
    pass.finish()
}

/// Where a top-level statement's configuration chain starts: its innermost
/// method call on a plain name, or the macro a chain is made on
/// (`faux::when!(…)`).
fn chain_start(expr: &syn::Expr) -> Option<(usize, usize)> {
    let syn::Expr::MethodCall(outer) = strip_parens(expr) else {
        return None;
    };
    let mut call = outer;
    while let syn::Expr::MethodCall(inner) = strip_parens(&call.receiver) {
        call = inner;
    }
    match strip_parens(&call.receiver) {
        syn::Expr::Macro(mac) => Some(start(&mac.mac.path)),
        receiver => receiver_handle(receiver).map(|_| start(&call.method)),
    }
}

/// The visitor over one function.
struct Pass<'p> {
    /// Where the function is and what its body names.
    body: Body<'p>,
    /// The doubles found so far.
    doubles: Doubles,
    /// The file's fakes the function may use.
    fakes: Fakes<'p>,
    /// Each static call on a mockall mock: where it starts, the mock and
    /// the member.
    statics: Vec<((usize, usize), String, String)>,
    /// The path of every path call the function makes, written out.
    path_calls: Vec<String>,
    /// Each static mock made, by mock and member.
    static_made: BTreeMap<(String, String), usize>,
}

impl Pass<'_> {
    /// Visit what the constructor `expr` is handed: its arguments, its
    /// receiver, its fields or its macro's tokens, never the constructor's
    /// own path.
    fn visit_made_arguments(&mut self, expr: &syn::Expr) {
        match expr {
            syn::Expr::Call(call) => {
                for argument in &call.args {
                    self.visit_expr(argument);
                }
            }
            syn::Expr::MethodCall(call) => {
                self.visit_expr(&call.receiver);
                for argument in &call.args {
                    self.visit_expr(argument);
                }
            }
            syn::Expr::Struct(literal) => {
                for field in &literal.fields {
                    self.visit_expr(&field.expr);
                }
                if let Some(rest) = &literal.rest {
                    self.visit_expr(rest);
                }
            }
            syn::Expr::Macro(mac) => self.visit_macro(&mac.mac),
            _ => {}
        }
    }

    /// The static mock a call `call` configures, made once per function.
    pub(super) fn static_mock(&mut self, call: &syn::ExprCall) -> Option<usize> {
        let syn::Expr::Path(func) = call.func.as_ref() else {
            return None;
        };
        if !self.body.visible(&func.path) {
            return None;
        }
        let context = self.body.site.frameworks;
        let container = self.body.site.container;
        let made = mry::static_mock(context, container, call)
            .or_else(|| mock_derive::static_mock(context, container, call))?;
        let (member, _) = made.member.clone()?;
        self.doubles
            .found
            .handles
            .static_members
            .insert(member.clone());
        let key = (made.mock.clone(), member);
        if let Some(index) = self.static_made.get(&key) {
            return Some(*index);
        }
        let index = self.doubles.make(&self.body, call.span(), made);
        self.static_made.insert(key, index);
        self.doubles
            .found
            .handles
            .made
            .insert(start(&call.func), index);
        Some(index)
    }

    /// Read a chain `calls` made on a static mock's configuration `call`
    /// (`Cat::mock_meow(…).returns(…)`): identity and pins only, no handle.
    pub(super) fn static_chain(
        &mut self,
        call: &syn::ExprCall,
        calls: &[&syn::ExprMethodCall],
    ) -> bool {
        let Some(index) = self.static_mock(call) else {
            return false;
        };
        let Some((member, api)) = self.doubles.found.doubles[index]
            .members
            .first()
            .map(|member| (member.name.clone(), member.api))
        else {
            return false;
        };
        let line = call.func.span().start().line;
        self.doubles.configure(
            index,
            None,
            (member, api),
            (line, start(&call.func), line),
            calls,
            false,
        );
        for argument in &call.args {
            self.visit_expr(argument);
        }
        true
    }

    /// Make the double of `f.mock_safe(…)` (or `mock_raw`), a mocked
    /// function's, when `node` is one.
    pub(super) fn mocked_function(&mut self, node: &syn::ExprMethodCall) -> bool {
        let syn::Expr::Path(receiver) = node.receiver.as_ref() else {
            return false;
        };
        let local = handle_name(receiver)
            .is_some_and(|name| self.doubles.found.handles.bound.contains_key(&name));
        if local || !self.body.visible(&receiver.path) {
            return false;
        }
        let Some((made, pins)) = mocktopus::made(node) else {
            return false;
        };
        let index = self.doubles.make(&self.body, node.span(), made);
        if let Some(member) = self.doubles.found.doubles[index].members.first_mut() {
            member.returns.extend(pins);
        }
        self.doubles
            .found
            .handles
            .made
            .insert(start(receiver), index);
        let span = node.span();
        self.doubles
            .found
            .handles
            .config_lines
            .push((span.start().line, span.end().line));
        for argument in &node.args {
            self.visit_expr(argument);
        }
        true
    }

    /// Read a `let` that binds a value of a fake, or else any `let`.
    pub(super) fn visit_fake_local(&mut self, node: &syn::Local) {
        let value = node
            .init
            .as_ref()
            .filter(|init| init.diverge.is_none())
            .and_then(|init| self.fakes.value(&init.expr));
        let Some((fake, first)) = value else {
            syn::visit::visit_local(self, node);
            return;
        };
        let pattern = match &node.pat {
            syn::Pat::Type(typed) => typed.pat.as_ref(),
            other => other,
        };
        // The type a binding of the value is annotated with names the
        // fake, but hands nothing on.
        self.visit_pat(pattern);
        match pattern {
            syn::Pat::Ident(ident) if ident.by_ref.is_none() && ident.subpat.is_none() => {
                self.doubles
                    .bind_fake(&ident_name(&ident.ident), fake, first);
            }
            // Bound to no one name: handed on.
            _ => self.doubles.invoke(first),
        }
        if let Some(init) = &node.init {
            self.visit_made_arguments(&init.expr);
        }
    }

    /// Settle the static calls and the fakes, and hand over.
    fn finish(mut self) -> FunctionDoubles {
        self.doubles.settle_trait_rivals(&self.body);
        for (at, mock, member) in std::mem::take(&mut self.statics) {
            let context = self.doubles.found.doubles.iter().position(|double| {
                double.members.first().is_some_and(|first| {
                    first.api == "context" && first.name == member && double.mock == mock
                })
            });
            if let Some(index) = context {
                self.doubles.invoke(index);
            }
            self.doubles.found.handles.statics.insert(at, context);
        }
        for (index, path) in std::mem::take(&mut self.doubles.invoked_by) {
            let calls = self
                .path_calls
                .iter()
                .filter(|called| **called == path)
                .count();
            if let Some(double) = self.doubles.found.doubles.get_mut(index) {
                double.invocations += calls;
            }
        }
        let fakes: Vec<DoubleFact> = self
            .doubles
            .found
            .doubles
            .drain(..self.fakes.slots.len())
            .collect();
        for (fake, double) in self.fakes.slots.iter().zip(fakes) {
            *self
                .doubles
                .found
                .fake_invocations
                .entry(fake.clone())
                .or_default() += double.invocations;
        }
        self.doubles.found
    }
}
