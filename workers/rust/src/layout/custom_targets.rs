//! Reach files below Cargo targets with nonstandard source directories.
use super::{BTreeMap, BTreeSet, Layout, ModDeclaration};

impl Layout {
    /// Index modules reached from explicit Cargo targets outside the usual
    /// source directories. Preserve each file’s original graph name and
    /// track competing declaring roots so shared modules have no guessed parent.
    pub(super) fn index_custom_targets(
        &mut self,
        declarations: &BTreeMap<String, Vec<ModDeclaration>>,
    ) {
        let mut pending = Vec::new();
        for path in &self.targets {
            let module = self.module_of(path);
            if declarations.contains_key(path) && !self.is_indexed(path, &module) {
                pending.push((path.clone(), path.clone()));
            }
        }
        let mut seen = BTreeSet::new();
        while let Some((path, root)) = pending.pop() {
            // A second root makes the owner ambiguous. Further roots
            // cannot change that decision or the reachable children.
            if self
                .target_parents
                .get(&path)
                .is_some_and(|roots| roots.len() >= 2)
                || !seen.insert((path.clone(), root.clone()))
            {
                continue;
            }
            let Some(items) = declarations.get(&path) else {
                continue;
            };
            let module = self.module_of(&path);
            self.placements.insert(path.clone(), module);
            if path != root {
                self.target_parents
                    .entry(path.clone())
                    .or_default()
                    .insert(root.clone());
            }
            for item in items {
                let Some(child) =
                    self.child_file(&path, &item.inline, &item.name, item.path.as_deref())
                else {
                    continue;
                };
                let directory = child
                    .strip_suffix(".rs")
                    .filter(|_| item.path.is_none())
                    .map(|s| format!("{s}/mod.rs"));
                let mut choices = [Some(child), directory]
                    .into_iter()
                    .flatten()
                    .filter(|x| declarations.contains_key(x));
                if let Some(next) = choices.next() {
                    if choices.next().is_none() && !self.is_crate_root(&next) {
                        pending.push((next, root.clone()));
                    }
                }
            }
        }
    }
}
