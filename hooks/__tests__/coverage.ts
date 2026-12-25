/** A successful format-2 pane read before any section-specific override. */
export const complete = { state: 'complete', reasons: [] } as const
export const paneFacts = { pane_format: 2, answer: complete, sections: {}, presentation: {} } as const
export const ledgerFacts = { ...paneFacts, sections: { history: complete } }
export const stopped = { state: 'partial', reasons: ['time_limit'] } as const
