/**
 * The enrichers a file's collector hands its framework conventions to.
 */

import { ComponentFrameworkEnricher } from "./component-framework-enricher.js";
import { DynamicImportCollector } from "./dynamic-import-collector.js";
import { NestJsFactEnricher } from "./nestjs-fact-enricher.js";
import { LaunchFacts } from "./launch-facts.js";
import { TableDispatch } from "./table-dispatch.js";
import { TypeScriptApplicationEnricher } from "./typescript-application-enricher.js";

/**
 * Creates a collector's enrichers, each handed the collector as its context,
 * in the order the collector keeps them.
 */
export function createEnrichers(collector) {
    return {
        application: new TypeScriptApplicationEnricher(collector),
        nest: new NestJsFactEnricher(collector),
        launches: new LaunchFacts(collector),
        tables: new TableDispatch(collector),
        frameworks: new ComponentFrameworkEnricher(collector),
        dynamicImports: new DynamicImportCollector(collector),
    };
}
