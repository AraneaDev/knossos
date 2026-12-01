//! The closures each function and method of the project takes, in the
//! declaration index: the types a closure handed to one is called with.

use super::{ClosureInputs, Declarations, FunctionClosures};

impl Declarations {
    /// Record one file's closure parameters, as
    /// [`index_facts`](super::super::index_facts) returned them. A path
    /// another file declares other ones at takes no one closure.
    pub fn add_closures(&mut self, closures: &FunctionClosures) {
        for (function, inputs) in closures {
            let known = self.closures.get(function).cloned();
            self.closures.insert(
                function.clone(),
                match known {
                    Some(earlier) if earlier != *inputs => None,
                    _ => inputs.clone(),
                },
            );
        }
    }

    /// The closure parameters of the function at `path`, as its own file
    /// resolved them, remembering that `path` was asked about. None for a
    /// path more than one file declares: another declaration may take none.
    pub fn closures_of(&self, path: &str) -> Option<ClosureInputs> {
        if self.get(path).is_some_and(|files| *files > 1) {
            return None;
        }
        self.closures.get(path)?.clone()
    }
}
