/**
 * The enrichers a file's collector hands its framework conventions to.
 *
 * A method of `TypeScriptLanguageFactCollector`, which takes it as its own:
 * `this` is the collector, handed to each enricher as its context.
 */

import { ComponentFrameworkEnricher } from "./component-framework-enricher.js";
import { DynamicImportCollector } from "./dynamic-import-collector.js";
import { NestJsFactEnricher } from "./nestjs-fact-enricher.js";
import { LaunchFacts } from "./launch-facts.js";
import { TableDispatch } from "./table-dispatch.js";
import { TypeScriptApplicationEnricher } from "./typescript-application-enricher.js";

export class CollectorEnrichers {
    /** Creates the enrichers, each handed the collector as its context. */
    createEnrichers() {
        this.application = new TypeScriptApplicationEnricher(this);
        this.nest = new NestJsFactEnricher(this);
        this.launches = new LaunchFacts(this);
        this.tables = new TableDispatch(this);
        this.frameworks = new ComponentFrameworkEnricher(this);
        this.dynamicImports = new DynamicImportCollector(this);
    }
}
