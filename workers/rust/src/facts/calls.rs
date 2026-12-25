//! Source positions for calls that can share the same line and target.

use super::{BTreeMap, Edge, Facts, Span, Value};

impl Facts {
    /// Tag only call edges whose syntax has a real source span.
    pub(super) fn call_attributes(&self, kind: &str, span: Span) -> BTreeMap<String, Value> {
        let mut attributes = BTreeMap::new();
        if kind == "calls" {
            // Span columns count characters. The byte range is file-local,
            // exclusive at the end, and empty for a synthetic call site.
            let range = span.byte_range();
            if !range.is_empty() {
                attributes.insert(
                    "_call_end".to_owned(),
                    Value::from(self.source_prefix + range.end - 1),
                );
            }
        }
        attributes
    }

    /// Keep a method's original evidence and graph id at its identifier.
    /// The closing parenthesis distinguishes the actual invocation.
    pub(crate) fn method_call(
        &mut self,
        source: &str,
        target: &str,
        node: &syn::ExprMethodCall,
        speculative: bool,
    ) {
        let mut attributes = self.call_attributes("calls", node.paren_token.span.close());
        if speculative {
            attributes.insert("speculative".to_owned(), Value::Bool(true));
        }
        let span = node.method.span();
        self.edges.push(Edge {
            kind: "calls".to_owned(),
            source: source.to_owned(),
            target: target.to_owned(),
            origin: "ast",
            confidence: self.capped("probable"),
            evidence: self.evidence(span, span),
            attributes,
        });
    }
}
