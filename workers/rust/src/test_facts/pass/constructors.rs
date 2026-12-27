//! The doubles an expression makes: each framework's constructors, and
//! mockall's context calls and defaults.

use syn::spanned::Spanned;

use super::body::Body;
use super::found::Doubles;
use crate::test_facts::frameworks::{faux, galvanic, mock_derive, mockers, mockiato, mry};
use crate::test_facts::handles::start;
use crate::test_facts::mockall::{self, MockCall};

/// The double `expr` makes when it is a constructor or a mockall
/// context call.
pub(super) fn constructed<'p>(
    body: &Body<'p>,
    doubles: &mut Doubles,
    expr: &syn::Expr,
) -> Option<usize> {
    let context = body.site.frameworks;
    let container = body.site.container;
    let (made, at) = match expr {
        syn::Expr::Call(call) => {
            if let Some(kind) = body.classify(&call.func) {
                return mockall_constructed(body, doubles, expr, call, kind);
            }
            let syn::Expr::Path(func) = call.func.as_ref() else {
                return None;
            };
            if !body.visible(&func.path) {
                return None;
            }
            let made = faux::constructed(context, container, call)
                .or_else(|| mockiato::constructed(context, container, call))
                .or_else(|| mock_derive::constructed(context, container, call))
                .or_else(|| mry::constructed(context, container, expr))?;
            (made, start(&call.func))
        }
        syn::Expr::MethodCall(call) => (
            mockers::constructed(context, container, call)?,
            start(&call.method),
        ),
        syn::Expr::Macro(mac) if body.visible(&mac.mac.path) => (
            galvanic::constructed(context, container, &mac.mac)
                .or_else(|| mry::constructed(context, container, expr))?,
            start(&mac.mac.path),
        ),
        syn::Expr::Struct(literal) if body.visible(&literal.path) => (
            mry::constructed(context, container, expr)?,
            start(&literal.path),
        ),
        _ => return None,
    };
    let index = doubles.make(body, expr.span(), made);
    doubles.found.handles.made.insert(at, index);
    Some(index)
}

/// The double a mockall constructor or context call `call` makes.
fn mockall_constructed<'p>(
    body: &Body<'p>,
    doubles: &mut Doubles,
    expr: &syn::Expr,
    call: &syn::ExprCall,
    kind: MockCall<'p>,
) -> Option<usize> {
    let index = match kind {
        MockCall::Constructor(mock, generated) => {
            doubles.make_mockall(body, expr, &mock, generated)
        }
        MockCall::Context(mock, generated, member) => {
            let index = doubles.make_mockall(body, expr, &mock, generated);
            let line = call.func.span().start().line;
            doubles.found.doubles[index].member(&member, "context", line);
            index
        }
        MockCall::Static(..) => return None,
    };
    doubles.found.handles.made.insert(start(&call.func), index);
    Some(index)
}

/// The double a `let NAME: MockS = Default::default();` makes.
pub(super) fn defaulted<'p>(
    body: &Body<'p>,
    doubles: &mut Doubles,
    local: &syn::Local,
    init: &syn::Expr,
) -> Option<usize> {
    let path = mockall::defaulted(local, init)?;
    let (mock, generated) = body.resolve(path)?;
    Some(doubles.make_mockall(body, init, &mock, generated))
}
