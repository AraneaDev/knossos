//! What the body of one function names: the mocks and macros of its module,
//! unless the body itself declares something of that name.

use std::collections::BTreeSet;

use super::Site;
use crate::resolve::ident_name;
use crate::test_facts::generated::MockResolver;
use crate::test_facts::mockall::{self, MockCall};
use crate::visit::GeneratedMock;

/// One function's place, and the names its body hides.
pub(super) struct Body<'p> {
    /// Where the function is.
    pub(super) site: &'p Site<'p>,
    /// Resolves the mock types it names.
    pub(super) resolver: &'p MockResolver<'p>,
    /// Every name an item or `use` in the body declares: it hides a
    /// generated mock or a fake of that name (a local `struct MockClock`).
    pub(super) hidden: BTreeSet<String>,
}

impl<'p> Body<'p> {
    /// Whether the body leaves `path`'s first name to the module: no item
    /// or `use` of the body declares it.
    pub(super) fn visible(&self, path: &syn::Path) -> bool {
        path.leading_colon.is_some()
            || path
                .segments
                .first()
                .is_some_and(|head| !self.hidden.contains(&ident_name(&head.ident)))
    }

    /// The mockall mock `path` names, unless the body declares its first
    /// name.
    pub(super) fn resolve(&self, path: &syn::Path) -> Option<(String, &'p GeneratedMock)> {
        if !self.visible(path) {
            return None;
        }
        self.resolver.resolve(self.site.container, path)
    }

    /// What a mockall path call `func` is.
    pub(super) fn classify(&self, func: &syn::Expr) -> Option<MockCall<'p>> {
        mockall::classify(func, &|path| self.resolve(path))
    }
}
