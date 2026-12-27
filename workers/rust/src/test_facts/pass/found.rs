//! The doubles a function's pass has found, and the calls on and hand-ons
//! of each.

use std::collections::{BTreeMap, BTreeSet};

use syn::spanned::Spanned;

use super::body::Body;
use super::FunctionDoubles;
use crate::test_facts::doubles::DoubleFact;
use crate::test_facts::frameworks::{Framework, Made};
use crate::visit::GeneratedMock;

/// The doubles found so far, by position.
pub(super) struct Doubles {
    /// What the pass hands over.
    pub(super) found: FunctionDoubles,
    /// Where each top-level statement's configuration chain starts.
    pub(super) top_level: BTreeSet<(usize, usize)>,
    /// Each double's framework, by position.
    pub(super) kinds: Vec<Framework>,
    /// Each double of a mocked function, with the path a call of it is
    /// written as.
    pub(super) invoked_by: Vec<(usize, String)>,
    /// The traits each mock a framework makes implements, by position
    /// (`None` for one that could not be placed): a call of any member,
    /// the mock's own or a trait's, may be taken by another trait in scope
    /// (see `TraitRivals`).
    /// A hand-written fake's pins are its own rule's.
    mock_traits: BTreeMap<usize, Vec<Option<String>>>,
}

impl Doubles {
    /// No doubles yet, of a function whose top-level statements start
    /// configuration chains at `top_level`.
    pub(super) fn new(top_level: BTreeSet<(usize, usize)>) -> Self {
        Self {
            found: FunctionDoubles::default(),
            top_level,
            kinds: Vec::new(),
            invoked_by: Vec::new(),
            mock_traits: BTreeMap::new(),
        }
    }

    /// Add one double, returning its position.
    pub(super) fn add(&mut self, fact: DoubleFact, framework: Framework) -> usize {
        self.found.handles.doubles.push(fact.canonical.clone());
        self.found.doubles.push(fact);
        self.kinds.push(framework);
        self.found.doubles.len() - 1
    }

    /// Make the double `made` describes, at the construct `span`, returning
    /// its position.
    pub(super) fn make(&mut self, body: &Body<'_>, span: proc_macro2::Span, made: Made) -> usize {
        let at = span.start();
        let canonical = format!(
            "{}#double:{}:{}",
            body.site.relative,
            at.line,
            at.column + 1
        );
        // The trait a mock stands in for; a mockall mock's are the
        // generator's, set after (see `make_mockall`).
        let traits = match &made.target {
            Some(("interface", path)) => vec![Some(path.clone())],
            _ => Vec::new(),
        };
        let fact = DoubleFact {
            canonical,
            mock: made.mock,
            span,
            framework: made.framework.name(),
            pattern: made.pattern,
            target: made.target,
            target_kind: made.target_kind,
            members: Vec::new(),
            invocations: 0,
            test_case: body.site.test_case.clone(),
            module: body.site.container.to_owned(),
        };
        let index = self.add(fact, made.framework);
        self.mock_traits.insert(index, traits);
        if let Some((member, api)) = made.member {
            self.found.doubles[index].member(&member, api, at.line);
        }
        if let Some(path) = made.invoked_by {
            self.invoked_by.push((index, path));
        }
        index
    }

    /// The double a mockall generator makes at `node`.
    pub(super) fn make_mockall(
        &mut self,
        body: &Body<'_>,
        node: &syn::Expr,
        mock: &str,
        generated: &GeneratedMock,
    ) -> usize {
        let made = Made {
            framework: Framework::Mockall,
            mock: mock.to_owned(),
            pattern: generated.pattern,
            target: generated
                .target
                .clone()
                .map(|target| (generated.target_kind, target)),
            target_kind: "class",
            member: None,
            invoked_by: None,
        };
        let index = self.make(body, node.span(), made);
        self.mock_traits.insert(index, generated.traits.clone());
        index
    }

    /// Count one call on or hand-on of the double at `index`.
    pub(super) fn invoke(&mut self, index: usize) {
        if let Some(double) = self.found.doubles.get_mut(index) {
            double.invocations += 1;
        }
    }

    /// Count a hand-on of the handle `name`, defeating its value when
    /// `defeats`.
    pub(super) fn hand_on(&mut self, name: &str, defeats: bool) {
        if let Some(index) = self.found.handles.bound.get(name).copied() {
            self.invoke(index);
            if defeats {
                self.found.handles.defeated.insert(name.to_owned());
            }
        }
    }

    /// Whether the double at `index` is of a framework whose clones may
    /// share its configuration: every one but mockall, whose mock clones
    /// only by a mocked `clone` (a fresh mock), and a fake, whose pins are
    /// its own code.
    pub(super) fn shares_clones(&self, index: usize) -> bool {
        !matches!(
            self.kinds[index],
            Framework::Mockall | Framework::HandWritten
        )
    }

    /// Note each configured member of a mock whose call another trait in
    /// scope may take (see `TraitRivals`), when a value would otherwise
    /// be told.
    pub(super) fn settle_trait_rivals(&mut self, body: &Body<'_>) {
        let handles = &self.found.handles;
        let rivalled: Vec<(String, String)> = handles
            .chains
            .iter()
            .filter(|(_, chains)| {
                matches!(chains.as_slice(), [chain] if matches!(chain.values.as_slice(), [Some(_)]))
            })
            .filter_map(|((handle, member), _)| {
                let index = handles
                    .member_doubles
                    .get(&(handle.clone(), member.clone()))
                    .or_else(|| handles.bound.get(handle))?;
                let traits = self.mock_traits.get(index)?;
                body.site
                    .trait_rivals
                    .rival(traits, member)
                    .then(|| (handle.clone(), member.clone()))
            })
            .collect();
        self.found.handles.rivalled.extend(rivalled);
    }
}
