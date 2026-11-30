/**
 * The enrichers a file's collector hands its framework conventions to.
 */

import { ComponentFrameworkEnricher } from "./component-framework-enricher.js";
import { DynamicImportCollector } from "./dynamic-import-collector.js";
import { NestJsFactEnricher } from "./nestjs-fact-enricher.js";
import { LaunchFacts } from "./launch-facts.js";
import { TableDispatch } from "./table-dispatch.js";
import { TypeScriptApplicationEnricher } from "./typescript-application-enricher.js";

/** Creates a collector's enrichers, each handed the collector as its context. */
export function createEnrichers(collector) {
    collector.application = new TypeScriptApplicationEnricher(collector);
    collector.nest = new NestJsFactEnricher(collector);
    collector.launches = new LaunchFacts(collector);
    collector.tables = new TableDispatch(collector);
    collector.frameworks = new ComponentFrameworkEnricher(collector);
    collector.dynamicImports = new DynamicImportCollector(collector);
}
