//! A crate root's `fn main`: what the runtime invokes when it starts the
//! program, which nothing in the source calls.

use super::state::Walk;
use crate::facts::reference;

impl Walk<'_> {
    /// Mark the crate-root `main` at `canonical`, declared in `container`.
    ///
    /// Nothing calls or imports it, so without the executable mark the
    /// whole entry point reads as dead code. Only this one is what a Cargo
    /// example, test or bench runs: a `main` in an inline `mod` is an
    /// ordinary function. In a crate Cargo builds into a program, the root
    /// module runs it: a test that launches the binary reaches the root
    /// module, and what `main` calls only through that edge.
    pub(super) fn root_main(
        &mut self,
        container: &str,
        container_kind: &str,
        canonical: &str,
        span: proc_macro2::Span,
    ) {
        self.facts.mark_executable();
        self.facts
            .node_attribute(canonical, "root_main", serde_json::Value::Bool(true));
        if self.layout.is_executable_root(&self.relative) {
            self.facts.edge(
                "calls",
                &reference(container_kind, container),
                &reference("function", canonical),
                "certain",
                span,
            );
        }
    }
}
