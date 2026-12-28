# Changelog

## [2.8.0](https://github.com/AraneaDev/knossos/compare/v2.7.1...v2.8.0) (2026-12-28)


### Features

* name every caller per file in one impact answer ([#678](https://github.com/AraneaDev/knossos/issues/678)) ([3678185](https://github.com/AraneaDev/knossos/commit/3678185b02b2ed857586233dd347017075800ef4))

## [2.7.1](https://github.com/AraneaDev/knossos/compare/v2.7.0...v2.7.1) (2026-12-28)


### Fixes

* keep answers whole and leave simple lookups to native search ([#672](https://github.com/AraneaDev/knossos/issues/672)) ([936257d](https://github.com/AraneaDev/knossos/commit/936257d3d05a9e73b4346004e8efc683364e0798))
* stop listing a property read as a caller of the method it shares a name with ([#675](https://github.com/AraneaDev/knossos/issues/675)) ([5945122](https://github.com/AraneaDev/knossos/commit/5945122122cd2a9504d294f0174cdfa260499fe0))
* type PHP variables that hold a fallback or a call result ([#674](https://github.com/AraneaDev/knossos/issues/674)) ([863694b](https://github.com/AraneaDev/knossos/commit/863694bb7fea88433ed51406fb8ab93c0df0b86e))

## [2.7.0](https://github.com/AraneaDev/knossos/compare/v2.6.0...v2.7.0) (2026-12-28)


### Features

* say when to ask the graph, and type a variable assigned from ?? ([#670](https://github.com/AraneaDev/knossos/issues/670)) ([449becd](https://github.com/AraneaDev/knossos/commit/449becd477d34c814ae650eae7adafebe7fb8403))

## [2.6.0](https://github.com/AraneaDev/knossos/compare/v2.5.3...v2.6.0) (2026-12-27)


### Features

* a Config tab and command to see and change a project's settings ([#668](https://github.com/AraneaDev/knossos/issues/668)) ([2d21f60](https://github.com/AraneaDev/knossos/commit/2d21f6057103c5f802a7eec1c43747e65df53205))


### Fixes

* **rust-worker:** end a re-export that a glob keeps leading back to ([#666](https://github.com/AraneaDev/knossos/issues/666)) ([7fe560c](https://github.com/AraneaDev/knossos/commit/7fe560cbbc964bc9b4575954f027e53de55034c5))


### Refactoring

* **rust-worker:** split the three largest types ([#665](https://github.com/AraneaDev/knossos/issues/665)) ([1fb8cdb](https://github.com/AraneaDev/knossos/commit/1fb8cdb5e5e83aee67fe560b86997cc84657354b))

## [2.5.3](https://github.com/AraneaDev/knossos/compare/v2.5.2...v2.5.3) (2026-12-27)


### Fixes

* correct the pane's counts and wording, and hint at a mistyped command ([#663](https://github.com/AraneaDev/knossos/issues/663)) ([7714872](https://github.com/AraneaDev/knossos/commit/77148723dcebd7859156340edd4127cd371a40a5))

## [2.5.2](https://github.com/AraneaDev/knossos/compare/v2.5.1...v2.5.2) (2026-12-27)


### Fixes

* a scan that had to wait is still the session's own ([#662](https://github.com/AraneaDev/knossos/issues/662)) ([d8934ae](https://github.com/AraneaDev/knossos/commit/d8934aea25f2d80e51e3ffbb1953372e9f97c5be))
* ask for a turn's summary again once a late scan lands ([#660](https://github.com/AraneaDev/knossos/issues/660)) ([974629f](https://github.com/AraneaDev/knossos/commit/974629fc0becd136feac820474cb27b912f88d14))

## [2.5.1](https://github.com/AraneaDev/knossos/compare/v2.5.0...v2.5.1) (2026-12-26)


### Fixes

* replace an outdated watcher and three smaller points after the shorter ids ([#658](https://github.com/AraneaDev/knossos/issues/658)) ([d4e7339](https://github.com/AraneaDev/knossos/commit/d4e733915311db2f85e56150be0f0cdda90a3c60))


### Performance

* read the health check's graph in one pass ([#656](https://github.com/AraneaDev/knossos/issues/656)) ([e2c7781](https://github.com/AraneaDev/knossos/commit/e2c77818ea9c66879b48372a992fee30f3ea9ba7))

## [2.5.0](https://github.com/AraneaDev/knossos/compare/v2.4.0...v2.5.0) (2026-12-26)


### Features

* show what a session made worse and better ([#654](https://github.com/AraneaDev/knossos/issues/654)) ([3f8ccb6](https://github.com/AraneaDev/knossos/commit/3f8ccb6e4fce6f5fe951f834113887c7e6793608))


### Fixes

* stop reading two kinds of shared names as a use ([#653](https://github.com/AraneaDev/knossos/issues/653)) ([b802310](https://github.com/AraneaDev/knossos/commit/b802310e2483968ddc026814c60862fa76186833))

## [2.4.0](https://github.com/AraneaDev/knossos/compare/v2.3.0...v2.4.0) (2026-12-26)


### Features

* start a scan over when a file changes under it ([#651](https://github.com/AraneaDev/knossos/issues/651)) ([9559970](https://github.com/AraneaDev/knossos/commit/9559970492d4a20dc16186e7cc65ae739a593386))

## [2.3.0](https://github.com/AraneaDev/knossos/compare/v2.2.0...v2.3.0) (2026-12-26)


### Performance

* shorten every id in the graph ([#650](https://github.com/AraneaDev/knossos/issues/650)) ([9811c7f](https://github.com/AraneaDev/knossos/commit/9811c7fcb1e7122970e426cfb1e17b417c6c49cc))
* store the scan cache compressed and its reads once ([#648](https://github.com/AraneaDev/knossos/issues/648)) ([fe27d49](https://github.com/AraneaDev/knossos/commit/fe27d491da25b77ec28bccbd2cd9022fb29d2768))

## [2.2.0](https://github.com/AraneaDev/knossos/compare/v2.1.1...v2.2.0) (2026-12-26)


### Features

* answer architecture_health and refresh the pane from the last read ([#642](https://github.com/AraneaDev/knossos/issues/642)) ([c70f867](https://github.com/AraneaDev/knossos/commit/c70f86728f7f9afdf0e840f7169142d4e5900e3b))
* ask Claude about a whole list with one key ([#643](https://github.com/AraneaDev/knossos/issues/643)) ([cd88b9c](https://github.com/AraneaDev/knossos/commit/cd88b9c161851c3e029381232218e5e54389d411))
* list the functions too long to follow ([#645](https://github.com/AraneaDev/knossos/issues/645)) ([0d90e3f](https://github.com/AraneaDev/knossos/commit/0d90e3f6bbae8448627ed38c72340583e7146854))
* record a verdict on a whole list ([#644](https://github.com/AraneaDev/knossos/issues/644)) ([58edd38](https://github.com/AraneaDev/knossos/commit/58edd382e04469e871cc794ce03ca6c687ee9924))


### Fixes

* fewer false alarms among dead code ([#646](https://github.com/AraneaDev/knossos/issues/646)) ([5c4efa0](https://github.com/AraneaDev/knossos/commit/5c4efa065a16efdb98d241c8491927aeb75a9415))

## [2.1.1](https://github.com/AraneaDev/knossos/compare/v2.1.0...v2.1.1) (2026-12-25)


### Fixes

* list god classes when the dead-code search uses up the time ([#640](https://github.com/AraneaDev/knossos/issues/640)) ([fb01aee](https://github.com/AraneaDev/knossos/commit/fb01aee50a61e4d16a1efb8d4f3d47b56235dbfc))

## [2.1.0](https://github.com/AraneaDev/knossos/compare/v2.0.0...v2.1.0) (2026-12-25)


### Features

* find god classes and fail the gate on new ones ([#639](https://github.com/AraneaDev/knossos/issues/639)) ([d4f5746](https://github.com/AraneaDev/knossos/commit/d4f5746baedafb7ea52235328486c5811cbefdbd))


### Fixes

* a string that spells a name no longer closes a dependency cycle ([#637](https://github.com/AraneaDev/knossos/issues/637)) ([36e6b8a](https://github.com/AraneaDev/knossos/commit/36e6b8a0fcaf7d337c697c8fd96ae3d8e481bdb3))

## [2.0.0](https://github.com/AraneaDev/knossos/compare/v1.0.0...v2.0.0) (2026-12-25)


### ⚠ BREAKING CHANGES

* analytical results use JSON schema 2 and the pane uses pane format 2. Update the CLI, the plugin and custom parsers together.

### Features

* qualify analytical answers, index Git history and draw the pane in the house style ([#631](https://github.com/AraneaDev/knossos/issues/631)) ([f6bb9db](https://github.com/AraneaDev/knossos/commit/f6bb9db786663ac9c986a7be0c1640670d899acb))

## [1.0.0](https://github.com/AraneaDev/knossos/compare/v0.67.1...v1.0.0) (2026-12-16)


### Fixes

* **ci:** accept the Go CVEs of 2026-12-10 in the quality image ([#626](https://github.com/AraneaDev/knossos/issues/626)) ([07e36c9](https://github.com/AraneaDev/knossos/commit/07e36c9690e084b0a7b94f2e7e46d04b8ae6ac36))
* **deps:** update vite to 8.4.4 for GHSA-p4f5-76q4-ffq7 ([#624](https://github.com/AraneaDev/knossos/issues/624)) ([e51614f](https://github.com/AraneaDev/knossos/commit/e51614f370bc5a544b8f1df70049678f5c114263))


### Documentation

* explain how to preview and verify a Knossos installation ([#620](https://github.com/AraneaDev/knossos/issues/620)) ([bd92aee](https://github.com/AraneaDev/knossos/commit/bd92aee78ed2e4dccace7451e1ddf12fa774e2f8))

## [0.67.1](https://github.com/AraneaDev/knossos/compare/v0.67.0...v0.67.1) (2026-12-12)


### Fixes

* show the watcher's first scan, and let a rescan wait for a scan that already runs ([#610](https://github.com/AraneaDev/knossos/issues/610)) ([aff3f58](https://github.com/AraneaDev/knossos/commit/aff3f5885df83e48debbfecf5a68157422639cfe))


### Performance

* rescan only the Python files an edit can affect ([#613](https://github.com/AraneaDev/knossos/issues/613)) ([03bac85](https://github.com/AraneaDev/knossos/commit/03bac858d677f0dab3191b0afdb44631ae217770))
* scan a large Python project with several workers at once ([#612](https://github.com/AraneaDev/knossos/issues/612)) ([3d42727](https://github.com/AraneaDev/knossos/commit/3d4272747ece96d3260b7cfee41733b8a1ddebd3))

## [0.67.0](https://github.com/AraneaDev/knossos/compare/v0.66.1...v0.67.0) (2026-12-12)


### Features

* open the pane on the last dashboard, and say where every read and scan is ([#608](https://github.com/AraneaDev/knossos/issues/608)) ([82d4c07](https://github.com/AraneaDev/knossos/commit/82d4c079f593d8d5d28d85b5f961faef13e06047))

## [0.66.1](https://github.com/AraneaDev/knossos/compare/v0.66.0...v0.66.1) (2026-12-12)


### Fixes

* run the server's scans in their own process, and keep a release that is still in use ([#605](https://github.com/AraneaDev/knossos/issues/605)) ([7546edc](https://github.com/AraneaDev/knossos/commit/7546edcaa67d2661e6d3684d7affdc1918aa9d01))

## [0.66.0](https://github.com/AraneaDev/knossos/compare/v0.65.1...v0.66.0) (2026-12-11)


### Features

* page dependency_cycles, say when a graph walk is incomplete, and fix eight false findings ([#603](https://github.com/AraneaDev/knossos/issues/603)) ([b772bd7](https://github.com/AraneaDev/knossos/commit/b772bd7c54bab606f71578b829d93456a370fd6a))

## [0.65.1](https://github.com/AraneaDev/knossos/compare/v0.65.0...v0.65.1) (2026-12-11)


### Performance

* scan the languages side by side, and type-check each TypeScript program once ([#601](https://github.com/AraneaDev/knossos/issues/601)) ([243f3cf](https://github.com/AraneaDev/knossos/commit/243f3cfccce55e84028277a2ba094ac28b87c486))

## [0.65.0](https://github.com/AraneaDev/knossos/compare/v0.64.0...v0.65.0) (2026-12-11)


### Features

* stream the pane's scan with progress, and never report a dropped language as ok ([#599](https://github.com/AraneaDev/knossos/issues/599)) ([6ac01cf](https://github.com/AraneaDev/knossos/commit/6ac01cf629d304e07811e4288a788ba221df4d01))

## [0.64.0](https://github.com/AraneaDev/knossos/compare/v0.63.1...v0.64.0) (2026-12-11)


### ⚠ BREAKING CHANGES

* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442))
* bare knossos no longer prints the usage list; use knossos usage.
* repeated edges of one kind between the same source and target are now one edge, collapsed in the core for every language. PHP never collapsed before, so list_usages and review evidence show one site per source and target, the one with the highest confidence. The other scanners used their own rules, so their edge counts and some edge ids change once on the first rescan.
* the CLI now reports a refused root, an unsafe path or an invalid project configuration as KNOSSOS_UNSAFE_PATH instead of KNOSSOS_DISCOVERY_ERROR, and a busy database as KNOSSOS_DATABASE_BUSY with a fixed message instead of KNOSSOS_STORAGE_ERROR, matching the MCP server.

### Features

* [@external](https://github.com/external) policies, orphaned notes, container watcher, larger snapshots ([#333](https://github.com/AraneaDev/knossos/issues/333)) ([6e2698e](https://github.com/AraneaDev/knossos/commit/6e2698ea312c3d4cfdfd4cc3173e75d2762bb1ee))
* a Branch tab that says first whether the branch broke anything ([#344](https://github.com/AraneaDev/knossos/issues/344)) ([05464bb](https://github.com/AraneaDev/knossos/commit/05464bb1e48838515a03ab45cc342ca159d9b814))
* a Celery task submission dispatches the task it queues ([#241](https://github.com/AraneaDev/knossos/issues/241)) ([dc2beb4](https://github.com/AraneaDev/knossos/commit/dc2beb44a80e9a30a593f6d0e95dd96839c6f404))
* a livelier, Claude Code native look for the pane, with a width gauge ([#343](https://github.com/AraneaDev/knossos/issues/343)) ([0e54027](https://github.com/AraneaDev/knossos/commit/0e540270447fdec396976ef19a39f49870e796b9))
* a Notes tab in the pane ([#338](https://github.com/AraneaDev/knossos/issues/338)) ([09d749c](https://github.com/AraneaDev/knossos/commit/09d749c4ab7e2d6abc53a939c8e49aaa5aaec6ec))
* a Notes tab you can read as a tree of where the notes live ([#345](https://github.com/AraneaDev/knossos/issues/345)) ([c11f972](https://github.com/AraneaDev/knossos/commit/c11f9722cc85cdd74b2ea4720093fcf81d7d0414))
* add uninstall.sh, and rehearse the install lifecycle with Theseus ([#519](https://github.com/AraneaDev/knossos/issues/519)) ([115f3c0](https://github.com/AraneaDev/knossos/commit/115f3c02f3a194f81f6286920a08cce975350a51))
* **annotations:** let an agent confirm a stale note ([#394](https://github.com/AraneaDev/knossos/issues/394)) ([4d0e4eb](https://github.com/AraneaDev/knossos/commit/4d0e4eb6e05ce0380b8c208cc20d74abf761fb1c))
* **annotations:** span-level staleness and note moves ([#397](https://github.com/AraneaDev/knossos/issues/397)) ([172c6e2](https://github.com/AraneaDev/knossos/commit/172c6e25e78cbf5c8703898fb8b5dafb7c0d6b12))
* answer a function with the line to call it by ([#494](https://github.com/AraneaDev/knossos/issues/494)) ([fa6af0f](https://github.com/AraneaDev/knossos/commit/fa6af0fdf71f4bcdc071534bdd03b8c1cf26c92a))
* brief an agent on a new file from stored folder facts ([#481](https://github.com/AraneaDev/knossos/issues/481)) ([596ce9e](https://github.com/AraneaDev/knossos/commit/596ce9e5cbd0b005351ab6a13cdf580ffe9f67d1))
* **cli:** manage enrichers and mark identity hops in the pane ([#376](https://github.com/AraneaDev/knossos/issues/376)) ([d142d5b](https://github.com/AraneaDev/knossos/commit/d142d5b449743d704ed0b45106b709be5f0950a5))
* close graph gaps the notes recorded ([#395](https://github.com/AraneaDev/knossos/issues/395)) ([f288686](https://github.com/AraneaDev/knossos/commit/f288686f7a357c204d84869680812bfd05e1bd2c))
* decompose pass with branch gate, config, CLI and scanner fixes ([#382](https://github.com/AraneaDev/knossos/issues/382)) ([2165641](https://github.com/AraneaDev/knossos/commit/2165641d04c8b4cd630adce618c5f3eb3607c080))
* draw the panes on the terminal's own background, and stop reporting called TypeScript methods as dead ([#440](https://github.com/AraneaDev/knossos/issues/440)) ([d446d4a](https://github.com/AraneaDev/knossos/commit/d446d4ae2ed07278d93dd84f715915bdfee889e3))
* **eval:** add a hard tier to the eval harness, with per-tier planning, reports and calibration ([#258](https://github.com/AraneaDev/knossos/issues/258)) ([ed67cd0](https://github.com/AraneaDev/knossos/commit/ed67cd05c2fb96d59403b192491b34e912fe8391))
* **eval:** measure whether a note saves the next agent work ([#264](https://github.com/AraneaDev/knossos/issues/264)) ([9c11947](https://github.com/AraneaDev/knossos/commit/9c119473ec611f6ff72a007db400a37d3fbdebc2))
* export and import a project's notes ([#446](https://github.com/AraneaDev/knossos/issues/446)) ([bb9f70d](https://github.com/AraneaDev/knossos/commit/bb9f70d130d929be6f20144a9471ade343425234))
* find a component by the file that declares it ([#274](https://github.com/AraneaDev/knossos/issues/274)) ([efbc233](https://github.com/AraneaDev/knossos/commit/efbc233085a53c06eaa7cde3e96e6c425e7d44c8))
* find a component by the text of a note on it ([#271](https://github.com/AraneaDev/knossos/issues/271)) ([2c0f5b4](https://github.com/AraneaDev/knossos/commit/2c0f5b442a5e1e5e6bcb5951baf1b83c336e7aa0))
* find a note in search even when the graph does not hold its name ([#303](https://github.com/AraneaDev/knossos/issues/303)) ([efdcafa](https://github.com/AraneaDev/knossos/commit/efdcafa01a85c225573ee54097ffc821eb9faa4c))
* follow a flow from an interface or parent method into its implementations ([#288](https://github.com/AraneaDev/knossos/issues/288)) ([182ce42](https://github.com/AraneaDev/knossos/commit/182ce42a5979e809cd43802e8c194c2b0d4ed194))
* follow a request from its caller through the route it resolves to ([#242](https://github.com/AraneaDev/knossos/issues/242)) ([78001dd](https://github.com/AraneaDev/knossos/commit/78001dde4090837bd50740f828be49af68f8e9ba))
* follow Django include() and DRF routers to the full URL ([#291](https://github.com/AraneaDev/knossos/issues/291)) ([a30e1eb](https://github.com/AraneaDev/knossos/commit/a30e1eb015f2aec12524a4486cd5cc1fcc5fae00))
* follow functions an object literal hands a factory that destructures and calls them ([15cfd6b](https://github.com/AraneaDev/knossos/commit/15cfd6ba018ae9455b67e6b04e897b2a008bb592))
* get agents to record what a Knossos answer missed ([#266](https://github.com/AraneaDev/knossos/issues/266)) ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* give a snapshot past the row cap a partial trend point of what it still counts ([#229](https://github.com/AraneaDev/knossos/issues/229)) ([16f55df](https://github.com/AraneaDev/knossos/commit/16f55dfbd6f04eb8dd965fe071bae01c727d39ab))
* improve Laravel analysis and clarify candidate confidence in the pane ([#244](https://github.com/AraneaDev/knossos/issues/244)) ([854af84](https://github.com/AraneaDev/knossos/commit/854af842e8f5f1382cb46543e02e90fef5134ab3))
* install and update Knossos from a release ([#497](https://github.com/AraneaDev/knossos/issues/497)) ([2cf3402](https://github.com/AraneaDev/knossos/commit/2cf34023b295eb9a46220c2afe167e33a043c181))
* keep a model note another session wrote unless the write says to replace it ([#322](https://github.com/AraneaDev/knossos/issues/322)) ([b8ce2b9](https://github.com/AraneaDev/knossos/commit/b8ce2b944c6c8f2fd097bcf0b741c5ff7d97ee9e))
* keep a Rust or Flask route with parameters as its template ([#290](https://github.com/AraneaDev/knossos/issues/290)) ([8d2010d](https://github.com/AraneaDev/knossos/commit/8d2010dfb54383ba4c3832a87eeb64a503cdcd5f))
* keep the pane's dashboard read under its limit; reach plugin hooks, typed literals and helper-launched scripts in untested_code; Cargo example/test/bench mains ([#562](https://github.com/AraneaDev/knossos/issues/562)) ([7d39160](https://github.com/AraneaDev/knossos/commit/7d3916035e99002ddd4a3bad8c6e0a421dea6188))
* knossos web serves the pane in a browser tab, for the project it runs in ([#361](https://github.com/AraneaDev/knossos/issues/361)) ([b3b2df0](https://github.com/AraneaDev/knossos/commit/b3b2df0861fd2cd4c4195e4185a77d2bbe71e50b))
* let a note rest on a file no scan reads ([#273](https://github.com/AraneaDev/knossos/issues/273)) ([167e44f](https://github.com/AraneaDev/knossos/commit/167e44f7e0ac4e46a088e1f567d74d004dcf29b1))
* let a project set its refresh budget, and cost a rescan from recent scans ([#307](https://github.com/AraneaDev/knossos/issues/307)) ([fe573ae](https://github.com/AraneaDev/knossos/commit/fe573ae56f60a3e1421b88de336c385a5f479ce0))
* let a result carry 1000 characters of a note ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* let explain_flow search deeper and longer by default ([#320](https://github.com/AraneaDev/knossos/issues/320)) ([453d407](https://github.com/AraneaDev/knossos/commit/453d407653404a07b01e72f71c51fd5cb5c42906))
* let the pane rescan at any time ([#205](https://github.com/AraneaDev/knossos/issues/205)) ([8fa2a42](https://github.com/AraneaDev/knossos/commit/8fa2a427a7c27a8f66b054bc0a326c0b6a62599f))
* let the person flag a note for the model, and give the pane notes commands ([#337](https://github.com/AraneaDev/knossos/issues/337)) ([5abd857](https://github.com/AraneaDev/knossos/commit/5abd857aca9d06b52d7ecef37ce60e6e6bdc034a))
* let the wheel scroll a list's window, the marker left where it is ([#354](https://github.com/AraneaDev/knossos/issues/354)) ([183043f](https://github.com/AraneaDev/knossos/commit/183043f9ec2dc691e0b5e72e0b2575e9609c9349))
* link a Celery task sent by its name to the sender ([#294](https://github.com/AraneaDev/knossos/issues/294)) ([4f3e406](https://github.com/AraneaDev/knossos/commit/4f3e40681f195eaf55d063805be44125a6607855))
* link a console command run by name to the command that declares it ([#323](https://github.com/AraneaDev/knossos/issues/323)) ([883f903](https://github.com/AraneaDev/knossos/commit/883f9039fae019f1458d869beba5c00f15940f09))
* link Python, TypeScript and Rust code to the files the processes it starts run ([#298](https://github.com/AraneaDev/knossos/issues/298)) ([5a5e926](https://github.com/AraneaDev/knossos/commit/5a5e926092bba15a1bdaf87522c15d3dd7d2bedc))
* link the code that builds a process argv to the file it runs ([#295](https://github.com/AraneaDev/knossos/issues/295)) ([cddfcbe](https://github.com/AraneaDev/knossos/commit/cddfcbe2765391d61ea179796f88035ab88f169e))
* list dead code, diagnostics and policies from the CLI, and stop the plugin hiding the MCP server ([#140](https://github.com/AraneaDev/knossos/issues/140)) ([c932d48](https://github.com/AraneaDev/knossos/commit/c932d48424508b5f4f9ee94b041645b9d9f25f08))
* list every boundary on the Boundaries tab past twelve ([#232](https://github.com/AraneaDev/knossos/issues/232)) ([4108d58](https://github.com/AraneaDev/knossos/commit/4108d58ca952159ca2559492612ea02acc592006))
* list the files a branch touched on the Branch tab, in place of the churn hotspots ([#209](https://github.com/AraneaDev/knossos/issues/209)) ([afbded9](https://github.com/AraneaDev/knossos/commit/afbded9e61f94425b948234e0c5d0f7306d03c69))
* list the files and components no test reaches ([#406](https://github.com/AraneaDev/knossos/issues/406)) ([bb27ec3](https://github.com/AraneaDev/knossos/commit/bb27ec3cd7b64d8518d92672d57461d4a772e510))
* list usages through interface and parent methods, and leave tests out on request ([#318](https://github.com/AraneaDev/knossos/issues/318)) ([8654af6](https://github.com/AraneaDev/knossos/commit/8654af625edf2448c84edcfef74ea501879f8077))
* make a project file no worker reads a component when something names it ([#299](https://github.com/AraneaDev/knossos/issues/299)) ([00962db](https://github.com/AraneaDev/knossos/commit/00962db119f70b7732d3363ee192380e81b03685))
* match relationships in a snapshot diff by what they join, not where ([#300](https://github.com/AraneaDev/knossos/issues/300)) ([72934f0](https://github.com/AraneaDev/knossos/commit/72934f0321f0af58da64e4388f51fc7a348ccf2b))
* move a project's notes to a moved checkout ([#308](https://github.com/AraneaDev/knossos/issues/308)) ([7ca1fc8](https://github.com/AraneaDev/knossos/commit/7ca1fc8ee5270c6a8e988f55d852fbd37830a1ea))
* name the file a member is declared in when its type lives elsewhere ([#305](https://github.com/AraneaDev/knossos/issues/305)) ([31fe1d4](https://github.com/AraneaDev/knossos/commit/31fe1d4e11fbbc0bbf65037754df782e006f4e68))
* on-request test fidelity tools (phase 6) ([#533](https://github.com/AraneaDev/knossos/issues/533)) ([1bbc9be](https://github.com/AraneaDev/knossos/commit/1bbc9bea7e64aa5f9c8f3a5d53438650142f880b))
* one cycle definition for the gate and dependency_cycles with named new cycles; fix a Rust worker stack overflow on glob re-exports; type PHP foreach destructuring ([#560](https://github.com/AraneaDev/knossos/issues/560)) ([270fe40](https://github.com/AraneaDev/knossos/commit/270fe40524c91d856d2f5a394d9b3f323ea023fb))
* one spacing and wording system for the pane ([#501](https://github.com/AraneaDev/knossos/issues/501)) ([9502ea8](https://github.com/AraneaDev/knossos/commit/9502ea8f61e06d48be3542fca992aa11bb9023c4))
* open the pane in the terminal with bare knossos ([#437](https://github.com/AraneaDev/knossos/issues/437)) ([bfe4219](https://github.com/AraneaDev/knossos/commit/bfe42190b936b2a6a7044b747ff654a7097bb425))
* **pane:** stay truthful without a live watcher ([#539](https://github.com/AraneaDev/knossos/issues/539)) ([b29cedc](https://github.com/AraneaDev/knossos/commit/b29cedc7cc1bc3ad9ab723cd39afa0775d342101))
* put the graph on screen in Claude Code, rename the project to Knossos, and rewrite the docs ([#135](https://github.com/AraneaDev/knossos/issues/135)) ([d0f7fb2](https://github.com/AraneaDev/knossos/commit/d0f7fb226201378c759f10c9664154c36159b4b2))
* put the signature of a PHP function on its node ([#492](https://github.com/AraneaDev/knossos/issues/492)) ([5f335e7](https://github.com/AraneaDev/knossos/commit/5f335e75e5c877f83fd2db02522ef6d3f4caff1e))
* put the signature of a Python function on its node ([#493](https://github.com/AraneaDev/knossos/issues/493)) ([ef427ea](https://github.com/AraneaDev/knossos/commit/ef427ea7147a5be30004e85aa2b24b18a92e2cd3))
* put the signature of a Rust function on its node ([#495](https://github.com/AraneaDev/knossos/issues/495)) ([e0711d3](https://github.com/AraneaDev/knossos/commit/e0711d3fea38860012570fb01e57a833dd0a1cd2))
* put the signature of a TypeScript function on its node ([#490](https://github.com/AraneaDev/knossos/issues/490)) ([16acc3c](https://github.com/AraneaDev/knossos/commit/16acc3c630a4778d6ab1781f66919121b95dc887))
* **python-worker:** honour pytest's python_files when deciding which modules are tests and which files are test code ([39d54c3](https://github.com/AraneaDev/knossos/commit/39d54c3fa41fedcf1ae23906162e167a8b9f5432))
* **python-worker:** read pytest's pythonpath from every config file pytest reads, and follow conftest sys.path additions ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** keep flow paths within one enricher profile ([#377](https://github.com/AraneaDev/knossos/issues/377)) ([5b0f231](https://github.com/AraneaDev/knossos/commit/5b0f2319c01add5bc5e2629d9dd84dc2411f9b6b))
* **query:** read review_diff's impacted set with one walk so limit caps only the listed components, and add change.impacted_total ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** report how many cycles touch a review's change, when the cycle search finished ([39d54c3](https://github.com/AraneaDev/knossos/commit/39d54c3fa41fedcf1ae23906162e167a8b9f5432))
* **query:** report truncation_reasons on review_diff's change, policy and cycle sections and on changed_files_impact ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* rank what matches most terms when no component matches them all ([#327](https://github.com/AraneaDev/knossos/issues/327)) ([5a00caf](https://github.com/AraneaDev/knossos/commit/5a00caf736d9d98c6af1c96872c93124fce368f3))
* read jsconfig.json as a TypeScript program ([#230](https://github.com/AraneaDev/knossos/issues/230)) ([e2cda4e](https://github.com/AraneaDev/knossos/commit/e2cda4e4c54bfe75aacdfae748398fe8f38c6d5e))
* read NestJS namespace-imported decorators and the global prefix ([#292](https://github.com/AraneaDev/knossos/issues/292)) ([a004dc4](https://github.com/AraneaDev/knossos/commit/a004dc422d8322fcd2dd31959ce9ac48c98e771f))
* record a class asked for with Angular's inject() as an injection ([#488](https://github.com/AraneaDev/knossos/issues/488)) ([7ca87da](https://github.com/AraneaDev/knossos/commit/7ca87dad8c0d3c72c9759e79a2ce2c812eee6d13))
* report tests that reach a change only through the wiring apart ([#289](https://github.com/AraneaDev/knossos/issues/289)) ([a62eeed](https://github.com/AraneaDev/knossos/commit/a62eeed0feb3ca976d08e50ded89af59e31d122c))
* require FFI for native installs, with a portable FFI opener ([#538](https://github.com/AraneaDev/knossos/issues/538)) ([2dc0bb2](https://github.com/AraneaDev/knossos/commit/2dc0bb2bdc3b052d165ead2f7e35fd552635c8e7))
* rescan only what a Python change reaches ([#163](https://github.com/AraneaDev/knossos/issues/163)) ([18be141](https://github.com/AraneaDev/knossos/commit/18be141c9eb836280a21d9aafe354600b86c046f))
* rescan only what a Rust change reaches ([#164](https://github.com/AraneaDev/knossos/issues/164)) ([50fcb42](https://github.com/AraneaDev/knossos/commit/50fcb42c5d1615f8f2db4152f0aa0fc2a4240a82))
* rescan only what a TypeScript change reaches ([#161](https://github.com/AraneaDev/knossos/issues/161)) ([969b32d](https://github.com/AraneaDev/knossos/commit/969b32d97494b141a56cd43932081441c41db0cf))
* resolve imports through the module roots and extensions a webpack config declares ([#231](https://github.com/AraneaDev/knossos/issues/231)) ([0b1a4a7](https://github.com/AraneaDev/knossos/commit/0b1a4a7f7621978bc490aecff9ee33689aa7c618))
* run Knossos from a container image with --mode=container ([#499](https://github.com/AraneaDev/knossos/issues/499)) ([7d2e684](https://github.com/AraneaDev/knossos/commit/7d2e684d41f0d7a68ee70d1a69a57883e63608c9))
* Rust test fidelity (phase 5) ([#532](https://github.com/AraneaDev/knossos/issues/532)) ([2eec83c](https://github.com/AraneaDev/knossos/commit/2eec83c7d2cc6bc13e8cdb48ff196ccc5d1f25a1))
* **rust-worker:** list serde-renamed fields under the keys serde reads, and hold closed Rust field lists to exact keys ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* say what a usage list covers, mark test call sites, and slim compact usage rows ([#256](https://github.com/AraneaDev/knossos/issues/256)) ([5ae7da9](https://github.com/AraneaDev/knossos/commit/5ae7da9a7cc4ca65ca931b71098997ce36f75830))
* say why a scan failed, keep the reason, and retry a killed pane scan once ([#444](https://github.com/AraneaDev/knossos/issues/444)) ([4672a64](https://github.com/AraneaDev/knossos/commit/4672a644e09ef20ead46a00eb357b4666f81ece9))
* scale omitted time budgets with the graph's size for the eight walk tools ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **scan:** add external enrichers and represents links ([#374](https://github.com/AraneaDev/knossos/issues/374)) ([98cd054](https://github.com/AraneaDev/knossos/commit/98cd054f743fea23dbd58200227046cf2b1807c1))
* **scan:** warm the pane's trend figures and review_diff's baseline gate figures after every scan, and cache the live trend point ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **scan:** warn about framework hints with no effect and generate the worker constants ([#398](https://github.com/AraneaDev/knossos/issues/398)) ([8f493d6](https://github.com/AraneaDev/knossos/commit/8f493d60265770d87e802f3fd9a5081c24a0e8b6))
* see calls in module-level macros and clap value parsers, and qualify macro-only modules as possibly dead ([#574](https://github.com/AraneaDev/knossos/issues/574)) ([fb07344](https://github.com/AraneaDev/knossos/commit/fb07344d25ef0759542ee29aa2189cc2ae3bf2c3))
* show dead code marked intentional or false positive beside the candidates ([#579](https://github.com/AraneaDev/knossos/issues/579)) ([386866e](https://github.com/AraneaDev/knossos/commit/386866e25de6728edd38d3fdd84a7fb61179198e))
* show how a function is called on its detail card in the pane ([#496](https://github.com/AraneaDev/knossos/issues/496)) ([d2d627c](https://github.com/AraneaDev/knossos/commit/d2d627c12e90b32729a4e98494b069274bd6650c))
* show the cycles inside one type on the Cycles tab, counted apart ([#340](https://github.com/AraneaDev/knossos/issues/340)) ([f74d289](https://github.com/AraneaDev/knossos/commit/f74d289a7d2e74cc47a1b806827e4364ea993c3e))
* start impact on a class from its members, and look six hops deep ([#304](https://github.com/AraneaDev/knossos/issues/304)) ([5b22e20](https://github.com/AraneaDev/knossos/commit/5b22e204ca219054df5be14b880c3a60fd85f530))
* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442)) ([318efd6](https://github.com/AraneaDev/knossos/commit/318efd6981f5edeeebe718c3a4f5ec71636a03b8))
* steer agents to Knossos at the moment they decide how to look ([#592](https://github.com/AraneaDev/knossos/issues/592)) ([4df0df9](https://github.com/AraneaDev/knossos/commit/4df0df9dc6d74bc39d8ca54f085dae492a218d45))
* support Laravel 13 and Livewire 4 ([#393](https://github.com/AraneaDev/knossos/issues/393)) ([e750fd3](https://github.com/AraneaDev/knossos/commit/e750fd32ccd9d84b6f4c7aefa94383d16bbd632d))
* surface annotations where they apply, and mark a model's stale when its files change ([#262](https://github.com/AraneaDev/knossos/issues/262)) ([ee52b82](https://github.com/AraneaDev/knossos/commit/ee52b821e96f354780a0fd4c3aee66cb29972057))
* surface test-fidelity findings in the gate, dashboard, brief and mod ([#529](https://github.com/AraneaDev/knossos/issues/529)) ([fbd9357](https://github.com/AraneaDev/knossos/commit/fbd9357728063c1354b3d07270454955218d6232))
* teach agents to record what they had to dig for ([#263](https://github.com/AraneaDev/knossos/issues/263)) ([ba36aef](https://github.com/AraneaDev/knossos/commit/ba36aef73eb278ff769e60a38cb7da6c0ffe6a80))
* tell a person's annotations from a model's, and let the person's win ([#261](https://github.com/AraneaDev/knossos/issues/261)) ([1b30121](https://github.com/AraneaDev/knossos/commit/1b301217c79b5ef4303afd7d61fe8a6ae1fe1659))
* test fidelity for TypeScript (Momus/Nemesis checks in Knossos, phase 1) ([#528](https://github.com/AraneaDev/knossos/issues/528)) ([d9d7903](https://github.com/AraneaDev/knossos/commit/d9d7903dc2e34c00a0eea1b6347b3271b2838cef))
* **test-fidelity:** PHP test facts and rules (phase 3) ([#530](https://github.com/AraneaDev/knossos/issues/530)) ([1715bbb](https://github.com/AraneaDev/knossos/commit/1715bbbe9440d9757f49fc8d5df469814d56cb1a))
* **test-fidelity:** Python test facts and rules (phase 4) ([#531](https://github.com/AraneaDev/knossos/issues/531)) ([70ab712](https://github.com/AraneaDev/knossos/commit/70ab7128bf032bf9bf0e71e69e976ed7fe64b162))
* treat the scripts an html page loads as entry points, resolved to one file or reported ([#365](https://github.com/AraneaDev/knossos/issues/365)) ([6c65a1d](https://github.com/AraneaDev/knossos/commit/6c65a1d0613453b62799547c6584caea0834723a))
* tune the creation brief against a replay of real commits ([#484](https://github.com/AraneaDev/knossos/issues/484)) ([8480d96](https://github.com/AraneaDev/knossos/commit/8480d96b87766f6a53409bfb3e0307df836e7f71))
* type PHP receivers from docblock lists and nullsafe calls; link trait implementations; split capped files and the Python collector ([#556](https://github.com/AraneaDev/knossos/issues/556)) ([ffe3867](https://github.com/AraneaDev/knossos/commit/ffe3867767e22b92190de689567994c01dfdec54))
* **typescript:** infer untyped destructured arguments from call sites in other files ([#385](https://github.com/AraneaDev/knossos/issues/385)) ([4b15d50](https://github.com/AraneaDev/knossos/commit/4b15d503abc9d2c96fa91278f2f5d79e0c342488))
* **typescript:** module-level function bindings as graph nodes ([#121](https://github.com/AraneaDev/knossos/issues/121)) ([c29bb43](https://github.com/AraneaDev/knossos/commit/c29bb43e87ccdc98a6ef6bf9845020b63f86e1c8))
* warn in doctor when the Rust worker binary is stale ([#175](https://github.com/AraneaDev/knossos/issues/175)) ([4191dae](https://github.com/AraneaDev/knossos/commit/4191daec95da9b5c8a8e84e1620926b94ef2c465))
* warn in the scan result when a worker binary was not built from the checked-out source ([#479](https://github.com/AraneaDev/knossos/issues/479)) ([cc80f08](https://github.com/AraneaDev/knossos/commit/cc80f086bfd9703bc3474fcca294987858fcbe69))
* **web:** polish terminal workspace and document browser client ([#372](https://github.com/AraneaDev/knossos/issues/372)) ([bdda3c6](https://github.com/AraneaDev/knossos/commit/bdda3c6a7cd0c2320eb657fea379e4c14770f2a7))


### Fixes

* a click on a file's place opens its detail instead of a file:// link ([#347](https://github.com/AraneaDev/knossos/issues/347)) ([ecfeb90](https://github.com/AraneaDev/knossos/commit/ecfeb90a3b10beda1a388314e8712c0269f007bd))
* a Notes tab that fills the pane, keeps its colours and lines up, under quieter titles ([#346](https://github.com/AraneaDev/knossos/issues/346)) ([847aee4](https://github.com/AraneaDev/knossos/commit/847aee4bdbf6ecd767a721fb361daa06d65ba75b))
* an incremental scan now matches a full one ([#157](https://github.com/AraneaDev/knossos/issues/157)) ([71bd5a5](https://github.com/AraneaDev/knossos/commit/71bd5a50c88dbb7260e539db4c9e9a7e6ca75948))
* anchor build excludes, read every manifest, keep boundary names ([#184](https://github.com/AraneaDev/knossos/issues/184)) ([deb9e2c](https://github.com/AraneaDev/knossos/commit/deb9e2c6337e5808aba7322cc6f3b42c01f7fab1))
* answer a request the server cannot hold during a scan ([#279](https://github.com/AraneaDev/knossos/issues/279)) ([d5e37d0](https://github.com/AraneaDev/knossos/commit/d5e37d08909e30e3930e34a28e185089395336c2))
* answer for a project file Knossos does not scan, and say a note makes it a component ([#324](https://github.com/AraneaDev/knossos/issues/324)) ([965bda7](https://github.com/AraneaDev/knossos/commit/965bda7bb5e6e522723d1b6c352f1fe4e86b7091))
* budget the pane by the text the engine draws, not its tree serialized ([#342](https://github.com/AraneaDev/knossos/issues/342)) ([2f32a05](https://github.com/AraneaDev/knossos/commit/2f32a05e0cd8994348a03c8d981bd2a02d680499))
* call a callable stored on self without inventing a method ([#281](https://github.com/AraneaDev/knossos/issues/281)) ([03c7446](https://github.com/AraneaDev/knossos/commit/03c7446971a9b2e376de3cf48db154d925d110a3))
* **ci:** accept CVE-2026-140229 in npm's bundled tar until npm bundles tar 8 ([#578](https://github.com/AraneaDev/knossos/issues/578)) ([68ca16c](https://github.com/AraneaDev/knossos/commit/68ca16cda8bec15b7c6d9d99503b36244ae68c16))
* **ci:** accept CVE-2026-140230 and CVE-2026-140231 in npm's bundled tar until npm bundles tar 8 ([#570](https://github.com/AraneaDev/knossos/issues/570)) ([d621529](https://github.com/AraneaDev/knossos/commit/d6215290ffc6dc3e9e8b3059c6381cd3645039f2))
* **ci:** accept CVE-2026-140252 in npm's bundled tar until an npm release bundles a fixed one ([#565](https://github.com/AraneaDev/knossos/issues/565)) ([a341aec](https://github.com/AraneaDev/knossos/commit/a341aec757a35f19f5762937b602f25335fb08dd))
* **ci:** clear the quality image findings that failed the v0.63.1 gate ([#597](https://github.com/AraneaDev/knossos/issues/597)) ([65bfc3f](https://github.com/AraneaDev/knossos/commit/65bfc3ff25448248b9648e21ec137219e99663ee))
* clear more Rust dead-code false positives: binary children, trait imports, cfg re-exports, _test.rs names ([#586](https://github.com/AraneaDev/knossos/issues/586)) ([aad5021](https://github.com/AraneaDev/knossos/commit/aad5021af09ebdfc507f8f6bb71ea0bf4fd6bd3b))
* clear the dead code Knossos reports on itself ([#339](https://github.com/AraneaDev/knossos/issues/339)) ([1f8dde4](https://github.com/AraneaDev/knossos/commit/1f8dde4f2a7f74c0d8d0b8fd2ae7c3af4a81406a))
* close code execution through repository git config and project binaries ([#142](https://github.com/AraneaDev/knossos/issues/142)) ([788245d](https://github.com/AraneaDev/knossos/commit/788245db22fde6c3fb15993cc4fc2b1470120341))
* close the minors left from the notes re-read ([#335](https://github.com/AraneaDev/knossos/issues/335)) ([3e6a0fa](https://github.com/AraneaDev/knossos/commit/3e6a0fa9cca91304c41bc0bc8691f6f3902ab901))
* close the open review findings ([#399](https://github.com/AraneaDev/knossos/issues/399)) ([21b01f6](https://github.com/AraneaDev/knossos/commit/21b01f68318263bd3d9b0a4929450d0465653390))
* component reader and resolution follow-ups ([#115](https://github.com/AraneaDev/knossos/issues/115)) ([2af9f90](https://github.com/AraneaDev/knossos/commit/2af9f90a1987d96a5702e136dceb4d1a298ae6d1))
* count a Celery signature as a probable dispatch, and follow a REST framework view to the validator that chose its field ([#251](https://github.com/AraneaDev/knossos/issues/251)) ([98caca9](https://github.com/AraneaDev/knossos/commit/98caca9e61e2e3420de88f533d2518c244adaf2a))
* count handlers a framework invokes as conventions, and assign their roles only inside the framework ([#280](https://github.com/AraneaDev/knossos/issues/280)) ([61cc87c](https://github.com/AraneaDev/knossos/commit/61cc87cb7bd292a907820797d13f4b90cb4ccf49))
* count inferred boundaries beside declared ones in the pane ([#506](https://github.com/AraneaDev/knossos/issues/506)) ([330f385](https://github.com/AraneaDev/knossos/commit/330f38500c00af8caabb71006d7c9b713542f72b))
* credit magic methods, declarations, object literals and entry points in untested_code; type more Rust and PHP receivers; split three hotspots ([#558](https://github.com/AraneaDev/knossos/issues/558)) ([ec6918e](https://github.com/AraneaDev/knossos/commit/ec6918e20bf7a9d9489eedfb293cbf5aca6e3da9))
* dead-code false positives from main guards, union contracts and VitePress pages ([#391](https://github.com/AraneaDev/knossos/issues/391)) ([d661e8a](https://github.com/AraneaDev/knossos/commit/d661e8a329ef7890b4df02b8b9d9432e219dc502))
* **deps:** bump serde_json to 1.0.157 in the Rust worker for RUSTSEC-2026-0649 ([#580](https://github.com/AraneaDev/knossos/issues/580)) ([004625a](https://github.com/AraneaDev/knossos/commit/004625a1fec717a0b04129d11c7ca82770763919))
* **deps:** move vite to 8.3.4 for the launch-editor advisories ([#380](https://github.com/AraneaDev/knossos/issues/380)) ([7003715](https://github.com/AraneaDev/knossos/commit/70037157764088f1832f5df70fc663fe06a12228))
* **deps:** pin the php 8.5.12 image for the security release ([#387](https://github.com/AraneaDev/knossos/issues/387)) ([77838ce](https://github.com/AraneaDev/knossos/commit/77838cea4fce918860a616868b4c6cab7bdf5b85))
* derive the lint lists, never skip a check silently, and make every report-only step assert its content ([#369](https://github.com/AraneaDev/knossos/issues/369)) ([6492fb2](https://github.com/AraneaDev/knossos/commit/6492fb22fd79cfd1d0c3d69c324e96b33db01385))
* detection follow-ups (shell tests in impact, trait hooks in test reach, core-rule rebuilds, TS const scope, printed shell text, slug marks) ([#550](https://github.com/AraneaDev/knossos/issues/550)) ([5f473c2](https://github.com/AraneaDev/knossos/commit/5f473c2ce9615a45e96b39a2f0125f6ab0a48f6f))
* **discovery:** exclude Claude Code's .claude/worktrees; drop an unused method ([#541](https://github.com/AraneaDev/knossos/issues/541)) ([3e28975](https://github.com/AraneaDev/knossos/commit/3e28975161a2fd3182754777b3bc5f0129a4fb44))
* **docker:** bundle tar 7.5.24 into npm, and accept npm's tar findings only tar 8 fixes ([#567](https://github.com/AraneaDev/knossos/issues/567)) ([8ae5289](https://github.com/AraneaDev/knossos/commit/8ae5289e652f1ca2f60cc282da2c53bcafec24ed))
* drop the web page's unused close and name the hub's contract with the port ([#363](https://github.com/AraneaDev/knossos/issues/363)) ([b363d7b](https://github.com/AraneaDev/knossos/commit/b363d7ba2d83f12813c6561375beb1aebe727c9d))
* drop three classes of false positives from TypeScript scans ([#420](https://github.com/AraneaDev/knossos/issues/420)) ([ff1c4ac](https://github.com/AraneaDev/knossos/commit/ff1c4ac4748aaffd34857a729d0f214b167ba1a8))
* **eval:** report only the comparisons a run planned, and show time in seconds ([#257](https://github.com/AraneaDev/knossos/issues/257)) ([2c658e0](https://github.com/AraneaDev/knossos/commit/2c658e0eab5a87af08a1cf248ea76249bb89f048))
* exclude only mutants that cannot be killed, pin every exclusion, and gate mutation runs on both floors and the population ([#367](https://github.com/AraneaDev/knossos/issues/367)) ([3ccec6d](https://github.com/AraneaDev/knossos/commit/3ccec6d2965fcdc976c4df1dfd64569fe993c90c))
* false positives from a stratified dead-code sample ([#127](https://github.com/AraneaDev/knossos/issues/127)) ([ee4afec](https://github.com/AraneaDev/knossos/commit/ee4afeca922df947ac3a11570f7e7e6e2b64544d))
* false positives from the full dogfood findings report ([#131](https://github.com/AraneaDev/knossos/issues/131)) ([7e52886](https://github.com/AraneaDev/knossos/commit/7e52886b568ac63ac05bab9cf146ee4d706d295e))
* find a component by its last segments, so a class and method without the namespace resolve ([#249](https://github.com/AraneaDev/knossos/issues/249)) ([182b3c0](https://github.com/AraneaDev/knossos/commit/182b3c07b685cb9a34c2792cb56342747ec17218))
* find every dependency cycle in a large graph ([#155](https://github.com/AraneaDev/knossos/issues/155)) ([3c00e2e](https://github.com/AraneaDev/knossos/commit/3c00e2ed3ea864c3b1c453753e10dcb0e2d01bdc))
* findings from another dogfood cycle ([#125](https://github.com/AraneaDev/knossos/issues/125)) ([61b80e5](https://github.com/AraneaDev/knossos/commit/61b80e50d52ffd8407d917a9f80eae117e72c430))
* findings from re-running Knossos over 53 repositories ([#123](https://github.com/AraneaDev/knossos/issues/123)) ([f049ba9](https://github.com/AraneaDev/knossos/commit/f049ba9faea6532d036aa0654709981c6b1adaec))
* first scan that never says it failed, WAL growth and false positives on a large repo ([#595](https://github.com/AraneaDev/knossos/issues/595)) ([32b6885](https://github.com/AraneaDev/knossos/commit/32b6885f6d0d147106fffd0cca5face19b90dba2))
* Fix CLI annotation option validation ([11438e0](https://github.com/AraneaDev/knossos/commit/11438e07f81fae264e936e21dfb8a054ae8ede52))
* follow facade extern crate re-exports and inline paths, keep blanket impls, and stop guessing prelude names in Rust ([#253](https://github.com/AraneaDev/knossos/issues/253)) ([56f6d9d](https://github.com/AraneaDev/knossos/commit/56f6d9d9dbd1b1346fd0d8dcfbda6c91b2dc71fa))
* follow PHP closure scopes, route groups and case-insensitive names ([#169](https://github.com/AraneaDev/knossos/issues/169)) ([caf94f9](https://github.com/AraneaDev/knossos/commit/caf94f9e37287de1bbad1ca12415bcfe2ba82e90))
* four dead-code false positives found scanning a Rust + TypeScript project ([#405](https://github.com/AraneaDev/knossos/issues/405)) ([9d52aa3](https://github.com/AraneaDev/knossos/commit/9d52aa3a273475c4e9f0ab051fa189599a5d3993))
* give dead-code marks a card of their own on the Issues tab ([#583](https://github.com/AraneaDev/knossos/issues/583)) ([a820cc9](https://github.com/AraneaDev/knossos/commit/a820cc9178dab1eeca5c7b726e5f5f0c4ccd1617))
* give each diagnostic its source and project path, mark a cut message, and say how many are not listed ([#224](https://github.com/AraneaDev/knossos/issues/224)) ([4fff877](https://github.com/AraneaDev/knossos/commit/4fff877b34d243f3b77793b781a2178f0e7ec63d))
* give Rust modules and calls the ids the code means ([#167](https://github.com/AraneaDev/knossos/issues/167)) ([c5ee5ac](https://github.com/AraneaDev/knossos/commit/c5ee5ac7c822d5eee470c0bc1e72730efd25545a))
* harden the container, CI and plugin tooling ([#145](https://github.com/AraneaDev/knossos/issues/145)) ([315526c](https://github.com/AraneaDev/knossos/commit/315526c026d08d2980c8003398120fa7afa410ec))
* **health:** lift member reachability to containers ([#105](https://github.com/AraneaDev/knossos/issues/105)) ([877cd02](https://github.com/AraneaDev/knossos/commit/877cd023c03377ac7b429c8a9be1d30a9549779c))
* **hooks:** drop PATH entries that do not resolve ([#144](https://github.com/AraneaDev/knossos/issues/144)) ([5eef0b5](https://github.com/AraneaDev/knossos/commit/5eef0b51fde976ff20211d0b5e15a555466d3f6c))
* **hooks:** make the plugin's guards refuse visibly, check shell-only edits, and test them through the engine ([#368](https://github.com/AraneaDev/knossos/issues/368)) ([db1cc81](https://github.com/AraneaDev/knossos/commit/db1cc81f4572753cf0779d455c7b68a61eb890e4))
* ignore release configuration changes ([#109](https://github.com/AraneaDev/knossos/issues/109)) ([7425156](https://github.com/AraneaDev/knossos/commit/7425156ef89dc54b9542fc286ca03d82fb2f3e02))
* import only the notes file the preview showed ([#448](https://github.com/AraneaDev/knossos/issues/448)) ([6ee90d8](https://github.com/AraneaDev/knossos/commit/6ee90d852b8c9c148b22e8461690025d75238574))
* install the quality tools apart from Debian's Python packages ([#160](https://github.com/AraneaDev/knossos/issues/160)) ([c812c0f](https://github.com/AraneaDev/knossos/commit/c812c0f36b08207209bd5b522f074033e944e186))
* keep a killed worker's signal instead of reading it as a clean exit ([#159](https://github.com/AraneaDev/knossos/issues/159)) ([7ad0ef2](https://github.com/AraneaDev/knossos/commit/7ad0ef295e0d944fe8232715f09af91019dd0a50))
* keep a note on a scanned file on that file, present, without promising it becomes a component ([#356](https://github.com/AraneaDev/knossos/issues/356)) ([2028d17](https://github.com/AraneaDev/knossos/commit/2028d1795d6d165d5e9236345600ce6ff382e3de))
* keep a Result's type through map_err, ok_or and context, and type map to a named variant or function ([#467](https://github.com/AraneaDev/knossos/issues/467)) ([53fd35b](https://github.com/AraneaDev/knossos/commit/53fd35b15f5afa5a3f7a903323949e966bf3dc01))
* keep every discovered path out of a redacted bundle ([#183](https://github.com/AraneaDev/knossos/issues/183)) ([173767e](https://github.com/AraneaDev/knossos/commit/173767ec7ab231b97915b9fa3147112135ff57e5))
* keep the cycles inside one type off the Overview tile, and name them by their type ([#341](https://github.com/AraneaDev/knossos/issues/341)) ([bd3c8ce](https://github.com/AraneaDev/knossos/commit/bd3c8cef5b7c81268fef5667632c0aaada47d1f7))
* keep the data copy test from timing out on a busy machine ([#162](https://github.com/AraneaDev/knossos/issues/162)) ([4ae2191](https://github.com/AraneaDev/knossos/commit/4ae2191b8b7f3002729b5ba6c2d57b19569400ad))
* keep the plugin spec stable across Claude Code test kits ([#158](https://github.com/AraneaDev/knossos/issues/158)) ([6415f69](https://github.com/AraneaDev/knossos/commit/6415f698b56ce25cef786dd2b978c33a544a7715))
* keep the stored edge attributes on each list_usages row ([#238](https://github.com/AraneaDev/knossos/issues/238)) ([e259f9d](https://github.com/AraneaDev/knossos/commit/e259f9d52bc2dd9f37b9b4cf4b9b83585d6806e1))
* keep two panes of one project on one server when theirs dies ([#508](https://github.com/AraneaDev/knossos/issues/508)) ([b6c6c00](https://github.com/AraneaDev/knossos/commit/b6c6c009868749f2c961bf0151a2b81c9e50147d))
* leave recursion inside one type out of the cycles ([#328](https://github.com/AraneaDev/knossos/issues/328)) ([6f84c19](https://github.com/AraneaDev/knossos/commit/6f84c19d820f7cb4dfc54d4c8b5c2ca6003259df))
* let a call through an interface or a parent reach every implementation ([#228](https://github.com/AraneaDev/knossos/issues/228)) ([9f07675](https://github.com/AraneaDev/knossos/commit/9f076750832b953fbceeaa42a76c35ed449e0321))
* let a first scan wait for another writer's lease ([#277](https://github.com/AraneaDev/knossos/issues/277)) ([40bdc5b](https://github.com/AraneaDev/knossos/commit/40bdc5bc0824c0d5c4100e9fda146a58df81d0d9))
* let a pane or tab that was away find its project's server again ([#510](https://github.com/AraneaDev/knossos/issues/510)) ([236c07a](https://github.com/AraneaDev/knossos/commit/236c07a2dc6202e5a0c8c9690478db2de20dda93))
* let a snapshot past the row limit cost the trend its point, not the whole dashboard ([#227](https://github.com/AraneaDev/knossos/issues/227)) ([e41afa2](https://github.com/AraneaDev/knossos/commit/e41afa2efd26f926f74b724ab02a0878e2b50697))
* let a test that launches a Rust binary reach what its main calls ([#590](https://github.com/AraneaDev/knossos/issues/590)) ([febb9e8](https://github.com/AraneaDev/knossos/commit/febb9e8d68b6b36fe9584b5aec018f083ec2521d))
* let a turn's brief wait out a scan the watcher is running instead of failing ([#349](https://github.com/AraneaDev/knossos/issues/349)) ([c6da7a6](https://github.com/AraneaDev/knossos/commit/c6da7a6fad7becf5a5c24ec79f87e29207f8fd8f))
* let a worker run without the core's rules leave out what a scan does ([#287](https://github.com/AraneaDev/knossos/issues/287)) ([9355f61](https://github.com/AraneaDev/knossos/commit/9355f616301110d0f448e01d30f6ce655424f01b))
* let the editor command be set, and say how it failed and where to set another ([#223](https://github.com/AraneaDev/knossos/issues/223)) ([a6acfd4](https://github.com/AraneaDev/knossos/commit/a6acfd4016e1ad5f52f5d8da1e512f8477151d98))
* let the eval's notes helper wait for a busy graph instead of failing at once ([#319](https://github.com/AraneaDev/knossos/issues/319)) ([bd12055](https://github.com/AraneaDev/knossos/commit/bd12055e7ed7f1f62cb3890c2581d4c6c83e5d06))
* let the finder find every kind of component, and keep the strongest matches inside its bound ([#220](https://github.com/AraneaDev/knossos/issues/220)) ([ea3e465](https://github.com/AraneaDev/knossos/commit/ea3e465263fb68a05830a82ae1c0ec27e7e2a968))
* let the pane's key list name all nine tabs and the v key ([#357](https://github.com/AraneaDev/knossos/issues/357)) ([5d2b08b](https://github.com/AraneaDev/knossos/commit/5d2b08b0ac9055a13b82f1697169e333c4d88f5f))
* let the PHP worker run under the memory limit it is started with ([#309](https://github.com/AraneaDev/knossos/issues/309)) ([d5b90b6](https://github.com/AraneaDev/knossos/commit/d5b90b6209e90597ce048ab0b5c141dd731382f0))
* let the quality gate follow a cycle whose members only moved ([#195](https://github.com/AraneaDev/knossos/issues/195)) ([11c43ff](https://github.com/AraneaDev/knossos/commit/11c43ff435199b571db1e1f60608f855ff0cd7d3))
* list untracked files by the tree's .gitignore only, as discovery does ([#316](https://github.com/AraneaDev/knossos/issues/316)) ([dd2a56c](https://github.com/AraneaDev/knossos/commit/dd2a56c3149a3f1d153d67838b7ab198b47eaead))
* m for a note sits in a detail's footer, where a long detail never scrolls it away ([#350](https://github.com/AraneaDev/knossos/issues/350)) ([5c2f23f](https://github.com/AraneaDev/knossos/commit/5c2f23fd8c7043c9da85694f462c869cd6c5070a))
* make every read tool answer what its summary claims ([#177](https://github.com/AraneaDev/knossos/issues/177)) ([066eb32](https://github.com/AraneaDev/knossos/commit/066eb32789776910a3d80eea7ab3c34d9e814db6))
* make the MCP transports and CLI keep their contracts ([#178](https://github.com/AraneaDev/knossos/issues/178)) ([20dc5e4](https://github.com/AraneaDev/knossos/commit/20dc5e4c3fa385b2191581a4c36870991f04c940))
* make untested_code see the tests it missed (launch helpers, prefixes, shell vars, Rust visitors, spec roots) ([#549](https://github.com/AraneaDev/knossos/issues/549)) ([5d5ff4c](https://github.com/AraneaDev/knossos/commit/5d5ff4c81f8eb270dbb80c9a7f14aa351072483e))
* name a class from an uninstalled package by its import, not as unknown ([#489](https://github.com/AraneaDev/knossos/issues/489)) ([13a8cda](https://github.com/AraneaDev/knossos/commit/13a8cda08bf31c8976e40b3ec3562eb195d7dda6))
* name a note on a file by its path, never by its extension ([#353](https://github.com/AraneaDev/knossos/issues/353)) ([418e253](https://github.com/AraneaDev/knossos/commit/418e25308e94b3ec79abf91a347ccb81aa94b4a5))
* name each side of a boundary coupling as the pane names it, and say where each is declared ([#225](https://github.com/AraneaDev/knossos/issues/225)) ([96dc68e](https://github.com/AraneaDev/knossos/commit/96dc68e81daeeace54d0029cb378de89d36a5519))
* name Python modules by the file an import finds ([#168](https://github.com/AraneaDev/knossos/issues/168)) ([dd1fb5b](https://github.com/AraneaDev/knossos/commit/dd1fb5b0e8e07e981019ee92492938c59cf06a69))
* name the recorder type source-reading.js documents ([#201](https://github.com/AraneaDev/knossos/issues/201)) ([2b58e09](https://github.com/AraneaDev/knossos/commit/2b58e09692ef5f6b9f25ced1739628a93658b2b1))
* name the review gate's baseline, and say when it is not base_ref ([#301](https://github.com/AraneaDev/knossos/issues/301)) ([298fa75](https://github.com/AraneaDev/knossos/commit/298fa7592aed22fa43be677f70a26fa2d1c09514))
* never cut a flow path or a cycle short under max_chars ([#278](https://github.com/AraneaDev/knossos/issues/278)) ([7056f2b](https://github.com/AraneaDev/knossos/commit/7056f2bc9cdf97c4d50319470900c113d5ce20ba))
* notice a stale or reinstalled plugin in the eval, whatever its version ([#284](https://github.com/AraneaDev/knossos/issues/284)) ([92ea79c](https://github.com/AraneaDev/knossos/commit/92ea79ceaf4fa097fdf3b7e38fbc4bd3fd28759b))
* one bad input no longer drops a language ([#151](https://github.com/AraneaDev/knossos/issues/151)) ([dfc7311](https://github.com/AraneaDev/knossos/commit/dfc73117a61e29ec30446ddb1d754e12e27f649f))
* open items after 0.52.5 (AnalysisHash layering, impact through Rust trait hooks, continued shell echo) ([#552](https://github.com/AraneaDev/knossos/issues/552)) ([6b6c65a](https://github.com/AraneaDev/knossos/commit/6b6c65ab750770d928e2b3dbe5162bdfd13ae512))
* order scans started in the same second by when they were made, not by their ids ([#219](https://github.com/AraneaDev/knossos/issues/219)) ([64be1a0](https://github.com/AraneaDev/knossos/commit/64be1a06da50617fe28fc5e6e98dba1663affb68))
* pane notes export/import, and a digits-only path in the drift probe ([#449](https://github.com/AraneaDev/knossos/issues/449)) ([c6a3666](https://github.com/AraneaDev/knossos/commit/c6a366688fa969cb80e2f22d430864d324acdca5))
* **pane:** allow and scan a new project from the pane ([#400](https://github.com/AraneaDev/knossos/issues/400)) ([be2b884](https://github.com/AraneaDev/knossos/commit/be2b8844681535dae1f2e75bda8a0bca0fa6e409))
* put project_id in every suggested next step ([#315](https://github.com/AraneaDev/knossos/issues/315)) ([2f13ef8](https://github.com/AraneaDev/knossos/commit/2f13ef8e08beb7205b797ba5fac58e6596646f90))
* **python:** type a receiver by a return annotation, a model manager lookup and a with target ([#269](https://github.com/AraneaDev/knossos/issues/269)) ([882bf17](https://github.com/AraneaDev/knossos/commit/882bf1731a99f184ae94ba430a9aff38397c11f0))
* **query:** bound changed_files_impact by its deadline ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** bound review_diff's quality gate by its budget, with a timeout_ms default of 15000 and a maximum of 30000 ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** demote methods of object literals handed to unseen code ([#119](https://github.com/AraneaDev/knossos/issues/119)) ([16206d9](https://github.com/AraneaDev/knossos/commit/16206d9036ca35ae531249035cf6b560e0a9dcb1))
* **query:** find dead-code candidates over the whole project ([#117](https://github.com/AraneaDev/knossos/issues/117)) ([95c14d9](https://github.com/AraneaDev/knossos/commit/95c14d9db8f605b0be3fc3e16ebedc122db7c855))
* **query:** leave test code out of the pane's over-budget functions ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* raise the query edge cap and check every cycle a change touches ([#329](https://github.com/AraneaDev/knossos/issues/329)) ([1f89979](https://github.com/AraneaDev/knossos/commit/1f89979597681e0cce60ec7585d907c6d258b8f0))
* raise the snapshot byte cap above what the row cap allows ([#268](https://github.com/AraneaDev/knossos/issues/268)) ([d78f84e](https://github.com/AraneaDev/knossos/commit/d78f84ed257e8041dcc6f5f75e2dfb72a1625a66))
* read a class property holding a function as a method, so the calls in its body are its own ([#252](https://github.com/AraneaDev/knossos/issues/252)) ([0ae8f71](https://github.com/AraneaDev/knossos/commit/0ae8f718c1126c57bce9f5e5a4433ff104941da3))
* read a name a Python function binds as its own local ([#188](https://github.com/AraneaDev/knossos/issues/188)) ([789881b](https://github.com/AraneaDev/knossos/commit/789881bb0bf6fe6bccf2d7b628818e334076947d))
* read select! arms, serde-named methods and module paths past a shared name in Rust ([#585](https://github.com/AraneaDev/knossos/issues/585)) ([4f74826](https://github.com/AraneaDev/knossos/commit/4f748268c9a020a661b19d2136691f7637534616))
* read the webpack config a package script names, and the base config it requires ([#239](https://github.com/AraneaDev/knossos/issues/239)) ([1e6f9f5](https://github.com/AraneaDev/knossos/commit/1e6f9f543661b1f94572eb97d8bab4a2ce7d3ba2))
* read Vue, Svelte and Astro components, and the false positives dogfooding found ([#113](https://github.com/AraneaDev/knossos/issues/113)) ([867294b](https://github.com/AraneaDev/knossos/commit/867294be42c4c209cb861f3f3a40ec1ba1f29179))
* read whole-tree git listings under a 64 MB ceiling and warn when the scanned tree cannot be listed ([#473](https://github.com/AraneaDev/knossos/issues/473)) ([f113977](https://github.com/AraneaDev/knossos/commit/f113977de005b99ef5914d13acd7be4d0d9047e2))
* rebuild the runtime image when its source changed ([#306](https://github.com/AraneaDev/knossos/issues/306)) ([ed52714](https://github.com/AraneaDev/knossos/commit/ed5271455b04bfd89db84b2c1b5e4d29e3d0cdb8))
* recompute trend figures when SharedNodeKinds changes ([#314](https://github.com/AraneaDev/knossos/issues/314)) ([b2cc7d1](https://github.com/AraneaDev/knossos/commit/b2cc7d110dfe9721d1257909b146762660676cca))
* refuse invalid budgets, and plant a violation for every numeric floor and the gate baseline ([#366](https://github.com/AraneaDev/knossos/issues/366)) ([391ea30](https://github.com/AraneaDev/knossos/commit/391ea306b2abbe10aeaaa357c76a119d2064f98e))
* replace a worker whose code changed since it started ([#275](https://github.com/AraneaDev/knossos/issues/275)) ([5230a12](https://github.com/AraneaDev/knossos/commit/5230a12147f011256b5e0a2442fad2ddb425d9a9))
* report TypeScript facts the code actually declares ([#170](https://github.com/AraneaDev/knossos/issues/170)) ([70e1675](https://github.com/AraneaDev/knossos/commit/70e167504564a2a5028547e99242b1577d12f59c))
* resolve a call through a child module's re-export to the function it names ([#478](https://github.com/AraneaDev/knossos/issues/478)) ([e6498ba](https://github.com/AraneaDev/knossos/commit/e6498bae367e17945ffbd14a3acd49afcdfcb892))
* resolve Rust glob imports and function-body use statements ([#207](https://github.com/AraneaDev/knossos/issues/207)) ([5265567](https://github.com/AraneaDev/knossos/commit/5265567ff0d9d3e54c864456e0f00ae2420abfd4))
* resolve Rust receivers and re-exports across files ([#204](https://github.com/AraneaDev/knossos/issues/204)) ([7e89a52](https://github.com/AraneaDev/knossos/commit/7e89a526797958006329981f92be121b344c88b9))
* resolve the Rust false positives found scanning theseus, and the Argos-MCP follow-ups ([#453](https://github.com/AraneaDev/knossos/issues/453)) ([db718d0](https://github.com/AraneaDev/knossos/commit/db718d0420e918232949d2ce48523551c1610708))
* **rust:** type a call on a function's result, and a receiver typed by an alias ([#270](https://github.com/AraneaDev/knossos/issues/270)) ([964a894](https://github.com/AraneaDev/knossos/commit/964a8941611be2b41a20b9c16578fd759d692245))
* say what was silent: unknown migrations and a timed-out brief ([#332](https://github.com/AraneaDev/knossos/issues/332)) ([d4995f0](https://github.com/AraneaDev/knossos/commit/d4995f0f81c88640bf0ff19736f07f7cc0ae499b))
* say why the session brief came out empty ([#285](https://github.com/AraneaDev/knossos/issues/285)) ([1ffb1a4](https://github.com/AraneaDev/knossos/commit/1ffb1a4e9ba45ad970c1e6e0e6b5e300ba4699c6))
* scope git to nested projects and let watch converge or stop ([#180](https://github.com/AraneaDev/knossos/issues/180)) ([6b25570](https://github.com/AraneaDev/knossos/commit/6b25570a082a5c18939829c3532c5c585f4234fc))
* scroll a field and the note's question into view before they take the keys ([#351](https://github.com/AraneaDev/knossos/issues/351)) ([f137ddb](https://github.com/AraneaDev/knossos/commit/f137ddb53608479c3cc2dc2a2d4e6e430d63c45f))
* send a request without parameters as an object, so workers answer shutdown ([#486](https://github.com/AraneaDev/knossos/issues/486)) ([9bd0855](https://github.com/AraneaDev/knossos/commit/9bd08558d17bf1babad291fcbccd19a9fd7abab4))
* send the pane's token only to a server that proved it is this project's ([#513](https://github.com/AraneaDev/knossos/issues/513)) ([4f417e3](https://github.com/AraneaDev/knossos/commit/4f417e38d6409da9c87c3c4c26e9598d86008591))
* set the core's memory limit instead of inheriting the host's ([#154](https://github.com/AraneaDev/knossos/issues/154)) ([5bed1ec](https://github.com/AraneaDev/knossos/commit/5bed1ec10a7e3cdbb8f03d3916acca021b69deb5))
* show a scan another process runs, and stop reporting reached code as dead or untested ([#246](https://github.com/AraneaDev/knossos/issues/246)) ([d3e1893](https://github.com/AraneaDev/knossos/commit/d3e18939b23b12169ee4b43a6510b4fe3040c444))
* show a spinner while the pane reads the graph, not an error during a cold start ([#359](https://github.com/AraneaDev/knossos/issues/359)) ([2b70014](https://github.com/AraneaDev/knossos/commit/2b70014de157ba9c0c33c407dfd91fd5c0f1bf86))
* show the pane's key list in place of the tab, so nothing drawn later pushes it out of view ([#222](https://github.com/AraneaDev/knossos/issues/222)) ([2137359](https://github.com/AraneaDev/knossos/commit/21373599cbe328f52e12ba1eb7872360bf42e409))
* stop the blast radius and test reach calling tested code untested ([#218](https://github.com/AraneaDev/knossos/issues/218)) ([2d9204e](https://github.com/AraneaDev/knossos/commit/2d9204e25822381e7de204b50494662f63eb51dc))
* stop tracking a node_modules symlink and ignore it in any form ([#165](https://github.com/AraneaDev/knossos/issues/165)) ([833161b](https://github.com/AraneaDev/knossos/commit/833161b0e54b0f970393c64a216da1a439e5657a))
* take a note in the footer, where a long detail cannot scroll it away ([#352](https://github.com/AraneaDev/knossos/issues/352)) ([5428139](https://github.com/AraneaDev/knossos/commit/54281393b007f5e8921069a00d2709706cf9750a))
* take over a scan lease whose process is gone ([#233](https://github.com/AraneaDev/knossos/issues/233)) ([23e8f76](https://github.com/AraneaDev/knossos/commit/23e8f763c859d5ebc9b31e86fe8ca421cfb90e7b))
* take the no-change shortcut on projects with boundaries in knossos.json ([#445](https://github.com/AraneaDev/knossos/issues/445)) ([a2f62ba](https://github.com/AraneaDev/knossos/commit/a2f62ba00fe1e736493143938f75b75e03fcceb2))
* take the terminal's background when it answers late, and shoot the last three screenshots again ([#517](https://github.com/AraneaDev/knossos/issues/517)) ([916ded7](https://github.com/AraneaDev/knossos/commit/916ded77389e60ced223bee1ddf98fcf9a70e776))
* test-fidelity gap sweep before Momus/Nemesis retire ([#534](https://github.com/AraneaDev/knossos/issues/534)) ([79bb8ab](https://github.com/AraneaDev/knossos/commit/79bb8abf7a8ba05fcc2f84ff35eb50933d54a3f3))
* **test-fidelity:** close the gaps a self-audit found in Python, PHP and TypeScript ([#543](https://github.com/AraneaDev/knossos/issues/543)) ([d6e4faf](https://github.com/AraneaDev/knossos/commit/d6e4faf12374dfadfca3a8d343f99d452bd8b52a))
* **test-fidelity:** close the gaps the Momus/Nemesis side-by-side found ([#536](https://github.com/AraneaDev/knossos/issues/536)) ([0aa850b](https://github.com/AraneaDev/knossos/commit/0aa850b5c0a4642cc6dcc3fe494e3c9285eefca5))
* **test-fidelity:** count every class a PHP test names; one dependency per Python package import ([#545](https://github.com/AraneaDev/knossos/issues/545)) ([9995228](https://github.com/AraneaDev/knossos/commit/99952289975e142b79cce857fe6eb6969a83ab2f))
* **test-fidelity:** say when no type of a packaged language declares deserialisable fields ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* the Python scanner follows a visitor's dispatch, a test's path-loaded fixture and a class's __init__ ([#348](https://github.com/AraneaDev/knossos/issues/348)) ([c26af05](https://github.com/AraneaDev/knossos/commit/c26af053669e3892f27ff566e570407e97d7cc86))
* the remaining false positives from the dead-code sample ([#129](https://github.com/AraneaDev/knossos/issues/129)) ([32c31b3](https://github.com/AraneaDev/knossos/commit/32c31b337b256bbe671b66c2e51edaa9f4c23b9c))
* three correctness bugs from an outside performance report ([#410](https://github.com/AraneaDev/knossos/issues/410)) ([e4d34ee](https://github.com/AraneaDev/knossos/commit/e4d34ee1aa8da06b711c17c3cf0997f6bfb7f806))
* **tools:** leave import preludes and block comments out of duplicate detection ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **tools:** retry a rate-limited link and warn rather than fail on a persistent 429 ([#138](https://github.com/AraneaDev/knossos/issues/138)) ([aa003f5](https://github.com/AraneaDev/knossos/commit/aa003f56fffad0dce60cb13763458df3b1278ebb))
* treat Python imports under TYPE_CHECKING as type-only ([#197](https://github.com/AraneaDev/knossos/issues/197)) ([87d619e](https://github.com/AraneaDev/knossos/commit/87d619ee0bd72f866b492d96a5c8f843cf2afc88))
* trim notes after evidence and legends, not with them ([#326](https://github.com/AraneaDev/knossos/issues/326)) ([edfc290](https://github.com/AraneaDev/knossos/commit/edfc290cee4d33ac85eef8eda3dbbe5021864b62))
* type a loop over a property documented as a list, and a copy of a typed variable ([#296](https://github.com/AraneaDev/knossos/issues/296)) ([3180ff9](https://github.com/AraneaDev/knossos/commit/3180ff9e5ad8951ff87a72cfea692f1bcbe215a5))
* type a PHP variable assigned from a typed property ([#203](https://github.com/AraneaDev/knossos/issues/203)) ([71e4ba6](https://github.com/AraneaDev/knossos/commit/71e4ba6e4531333e7c58659cd6d16d577078b50e))
* type Python receivers held as optional collaborators ([#202](https://github.com/AraneaDev/knossos/issues/202)) ([e9c0423](https://github.com/AraneaDev/knossos/commit/e9c0423ed9fca583ffe00667a623d4cde468c936))
* type Rust receivers across cfg alternatives, block globs and Option chains, and leave untyped-only dead-code candidates out ([#465](https://github.com/AraneaDev/knossos/issues/465)) ([40a5607](https://github.com/AraneaDev/knossos/commit/40a56079cab65db1ae082dd2dba8cc4d9c717e18))
* type Rust receivers through returns, patterns and bounds, and rank untyped-only dead-code candidates last ([#461](https://github.com/AraneaDev/knossos/issues/461)) ([d4ac828](https://github.com/AraneaDev/knossos/commit/d4ac828a29bcfea1c51de69ad52af19535eef7f3))
* type the receivers behind Knossos's own dead-code candidates ([#187](https://github.com/AraneaDev/knossos/issues/187)) ([b7069c3](https://github.com/AraneaDev/knossos/commit/b7069c3a8833448cbd8879254e836661f06cce9c))
* type the variable of a catch by the class it catches, so calls on a caught exception resolve ([#236](https://github.com/AraneaDev/knossos/issues/236)) ([c0f1a9a](https://github.com/AraneaDev/knossos/commit/c0f1a9aeee807bb3e8d1a05ec634f369fb54e7e7))
* **typescript:** count a table lookup as a reference to the functions it can reach ([#370](https://github.com/AraneaDev/knossos/issues/370)) ([0ae90da](https://github.com/AraneaDev/knossos/commit/0ae90dae9d402911cb79fed5c3aeadbe6b409822))
* **typescript:** hold functions written as IIFEs, wrapped properties and literal properties ([#267](https://github.com/AraneaDev/knossos/issues/267)) ([488fc16](https://github.com/AraneaDev/knossos/commit/488fc1617fb7217916472881d370fb06c1db5984))
* unregister from Claude Code before stopping containers in uninstall.sh ([#522](https://github.com/AraneaDev/knossos/issues/522)) ([d4716fa](https://github.com/AraneaDev/knossos/commit/d4716faf429f4de14c985af1d3a77d02aae99be3))
* **web:** scroll the pane's lists with a finger on touch screens ([#432](https://github.com/AraneaDev/knossos/issues/432)) ([4d2985a](https://github.com/AraneaDev/knossos/commit/4d2985aae98b47e4ddd9de0869f997900db39b97))
* **workers:** attribute a uses_hook edge to vue or react by what the hook's file imports ([#412](https://github.com/AraneaDev/knossos/issues/412)) ([c909c4d](https://github.com/AraneaDev/knossos/commit/c909c4d87db61d77562c37aa1ac8c13574988b04))
* **workers:** treat a super call of a method's own name as an override ([#403](https://github.com/AraneaDev/knossos/issues/403)) ([8c225b8](https://github.com/AraneaDev/knossos/commit/8c225b8a2ad92c78d88025b550ea3f56d715047d))
* **workers:** type a Rust binding by the return type of a function the file declares ([#408](https://github.com/AraneaDev/knossos/issues/408)) ([eab5c8e](https://github.com/AraneaDev/knossos/commit/eab5c8e3886306e61248829c79c6fda36cc77c6c))


### Performance

* build the dependency-cycle graph without a nested array per edge ([#424](https://github.com/AraneaDev/knossos/issues/424)) ([4b601f0](https://github.com/AraneaDev/knossos/commit/4b601f0769f4f973f526d9a3186341939d79f96d))
* check a scan's foreign keys over its own project and prune large tables by primary key ([#474](https://github.com/AraneaDev/knossos/issues/474)) ([bfc46ae](https://github.com/AraneaDev/knossos/commit/bfc46ae23a83a683baebf6d8c1c6a75b0095f7ad))
* count a diagram's degrees from the endpoint indexes when every confidence is admitted ([#430](https://github.com/AraneaDev/knossos/issues/430)) ([ec5e90f](https://github.com/AraneaDev/knossos/commit/ec5e90f8942bc2cf966e0795e545c1e47aa155a0))
* count hub degrees and read boundary memberships from indexes alone ([#422](https://github.com/AraneaDev/knossos/issues/422)) ([da43cdc](https://github.com/AraneaDev/knossos/commit/da43cdc7bfbacdee8ddc23da44d1bad1fbb5b02f))
* cut the text every MCP tool definition carries, so the tool list costs a quarter less context per turn ([#254](https://github.com/AraneaDev/knossos/issues/254)) ([c7ad1cd](https://github.com/AraneaDev/knossos/commit/c7ad1cd18e618d43bbf2a23af615b13360745be1))
* decode a node's attributes once and look up convention roles by key in dead-code classification ([#416](https://github.com/AraneaDev/knossos/issues/416)) ([7940f52](https://github.com/AraneaDev/knossos/commit/7940f52ceb5404daff8475a62674b351276ce6f5))
* leave nodes, edges, classifications and memberships on the scan that wrote them ([#477](https://github.com/AraneaDev/knossos/issues/477)) ([03ac2db](https://github.com/AraneaDev/knossos/commit/03ac2db03bdde74fd05a3b570a79d0e6ecf37ed9))
* let a query-time knossos.json edit reuse every cached file ([#302](https://github.com/AraneaDev/knossos/issues/302)) ([b6bc3fc](https://github.com/AraneaDev/knossos/commit/b6bc3fc17f64e95eedc719476b716cf4b2989a6c))
* **query:** read suggest_location's members by boundary and share max_members fairly ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** stream only the edges architecture policies can match in check_architecture ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* quick wins for the session brief, SQLite and the PHP workers ([#587](https://github.com/AraneaDev/knossos/issues/587)) ([8a05d04](https://github.com/AraneaDev/knossos/commit/8a05d04e292210e327e405d4d658d63b088e4c4e))
* rank and cut the file fan-in before reading its dependents' boundaries ([#221](https://github.com/AraneaDev/knossos/issues/221)) ([2e46345](https://github.com/AraneaDev/knossos/commit/2e4634502e4b770e44502e71f441f02c4eb2aa3f))
* read degrees and boundaries only for the nodes that stay dead-code candidates ([#418](https://github.com/AraneaDev/knossos/issues/418)) ([6305b56](https://github.com/AraneaDev/knossos/commit/6305b5652a13aa3eaf20fee08aa6f15f22d94c58))
* read file_context's edges and nodes from the file out, not from the whole project ([#426](https://github.com/AraneaDev/knossos/issues/426)) ([82530b3](https://github.com/AraneaDev/knossos/commit/82530b3b639e6f1ac61af8bc2f8923a04ac5d20d))
* read whole-project edges in source order and seek the untested walk by source ([#429](https://github.com/AraneaDev/knossos/issues/429)) ([eb8de19](https://github.com/AraneaDev/knossos/commit/eb8de1917a5ec2081a1de663df09021c71e24a5c))
* seek a node's edges once, not once per kind, in the dead-code candidate search ([#414](https://github.com/AraneaDev/knossos/issues/414)) ([7945d6a](https://github.com/AraneaDev/knossos/commit/7945d6acd60cfb14a53977cc394c5146bb09f8be))
* seek the members, top dependents and member-seeded edges changed_files_impact reads ([#427](https://github.com/AraneaDev/knossos/issues/427)) ([f3bff69](https://github.com/AraneaDev/knossos/commit/f3bff6971cf7328e019e501f5b4c7e02fb8582a6))
* state each read once in the TypeScript worker's reply ([#487](https://github.com/AraneaDev/knossos/issues/487)) ([e4962e0](https://github.com/AraneaDev/knossos/commit/e4962e083bff439ebbe366776f8bb09242c9b60f))
* stop the TypeScript worker re-walking the compiler's shared lookup lists for every file ([#485](https://github.com/AraneaDev/knossos/issues/485)) ([d03462a](https://github.com/AraneaDev/knossos/commit/d03462a11dbc0c66c0f4b72d8c603dc1c6dfbdaf))
* store a snapshot's gzip bytes as a BLOB instead of base64 text ([#476](https://github.com/AraneaDev/knossos/issues/476)) ([ad9c010](https://github.com/AraneaDev/knossos/commit/ad9c010e38d694f087e51d64836d146d92247640))


### Refactoring

* answer the pane's rings, routes and finder with the core queries ([#336](https://github.com/AraneaDev/knossos/issues/336)) ([efe5244](https://github.com/AraneaDev/knossos/commit/efe5244a0c6e29e950638c901457c6bad227a66b))
* break the namespace cycles in src and wire the query services outside the facade ([#200](https://github.com/AraneaDev/knossos/issues/200)) ([c0f274f](https://github.com/AraneaDev/knossos/commit/c0f274f38b116795446a1a14120ba82ddd90ecbf))
* deduplicate tool bindings, edge collapse and shared helpers ([#389](https://github.com/AraneaDev/knossos/issues/389)) ([3d7f88f](https://github.com/AraneaDev/knossos/commit/3d7f88f2fde97f389a4fbd1b73abef718497d12c))
* **discovery:** read enrichers.json only through load() ([#379](https://github.com/AraneaDev/knossos/issues/379)) ([c5f4811](https://github.com/AraneaDev/knossos/commit/c5f481188d0b5efec82d420d1edbcd66cab0fee7))
* extract the MCP dispatcher from the stdio server ([#194](https://github.com/AraneaDev/knossos/issues/194)) ([652faf2](https://github.com/AraneaDev/knossos/commit/652faf20d8dc80222959613459c55f354ec7d436))
* move the scan ledger and scan target into Scan ([#206](https://github.com/AraneaDev/knossos/issues/206)) ([303f3f5](https://github.com/AraneaDev/knossos/commit/303f3f5873a2602c72e973dae8ac0f224d6bdf2e))
* remove three items Knossos reports dead in its own code ([#463](https://github.com/AraneaDev/knossos/issues/463)) ([a0bd75f](https://github.com/AraneaDev/knossos/commit/a0bd75fa570ed728713aa78acad8e82e6ebc8cb7))
* second decompose pass with migration lock, CommonJS inference and one error-code table ([#388](https://github.com/AraneaDev/knossos/issues/388)) ([4bd4917](https://github.com/AraneaDev/knossos/commit/4bd491765d51185cd73d0316c539533e7c39d471))
* split over-budget functions and lower the maintainability budgets to complexity 28, lines 127 and 0 duplicates ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* split ProjectDiscoverer into a walker, readers and resolvers ([#185](https://github.com/AraneaDev/knossos/issues/185)) ([ad0840f](https://github.com/AraneaDev/knossos/commit/ad0840fbe5e558ab63a01683b0c1e5c09c0707a2))
* split the complexity hotspots (TS collector, PHP FactCollector, ShellManifest) and fold duplicates ([#554](https://github.com/AraneaDev/knossos/issues/554)) ([75e9d35](https://github.com/AraneaDev/knossos/commit/75e9d3564377dd18748f9dc61bccc05cb2d293c9))
* split the dead-code inheritance graph, diagram export, tree walk and annotation writes ([#199](https://github.com/AraneaDev/knossos/issues/199)) ([24c54cd](https://github.com/AraneaDev/knossos/commit/24c54cd2cd3524846419a5f1a293189389ace786))
* split the PHP worker's fact collector ([#196](https://github.com/AraneaDev/knossos/issues/196)) ([9d490ac](https://github.com/AraneaDev/knossos/commit/9d490ac13c8cdedd824dbb520e067dc8b4ab65c1))
* split the Python worker into a package ([#192](https://github.com/AraneaDev/knossos/issues/192)) ([ccab5bd](https://github.com/AraneaDev/knossos/commit/ccab5bdbfda63b006757e65ba666c73b8dcdca98))
* split the reconciler, read-set invalidator and scan request building ([#198](https://github.com/AraneaDev/knossos/issues/198)) ([fe897b1](https://github.com/AraneaDev/knossos/commit/fe897b15dbf33d2fe9d8e3477b752787ac313fc2))
* split the Rust worker's visitor and server into modules ([#191](https://github.com/AraneaDev/knossos/issues/191)) ([5d3ae75](https://github.com/AraneaDev/knossos/commit/5d3ae755dc49fd8fb75b7ad8a66b60a3c8b0e36a))
* split the topology and catalog query services ([#189](https://github.com/AraneaDev/knossos/issues/189)) ([a550468](https://github.com/AraneaDev/knossos/commit/a55046857493a9e4d4ffef9037097ce1278ced96))
* split the TypeScript scanner into modules ([#190](https://github.com/AraneaDev/knossos/issues/190)) ([8bee6f4](https://github.com/AraneaDev/knossos/commit/8bee6f406313026c6bef482945f30ffb344c74aa))
* **test-fidelity:** drop TestFidelityAnalysis::analyze, a test-only wrapper of report() ([#547](https://github.com/AraneaDev/knossos/issues/547)) ([159450c](https://github.com/AraneaDev/knossos/commit/159450cda7a590a159aa921a6c0277478b12ee00))

## [0.63.1](https://github.com/AraneaDev/knossos/compare/v0.63.0...v0.63.1) (2026-12-11)


### Fixes

* first scan that never says it failed, WAL growth and false positives on a large repo ([#595](https://github.com/AraneaDev/knossos/issues/595)) ([32b6885](https://github.com/AraneaDev/knossos/commit/32b6885f6d0d147106fffd0cca5face19b90dba2))

## [0.63.0](https://github.com/AraneaDev/knossos/compare/v0.62.3...v0.63.0) (2026-12-08)


### Features

* steer agents to Knossos at the moment they decide how to look ([#592](https://github.com/AraneaDev/knossos/issues/592)) ([4df0df9](https://github.com/AraneaDev/knossos/commit/4df0df9dc6d74bc39d8ca54f085dae492a218d45))

## [0.62.3](https://github.com/AraneaDev/knossos/compare/v0.62.2...v0.62.3) (2026-12-08)


### Fixes

* let a test that launches a Rust binary reach what its main calls ([#590](https://github.com/AraneaDev/knossos/issues/590)) ([febb9e8](https://github.com/AraneaDev/knossos/commit/febb9e8d68b6b36fe9584b5aec018f083ec2521d))

## [0.62.2](https://github.com/AraneaDev/knossos/compare/v0.62.1...v0.62.2) (2026-12-07)


### Performance

* quick wins for the session brief, SQLite and the PHP workers ([#587](https://github.com/AraneaDev/knossos/issues/587)) ([8a05d04](https://github.com/AraneaDev/knossos/commit/8a05d04e292210e327e405d4d658d63b088e4c4e))

## [0.62.1](https://github.com/AraneaDev/knossos/compare/v0.62.0...v0.62.1) (2026-12-07)


### Fixes

* clear more Rust dead-code false positives: binary children, trait imports, cfg re-exports, _test.rs names ([#586](https://github.com/AraneaDev/knossos/issues/586)) ([aad5021](https://github.com/AraneaDev/knossos/commit/aad5021af09ebdfc507f8f6bb71ea0bf4fd6bd3b))
* give dead-code marks a card of their own on the Issues tab ([#583](https://github.com/AraneaDev/knossos/issues/583)) ([a820cc9](https://github.com/AraneaDev/knossos/commit/a820cc9178dab1eeca5c7b726e5f5f0c4ccd1617))
* read select! arms, serde-named methods and module paths past a shared name in Rust ([#585](https://github.com/AraneaDev/knossos/issues/585)) ([4f74826](https://github.com/AraneaDev/knossos/commit/4f748268c9a020a661b19d2136691f7637534616))

## [0.62.0](https://github.com/AraneaDev/knossos/compare/v0.61.0...v0.62.0) (2026-12-07)


### Features

* show dead code marked intentional or false positive beside the candidates ([#579](https://github.com/AraneaDev/knossos/issues/579)) ([386866e](https://github.com/AraneaDev/knossos/commit/386866e25de6728edd38d3fdd84a7fb61179198e))


### Fixes

* **deps:** bump serde_json to 1.0.157 in the Rust worker for RUSTSEC-2026-0649 ([#580](https://github.com/AraneaDev/knossos/issues/580)) ([004625a](https://github.com/AraneaDev/knossos/commit/004625a1fec717a0b04129d11c7ca82770763919))

## [0.61.0](https://github.com/AraneaDev/knossos/compare/v0.60.0...v0.61.0) (2026-12-06)


### Features

* follow functions an object literal hands a factory that destructures and calls them ([15cfd6b](https://github.com/AraneaDev/knossos/commit/15cfd6ba018ae9455b67e6b04e897b2a008bb592))


### Fixes

* **ci:** accept CVE-2026-140229 in npm's bundled tar until npm bundles tar 8 ([#578](https://github.com/AraneaDev/knossos/issues/578)) ([68ca16c](https://github.com/AraneaDev/knossos/commit/68ca16cda8bec15b7c6d9d99503b36244ae68c16))

## [0.60.0](https://github.com/AraneaDev/knossos/compare/v0.59.0...v0.60.0) (2026-12-05)


### Features

* see calls in module-level macros and clap value parsers, and qualify macro-only modules as possibly dead ([#574](https://github.com/AraneaDev/knossos/issues/574)) ([fb07344](https://github.com/AraneaDev/knossos/commit/fb07344d25ef0759542ee29aa2189cc2ae3bf2c3))

## [0.59.0](https://github.com/AraneaDev/knossos/compare/v0.58.0...v0.59.0) (2026-12-03)


### Features

* **python-worker:** honour pytest's python_files when deciding which modules are tests and which files are test code ([39d54c3](https://github.com/AraneaDev/knossos/commit/39d54c3fa41fedcf1ae23906162e167a8b9f5432))
* **query:** report how many cycles touch a review's change, when the cycle search finished ([39d54c3](https://github.com/AraneaDev/knossos/commit/39d54c3fa41fedcf1ae23906162e167a8b9f5432))

## [0.58.0](https://github.com/AraneaDev/knossos/compare/v0.57.0...v0.58.0) (2026-12-03)


### Features

* **python-worker:** read pytest's pythonpath from every config file pytest reads, and follow conftest sys.path additions ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** read review_diff's impacted set with one walk so limit caps only the listed components, and add change.impacted_total ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** report truncation_reasons on review_diff's change, policy and cycle sections and on changed_files_impact ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **rust-worker:** list serde-renamed fields under the keys serde reads, and hold closed Rust field lists to exact keys ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* scale omitted time budgets with the graph's size for the eight walk tools ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **scan:** warm the pane's trend figures and review_diff's baseline gate figures after every scan, and cache the live trend point ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))


### Fixes

* **ci:** accept CVE-2026-140230 and CVE-2026-140231 in npm's bundled tar until npm bundles tar 8 ([#570](https://github.com/AraneaDev/knossos/issues/570)) ([d621529](https://github.com/AraneaDev/knossos/commit/d6215290ffc6dc3e9e8b3059c6381cd3645039f2))
* **query:** bound changed_files_impact by its deadline ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** bound review_diff's quality gate by its budget, with a timeout_ms default of 15000 and a maximum of 30000 ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** leave test code out of the pane's over-budget functions ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **test-fidelity:** say when no type of a packaged language declares deserialisable fields ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **tools:** leave import preludes and block comments out of duplicate detection ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))


### Performance

* **query:** read suggest_location's members by boundary and share max_members fairly ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))
* **query:** stream only the edges architecture policies can match in check_architecture ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))


### Refactoring

* split over-budget functions and lower the maintainability budgets to complexity 28, lines 127 and 0 duplicates ([3d05ee5](https://github.com/AraneaDev/knossos/commit/3d05ee5fafcbbe6fdb2c4cdc6d66d0e3078b7e56))

## [0.57.0](https://github.com/AraneaDev/knossos/compare/v0.56.0...v0.57.0) (2026-12-02)


### ⚠ BREAKING CHANGES

* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442))
* bare knossos no longer prints the usage list; use knossos usage.
* repeated edges of one kind between the same source and target are now one edge, collapsed in the core for every language. PHP never collapsed before, so list_usages and review evidence show one site per source and target, the one with the highest confidence. The other scanners used their own rules, so their edge counts and some edge ids change once on the first rescan.
* the CLI now reports a refused root, an unsafe path or an invalid project configuration as KNOSSOS_UNSAFE_PATH instead of KNOSSOS_DISCOVERY_ERROR, and a busy database as KNOSSOS_DATABASE_BUSY with a fixed message instead of KNOSSOS_STORAGE_ERROR, matching the MCP server.

### Features

* [@external](https://github.com/external) policies, orphaned notes, container watcher, larger snapshots ([#333](https://github.com/AraneaDev/knossos/issues/333)) ([6e2698e](https://github.com/AraneaDev/knossos/commit/6e2698ea312c3d4cfdfd4cc3173e75d2762bb1ee))
* a Branch tab that says first whether the branch broke anything ([#344](https://github.com/AraneaDev/knossos/issues/344)) ([05464bb](https://github.com/AraneaDev/knossos/commit/05464bb1e48838515a03ab45cc342ca159d9b814))
* a Celery task submission dispatches the task it queues ([#241](https://github.com/AraneaDev/knossos/issues/241)) ([dc2beb4](https://github.com/AraneaDev/knossos/commit/dc2beb44a80e9a30a593f6d0e95dd96839c6f404))
* a livelier, Claude Code native look for the pane, with a width gauge ([#343](https://github.com/AraneaDev/knossos/issues/343)) ([0e54027](https://github.com/AraneaDev/knossos/commit/0e540270447fdec396976ef19a39f49870e796b9))
* a Notes tab in the pane ([#338](https://github.com/AraneaDev/knossos/issues/338)) ([09d749c](https://github.com/AraneaDev/knossos/commit/09d749c4ab7e2d6abc53a939c8e49aaa5aaec6ec))
* a Notes tab you can read as a tree of where the notes live ([#345](https://github.com/AraneaDev/knossos/issues/345)) ([c11f972](https://github.com/AraneaDev/knossos/commit/c11f9722cc85cdd74b2ea4720093fcf81d7d0414))
* add uninstall.sh, and rehearse the install lifecycle with Theseus ([#519](https://github.com/AraneaDev/knossos/issues/519)) ([115f3c0](https://github.com/AraneaDev/knossos/commit/115f3c02f3a194f81f6286920a08cce975350a51))
* **annotations:** let an agent confirm a stale note ([#394](https://github.com/AraneaDev/knossos/issues/394)) ([4d0e4eb](https://github.com/AraneaDev/knossos/commit/4d0e4eb6e05ce0380b8c208cc20d74abf761fb1c))
* **annotations:** span-level staleness and note moves ([#397](https://github.com/AraneaDev/knossos/issues/397)) ([172c6e2](https://github.com/AraneaDev/knossos/commit/172c6e25e78cbf5c8703898fb8b5dafb7c0d6b12))
* answer a function with the line to call it by ([#494](https://github.com/AraneaDev/knossos/issues/494)) ([fa6af0f](https://github.com/AraneaDev/knossos/commit/fa6af0fdf71f4bcdc071534bdd03b8c1cf26c92a))
* brief an agent on a new file from stored folder facts ([#481](https://github.com/AraneaDev/knossos/issues/481)) ([596ce9e](https://github.com/AraneaDev/knossos/commit/596ce9e5cbd0b005351ab6a13cdf580ffe9f67d1))
* **cli:** manage enrichers and mark identity hops in the pane ([#376](https://github.com/AraneaDev/knossos/issues/376)) ([d142d5b](https://github.com/AraneaDev/knossos/commit/d142d5b449743d704ed0b45106b709be5f0950a5))
* close graph gaps the notes recorded ([#395](https://github.com/AraneaDev/knossos/issues/395)) ([f288686](https://github.com/AraneaDev/knossos/commit/f288686f7a357c204d84869680812bfd05e1bd2c))
* decompose pass with branch gate, config, CLI and scanner fixes ([#382](https://github.com/AraneaDev/knossos/issues/382)) ([2165641](https://github.com/AraneaDev/knossos/commit/2165641d04c8b4cd630adce618c5f3eb3607c080))
* draw the panes on the terminal's own background, and stop reporting called TypeScript methods as dead ([#440](https://github.com/AraneaDev/knossos/issues/440)) ([d446d4a](https://github.com/AraneaDev/knossos/commit/d446d4ae2ed07278d93dd84f715915bdfee889e3))
* **eval:** add a hard tier to the eval harness, with per-tier planning, reports and calibration ([#258](https://github.com/AraneaDev/knossos/issues/258)) ([ed67cd0](https://github.com/AraneaDev/knossos/commit/ed67cd05c2fb96d59403b192491b34e912fe8391))
* **eval:** measure whether a note saves the next agent work ([#264](https://github.com/AraneaDev/knossos/issues/264)) ([9c11947](https://github.com/AraneaDev/knossos/commit/9c119473ec611f6ff72a007db400a37d3fbdebc2))
* export and import a project's notes ([#446](https://github.com/AraneaDev/knossos/issues/446)) ([bb9f70d](https://github.com/AraneaDev/knossos/commit/bb9f70d130d929be6f20144a9471ade343425234))
* find a component by the file that declares it ([#274](https://github.com/AraneaDev/knossos/issues/274)) ([efbc233](https://github.com/AraneaDev/knossos/commit/efbc233085a53c06eaa7cde3e96e6c425e7d44c8))
* find a component by the text of a note on it ([#271](https://github.com/AraneaDev/knossos/issues/271)) ([2c0f5b4](https://github.com/AraneaDev/knossos/commit/2c0f5b442a5e1e5e6bcb5951baf1b83c336e7aa0))
* find a note in search even when the graph does not hold its name ([#303](https://github.com/AraneaDev/knossos/issues/303)) ([efdcafa](https://github.com/AraneaDev/knossos/commit/efdcafa01a85c225573ee54097ffc821eb9faa4c))
* follow a flow from an interface or parent method into its implementations ([#288](https://github.com/AraneaDev/knossos/issues/288)) ([182ce42](https://github.com/AraneaDev/knossos/commit/182ce42a5979e809cd43802e8c194c2b0d4ed194))
* follow a request from its caller through the route it resolves to ([#242](https://github.com/AraneaDev/knossos/issues/242)) ([78001dd](https://github.com/AraneaDev/knossos/commit/78001dde4090837bd50740f828be49af68f8e9ba))
* follow Django include() and DRF routers to the full URL ([#291](https://github.com/AraneaDev/knossos/issues/291)) ([a30e1eb](https://github.com/AraneaDev/knossos/commit/a30e1eb015f2aec12524a4486cd5cc1fcc5fae00))
* get agents to record what a Knossos answer missed ([#266](https://github.com/AraneaDev/knossos/issues/266)) ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* give a snapshot past the row cap a partial trend point of what it still counts ([#229](https://github.com/AraneaDev/knossos/issues/229)) ([16f55df](https://github.com/AraneaDev/knossos/commit/16f55dfbd6f04eb8dd965fe071bae01c727d39ab))
* improve Laravel analysis and clarify candidate confidence in the pane ([#244](https://github.com/AraneaDev/knossos/issues/244)) ([854af84](https://github.com/AraneaDev/knossos/commit/854af842e8f5f1382cb46543e02e90fef5134ab3))
* install and update Knossos from a release ([#497](https://github.com/AraneaDev/knossos/issues/497)) ([2cf3402](https://github.com/AraneaDev/knossos/commit/2cf34023b295eb9a46220c2afe167e33a043c181))
* keep a model note another session wrote unless the write says to replace it ([#322](https://github.com/AraneaDev/knossos/issues/322)) ([b8ce2b9](https://github.com/AraneaDev/knossos/commit/b8ce2b944c6c8f2fd097bcf0b741c5ff7d97ee9e))
* keep a Rust or Flask route with parameters as its template ([#290](https://github.com/AraneaDev/knossos/issues/290)) ([8d2010d](https://github.com/AraneaDev/knossos/commit/8d2010dfb54383ba4c3832a87eeb64a503cdcd5f))
* keep the pane's dashboard read under its limit; reach plugin hooks, typed literals and helper-launched scripts in untested_code; Cargo example/test/bench mains ([#562](https://github.com/AraneaDev/knossos/issues/562)) ([7d39160](https://github.com/AraneaDev/knossos/commit/7d3916035e99002ddd4a3bad8c6e0a421dea6188))
* knossos web serves the pane in a browser tab, for the project it runs in ([#361](https://github.com/AraneaDev/knossos/issues/361)) ([b3b2df0](https://github.com/AraneaDev/knossos/commit/b3b2df0861fd2cd4c4195e4185a77d2bbe71e50b))
* let a note rest on a file no scan reads ([#273](https://github.com/AraneaDev/knossos/issues/273)) ([167e44f](https://github.com/AraneaDev/knossos/commit/167e44f7e0ac4e46a088e1f567d74d004dcf29b1))
* let a project set its refresh budget, and cost a rescan from recent scans ([#307](https://github.com/AraneaDev/knossos/issues/307)) ([fe573ae](https://github.com/AraneaDev/knossos/commit/fe573ae56f60a3e1421b88de336c385a5f479ce0))
* let a result carry 1000 characters of a note ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* let explain_flow search deeper and longer by default ([#320](https://github.com/AraneaDev/knossos/issues/320)) ([453d407](https://github.com/AraneaDev/knossos/commit/453d407653404a07b01e72f71c51fd5cb5c42906))
* let the pane rescan at any time ([#205](https://github.com/AraneaDev/knossos/issues/205)) ([8fa2a42](https://github.com/AraneaDev/knossos/commit/8fa2a427a7c27a8f66b054bc0a326c0b6a62599f))
* let the person flag a note for the model, and give the pane notes commands ([#337](https://github.com/AraneaDev/knossos/issues/337)) ([5abd857](https://github.com/AraneaDev/knossos/commit/5abd857aca9d06b52d7ecef37ce60e6e6bdc034a))
* let the wheel scroll a list's window, the marker left where it is ([#354](https://github.com/AraneaDev/knossos/issues/354)) ([183043f](https://github.com/AraneaDev/knossos/commit/183043f9ec2dc691e0b5e72e0b2575e9609c9349))
* link a Celery task sent by its name to the sender ([#294](https://github.com/AraneaDev/knossos/issues/294)) ([4f3e406](https://github.com/AraneaDev/knossos/commit/4f3e40681f195eaf55d063805be44125a6607855))
* link a console command run by name to the command that declares it ([#323](https://github.com/AraneaDev/knossos/issues/323)) ([883f903](https://github.com/AraneaDev/knossos/commit/883f9039fae019f1458d869beba5c00f15940f09))
* link Python, TypeScript and Rust code to the files the processes it starts run ([#298](https://github.com/AraneaDev/knossos/issues/298)) ([5a5e926](https://github.com/AraneaDev/knossos/commit/5a5e926092bba15a1bdaf87522c15d3dd7d2bedc))
* link the code that builds a process argv to the file it runs ([#295](https://github.com/AraneaDev/knossos/issues/295)) ([cddfcbe](https://github.com/AraneaDev/knossos/commit/cddfcbe2765391d61ea179796f88035ab88f169e))
* list dead code, diagnostics and policies from the CLI, and stop the plugin hiding the MCP server ([#140](https://github.com/AraneaDev/knossos/issues/140)) ([c932d48](https://github.com/AraneaDev/knossos/commit/c932d48424508b5f4f9ee94b041645b9d9f25f08))
* list every boundary on the Boundaries tab past twelve ([#232](https://github.com/AraneaDev/knossos/issues/232)) ([4108d58](https://github.com/AraneaDev/knossos/commit/4108d58ca952159ca2559492612ea02acc592006))
* list the files a branch touched on the Branch tab, in place of the churn hotspots ([#209](https://github.com/AraneaDev/knossos/issues/209)) ([afbded9](https://github.com/AraneaDev/knossos/commit/afbded9e61f94425b948234e0c5d0f7306d03c69))
* list the files and components no test reaches ([#406](https://github.com/AraneaDev/knossos/issues/406)) ([bb27ec3](https://github.com/AraneaDev/knossos/commit/bb27ec3cd7b64d8518d92672d57461d4a772e510))
* list usages through interface and parent methods, and leave tests out on request ([#318](https://github.com/AraneaDev/knossos/issues/318)) ([8654af6](https://github.com/AraneaDev/knossos/commit/8654af625edf2448c84edcfef74ea501879f8077))
* make a project file no worker reads a component when something names it ([#299](https://github.com/AraneaDev/knossos/issues/299)) ([00962db](https://github.com/AraneaDev/knossos/commit/00962db119f70b7732d3363ee192380e81b03685))
* match relationships in a snapshot diff by what they join, not where ([#300](https://github.com/AraneaDev/knossos/issues/300)) ([72934f0](https://github.com/AraneaDev/knossos/commit/72934f0321f0af58da64e4388f51fc7a348ccf2b))
* move a project's notes to a moved checkout ([#308](https://github.com/AraneaDev/knossos/issues/308)) ([7ca1fc8](https://github.com/AraneaDev/knossos/commit/7ca1fc8ee5270c6a8e988f55d852fbd37830a1ea))
* name the file a member is declared in when its type lives elsewhere ([#305](https://github.com/AraneaDev/knossos/issues/305)) ([31fe1d4](https://github.com/AraneaDev/knossos/commit/31fe1d4e11fbbc0bbf65037754df782e006f4e68))
* on-request test fidelity tools (phase 6) ([#533](https://github.com/AraneaDev/knossos/issues/533)) ([1bbc9be](https://github.com/AraneaDev/knossos/commit/1bbc9bea7e64aa5f9c8f3a5d53438650142f880b))
* one cycle definition for the gate and dependency_cycles with named new cycles; fix a Rust worker stack overflow on glob re-exports; type PHP foreach destructuring ([#560](https://github.com/AraneaDev/knossos/issues/560)) ([270fe40](https://github.com/AraneaDev/knossos/commit/270fe40524c91d856d2f5a394d9b3f323ea023fb))
* one spacing and wording system for the pane ([#501](https://github.com/AraneaDev/knossos/issues/501)) ([9502ea8](https://github.com/AraneaDev/knossos/commit/9502ea8f61e06d48be3542fca992aa11bb9023c4))
* open the pane in the terminal with bare knossos ([#437](https://github.com/AraneaDev/knossos/issues/437)) ([bfe4219](https://github.com/AraneaDev/knossos/commit/bfe42190b936b2a6a7044b747ff654a7097bb425))
* **pane:** stay truthful without a live watcher ([#539](https://github.com/AraneaDev/knossos/issues/539)) ([b29cedc](https://github.com/AraneaDev/knossos/commit/b29cedc7cc1bc3ad9ab723cd39afa0775d342101))
* put the graph on screen in Claude Code, rename the project to Knossos, and rewrite the docs ([#135](https://github.com/AraneaDev/knossos/issues/135)) ([d0f7fb2](https://github.com/AraneaDev/knossos/commit/d0f7fb226201378c759f10c9664154c36159b4b2))
* put the signature of a PHP function on its node ([#492](https://github.com/AraneaDev/knossos/issues/492)) ([5f335e7](https://github.com/AraneaDev/knossos/commit/5f335e75e5c877f83fd2db02522ef6d3f4caff1e))
* put the signature of a Python function on its node ([#493](https://github.com/AraneaDev/knossos/issues/493)) ([ef427ea](https://github.com/AraneaDev/knossos/commit/ef427ea7147a5be30004e85aa2b24b18a92e2cd3))
* put the signature of a Rust function on its node ([#495](https://github.com/AraneaDev/knossos/issues/495)) ([e0711d3](https://github.com/AraneaDev/knossos/commit/e0711d3fea38860012570fb01e57a833dd0a1cd2))
* put the signature of a TypeScript function on its node ([#490](https://github.com/AraneaDev/knossos/issues/490)) ([16acc3c](https://github.com/AraneaDev/knossos/commit/16acc3c630a4778d6ab1781f66919121b95dc887))
* **python:** discover FastAPI routes declared inside a register function ([1e8c308](https://github.com/AraneaDev/knossos/commit/1e8c30894d13f21ab359afadc31bcdb918a39a60))
* **python:** record a declaration held as a value, not just called ([c49847f](https://github.com/AraneaDev/knossos/commit/c49847fb8d521b9904999e33cc64f618ed794243))
* **query:** keep flow paths within one enricher profile ([#377](https://github.com/AraneaDev/knossos/issues/377)) ([5b0f231](https://github.com/AraneaDev/knossos/commit/5b0f2319c01add5bc5e2629d9dd84dc2411f9b6b))
* rank what matches most terms when no component matches them all ([#327](https://github.com/AraneaDev/knossos/issues/327)) ([5a00caf](https://github.com/AraneaDev/knossos/commit/5a00caf736d9d98c6af1c96872c93124fce368f3))
* read jsconfig.json as a TypeScript program ([#230](https://github.com/AraneaDev/knossos/issues/230)) ([e2cda4e](https://github.com/AraneaDev/knossos/commit/e2cda4e4c54bfe75aacdfae748398fe8f38c6d5e))
* read NestJS namespace-imported decorators and the global prefix ([#292](https://github.com/AraneaDev/knossos/issues/292)) ([a004dc4](https://github.com/AraneaDev/knossos/commit/a004dc422d8322fcd2dd31959ce9ac48c98e771f))
* record a class asked for with Angular's inject() as an injection ([#488](https://github.com/AraneaDev/knossos/issues/488)) ([7ca87da](https://github.com/AraneaDev/knossos/commit/7ca87dad8c0d3c72c9759e79a2ce2c812eee6d13))
* report tests that reach a change only through the wiring apart ([#289](https://github.com/AraneaDev/knossos/issues/289)) ([a62eeed](https://github.com/AraneaDev/knossos/commit/a62eeed0feb3ca976d08e50ded89af59e31d122c))
* require FFI for native installs, with a portable FFI opener ([#538](https://github.com/AraneaDev/knossos/issues/538)) ([2dc0bb2](https://github.com/AraneaDev/knossos/commit/2dc0bb2bdc3b052d165ead2f7e35fd552635c8e7))
* rescan only what a Python change reaches ([#163](https://github.com/AraneaDev/knossos/issues/163)) ([18be141](https://github.com/AraneaDev/knossos/commit/18be141c9eb836280a21d9aafe354600b86c046f))
* rescan only what a Rust change reaches ([#164](https://github.com/AraneaDev/knossos/issues/164)) ([50fcb42](https://github.com/AraneaDev/knossos/commit/50fcb42c5d1615f8f2db4152f0aa0fc2a4240a82))
* rescan only what a TypeScript change reaches ([#161](https://github.com/AraneaDev/knossos/issues/161)) ([969b32d](https://github.com/AraneaDev/knossos/commit/969b32d97494b141a56cd43932081441c41db0cf))
* resolve imports through the module roots and extensions a webpack config declares ([#231](https://github.com/AraneaDev/knossos/issues/231)) ([0b1a4a7](https://github.com/AraneaDev/knossos/commit/0b1a4a7f7621978bc490aecff9ee33689aa7c618))
* run Knossos from a container image with --mode=container ([#499](https://github.com/AraneaDev/knossos/issues/499)) ([7d2e684](https://github.com/AraneaDev/knossos/commit/7d2e684d41f0d7a68ee70d1a69a57883e63608c9))
* Rust test fidelity (phase 5) ([#532](https://github.com/AraneaDev/knossos/issues/532)) ([2eec83c](https://github.com/AraneaDev/knossos/commit/2eec83c7d2cc6bc13e8cdb48ff196ccc5d1f25a1))
* say what a usage list covers, mark test call sites, and slim compact usage rows ([#256](https://github.com/AraneaDev/knossos/issues/256)) ([5ae7da9](https://github.com/AraneaDev/knossos/commit/5ae7da9a7cc4ca65ca931b71098997ce36f75830))
* say why a scan failed, keep the reason, and retry a killed pane scan once ([#444](https://github.com/AraneaDev/knossos/issues/444)) ([4672a64](https://github.com/AraneaDev/knossos/commit/4672a644e09ef20ead46a00eb357b4666f81ece9))
* **scan:** add external enrichers and represents links ([#374](https://github.com/AraneaDev/knossos/issues/374)) ([98cd054](https://github.com/AraneaDev/knossos/commit/98cd054f743fea23dbd58200227046cf2b1807c1))
* **scan:** report how much heap the worker needed, and name the setting that raises it ([d9b55ff](https://github.com/AraneaDev/knossos/commit/d9b55ff989be4f5674b965912f2e3bfa521965ea))
* **scan:** warn about framework hints with no effect and generate the worker constants ([#398](https://github.com/AraneaDev/knossos/issues/398)) ([8f493d6](https://github.com/AraneaDev/knossos/commit/8f493d60265770d87e802f3fd9a5081c24a0e8b6))
* show how a function is called on its detail card in the pane ([#496](https://github.com/AraneaDev/knossos/issues/496)) ([d2d627c](https://github.com/AraneaDev/knossos/commit/d2d627c12e90b32729a4e98494b069274bd6650c))
* show the cycles inside one type on the Cycles tab, counted apart ([#340](https://github.com/AraneaDev/knossos/issues/340)) ([f74d289](https://github.com/AraneaDev/knossos/commit/f74d289a7d2e74cc47a1b806827e4364ea993c3e))
* start impact on a class from its members, and look six hops deep ([#304](https://github.com/AraneaDev/knossos/issues/304)) ([5b22e20](https://github.com/AraneaDev/knossos/commit/5b22e204ca219054df5be14b880c3a60fd85f530))
* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442)) ([318efd6](https://github.com/AraneaDev/knossos/commit/318efd6981f5edeeebe718c3a4f5ec71636a03b8))
* support Laravel 13 and Livewire 4 ([#393](https://github.com/AraneaDev/knossos/issues/393)) ([e750fd3](https://github.com/AraneaDev/knossos/commit/e750fd32ccd9d84b6f4c7aefa94383d16bbd632d))
* surface annotations where they apply, and mark a model's stale when its files change ([#262](https://github.com/AraneaDev/knossos/issues/262)) ([ee52b82](https://github.com/AraneaDev/knossos/commit/ee52b821e96f354780a0fd4c3aee66cb29972057))
* surface test-fidelity findings in the gate, dashboard, brief and mod ([#529](https://github.com/AraneaDev/knossos/issues/529)) ([fbd9357](https://github.com/AraneaDev/knossos/commit/fbd9357728063c1354b3d07270454955218d6232))
* teach agents to record what they had to dig for ([#263](https://github.com/AraneaDev/knossos/issues/263)) ([ba36aef](https://github.com/AraneaDev/knossos/commit/ba36aef73eb278ff769e60a38cb7da6c0ffe6a80))
* tell a person's annotations from a model's, and let the person's win ([#261](https://github.com/AraneaDev/knossos/issues/261)) ([1b30121](https://github.com/AraneaDev/knossos/commit/1b301217c79b5ef4303afd7d61fe8a6ae1fe1659))
* test fidelity for TypeScript (Momus/Nemesis checks in Knossos, phase 1) ([#528](https://github.com/AraneaDev/knossos/issues/528)) ([d9d7903](https://github.com/AraneaDev/knossos/commit/d9d7903dc2e34c00a0eea1b6347b3271b2838cef))
* **test-fidelity:** PHP test facts and rules (phase 3) ([#530](https://github.com/AraneaDev/knossos/issues/530)) ([1715bbb](https://github.com/AraneaDev/knossos/commit/1715bbbe9440d9757f49fc8d5df469814d56cb1a))
* **test-fidelity:** Python test facts and rules (phase 4) ([#531](https://github.com/AraneaDev/knossos/issues/531)) ([70ab712](https://github.com/AraneaDev/knossos/commit/70ab7128bf032bf9bf0e71e69e976ed7fe64b162))
* treat the scripts an html page loads as entry points, resolved to one file or reported ([#365](https://github.com/AraneaDev/knossos/issues/365)) ([6c65a1d](https://github.com/AraneaDev/knossos/commit/6c65a1d0613453b62799547c6584caea0834723a))
* tune the creation brief against a replay of real commits ([#484](https://github.com/AraneaDev/knossos/issues/484)) ([8480d96](https://github.com/AraneaDev/knossos/commit/8480d96b87766f6a53409bfb3e0307df836e7f71))
* type PHP receivers from docblock lists and nullsafe calls; link trait implementations; split capped files and the Python collector ([#556](https://github.com/AraneaDev/knossos/issues/556)) ([ffe3867](https://github.com/AraneaDev/knossos/commit/ffe3867767e22b92190de689567994c01dfdec54))
* **typescript:** infer untyped destructured arguments from call sites in other files ([#385](https://github.com/AraneaDev/knossos/issues/385)) ([4b15d50](https://github.com/AraneaDev/knossos/commit/4b15d503abc9d2c96fa91278f2f5d79e0c342488))
* **typescript:** module-level function bindings as graph nodes ([#121](https://github.com/AraneaDev/knossos/issues/121)) ([c29bb43](https://github.com/AraneaDev/knossos/commit/c29bb43e87ccdc98a6ef6bf9845020b63f86e1c8))
* warn in doctor when the Rust worker binary is stale ([#175](https://github.com/AraneaDev/knossos/issues/175)) ([4191dae](https://github.com/AraneaDev/knossos/commit/4191daec95da9b5c8a8e84e1620926b94ef2c465))
* warn in the scan result when a worker binary was not built from the checked-out source ([#479](https://github.com/AraneaDev/knossos/issues/479)) ([cc80f08](https://github.com/AraneaDev/knossos/commit/cc80f086bfd9703bc3474fcca294987858fcbe69))
* **web:** polish terminal workspace and document browser client ([#372](https://github.com/AraneaDev/knossos/issues/372)) ([bdda3c6](https://github.com/AraneaDev/knossos/commit/bdda3c6a7cd0c2320eb657fea379e4c14770f2a7))


### Fixes

* a click on a file's place opens its detail instead of a file:// link ([#347](https://github.com/AraneaDev/knossos/issues/347)) ([ecfeb90](https://github.com/AraneaDev/knossos/commit/ecfeb90a3b10beda1a388314e8712c0269f007bd))
* a Notes tab that fills the pane, keeps its colours and lines up, under quieter titles ([#346](https://github.com/AraneaDev/knossos/issues/346)) ([847aee4](https://github.com/AraneaDev/knossos/commit/847aee4bdbf6ecd767a721fb361daa06d65ba75b))
* address review findings ([beaeb18](https://github.com/AraneaDev/knossos/commit/beaeb186680b9e75b36033336fb94db40a3581d3))
* an incremental scan now matches a full one ([#157](https://github.com/AraneaDev/knossos/issues/157)) ([71bd5a5](https://github.com/AraneaDev/knossos/commit/71bd5a50c88dbb7260e539db4c9e9a7e6ca75948))
* anchor build excludes, read every manifest, keep boundary names ([#184](https://github.com/AraneaDev/knossos/issues/184)) ([deb9e2c](https://github.com/AraneaDev/knossos/commit/deb9e2c6337e5808aba7322cc6f3b42c01f7fab1))
* answer a request the server cannot hold during a scan ([#279](https://github.com/AraneaDev/knossos/issues/279)) ([d5e37d0](https://github.com/AraneaDev/knossos/commit/d5e37d08909e30e3930e34a28e185089395336c2))
* answer for a project file Knossos does not scan, and say a note makes it a component ([#324](https://github.com/AraneaDev/knossos/issues/324)) ([965bda7](https://github.com/AraneaDev/knossos/commit/965bda7bb5e6e522723d1b6c352f1fe4e86b7091))
* budget the pane by the text the engine draws, not its tree serialized ([#342](https://github.com/AraneaDev/knossos/issues/342)) ([2f32a05](https://github.com/AraneaDev/knossos/commit/2f32a05e0cd8994348a03c8d981bd2a02d680499))
* call a callable stored on self without inventing a method ([#281](https://github.com/AraneaDev/knossos/issues/281)) ([03c7446](https://github.com/AraneaDev/knossos/commit/03c7446971a9b2e376de3cf48db154d925d110a3))
* **ci:** accept CVE-2026-140252 in npm's bundled tar until an npm release bundles a fixed one ([#565](https://github.com/AraneaDev/knossos/issues/565)) ([a341aec](https://github.com/AraneaDev/knossos/commit/a341aec757a35f19f5762937b602f25335fb08dd))
* clear the dead code Knossos reports on itself ([#339](https://github.com/AraneaDev/knossos/issues/339)) ([1f8dde4](https://github.com/AraneaDev/knossos/commit/1f8dde4f2a7f74c0d8d0b8fd2ae7c3af4a81406a))
* **cli:** refuse to create a roots store inside the granted directory ([2b78a9a](https://github.com/AraneaDev/knossos/commit/2b78a9a008f322c3490e696c4ee8aed3751b06d2))
* close code execution through repository git config and project binaries ([#142](https://github.com/AraneaDev/knossos/issues/142)) ([788245d](https://github.com/AraneaDev/knossos/commit/788245db22fde6c3fb15993cc4fc2b1470120341))
* close the minors left from the notes re-read ([#335](https://github.com/AraneaDev/knossos/issues/335)) ([3e6a0fa](https://github.com/AraneaDev/knossos/commit/3e6a0fa9cca91304c41bc0bc8691f6f3902ab901))
* close the open review findings ([#399](https://github.com/AraneaDev/knossos/issues/399)) ([21b01f6](https://github.com/AraneaDev/knossos/commit/21b01f68318263bd3d9b0a4929450d0465653390))
* component reader and resolution follow-ups ([#115](https://github.com/AraneaDev/knossos/issues/115)) ([2af9f90](https://github.com/AraneaDev/knossos/commit/2af9f90a1987d96a5702e136dceb4d1a298ae6d1))
* **config:** declare worker_memory_mb in the published schema ([6ab7ea7](https://github.com/AraneaDev/knossos/commit/6ab7ea754fe3e94392bc96bc7f693aae5e55471a))
* count a Celery signature as a probable dispatch, and follow a REST framework view to the validator that chose its field ([#251](https://github.com/AraneaDev/knossos/issues/251)) ([98caca9](https://github.com/AraneaDev/knossos/commit/98caca9e61e2e3420de88f533d2518c244adaf2a))
* count handlers a framework invokes as conventions, and assign their roles only inside the framework ([#280](https://github.com/AraneaDev/knossos/issues/280)) ([61cc87c](https://github.com/AraneaDev/knossos/commit/61cc87cb7bd292a907820797d13f4b90cb4ccf49))
* count inferred boundaries beside declared ones in the pane ([#506](https://github.com/AraneaDev/knossos/issues/506)) ([330f385](https://github.com/AraneaDev/knossos/commit/330f38500c00af8caabb71006d7c9b713542f72b))
* credit magic methods, declarations, object literals and entry points in untested_code; type more Rust and PHP receivers; split three hotspots ([#558](https://github.com/AraneaDev/knossos/issues/558)) ([ec6918e](https://github.com/AraneaDev/knossos/commit/ec6918e20bf7a9d9489eedfb293cbf5aca6e3da9))
* dead-code false positives from main guards, union contracts and VitePress pages ([#391](https://github.com/AraneaDev/knossos/issues/391)) ([d661e8a](https://github.com/AraneaDev/knossos/commit/d661e8a329ef7890b4df02b8b9d9432e219dc502))
* **deps:** move vite to 8.3.4 for the launch-editor advisories ([#380](https://github.com/AraneaDev/knossos/issues/380)) ([7003715](https://github.com/AraneaDev/knossos/commit/70037157764088f1832f5df70fc663fe06a12228))
* **deps:** pin the php 8.5.12 image for the security release ([#387](https://github.com/AraneaDev/knossos/issues/387)) ([77838ce](https://github.com/AraneaDev/knossos/commit/77838cea4fce918860a616868b4c6cab7bdf5b85))
* derive the lint lists, never skip a check silently, and make every report-only step assert its content ([#369](https://github.com/AraneaDev/knossos/issues/369)) ([6492fb2](https://github.com/AraneaDev/knossos/commit/6492fb22fd79cfd1d0c3d69c324e96b33db01385))
* detection follow-ups (shell tests in impact, trait hooks in test reach, core-rule rebuilds, TS const scope, printed shell text, slug marks) ([#550](https://github.com/AraneaDev/knossos/issues/550)) ([5f473c2](https://github.com/AraneaDev/knossos/commit/5f473c2ce9615a45e96b39a2f0125f6ab0a48f6f))
* **discovery:** exclude Claude Code's .claude/worktrees; drop an unused method ([#541](https://github.com/AraneaDev/knossos/issues/541)) ([3e28975](https://github.com/AraneaDev/knossos/commit/3e28975161a2fd3182754777b3bc5f0129a4fb44))
* **docker:** bundle tar 7.5.24 into npm, and accept npm's tar findings only tar 8 fixes ([#567](https://github.com/AraneaDev/knossos/issues/567)) ([8ae5289](https://github.com/AraneaDev/knossos/commit/8ae5289e652f1ca2f60cc282da2c53bcafec24ed))
* drop the web page's unused close and name the hub's contract with the port ([#363](https://github.com/AraneaDev/knossos/issues/363)) ([b363d7b](https://github.com/AraneaDev/knossos/commit/b363d7ba2d83f12813c6561375beb1aebe727c9d))
* drop three classes of false positives from TypeScript scans ([#420](https://github.com/AraneaDev/knossos/issues/420)) ([ff1c4ac](https://github.com/AraneaDev/knossos/commit/ff1c4ac4748aaffd34857a729d0f214b167ba1a8))
* **eval:** report only the comparisons a run planned, and show time in seconds ([#257](https://github.com/AraneaDev/knossos/issues/257)) ([2c658e0](https://github.com/AraneaDev/knossos/commit/2c658e0eab5a87af08a1cf248ea76249bb89f048))
* exclude only mutants that cannot be killed, pin every exclusion, and gate mutation runs on both floors and the population ([#367](https://github.com/AraneaDev/knossos/issues/367)) ([3ccec6d](https://github.com/AraneaDev/knossos/commit/3ccec6d2965fcdc976c4df1dfd64569fe993c90c))
* false positives from a stratified dead-code sample ([#127](https://github.com/AraneaDev/knossos/issues/127)) ([ee4afec](https://github.com/AraneaDev/knossos/commit/ee4afeca922df947ac3a11570f7e7e6e2b64544d))
* false positives from the full dogfood findings report ([#131](https://github.com/AraneaDev/knossos/issues/131)) ([7e52886](https://github.com/AraneaDev/knossos/commit/7e52886b568ac63ac05bab9cf146ee4d706d295e))
* find a component by its last segments, so a class and method without the namespace resolve ([#249](https://github.com/AraneaDev/knossos/issues/249)) ([182b3c0](https://github.com/AraneaDev/knossos/commit/182b3c07b685cb9a34c2792cb56342747ec17218))
* find every dependency cycle in a large graph ([#155](https://github.com/AraneaDev/knossos/issues/155)) ([3c00e2e](https://github.com/AraneaDev/knossos/commit/3c00e2ed3ea864c3b1c453753e10dcb0e2d01bdc))
* findings from another dogfood cycle ([#125](https://github.com/AraneaDev/knossos/issues/125)) ([61b80e5](https://github.com/AraneaDev/knossos/commit/61b80e50d52ffd8407d917a9f80eae117e72c430))
* findings from re-running Knossos over 53 repositories ([#123](https://github.com/AraneaDev/knossos/issues/123)) ([f049ba9](https://github.com/AraneaDev/knossos/commit/f049ba9faea6532d036aa0654709981c6b1adaec))
* Fix CLI annotation option validation ([11438e0](https://github.com/AraneaDev/knossos/commit/11438e07f81fae264e936e21dfb8a054ae8ede52))
* follow facade extern crate re-exports and inline paths, keep blanket impls, and stop guessing prelude names in Rust ([#253](https://github.com/AraneaDev/knossos/issues/253)) ([56f6d9d](https://github.com/AraneaDev/knossos/commit/56f6d9d9dbd1b1346fd0d8dcfbda6c91b2dc71fa))
* follow PHP closure scopes, route groups and case-insensitive names ([#169](https://github.com/AraneaDev/knossos/issues/169)) ([caf94f9](https://github.com/AraneaDev/knossos/commit/caf94f9e37287de1bbad1ca12415bcfe2ba82e90))
* four dead-code false positives found scanning a Rust + TypeScript project ([#405](https://github.com/AraneaDev/knossos/issues/405)) ([9d52aa3](https://github.com/AraneaDev/knossos/commit/9d52aa3a273475c4e9f0ab051fa189599a5d3993))
* **gate:** allow larger architecture snapshots ([70f5ede](https://github.com/AraneaDev/knossos/commit/70f5edec4a8c153ef0a839b68371c37d8b6be93e))
* give each diagnostic its source and project path, mark a cut message, and say how many are not listed ([#224](https://github.com/AraneaDev/knossos/issues/224)) ([4fff877](https://github.com/AraneaDev/knossos/commit/4fff877b34d243f3b77793b781a2178f0e7ec63d))
* give Rust modules and calls the ids the code means ([#167](https://github.com/AraneaDev/knossos/issues/167)) ([c5ee5ac](https://github.com/AraneaDev/knossos/commit/c5ee5ac7c822d5eee470c0bc1e72730efd25545a))
* harden scanner dogfood paths ([a0c7ba3](https://github.com/AraneaDev/knossos/commit/a0c7ba36f4f8f661def2e92c41ef657009ee66f7))
* harden scanner dogfood paths ([a0c7ba3](https://github.com/AraneaDev/knossos/commit/a0c7ba36f4f8f661def2e92c41ef657009ee66f7))
* harden scanner dogfood paths ([5804324](https://github.com/AraneaDev/knossos/commit/58043248726c3e102e54c2afc6ebcf29267957ce))
* harden the container, CI and plugin tooling ([#145](https://github.com/AraneaDev/knossos/issues/145)) ([315526c](https://github.com/AraneaDev/knossos/commit/315526c026d08d2980c8003398120fa7afa410ec))
* **health:** lift member reachability to containers ([#105](https://github.com/AraneaDev/knossos/issues/105)) ([877cd02](https://github.com/AraneaDev/knossos/commit/877cd023c03377ac7b429c8a9be1d30a9549779c))
* **hooks:** drop PATH entries that do not resolve ([#144](https://github.com/AraneaDev/knossos/issues/144)) ([5eef0b5](https://github.com/AraneaDev/knossos/commit/5eef0b51fde976ff20211d0b5e15a555466d3f6c))
* **hooks:** make the plugin's guards refuse visibly, check shell-only edits, and test them through the engine ([#368](https://github.com/AraneaDev/knossos/issues/368)) ([db1cc81](https://github.com/AraneaDev/knossos/commit/db1cc81f4572753cf0779d455c7b68a61eb890e4))
* ignore release configuration changes ([#109](https://github.com/AraneaDev/knossos/issues/109)) ([7425156](https://github.com/AraneaDev/knossos/commit/7425156ef89dc54b9542fc286ca03d82fb2f3e02))
* import only the notes file the preview showed ([#448](https://github.com/AraneaDev/knossos/issues/448)) ([6ee90d8](https://github.com/AraneaDev/knossos/commit/6ee90d852b8c9c148b22e8461690025d75238574))
* Improve boundary inference resilience ([af1864a](https://github.com/AraneaDev/knossos/commit/af1864adc2cbf6854fcdc53020b15589c9007759))
* install the quality tools apart from Debian's Python packages ([#160](https://github.com/AraneaDev/knossos/issues/160)) ([c812c0f](https://github.com/AraneaDev/knossos/commit/c812c0f36b08207209bd5b522f074033e944e186))
* keep a killed worker's signal instead of reading it as a clean exit ([#159](https://github.com/AraneaDev/knossos/issues/159)) ([7ad0ef2](https://github.com/AraneaDev/knossos/commit/7ad0ef295e0d944fe8232715f09af91019dd0a50))
* keep a note on a scanned file on that file, present, without promising it becomes a component ([#356](https://github.com/AraneaDev/knossos/issues/356)) ([2028d17](https://github.com/AraneaDev/knossos/commit/2028d1795d6d165d5e9236345600ce6ff382e3de))
* keep a Result's type through map_err, ok_or and context, and type map to a named variant or function ([#467](https://github.com/AraneaDev/knossos/issues/467)) ([53fd35b](https://github.com/AraneaDev/knossos/commit/53fd35b15f5afa5a3f7a903323949e966bf3dc01))
* keep every discovered path out of a redacted bundle ([#183](https://github.com/AraneaDev/knossos/issues/183)) ([173767e](https://github.com/AraneaDev/knossos/commit/173767ec7ab231b97915b9fa3147112135ff57e5))
* keep the cycles inside one type off the Overview tile, and name them by their type ([#341](https://github.com/AraneaDev/knossos/issues/341)) ([bd3c8ce](https://github.com/AraneaDev/knossos/commit/bd3c8cef5b7c81268fef5667632c0aaada47d1f7))
* keep the data copy test from timing out on a busy machine ([#162](https://github.com/AraneaDev/knossos/issues/162)) ([4ae2191](https://github.com/AraneaDev/knossos/commit/4ae2191b8b7f3002729b5ba6c2d57b19569400ad))
* keep the plugin spec stable across Claude Code test kits ([#158](https://github.com/AraneaDev/knossos/issues/158)) ([6415f69](https://github.com/AraneaDev/knossos/commit/6415f698b56ce25cef786dd2b978c33a544a7715))
* keep the stored edge attributes on each list_usages row ([#238](https://github.com/AraneaDev/knossos/issues/238)) ([e259f9d](https://github.com/AraneaDev/knossos/commit/e259f9d52bc2dd9f37b9b4cf4b9b83585d6806e1))
* keep two panes of one project on one server when theirs dies ([#508](https://github.com/AraneaDev/knossos/issues/508)) ([b6c6c00](https://github.com/AraneaDev/knossos/commit/b6c6c009868749f2c961bf0151a2b81c9e50147d))
* leave recursion inside one type out of the cycles ([#328](https://github.com/AraneaDev/knossos/issues/328)) ([6f84c19](https://github.com/AraneaDev/knossos/commit/6f84c19d820f7cb4dfc54d4c8b5c2ca6003259df))
* let a call through an interface or a parent reach every implementation ([#228](https://github.com/AraneaDev/knossos/issues/228)) ([9f07675](https://github.com/AraneaDev/knossos/commit/9f076750832b953fbceeaa42a76c35ed449e0321))
* let a first scan wait for another writer's lease ([#277](https://github.com/AraneaDev/knossos/issues/277)) ([40bdc5b](https://github.com/AraneaDev/knossos/commit/40bdc5bc0824c0d5c4100e9fda146a58df81d0d9))
* let a pane or tab that was away find its project's server again ([#510](https://github.com/AraneaDev/knossos/issues/510)) ([236c07a](https://github.com/AraneaDev/knossos/commit/236c07a2dc6202e5a0c8c9690478db2de20dda93))
* let a snapshot past the row limit cost the trend its point, not the whole dashboard ([#227](https://github.com/AraneaDev/knossos/issues/227)) ([e41afa2](https://github.com/AraneaDev/knossos/commit/e41afa2efd26f926f74b724ab02a0878e2b50697))
* let a turn's brief wait out a scan the watcher is running instead of failing ([#349](https://github.com/AraneaDev/knossos/issues/349)) ([c6da7a6](https://github.com/AraneaDev/knossos/commit/c6da7a6fad7becf5a5c24ec79f87e29207f8fd8f))
* let a worker run without the core's rules leave out what a scan does ([#287](https://github.com/AraneaDev/knossos/issues/287)) ([9355f61](https://github.com/AraneaDev/knossos/commit/9355f616301110d0f448e01d30f6ce655424f01b))
* let the editor command be set, and say how it failed and where to set another ([#223](https://github.com/AraneaDev/knossos/issues/223)) ([a6acfd4](https://github.com/AraneaDev/knossos/commit/a6acfd4016e1ad5f52f5d8da1e512f8477151d98))
* let the eval's notes helper wait for a busy graph instead of failing at once ([#319](https://github.com/AraneaDev/knossos/issues/319)) ([bd12055](https://github.com/AraneaDev/knossos/commit/bd12055e7ed7f1f62cb3890c2581d4c6c83e5d06))
* let the finder find every kind of component, and keep the strongest matches inside its bound ([#220](https://github.com/AraneaDev/knossos/issues/220)) ([ea3e465](https://github.com/AraneaDev/knossos/commit/ea3e465263fb68a05830a82ae1c0ec27e7e2a968))
* let the pane's key list name all nine tabs and the v key ([#357](https://github.com/AraneaDev/knossos/issues/357)) ([5d2b08b](https://github.com/AraneaDev/knossos/commit/5d2b08b0ac9055a13b82f1697169e333c4d88f5f))
* let the PHP worker run under the memory limit it is started with ([#309](https://github.com/AraneaDev/knossos/issues/309)) ([d5b90b6](https://github.com/AraneaDev/knossos/commit/d5b90b6209e90597ce048ab0b5c141dd731382f0))
* let the quality gate follow a cycle whose members only moved ([#195](https://github.com/AraneaDev/knossos/issues/195)) ([11c43ff](https://github.com/AraneaDev/knossos/commit/11c43ff435199b571db1e1f60608f855ff0cd7d3))
* list untracked files by the tree's .gitignore only, as discovery does ([#316](https://github.com/AraneaDev/knossos/issues/316)) ([dd2a56c](https://github.com/AraneaDev/knossos/commit/dd2a56c3149a3f1d153d67838b7ab198b47eaead))
* m for a note sits in a detail's footer, where a long detail never scrolls it away ([#350](https://github.com/AraneaDev/knossos/issues/350)) ([5c2f23f](https://github.com/AraneaDev/knossos/commit/5c2f23fd8c7043c9da85694f462c869cd6c5070a))
* make every read tool answer what its summary claims ([#177](https://github.com/AraneaDev/knossos/issues/177)) ([066eb32](https://github.com/AraneaDev/knossos/commit/066eb32789776910a3d80eea7ab3c34d9e814db6))
* make the MCP transports and CLI keep their contracts ([#178](https://github.com/AraneaDev/knossos/issues/178)) ([20dc5e4](https://github.com/AraneaDev/knossos/commit/20dc5e4c3fa385b2191581a4c36870991f04c940))
* make untested_code see the tests it missed (launch helpers, prefixes, shell vars, Rust visitors, spec roots) ([#549](https://github.com/AraneaDev/knossos/issues/549)) ([5d5ff4c](https://github.com/AraneaDev/knossos/commit/5d5ff4c81f8eb270dbb80c9a7f14aa351072483e))
* name a class from an uninstalled package by its import, not as unknown ([#489](https://github.com/AraneaDev/knossos/issues/489)) ([13a8cda](https://github.com/AraneaDev/knossos/commit/13a8cda08bf31c8976e40b3ec3562eb195d7dda6))
* name a note on a file by its path, never by its extension ([#353](https://github.com/AraneaDev/knossos/issues/353)) ([418e253](https://github.com/AraneaDev/knossos/commit/418e25308e94b3ec79abf91a347ccb81aa94b4a5))
* name each side of a boundary coupling as the pane names it, and say where each is declared ([#225](https://github.com/AraneaDev/knossos/issues/225)) ([96dc68e](https://github.com/AraneaDev/knossos/commit/96dc68e81daeeace54d0029cb378de89d36a5519))
* name Python modules by the file an import finds ([#168](https://github.com/AraneaDev/knossos/issues/168)) ([dd1fb5b](https://github.com/AraneaDev/knossos/commit/dd1fb5b0e8e07e981019ee92492938c59cf06a69))
* name the recorder type source-reading.js documents ([#201](https://github.com/AraneaDev/knossos/issues/201)) ([2b58e09](https://github.com/AraneaDev/knossos/commit/2b58e09692ef5f6b9f25ced1739628a93658b2b1))
* name the review gate's baseline, and say when it is not base_ref ([#301](https://github.com/AraneaDev/knossos/issues/301)) ([298fa75](https://github.com/AraneaDev/knossos/commit/298fa7592aed22fa43be677f70a26fa2d1c09514))
* never cut a flow path or a cycle short under max_chars ([#278](https://github.com/AraneaDev/knossos/issues/278)) ([7056f2b](https://github.com/AraneaDev/knossos/commit/7056f2bc9cdf97c4d50319470900c113d5ce20ba))
* notice a stale or reinstalled plugin in the eval, whatever its version ([#284](https://github.com/AraneaDev/knossos/issues/284)) ([92ea79c](https://github.com/AraneaDev/knossos/commit/92ea79ceaf4fa097fdf3b7e38fbc4bd3fd28759b))
* one bad input no longer drops a language ([#151](https://github.com/AraneaDev/knossos/issues/151)) ([dfc7311](https://github.com/AraneaDev/knossos/commit/dfc73117a61e29ec30446ddb1d754e12e27f649f))
* open items after 0.52.5 (AnalysisHash layering, impact through Rust trait hooks, continued shell echo) ([#552](https://github.com/AraneaDev/knossos/issues/552)) ([6b6c65a](https://github.com/AraneaDev/knossos/commit/6b6c65ab750770d928e2b3dbe5162bdfd13ae512))
* order scans started in the same second by when they were made, not by their ids ([#219](https://github.com/AraneaDev/knossos/issues/219)) ([64be1a0](https://github.com/AraneaDev/knossos/commit/64be1a06da50617fe28fc5e6e98dba1663affb68))
* pane notes export/import, and a digits-only path in the drift probe ([#449](https://github.com/AraneaDev/knossos/issues/449)) ([c6a3666](https://github.com/AraneaDev/knossos/commit/c6a366688fa969cb80e2f22d430864d324acdca5))
* **pane:** allow and scan a new project from the pane ([#400](https://github.com/AraneaDev/knossos/issues/400)) ([be2b884](https://github.com/AraneaDev/knossos/commit/be2b8844681535dae1f2e75bda8a0bca0fa6e409))
* put project_id in every suggested next step ([#315](https://github.com/AraneaDev/knossos/issues/315)) ([2f13ef8](https://github.com/AraneaDev/knossos/commit/2f13ef8e08beb7205b797ba5fac58e6596646f90))
* **python:** resolve a suffixless script's own declarations ([5942e0b](https://github.com/AraneaDev/knossos/commit/5942e0b60062f2368bef4078f3e6883caf95739e))
* **python:** type a receiver by a return annotation, a model manager lookup and a with target ([#269](https://github.com/AraneaDev/knossos/issues/269)) ([882bf17](https://github.com/AraneaDev/knossos/commit/882bf1731a99f184ae94ba430a9aff38397c11f0))
* **query:** demote methods of object literals handed to unseen code ([#119](https://github.com/AraneaDev/knossos/issues/119)) ([16206d9](https://github.com/AraneaDev/knossos/commit/16206d9036ca35ae531249035cf6b560e0a9dcb1))
* **query:** find dead-code candidates over the whole project ([#117](https://github.com/AraneaDev/knossos/issues/117)) ([95c14d9](https://github.com/AraneaDev/knossos/commit/95c14d9db8f605b0be3fc3e16ebedc122db7c855))
* raise the query edge cap and check every cycle a change touches ([#329](https://github.com/AraneaDev/knossos/issues/329)) ([1f89979](https://github.com/AraneaDev/knossos/commit/1f89979597681e0cce60ec7585d907c6d258b8f0))
* raise the snapshot byte cap above what the row cap allows ([#268](https://github.com/AraneaDev/knossos/issues/268)) ([d78f84e](https://github.com/AraneaDev/knossos/commit/d78f84ed257e8041dcc6f5f75e2dfb72a1625a66))
* read a class property holding a function as a method, so the calls in its body are its own ([#252](https://github.com/AraneaDev/knossos/issues/252)) ([0ae8f71](https://github.com/AraneaDev/knossos/commit/0ae8f718c1126c57bce9f5e5a4433ff104941da3))
* read a name a Python function binds as its own local ([#188](https://github.com/AraneaDev/knossos/issues/188)) ([789881b](https://github.com/AraneaDev/knossos/commit/789881bb0bf6fe6bccf2d7b628818e334076947d))
* read the webpack config a package script names, and the base config it requires ([#239](https://github.com/AraneaDev/knossos/issues/239)) ([1e6f9f5](https://github.com/AraneaDev/knossos/commit/1e6f9f543661b1f94572eb97d8bab4a2ce7d3ba2))
* read Vue, Svelte and Astro components, and the false positives dogfooding found ([#113](https://github.com/AraneaDev/knossos/issues/113)) ([867294b](https://github.com/AraneaDev/knossos/commit/867294be42c4c209cb861f3f3a40ec1ba1f29179))
* read whole-tree git listings under a 64 MB ceiling and warn when the scanned tree cannot be listed ([#473](https://github.com/AraneaDev/knossos/issues/473)) ([f113977](https://github.com/AraneaDev/knossos/commit/f113977de005b99ef5914d13acd7be4d0d9047e2))
* rebuild the runtime image when its source changed ([#306](https://github.com/AraneaDev/knossos/issues/306)) ([ed52714](https://github.com/AraneaDev/knossos/commit/ed5271455b04bfd89db84b2c1b5e4d29e3d0cdb8))
* recompute trend figures when SharedNodeKinds changes ([#314](https://github.com/AraneaDev/knossos/issues/314)) ([b2cc7d1](https://github.com/AraneaDev/knossos/commit/b2cc7d110dfe9721d1257909b146762660676cca))
* refuse invalid budgets, and plant a violation for every numeric floor and the gate baseline ([#366](https://github.com/AraneaDev/knossos/issues/366)) ([391ea30](https://github.com/AraneaDev/knossos/commit/391ea306b2abbe10aeaaa357c76a119d2064f98e))
* replace a worker whose code changed since it started ([#275](https://github.com/AraneaDev/knossos/issues/275)) ([5230a12](https://github.com/AraneaDev/knossos/commit/5230a12147f011256b5e0a2442fad2ddb425d9a9))
* report TypeScript facts the code actually declares ([#170](https://github.com/AraneaDev/knossos/issues/170)) ([70e1675](https://github.com/AraneaDev/knossos/commit/70e167504564a2a5028547e99242b1577d12f59c))
* resolve a call through a child module's re-export to the function it names ([#478](https://github.com/AraneaDev/knossos/issues/478)) ([e6498ba](https://github.com/AraneaDev/knossos/commit/e6498bae367e17945ffbd14a3acd49afcdfcb892))
* resolve Rust glob imports and function-body use statements ([#207](https://github.com/AraneaDev/knossos/issues/207)) ([5265567](https://github.com/AraneaDev/knossos/commit/5265567ff0d9d3e54c864456e0f00ae2420abfd4))
* resolve Rust receivers and re-exports across files ([#204](https://github.com/AraneaDev/knossos/issues/204)) ([7e89a52](https://github.com/AraneaDev/knossos/commit/7e89a526797958006329981f92be121b344c88b9))
* resolve the Rust false positives found scanning theseus, and the Argos-MCP follow-ups ([#453](https://github.com/AraneaDev/knossos/issues/453)) ([db718d0](https://github.com/AraneaDev/knossos/commit/db718d0420e918232949d2ce48523551c1610708))
* **rust:** type a call on a function's result, and a receiver typed by an alias ([#270](https://github.com/AraneaDev/knossos/issues/270)) ([964a894](https://github.com/AraneaDev/knossos/commit/964a8941611be2b41a20b9c16578fd759d692245))
* say what was silent: unknown migrations and a timed-out brief ([#332](https://github.com/AraneaDev/knossos/issues/332)) ([d4995f0](https://github.com/AraneaDev/knossos/commit/d4995f0f81c88640bf0ff19736f07f7cc0ae499b))
* say why the session brief came out empty ([#285](https://github.com/AraneaDev/knossos/issues/285)) ([1ffb1a4](https://github.com/AraneaDev/knossos/commit/1ffb1a4e9ba45ad970c1e6e0e6b5e300ba4699c6))
* **scan:** address review findings on the worker diagnostics and root guard ([4528e1c](https://github.com/AraneaDev/knossos/commit/4528e1cb4b267977e6b20a1796d97621e810d05f))
* **scan:** let a dependency's own layout govern below node_modules ([5b9de11](https://github.com/AraneaDev/knossos/commit/5b9de1194ea823673276e65052039b1c73b9ae11))
* **scan:** raise the TypeScript worker's default heap to 2048 MB ([8072100](https://github.com/AraneaDev/knossos/commit/80721005692f2ff466edbbe6609cef160bc8ab67))
* **scan:** say on the summary line when a language degraded ([c42845d](https://github.com/AraneaDev/knossos/commit/c42845d0174427e59f3ef80db02380631af806af))
* **scan:** unblock scanning a project whose dependencies ship types under dist/ ([952f5da](https://github.com/AraneaDev/knossos/commit/952f5daf797809fbbd4141207dbaf35b3ac05334))
* scope git to nested projects and let watch converge or stop ([#180](https://github.com/AraneaDev/knossos/issues/180)) ([6b25570](https://github.com/AraneaDev/knossos/commit/6b25570a082a5c18939829c3532c5c585f4234fc))
* scroll a field and the note's question into view before they take the keys ([#351](https://github.com/AraneaDev/knossos/issues/351)) ([f137ddb](https://github.com/AraneaDev/knossos/commit/f137ddb53608479c3cc2dc2a2d4e6e430d63c45f))
* send a request without parameters as an object, so workers answer shutdown ([#486](https://github.com/AraneaDev/knossos/issues/486)) ([9bd0855](https://github.com/AraneaDev/knossos/commit/9bd08558d17bf1babad291fcbccd19a9fd7abab4))
* send the pane's token only to a server that proved it is this project's ([#513](https://github.com/AraneaDev/knossos/issues/513)) ([4f417e3](https://github.com/AraneaDev/knossos/commit/4f417e38d6409da9c87c3c4c26e9598d86008591))
* set the core's memory limit instead of inheriting the host's ([#154](https://github.com/AraneaDev/knossos/issues/154)) ([5bed1ec](https://github.com/AraneaDev/knossos/commit/5bed1ec10a7e3cdbb8f03d3916acca021b69deb5))
* show a scan another process runs, and stop reporting reached code as dead or untested ([#246](https://github.com/AraneaDev/knossos/issues/246)) ([d3e1893](https://github.com/AraneaDev/knossos/commit/d3e18939b23b12169ee4b43a6510b4fe3040c444))
* show a spinner while the pane reads the graph, not an error during a cold start ([#359](https://github.com/AraneaDev/knossos/issues/359)) ([2b70014](https://github.com/AraneaDev/knossos/commit/2b70014de157ba9c0c33c407dfd91fd5c0f1bf86))
* show the pane's key list in place of the tab, so nothing drawn later pushes it out of view ([#222](https://github.com/AraneaDev/knossos/issues/222)) ([2137359](https://github.com/AraneaDev/knossos/commit/21373599cbe328f52e12ba1eb7872360bf42e409))
* stop the blast radius and test reach calling tested code untested ([#218](https://github.com/AraneaDev/knossos/issues/218)) ([2d9204e](https://github.com/AraneaDev/knossos/commit/2d9204e25822381e7de204b50494662f63eb51dc))
* stop tracking a node_modules symlink and ignore it in any form ([#165](https://github.com/AraneaDev/knossos/issues/165)) ([833161b](https://github.com/AraneaDev/knossos/commit/833161b0e54b0f970393c64a216da1a439e5657a))
* take a note in the footer, where a long detail cannot scroll it away ([#352](https://github.com/AraneaDev/knossos/issues/352)) ([5428139](https://github.com/AraneaDev/knossos/commit/54281393b007f5e8921069a00d2709706cf9750a))
* take over a scan lease whose process is gone ([#233](https://github.com/AraneaDev/knossos/issues/233)) ([23e8f76](https://github.com/AraneaDev/knossos/commit/23e8f763c859d5ebc9b31e86fe8ca421cfb90e7b))
* take the no-change shortcut on projects with boundaries in knossos.json ([#445](https://github.com/AraneaDev/knossos/issues/445)) ([a2f62ba](https://github.com/AraneaDev/knossos/commit/a2f62ba00fe1e736493143938f75b75e03fcceb2))
* take the terminal's background when it answers late, and shoot the last three screenshots again ([#517](https://github.com/AraneaDev/knossos/issues/517)) ([916ded7](https://github.com/AraneaDev/knossos/commit/916ded77389e60ced223bee1ddf98fcf9a70e776))
* test-fidelity gap sweep before Momus/Nemesis retire ([#534](https://github.com/AraneaDev/knossos/issues/534)) ([79bb8ab](https://github.com/AraneaDev/knossos/commit/79bb8abf7a8ba05fcc2f84ff35eb50933d54a3f3))
* **test-fidelity:** close the gaps a self-audit found in Python, PHP and TypeScript ([#543](https://github.com/AraneaDev/knossos/issues/543)) ([d6e4faf](https://github.com/AraneaDev/knossos/commit/d6e4faf12374dfadfca3a8d343f99d452bd8b52a))
* **test-fidelity:** close the gaps the Momus/Nemesis side-by-side found ([#536](https://github.com/AraneaDev/knossos/issues/536)) ([0aa850b](https://github.com/AraneaDev/knossos/commit/0aa850b5c0a4642cc6dcc3fe494e3c9285eefca5))
* **test-fidelity:** count every class a PHP test names; one dependency per Python package import ([#545](https://github.com/AraneaDev/knossos/issues/545)) ([9995228](https://github.com/AraneaDev/knossos/commit/99952289975e142b79cce857fe6eb6969a83ab2f))
* the Python scanner follows a visitor's dispatch, a test's path-loaded fixture and a class's __init__ ([#348](https://github.com/AraneaDev/knossos/issues/348)) ([c26af05](https://github.com/AraneaDev/knossos/commit/c26af053669e3892f27ff566e570407e97d7cc86))
* the remaining false positives from the dead-code sample ([#129](https://github.com/AraneaDev/knossos/issues/129)) ([32c31b3](https://github.com/AraneaDev/knossos/commit/32c31b337b256bbe671b66c2e51edaa9f4c23b9c))
* three correctness bugs from an outside performance report ([#410](https://github.com/AraneaDev/knossos/issues/410)) ([e4d34ee](https://github.com/AraneaDev/knossos/commit/e4d34ee1aa8da06b711c17c3cf0997f6bfb7f806))
* **tools:** retry a rate-limited link and warn rather than fail on a persistent 429 ([#138](https://github.com/AraneaDev/knossos/issues/138)) ([aa003f5](https://github.com/AraneaDev/knossos/commit/aa003f56fffad0dce60cb13763458df3b1278ebb))
* treat Python imports under TYPE_CHECKING as type-only ([#197](https://github.com/AraneaDev/knossos/issues/197)) ([87d619e](https://github.com/AraneaDev/knossos/commit/87d619ee0bd72f866b492d96a5c8f843cf2afc88))
* trim notes after evidence and legends, not with them ([#326](https://github.com/AraneaDev/knossos/issues/326)) ([edfc290](https://github.com/AraneaDev/knossos/commit/edfc290cee4d33ac85eef8eda3dbbe5021864b62))
* type a loop over a property documented as a list, and a copy of a typed variable ([#296](https://github.com/AraneaDev/knossos/issues/296)) ([3180ff9](https://github.com/AraneaDev/knossos/commit/3180ff9e5ad8951ff87a72cfea692f1bcbe215a5))
* type a PHP variable assigned from a typed property ([#203](https://github.com/AraneaDev/knossos/issues/203)) ([71e4ba6](https://github.com/AraneaDev/knossos/commit/71e4ba6e4531333e7c58659cd6d16d577078b50e))
* type Python receivers held as optional collaborators ([#202](https://github.com/AraneaDev/knossos/issues/202)) ([e9c0423](https://github.com/AraneaDev/knossos/commit/e9c0423ed9fca583ffe00667a623d4cde468c936))
* type Rust receivers across cfg alternatives, block globs and Option chains, and leave untyped-only dead-code candidates out ([#465](https://github.com/AraneaDev/knossos/issues/465)) ([40a5607](https://github.com/AraneaDev/knossos/commit/40a56079cab65db1ae082dd2dba8cc4d9c717e18))
* type Rust receivers through returns, patterns and bounds, and rank untyped-only dead-code candidates last ([#461](https://github.com/AraneaDev/knossos/issues/461)) ([d4ac828](https://github.com/AraneaDev/knossos/commit/d4ac828a29bcfea1c51de69ad52af19535eef7f3))
* type the receivers behind Knossos's own dead-code candidates ([#187](https://github.com/AraneaDev/knossos/issues/187)) ([b7069c3](https://github.com/AraneaDev/knossos/commit/b7069c3a8833448cbd8879254e836661f06cce9c))
* type the variable of a catch by the class it catches, so calls on a caught exception resolve ([#236](https://github.com/AraneaDev/knossos/issues/236)) ([c0f1a9a](https://github.com/AraneaDev/knossos/commit/c0f1a9aeee807bb3e8d1a05ec634f369fb54e7e7))
* **typescript:** count a table lookup as a reference to the functions it can reach ([#370](https://github.com/AraneaDev/knossos/issues/370)) ([0ae90da](https://github.com/AraneaDev/knossos/commit/0ae90dae9d402911cb79fed5c3aeadbe6b409822))
* **typescript:** hold functions written as IIFEs, wrapped properties and literal properties ([#267](https://github.com/AraneaDev/knossos/issues/267)) ([488fc16](https://github.com/AraneaDev/knossos/commit/488fc1617fb7217916472881d370fb06c1db5984))
* unregister from Claude Code before stopping containers in uninstall.sh ([#522](https://github.com/AraneaDev/knossos/issues/522)) ([d4716fa](https://github.com/AraneaDev/knossos/commit/d4716faf429f4de14c985af1d3a77d02aae99be3))
* **web:** scroll the pane's lists with a finger on touch screens ([#432](https://github.com/AraneaDev/knossos/issues/432)) ([4d2985a](https://github.com/AraneaDev/knossos/commit/4d2985aae98b47e4ddd9de0869f997900db39b97))
* **worker:** keep a worker's dying words past the request it died in ([1f486d9](https://github.com/AraneaDev/knossos/commit/1f486d90f1af95c4e50cb20c78f4a60859c42e0d))
* **worker:** report what a worker printed before it died ([8d5e125](https://github.com/AraneaDev/knossos/commit/8d5e1254e5881aa75a7a10cf66b09061bfc0ab18))
* **workers:** attribute a uses_hook edge to vue or react by what the hook's file imports ([#412](https://github.com/AraneaDev/knossos/issues/412)) ([c909c4d](https://github.com/AraneaDev/knossos/commit/c909c4d87db61d77562c37aa1ac8c13574988b04))
* **worker:** say when a worker was killed rather than reporting exit -1 ([68e62ab](https://github.com/AraneaDev/knossos/commit/68e62ab19e6be7df3570f724a6cd7c22861aff54))
* **workers:** treat a super call of a method's own name as an override ([#403](https://github.com/AraneaDev/knossos/issues/403)) ([8c225b8](https://github.com/AraneaDev/knossos/commit/8c225b8a2ad92c78d88025b550ea3f56d715047d))
* **workers:** type a Rust binding by the return type of a function the file declares ([#408](https://github.com/AraneaDev/knossos/issues/408)) ([eab5c8e](https://github.com/AraneaDev/knossos/commit/eab5c8e3886306e61248829c79c6fda36cc77c6c))


### Performance

* build the dependency-cycle graph without a nested array per edge ([#424](https://github.com/AraneaDev/knossos/issues/424)) ([4b601f0](https://github.com/AraneaDev/knossos/commit/4b601f0769f4f973f526d9a3186341939d79f96d))
* check a scan's foreign keys over its own project and prune large tables by primary key ([#474](https://github.com/AraneaDev/knossos/issues/474)) ([bfc46ae](https://github.com/AraneaDev/knossos/commit/bfc46ae23a83a683baebf6d8c1c6a75b0095f7ad))
* count a diagram's degrees from the endpoint indexes when every confidence is admitted ([#430](https://github.com/AraneaDev/knossos/issues/430)) ([ec5e90f](https://github.com/AraneaDev/knossos/commit/ec5e90f8942bc2cf966e0795e545c1e47aa155a0))
* count hub degrees and read boundary memberships from indexes alone ([#422](https://github.com/AraneaDev/knossos/issues/422)) ([da43cdc](https://github.com/AraneaDev/knossos/commit/da43cdc7bfbacdee8ddc23da44d1bad1fbb5b02f))
* cut the text every MCP tool definition carries, so the tool list costs a quarter less context per turn ([#254](https://github.com/AraneaDev/knossos/issues/254)) ([c7ad1cd](https://github.com/AraneaDev/knossos/commit/c7ad1cd18e618d43bbf2a23af615b13360745be1))
* decode a node's attributes once and look up convention roles by key in dead-code classification ([#416](https://github.com/AraneaDev/knossos/issues/416)) ([7940f52](https://github.com/AraneaDev/knossos/commit/7940f52ceb5404daff8475a62674b351276ce6f5))
* leave nodes, edges, classifications and memberships on the scan that wrote them ([#477](https://github.com/AraneaDev/knossos/issues/477)) ([03ac2db](https://github.com/AraneaDev/knossos/commit/03ac2db03bdde74fd05a3b570a79d0e6ecf37ed9))
* let a query-time knossos.json edit reuse every cached file ([#302](https://github.com/AraneaDev/knossos/issues/302)) ([b6bc3fc](https://github.com/AraneaDev/knossos/commit/b6bc3fc17f64e95eedc719476b716cf4b2989a6c))
* rank and cut the file fan-in before reading its dependents' boundaries ([#221](https://github.com/AraneaDev/knossos/issues/221)) ([2e46345](https://github.com/AraneaDev/knossos/commit/2e4634502e4b770e44502e71f441f02c4eb2aa3f))
* read degrees and boundaries only for the nodes that stay dead-code candidates ([#418](https://github.com/AraneaDev/knossos/issues/418)) ([6305b56](https://github.com/AraneaDev/knossos/commit/6305b5652a13aa3eaf20fee08aa6f15f22d94c58))
* read file_context's edges and nodes from the file out, not from the whole project ([#426](https://github.com/AraneaDev/knossos/issues/426)) ([82530b3](https://github.com/AraneaDev/knossos/commit/82530b3b639e6f1ac61af8bc2f8923a04ac5d20d))
* read whole-project edges in source order and seek the untested walk by source ([#429](https://github.com/AraneaDev/knossos/issues/429)) ([eb8de19](https://github.com/AraneaDev/knossos/commit/eb8de1917a5ec2081a1de663df09021c71e24a5c))
* **scan:** release the program cache once a request outgrows it ([367c973](https://github.com/AraneaDev/knossos/commit/367c9734a0d297712432d652ee00550368b42fae))
* seek a node's edges once, not once per kind, in the dead-code candidate search ([#414](https://github.com/AraneaDev/knossos/issues/414)) ([7945d6a](https://github.com/AraneaDev/knossos/commit/7945d6acd60cfb14a53977cc394c5146bb09f8be))
* seek the members, top dependents and member-seeded edges changed_files_impact reads ([#427](https://github.com/AraneaDev/knossos/issues/427)) ([f3bff69](https://github.com/AraneaDev/knossos/commit/f3bff6971cf7328e019e501f5b4c7e02fb8582a6))
* state each read once in the TypeScript worker's reply ([#487](https://github.com/AraneaDev/knossos/issues/487)) ([e4962e0](https://github.com/AraneaDev/knossos/commit/e4962e083bff439ebbe366776f8bb09242c9b60f))
* stop the TypeScript worker re-walking the compiler's shared lookup lists for every file ([#485](https://github.com/AraneaDev/knossos/issues/485)) ([d03462a](https://github.com/AraneaDev/knossos/commit/d03462a11dbc0c66c0f4b72d8c603dc1c6dfbdaf))
* store a snapshot's gzip bytes as a BLOB instead of base64 text ([#476](https://github.com/AraneaDev/knossos/issues/476)) ([ad9c010](https://github.com/AraneaDev/knossos/commit/ad9c010e38d694f087e51d64836d146d92247640))


### Refactoring

* answer the pane's rings, routes and finder with the core queries ([#336](https://github.com/AraneaDev/knossos/issues/336)) ([efe5244](https://github.com/AraneaDev/knossos/commit/efe5244a0c6e29e950638c901457c6bad227a66b))
* break the namespace cycles in src and wire the query services outside the facade ([#200](https://github.com/AraneaDev/knossos/issues/200)) ([c0f274f](https://github.com/AraneaDev/knossos/commit/c0f274f38b116795446a1a14120ba82ddd90ecbf))
* deduplicate tool bindings, edge collapse and shared helpers ([#389](https://github.com/AraneaDev/knossos/issues/389)) ([3d7f88f](https://github.com/AraneaDev/knossos/commit/3d7f88f2fde97f389a4fbd1b73abef718497d12c))
* **discovery:** read enrichers.json only through load() ([#379](https://github.com/AraneaDev/knossos/issues/379)) ([c5f4811](https://github.com/AraneaDev/knossos/commit/c5f481188d0b5efec82d420d1edbcd66cab0fee7))
* extract the MCP dispatcher from the stdio server ([#194](https://github.com/AraneaDev/knossos/issues/194)) ([652faf2](https://github.com/AraneaDev/knossos/commit/652faf20d8dc80222959613459c55f354ec7d436))
* move the scan ledger and scan target into Scan ([#206](https://github.com/AraneaDev/knossos/issues/206)) ([303f3f5](https://github.com/AraneaDev/knossos/commit/303f3f5873a2602c72e973dae8ac0f224d6bdf2e))
* remove three items Knossos reports dead in its own code ([#463](https://github.com/AraneaDev/knossos/issues/463)) ([a0bd75f](https://github.com/AraneaDev/knossos/commit/a0bd75fa570ed728713aa78acad8e82e6ebc8cb7))
* second decompose pass with migration lock, CommonJS inference and one error-code table ([#388](https://github.com/AraneaDev/knossos/issues/388)) ([4bd4917](https://github.com/AraneaDev/knossos/commit/4bd491765d51185cd73d0316c539533e7c39d471))
* split ProjectDiscoverer into a walker, readers and resolvers ([#185](https://github.com/AraneaDev/knossos/issues/185)) ([ad0840f](https://github.com/AraneaDev/knossos/commit/ad0840fbe5e558ab63a01683b0c1e5c09c0707a2))
* split the complexity hotspots (TS collector, PHP FactCollector, ShellManifest) and fold duplicates ([#554](https://github.com/AraneaDev/knossos/issues/554)) ([75e9d35](https://github.com/AraneaDev/knossos/commit/75e9d3564377dd18748f9dc61bccc05cb2d293c9))
* split the dead-code inheritance graph, diagram export, tree walk and annotation writes ([#199](https://github.com/AraneaDev/knossos/issues/199)) ([24c54cd](https://github.com/AraneaDev/knossos/commit/24c54cd2cd3524846419a5f1a293189389ace786))
* split the PHP worker's fact collector ([#196](https://github.com/AraneaDev/knossos/issues/196)) ([9d490ac](https://github.com/AraneaDev/knossos/commit/9d490ac13c8cdedd824dbb520e067dc8b4ab65c1))
* split the Python worker into a package ([#192](https://github.com/AraneaDev/knossos/issues/192)) ([ccab5bd](https://github.com/AraneaDev/knossos/commit/ccab5bdbfda63b006757e65ba666c73b8dcdca98))
* split the reconciler, read-set invalidator and scan request building ([#198](https://github.com/AraneaDev/knossos/issues/198)) ([fe897b1](https://github.com/AraneaDev/knossos/commit/fe897b15dbf33d2fe9d8e3477b752787ac313fc2))
* split the Rust worker's visitor and server into modules ([#191](https://github.com/AraneaDev/knossos/issues/191)) ([5d3ae75](https://github.com/AraneaDev/knossos/commit/5d3ae755dc49fd8fb75b7ad8a66b60a3c8b0e36a))
* split the topology and catalog query services ([#189](https://github.com/AraneaDev/knossos/issues/189)) ([a550468](https://github.com/AraneaDev/knossos/commit/a55046857493a9e4d4ffef9037097ce1278ced96))
* split the TypeScript scanner into modules ([#190](https://github.com/AraneaDev/knossos/issues/190)) ([8bee6f4](https://github.com/AraneaDev/knossos/commit/8bee6f406313026c6bef482945f30ffb344c74aa))
* **test-fidelity:** drop TestFidelityAnalysis::analyze, a test-only wrapper of report() ([#547](https://github.com/AraneaDev/knossos/issues/547)) ([159450c](https://github.com/AraneaDev/knossos/commit/159450cda7a590a159aa921a6c0277478b12ee00))

## [0.56.0](https://github.com/AraneaDev/knossos/compare/v0.55.0...v0.56.0) (2026-12-02)


### ⚠ BREAKING CHANGES

* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442))
* bare knossos no longer prints the usage list; use knossos usage.
* repeated edges of one kind between the same source and target are now one edge, collapsed in the core for every language. PHP never collapsed before, so list_usages and review evidence show one site per source and target, the one with the highest confidence. The other scanners used their own rules, so their edge counts and some edge ids change once on the first rescan.
* the CLI now reports a refused root, an unsafe path or an invalid project configuration as KNOSSOS_UNSAFE_PATH instead of KNOSSOS_DISCOVERY_ERROR, and a busy database as KNOSSOS_DATABASE_BUSY with a fixed message instead of KNOSSOS_STORAGE_ERROR, matching the MCP server.

### Features

* [@external](https://github.com/external) policies, orphaned notes, container watcher, larger snapshots ([#333](https://github.com/AraneaDev/knossos/issues/333)) ([6e2698e](https://github.com/AraneaDev/knossos/commit/6e2698ea312c3d4cfdfd4cc3173e75d2762bb1ee))
* a Branch tab that says first whether the branch broke anything ([#344](https://github.com/AraneaDev/knossos/issues/344)) ([05464bb](https://github.com/AraneaDev/knossos/commit/05464bb1e48838515a03ab45cc342ca159d9b814))
* a Celery task submission dispatches the task it queues ([#241](https://github.com/AraneaDev/knossos/issues/241)) ([dc2beb4](https://github.com/AraneaDev/knossos/commit/dc2beb44a80e9a30a593f6d0e95dd96839c6f404))
* a livelier, Claude Code native look for the pane, with a width gauge ([#343](https://github.com/AraneaDev/knossos/issues/343)) ([0e54027](https://github.com/AraneaDev/knossos/commit/0e540270447fdec396976ef19a39f49870e796b9))
* a Notes tab in the pane ([#338](https://github.com/AraneaDev/knossos/issues/338)) ([09d749c](https://github.com/AraneaDev/knossos/commit/09d749c4ab7e2d6abc53a939c8e49aaa5aaec6ec))
* a Notes tab you can read as a tree of where the notes live ([#345](https://github.com/AraneaDev/knossos/issues/345)) ([c11f972](https://github.com/AraneaDev/knossos/commit/c11f9722cc85cdd74b2ea4720093fcf81d7d0414))
* add uninstall.sh, and rehearse the install lifecycle with Theseus ([#519](https://github.com/AraneaDev/knossos/issues/519)) ([115f3c0](https://github.com/AraneaDev/knossos/commit/115f3c02f3a194f81f6286920a08cce975350a51))
* **annotations:** let an agent confirm a stale note ([#394](https://github.com/AraneaDev/knossos/issues/394)) ([4d0e4eb](https://github.com/AraneaDev/knossos/commit/4d0e4eb6e05ce0380b8c208cc20d74abf761fb1c))
* **annotations:** span-level staleness and note moves ([#397](https://github.com/AraneaDev/knossos/issues/397)) ([172c6e2](https://github.com/AraneaDev/knossos/commit/172c6e25e78cbf5c8703898fb8b5dafb7c0d6b12))
* answer a function with the line to call it by ([#494](https://github.com/AraneaDev/knossos/issues/494)) ([fa6af0f](https://github.com/AraneaDev/knossos/commit/fa6af0fdf71f4bcdc071534bdd03b8c1cf26c92a))
* brief an agent on a new file from stored folder facts ([#481](https://github.com/AraneaDev/knossos/issues/481)) ([596ce9e](https://github.com/AraneaDev/knossos/commit/596ce9e5cbd0b005351ab6a13cdf580ffe9f67d1))
* **cli:** manage enrichers and mark identity hops in the pane ([#376](https://github.com/AraneaDev/knossos/issues/376)) ([d142d5b](https://github.com/AraneaDev/knossos/commit/d142d5b449743d704ed0b45106b709be5f0950a5))
* close graph gaps the notes recorded ([#395](https://github.com/AraneaDev/knossos/issues/395)) ([f288686](https://github.com/AraneaDev/knossos/commit/f288686f7a357c204d84869680812bfd05e1bd2c))
* decompose pass with branch gate, config, CLI and scanner fixes ([#382](https://github.com/AraneaDev/knossos/issues/382)) ([2165641](https://github.com/AraneaDev/knossos/commit/2165641d04c8b4cd630adce618c5f3eb3607c080))
* draw the panes on the terminal's own background, and stop reporting called TypeScript methods as dead ([#440](https://github.com/AraneaDev/knossos/issues/440)) ([d446d4a](https://github.com/AraneaDev/knossos/commit/d446d4ae2ed07278d93dd84f715915bdfee889e3))
* **eval:** add a hard tier to the eval harness, with per-tier planning, reports and calibration ([#258](https://github.com/AraneaDev/knossos/issues/258)) ([ed67cd0](https://github.com/AraneaDev/knossos/commit/ed67cd05c2fb96d59403b192491b34e912fe8391))
* **eval:** measure whether a note saves the next agent work ([#264](https://github.com/AraneaDev/knossos/issues/264)) ([9c11947](https://github.com/AraneaDev/knossos/commit/9c119473ec611f6ff72a007db400a37d3fbdebc2))
* export and import a project's notes ([#446](https://github.com/AraneaDev/knossos/issues/446)) ([bb9f70d](https://github.com/AraneaDev/knossos/commit/bb9f70d130d929be6f20144a9471ade343425234))
* find a component by the file that declares it ([#274](https://github.com/AraneaDev/knossos/issues/274)) ([efbc233](https://github.com/AraneaDev/knossos/commit/efbc233085a53c06eaa7cde3e96e6c425e7d44c8))
* find a component by the text of a note on it ([#271](https://github.com/AraneaDev/knossos/issues/271)) ([2c0f5b4](https://github.com/AraneaDev/knossos/commit/2c0f5b442a5e1e5e6bcb5951baf1b83c336e7aa0))
* find a note in search even when the graph does not hold its name ([#303](https://github.com/AraneaDev/knossos/issues/303)) ([efdcafa](https://github.com/AraneaDev/knossos/commit/efdcafa01a85c225573ee54097ffc821eb9faa4c))
* follow a flow from an interface or parent method into its implementations ([#288](https://github.com/AraneaDev/knossos/issues/288)) ([182ce42](https://github.com/AraneaDev/knossos/commit/182ce42a5979e809cd43802e8c194c2b0d4ed194))
* follow a request from its caller through the route it resolves to ([#242](https://github.com/AraneaDev/knossos/issues/242)) ([78001dd](https://github.com/AraneaDev/knossos/commit/78001dde4090837bd50740f828be49af68f8e9ba))
* follow Django include() and DRF routers to the full URL ([#291](https://github.com/AraneaDev/knossos/issues/291)) ([a30e1eb](https://github.com/AraneaDev/knossos/commit/a30e1eb015f2aec12524a4486cd5cc1fcc5fae00))
* get agents to record what a Knossos answer missed ([#266](https://github.com/AraneaDev/knossos/issues/266)) ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* give a snapshot past the row cap a partial trend point of what it still counts ([#229](https://github.com/AraneaDev/knossos/issues/229)) ([16f55df](https://github.com/AraneaDev/knossos/commit/16f55dfbd6f04eb8dd965fe071bae01c727d39ab))
* improve Laravel analysis and clarify candidate confidence in the pane ([#244](https://github.com/AraneaDev/knossos/issues/244)) ([854af84](https://github.com/AraneaDev/knossos/commit/854af842e8f5f1382cb46543e02e90fef5134ab3))
* install and update Knossos from a release ([#497](https://github.com/AraneaDev/knossos/issues/497)) ([2cf3402](https://github.com/AraneaDev/knossos/commit/2cf34023b295eb9a46220c2afe167e33a043c181))
* keep a model note another session wrote unless the write says to replace it ([#322](https://github.com/AraneaDev/knossos/issues/322)) ([b8ce2b9](https://github.com/AraneaDev/knossos/commit/b8ce2b944c6c8f2fd097bcf0b741c5ff7d97ee9e))
* keep a Rust or Flask route with parameters as its template ([#290](https://github.com/AraneaDev/knossos/issues/290)) ([8d2010d](https://github.com/AraneaDev/knossos/commit/8d2010dfb54383ba4c3832a87eeb64a503cdcd5f))
* keep the pane's dashboard read under its limit; reach plugin hooks, typed literals and helper-launched scripts in untested_code; Cargo example/test/bench mains ([#562](https://github.com/AraneaDev/knossos/issues/562)) ([7d39160](https://github.com/AraneaDev/knossos/commit/7d3916035e99002ddd4a3bad8c6e0a421dea6188))
* knossos web serves the pane in a browser tab, for the project it runs in ([#361](https://github.com/AraneaDev/knossos/issues/361)) ([b3b2df0](https://github.com/AraneaDev/knossos/commit/b3b2df0861fd2cd4c4195e4185a77d2bbe71e50b))
* let a note rest on a file no scan reads ([#273](https://github.com/AraneaDev/knossos/issues/273)) ([167e44f](https://github.com/AraneaDev/knossos/commit/167e44f7e0ac4e46a088e1f567d74d004dcf29b1))
* let a project set its refresh budget, and cost a rescan from recent scans ([#307](https://github.com/AraneaDev/knossos/issues/307)) ([fe573ae](https://github.com/AraneaDev/knossos/commit/fe573ae56f60a3e1421b88de336c385a5f479ce0))
* let a result carry 1000 characters of a note ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* let explain_flow search deeper and longer by default ([#320](https://github.com/AraneaDev/knossos/issues/320)) ([453d407](https://github.com/AraneaDev/knossos/commit/453d407653404a07b01e72f71c51fd5cb5c42906))
* let the pane rescan at any time ([#205](https://github.com/AraneaDev/knossos/issues/205)) ([8fa2a42](https://github.com/AraneaDev/knossos/commit/8fa2a427a7c27a8f66b054bc0a326c0b6a62599f))
* let the person flag a note for the model, and give the pane notes commands ([#337](https://github.com/AraneaDev/knossos/issues/337)) ([5abd857](https://github.com/AraneaDev/knossos/commit/5abd857aca9d06b52d7ecef37ce60e6e6bdc034a))
* let the wheel scroll a list's window, the marker left where it is ([#354](https://github.com/AraneaDev/knossos/issues/354)) ([183043f](https://github.com/AraneaDev/knossos/commit/183043f9ec2dc691e0b5e72e0b2575e9609c9349))
* link a Celery task sent by its name to the sender ([#294](https://github.com/AraneaDev/knossos/issues/294)) ([4f3e406](https://github.com/AraneaDev/knossos/commit/4f3e40681f195eaf55d063805be44125a6607855))
* link a console command run by name to the command that declares it ([#323](https://github.com/AraneaDev/knossos/issues/323)) ([883f903](https://github.com/AraneaDev/knossos/commit/883f9039fae019f1458d869beba5c00f15940f09))
* link Python, TypeScript and Rust code to the files the processes it starts run ([#298](https://github.com/AraneaDev/knossos/issues/298)) ([5a5e926](https://github.com/AraneaDev/knossos/commit/5a5e926092bba15a1bdaf87522c15d3dd7d2bedc))
* link the code that builds a process argv to the file it runs ([#295](https://github.com/AraneaDev/knossos/issues/295)) ([cddfcbe](https://github.com/AraneaDev/knossos/commit/cddfcbe2765391d61ea179796f88035ab88f169e))
* list dead code, diagnostics and policies from the CLI, and stop the plugin hiding the MCP server ([#140](https://github.com/AraneaDev/knossos/issues/140)) ([c932d48](https://github.com/AraneaDev/knossos/commit/c932d48424508b5f4f9ee94b041645b9d9f25f08))
* list every boundary on the Boundaries tab past twelve ([#232](https://github.com/AraneaDev/knossos/issues/232)) ([4108d58](https://github.com/AraneaDev/knossos/commit/4108d58ca952159ca2559492612ea02acc592006))
* list the files a branch touched on the Branch tab, in place of the churn hotspots ([#209](https://github.com/AraneaDev/knossos/issues/209)) ([afbded9](https://github.com/AraneaDev/knossos/commit/afbded9e61f94425b948234e0c5d0f7306d03c69))
* list the files and components no test reaches ([#406](https://github.com/AraneaDev/knossos/issues/406)) ([bb27ec3](https://github.com/AraneaDev/knossos/commit/bb27ec3cd7b64d8518d92672d57461d4a772e510))
* list usages through interface and parent methods, and leave tests out on request ([#318](https://github.com/AraneaDev/knossos/issues/318)) ([8654af6](https://github.com/AraneaDev/knossos/commit/8654af625edf2448c84edcfef74ea501879f8077))
* make a project file no worker reads a component when something names it ([#299](https://github.com/AraneaDev/knossos/issues/299)) ([00962db](https://github.com/AraneaDev/knossos/commit/00962db119f70b7732d3363ee192380e81b03685))
* match relationships in a snapshot diff by what they join, not where ([#300](https://github.com/AraneaDev/knossos/issues/300)) ([72934f0](https://github.com/AraneaDev/knossos/commit/72934f0321f0af58da64e4388f51fc7a348ccf2b))
* move a project's notes to a moved checkout ([#308](https://github.com/AraneaDev/knossos/issues/308)) ([7ca1fc8](https://github.com/AraneaDev/knossos/commit/7ca1fc8ee5270c6a8e988f55d852fbd37830a1ea))
* name the file a member is declared in when its type lives elsewhere ([#305](https://github.com/AraneaDev/knossos/issues/305)) ([31fe1d4](https://github.com/AraneaDev/knossos/commit/31fe1d4e11fbbc0bbf65037754df782e006f4e68))
* on-request test fidelity tools (phase 6) ([#533](https://github.com/AraneaDev/knossos/issues/533)) ([1bbc9be](https://github.com/AraneaDev/knossos/commit/1bbc9bea7e64aa5f9c8f3a5d53438650142f880b))
* one cycle definition for the gate and dependency_cycles with named new cycles; fix a Rust worker stack overflow on glob re-exports; type PHP foreach destructuring ([#560](https://github.com/AraneaDev/knossos/issues/560)) ([270fe40](https://github.com/AraneaDev/knossos/commit/270fe40524c91d856d2f5a394d9b3f323ea023fb))
* one spacing and wording system for the pane ([#501](https://github.com/AraneaDev/knossos/issues/501)) ([9502ea8](https://github.com/AraneaDev/knossos/commit/9502ea8f61e06d48be3542fca992aa11bb9023c4))
* open the pane in the terminal with bare knossos ([#437](https://github.com/AraneaDev/knossos/issues/437)) ([bfe4219](https://github.com/AraneaDev/knossos/commit/bfe42190b936b2a6a7044b747ff654a7097bb425))
* **pane:** stay truthful without a live watcher ([#539](https://github.com/AraneaDev/knossos/issues/539)) ([b29cedc](https://github.com/AraneaDev/knossos/commit/b29cedc7cc1bc3ad9ab723cd39afa0775d342101))
* put the graph on screen in Claude Code, rename the project to Knossos, and rewrite the docs ([#135](https://github.com/AraneaDev/knossos/issues/135)) ([d0f7fb2](https://github.com/AraneaDev/knossos/commit/d0f7fb226201378c759f10c9664154c36159b4b2))
* put the signature of a PHP function on its node ([#492](https://github.com/AraneaDev/knossos/issues/492)) ([5f335e7](https://github.com/AraneaDev/knossos/commit/5f335e75e5c877f83fd2db02522ef6d3f4caff1e))
* put the signature of a Python function on its node ([#493](https://github.com/AraneaDev/knossos/issues/493)) ([ef427ea](https://github.com/AraneaDev/knossos/commit/ef427ea7147a5be30004e85aa2b24b18a92e2cd3))
* put the signature of a Rust function on its node ([#495](https://github.com/AraneaDev/knossos/issues/495)) ([e0711d3](https://github.com/AraneaDev/knossos/commit/e0711d3fea38860012570fb01e57a833dd0a1cd2))
* put the signature of a TypeScript function on its node ([#490](https://github.com/AraneaDev/knossos/issues/490)) ([16acc3c](https://github.com/AraneaDev/knossos/commit/16acc3c630a4778d6ab1781f66919121b95dc887))
* **python:** discover FastAPI routes declared inside a register function ([1e8c308](https://github.com/AraneaDev/knossos/commit/1e8c30894d13f21ab359afadc31bcdb918a39a60))
* **python:** record a declaration held as a value, not just called ([c49847f](https://github.com/AraneaDev/knossos/commit/c49847fb8d521b9904999e33cc64f618ed794243))
* **query:** keep flow paths within one enricher profile ([#377](https://github.com/AraneaDev/knossos/issues/377)) ([5b0f231](https://github.com/AraneaDev/knossos/commit/5b0f2319c01add5bc5e2629d9dd84dc2411f9b6b))
* rank what matches most terms when no component matches them all ([#327](https://github.com/AraneaDev/knossos/issues/327)) ([5a00caf](https://github.com/AraneaDev/knossos/commit/5a00caf736d9d98c6af1c96872c93124fce368f3))
* read jsconfig.json as a TypeScript program ([#230](https://github.com/AraneaDev/knossos/issues/230)) ([e2cda4e](https://github.com/AraneaDev/knossos/commit/e2cda4e4c54bfe75aacdfae748398fe8f38c6d5e))
* read NestJS namespace-imported decorators and the global prefix ([#292](https://github.com/AraneaDev/knossos/issues/292)) ([a004dc4](https://github.com/AraneaDev/knossos/commit/a004dc422d8322fcd2dd31959ce9ac48c98e771f))
* record a class asked for with Angular's inject() as an injection ([#488](https://github.com/AraneaDev/knossos/issues/488)) ([7ca87da](https://github.com/AraneaDev/knossos/commit/7ca87dad8c0d3c72c9759e79a2ce2c812eee6d13))
* report tests that reach a change only through the wiring apart ([#289](https://github.com/AraneaDev/knossos/issues/289)) ([a62eeed](https://github.com/AraneaDev/knossos/commit/a62eeed0feb3ca976d08e50ded89af59e31d122c))
* require FFI for native installs, with a portable FFI opener ([#538](https://github.com/AraneaDev/knossos/issues/538)) ([2dc0bb2](https://github.com/AraneaDev/knossos/commit/2dc0bb2bdc3b052d165ead2f7e35fd552635c8e7))
* rescan only what a Python change reaches ([#163](https://github.com/AraneaDev/knossos/issues/163)) ([18be141](https://github.com/AraneaDev/knossos/commit/18be141c9eb836280a21d9aafe354600b86c046f))
* rescan only what a Rust change reaches ([#164](https://github.com/AraneaDev/knossos/issues/164)) ([50fcb42](https://github.com/AraneaDev/knossos/commit/50fcb42c5d1615f8f2db4152f0aa0fc2a4240a82))
* rescan only what a TypeScript change reaches ([#161](https://github.com/AraneaDev/knossos/issues/161)) ([969b32d](https://github.com/AraneaDev/knossos/commit/969b32d97494b141a56cd43932081441c41db0cf))
* resolve imports through the module roots and extensions a webpack config declares ([#231](https://github.com/AraneaDev/knossos/issues/231)) ([0b1a4a7](https://github.com/AraneaDev/knossos/commit/0b1a4a7f7621978bc490aecff9ee33689aa7c618))
* run Knossos from a container image with --mode=container ([#499](https://github.com/AraneaDev/knossos/issues/499)) ([7d2e684](https://github.com/AraneaDev/knossos/commit/7d2e684d41f0d7a68ee70d1a69a57883e63608c9))
* Rust test fidelity (phase 5) ([#532](https://github.com/AraneaDev/knossos/issues/532)) ([2eec83c](https://github.com/AraneaDev/knossos/commit/2eec83c7d2cc6bc13e8cdb48ff196ccc5d1f25a1))
* say what a usage list covers, mark test call sites, and slim compact usage rows ([#256](https://github.com/AraneaDev/knossos/issues/256)) ([5ae7da9](https://github.com/AraneaDev/knossos/commit/5ae7da9a7cc4ca65ca931b71098997ce36f75830))
* say why a scan failed, keep the reason, and retry a killed pane scan once ([#444](https://github.com/AraneaDev/knossos/issues/444)) ([4672a64](https://github.com/AraneaDev/knossos/commit/4672a644e09ef20ead46a00eb357b4666f81ece9))
* **scan:** add external enrichers and represents links ([#374](https://github.com/AraneaDev/knossos/issues/374)) ([98cd054](https://github.com/AraneaDev/knossos/commit/98cd054f743fea23dbd58200227046cf2b1807c1))
* **scan:** report how much heap the worker needed, and name the setting that raises it ([d9b55ff](https://github.com/AraneaDev/knossos/commit/d9b55ff989be4f5674b965912f2e3bfa521965ea))
* **scan:** warn about framework hints with no effect and generate the worker constants ([#398](https://github.com/AraneaDev/knossos/issues/398)) ([8f493d6](https://github.com/AraneaDev/knossos/commit/8f493d60265770d87e802f3fd9a5081c24a0e8b6))
* show how a function is called on its detail card in the pane ([#496](https://github.com/AraneaDev/knossos/issues/496)) ([d2d627c](https://github.com/AraneaDev/knossos/commit/d2d627c12e90b32729a4e98494b069274bd6650c))
* show the cycles inside one type on the Cycles tab, counted apart ([#340](https://github.com/AraneaDev/knossos/issues/340)) ([f74d289](https://github.com/AraneaDev/knossos/commit/f74d289a7d2e74cc47a1b806827e4364ea993c3e))
* start impact on a class from its members, and look six hops deep ([#304](https://github.com/AraneaDev/knossos/issues/304)) ([5b22e20](https://github.com/AraneaDev/knossos/commit/5b22e204ca219054df5be14b880c3a60fd85f530))
* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442)) ([318efd6](https://github.com/AraneaDev/knossos/commit/318efd6981f5edeeebe718c3a4f5ec71636a03b8))
* support Laravel 13 and Livewire 4 ([#393](https://github.com/AraneaDev/knossos/issues/393)) ([e750fd3](https://github.com/AraneaDev/knossos/commit/e750fd32ccd9d84b6f4c7aefa94383d16bbd632d))
* surface annotations where they apply, and mark a model's stale when its files change ([#262](https://github.com/AraneaDev/knossos/issues/262)) ([ee52b82](https://github.com/AraneaDev/knossos/commit/ee52b821e96f354780a0fd4c3aee66cb29972057))
* surface test-fidelity findings in the gate, dashboard, brief and mod ([#529](https://github.com/AraneaDev/knossos/issues/529)) ([fbd9357](https://github.com/AraneaDev/knossos/commit/fbd9357728063c1354b3d07270454955218d6232))
* teach agents to record what they had to dig for ([#263](https://github.com/AraneaDev/knossos/issues/263)) ([ba36aef](https://github.com/AraneaDev/knossos/commit/ba36aef73eb278ff769e60a38cb7da6c0ffe6a80))
* tell a person's annotations from a model's, and let the person's win ([#261](https://github.com/AraneaDev/knossos/issues/261)) ([1b30121](https://github.com/AraneaDev/knossos/commit/1b301217c79b5ef4303afd7d61fe8a6ae1fe1659))
* test fidelity for TypeScript (Momus/Nemesis checks in Knossos, phase 1) ([#528](https://github.com/AraneaDev/knossos/issues/528)) ([d9d7903](https://github.com/AraneaDev/knossos/commit/d9d7903dc2e34c00a0eea1b6347b3271b2838cef))
* **test-fidelity:** PHP test facts and rules (phase 3) ([#530](https://github.com/AraneaDev/knossos/issues/530)) ([1715bbb](https://github.com/AraneaDev/knossos/commit/1715bbbe9440d9757f49fc8d5df469814d56cb1a))
* **test-fidelity:** Python test facts and rules (phase 4) ([#531](https://github.com/AraneaDev/knossos/issues/531)) ([70ab712](https://github.com/AraneaDev/knossos/commit/70ab7128bf032bf9bf0e71e69e976ed7fe64b162))
* treat the scripts an html page loads as entry points, resolved to one file or reported ([#365](https://github.com/AraneaDev/knossos/issues/365)) ([6c65a1d](https://github.com/AraneaDev/knossos/commit/6c65a1d0613453b62799547c6584caea0834723a))
* tune the creation brief against a replay of real commits ([#484](https://github.com/AraneaDev/knossos/issues/484)) ([8480d96](https://github.com/AraneaDev/knossos/commit/8480d96b87766f6a53409bfb3e0307df836e7f71))
* type PHP receivers from docblock lists and nullsafe calls; link trait implementations; split capped files and the Python collector ([#556](https://github.com/AraneaDev/knossos/issues/556)) ([ffe3867](https://github.com/AraneaDev/knossos/commit/ffe3867767e22b92190de689567994c01dfdec54))
* **typescript:** infer untyped destructured arguments from call sites in other files ([#385](https://github.com/AraneaDev/knossos/issues/385)) ([4b15d50](https://github.com/AraneaDev/knossos/commit/4b15d503abc9d2c96fa91278f2f5d79e0c342488))
* **typescript:** module-level function bindings as graph nodes ([#121](https://github.com/AraneaDev/knossos/issues/121)) ([c29bb43](https://github.com/AraneaDev/knossos/commit/c29bb43e87ccdc98a6ef6bf9845020b63f86e1c8))
* warn in doctor when the Rust worker binary is stale ([#175](https://github.com/AraneaDev/knossos/issues/175)) ([4191dae](https://github.com/AraneaDev/knossos/commit/4191daec95da9b5c8a8e84e1620926b94ef2c465))
* warn in the scan result when a worker binary was not built from the checked-out source ([#479](https://github.com/AraneaDev/knossos/issues/479)) ([cc80f08](https://github.com/AraneaDev/knossos/commit/cc80f086bfd9703bc3474fcca294987858fcbe69))
* **web:** polish terminal workspace and document browser client ([#372](https://github.com/AraneaDev/knossos/issues/372)) ([bdda3c6](https://github.com/AraneaDev/knossos/commit/bdda3c6a7cd0c2320eb657fea379e4c14770f2a7))


### Fixes

* a click on a file's place opens its detail instead of a file:// link ([#347](https://github.com/AraneaDev/knossos/issues/347)) ([ecfeb90](https://github.com/AraneaDev/knossos/commit/ecfeb90a3b10beda1a388314e8712c0269f007bd))
* a Notes tab that fills the pane, keeps its colours and lines up, under quieter titles ([#346](https://github.com/AraneaDev/knossos/issues/346)) ([847aee4](https://github.com/AraneaDev/knossos/commit/847aee4bdbf6ecd767a721fb361daa06d65ba75b))
* address review findings ([beaeb18](https://github.com/AraneaDev/knossos/commit/beaeb186680b9e75b36033336fb94db40a3581d3))
* an incremental scan now matches a full one ([#157](https://github.com/AraneaDev/knossos/issues/157)) ([71bd5a5](https://github.com/AraneaDev/knossos/commit/71bd5a50c88dbb7260e539db4c9e9a7e6ca75948))
* anchor build excludes, read every manifest, keep boundary names ([#184](https://github.com/AraneaDev/knossos/issues/184)) ([deb9e2c](https://github.com/AraneaDev/knossos/commit/deb9e2c6337e5808aba7322cc6f3b42c01f7fab1))
* answer a request the server cannot hold during a scan ([#279](https://github.com/AraneaDev/knossos/issues/279)) ([d5e37d0](https://github.com/AraneaDev/knossos/commit/d5e37d08909e30e3930e34a28e185089395336c2))
* answer for a project file Knossos does not scan, and say a note makes it a component ([#324](https://github.com/AraneaDev/knossos/issues/324)) ([965bda7](https://github.com/AraneaDev/knossos/commit/965bda7bb5e6e522723d1b6c352f1fe4e86b7091))
* budget the pane by the text the engine draws, not its tree serialized ([#342](https://github.com/AraneaDev/knossos/issues/342)) ([2f32a05](https://github.com/AraneaDev/knossos/commit/2f32a05e0cd8994348a03c8d981bd2a02d680499))
* call a callable stored on self without inventing a method ([#281](https://github.com/AraneaDev/knossos/issues/281)) ([03c7446](https://github.com/AraneaDev/knossos/commit/03c7446971a9b2e376de3cf48db154d925d110a3))
* **ci:** accept CVE-2026-140252 in npm's bundled tar until an npm release bundles a fixed one ([#565](https://github.com/AraneaDev/knossos/issues/565)) ([a341aec](https://github.com/AraneaDev/knossos/commit/a341aec757a35f19f5762937b602f25335fb08dd))
* clear the dead code Knossos reports on itself ([#339](https://github.com/AraneaDev/knossos/issues/339)) ([1f8dde4](https://github.com/AraneaDev/knossos/commit/1f8dde4f2a7f74c0d8d0b8fd2ae7c3af4a81406a))
* **cli:** refuse to create a roots store inside the granted directory ([2b78a9a](https://github.com/AraneaDev/knossos/commit/2b78a9a008f322c3490e696c4ee8aed3751b06d2))
* close code execution through repository git config and project binaries ([#142](https://github.com/AraneaDev/knossos/issues/142)) ([788245d](https://github.com/AraneaDev/knossos/commit/788245db22fde6c3fb15993cc4fc2b1470120341))
* close the minors left from the notes re-read ([#335](https://github.com/AraneaDev/knossos/issues/335)) ([3e6a0fa](https://github.com/AraneaDev/knossos/commit/3e6a0fa9cca91304c41bc0bc8691f6f3902ab901))
* close the open review findings ([#399](https://github.com/AraneaDev/knossos/issues/399)) ([21b01f6](https://github.com/AraneaDev/knossos/commit/21b01f68318263bd3d9b0a4929450d0465653390))
* component reader and resolution follow-ups ([#115](https://github.com/AraneaDev/knossos/issues/115)) ([2af9f90](https://github.com/AraneaDev/knossos/commit/2af9f90a1987d96a5702e136dceb4d1a298ae6d1))
* **config:** declare worker_memory_mb in the published schema ([6ab7ea7](https://github.com/AraneaDev/knossos/commit/6ab7ea754fe3e94392bc96bc7f693aae5e55471a))
* count a Celery signature as a probable dispatch, and follow a REST framework view to the validator that chose its field ([#251](https://github.com/AraneaDev/knossos/issues/251)) ([98caca9](https://github.com/AraneaDev/knossos/commit/98caca9e61e2e3420de88f533d2518c244adaf2a))
* count handlers a framework invokes as conventions, and assign their roles only inside the framework ([#280](https://github.com/AraneaDev/knossos/issues/280)) ([61cc87c](https://github.com/AraneaDev/knossos/commit/61cc87cb7bd292a907820797d13f4b90cb4ccf49))
* count inferred boundaries beside declared ones in the pane ([#506](https://github.com/AraneaDev/knossos/issues/506)) ([330f385](https://github.com/AraneaDev/knossos/commit/330f38500c00af8caabb71006d7c9b713542f72b))
* credit magic methods, declarations, object literals and entry points in untested_code; type more Rust and PHP receivers; split three hotspots ([#558](https://github.com/AraneaDev/knossos/issues/558)) ([ec6918e](https://github.com/AraneaDev/knossos/commit/ec6918e20bf7a9d9489eedfb293cbf5aca6e3da9))
* dead-code false positives from main guards, union contracts and VitePress pages ([#391](https://github.com/AraneaDev/knossos/issues/391)) ([d661e8a](https://github.com/AraneaDev/knossos/commit/d661e8a329ef7890b4df02b8b9d9432e219dc502))
* **deps:** move vite to 8.3.4 for the launch-editor advisories ([#380](https://github.com/AraneaDev/knossos/issues/380)) ([7003715](https://github.com/AraneaDev/knossos/commit/70037157764088f1832f5df70fc663fe06a12228))
* **deps:** pin the php 8.5.12 image for the security release ([#387](https://github.com/AraneaDev/knossos/issues/387)) ([77838ce](https://github.com/AraneaDev/knossos/commit/77838cea4fce918860a616868b4c6cab7bdf5b85))
* derive the lint lists, never skip a check silently, and make every report-only step assert its content ([#369](https://github.com/AraneaDev/knossos/issues/369)) ([6492fb2](https://github.com/AraneaDev/knossos/commit/6492fb22fd79cfd1d0c3d69c324e96b33db01385))
* detection follow-ups (shell tests in impact, trait hooks in test reach, core-rule rebuilds, TS const scope, printed shell text, slug marks) ([#550](https://github.com/AraneaDev/knossos/issues/550)) ([5f473c2](https://github.com/AraneaDev/knossos/commit/5f473c2ce9615a45e96b39a2f0125f6ab0a48f6f))
* **discovery:** exclude Claude Code's .claude/worktrees; drop an unused method ([#541](https://github.com/AraneaDev/knossos/issues/541)) ([3e28975](https://github.com/AraneaDev/knossos/commit/3e28975161a2fd3182754777b3bc5f0129a4fb44))
* drop the web page's unused close and name the hub's contract with the port ([#363](https://github.com/AraneaDev/knossos/issues/363)) ([b363d7b](https://github.com/AraneaDev/knossos/commit/b363d7ba2d83f12813c6561375beb1aebe727c9d))
* drop three classes of false positives from TypeScript scans ([#420](https://github.com/AraneaDev/knossos/issues/420)) ([ff1c4ac](https://github.com/AraneaDev/knossos/commit/ff1c4ac4748aaffd34857a729d0f214b167ba1a8))
* **eval:** report only the comparisons a run planned, and show time in seconds ([#257](https://github.com/AraneaDev/knossos/issues/257)) ([2c658e0](https://github.com/AraneaDev/knossos/commit/2c658e0eab5a87af08a1cf248ea76249bb89f048))
* exclude only mutants that cannot be killed, pin every exclusion, and gate mutation runs on both floors and the population ([#367](https://github.com/AraneaDev/knossos/issues/367)) ([3ccec6d](https://github.com/AraneaDev/knossos/commit/3ccec6d2965fcdc976c4df1dfd64569fe993c90c))
* false positives from a stratified dead-code sample ([#127](https://github.com/AraneaDev/knossos/issues/127)) ([ee4afec](https://github.com/AraneaDev/knossos/commit/ee4afeca922df947ac3a11570f7e7e6e2b64544d))
* false positives from the full dogfood findings report ([#131](https://github.com/AraneaDev/knossos/issues/131)) ([7e52886](https://github.com/AraneaDev/knossos/commit/7e52886b568ac63ac05bab9cf146ee4d706d295e))
* find a component by its last segments, so a class and method without the namespace resolve ([#249](https://github.com/AraneaDev/knossos/issues/249)) ([182b3c0](https://github.com/AraneaDev/knossos/commit/182b3c07b685cb9a34c2792cb56342747ec17218))
* find every dependency cycle in a large graph ([#155](https://github.com/AraneaDev/knossos/issues/155)) ([3c00e2e](https://github.com/AraneaDev/knossos/commit/3c00e2ed3ea864c3b1c453753e10dcb0e2d01bdc))
* findings from another dogfood cycle ([#125](https://github.com/AraneaDev/knossos/issues/125)) ([61b80e5](https://github.com/AraneaDev/knossos/commit/61b80e50d52ffd8407d917a9f80eae117e72c430))
* findings from re-running Knossos over 53 repositories ([#123](https://github.com/AraneaDev/knossos/issues/123)) ([f049ba9](https://github.com/AraneaDev/knossos/commit/f049ba9faea6532d036aa0654709981c6b1adaec))
* Fix CLI annotation option validation ([11438e0](https://github.com/AraneaDev/knossos/commit/11438e07f81fae264e936e21dfb8a054ae8ede52))
* follow facade extern crate re-exports and inline paths, keep blanket impls, and stop guessing prelude names in Rust ([#253](https://github.com/AraneaDev/knossos/issues/253)) ([56f6d9d](https://github.com/AraneaDev/knossos/commit/56f6d9d9dbd1b1346fd0d8dcfbda6c91b2dc71fa))
* follow PHP closure scopes, route groups and case-insensitive names ([#169](https://github.com/AraneaDev/knossos/issues/169)) ([caf94f9](https://github.com/AraneaDev/knossos/commit/caf94f9e37287de1bbad1ca12415bcfe2ba82e90))
* four dead-code false positives found scanning a Rust + TypeScript project ([#405](https://github.com/AraneaDev/knossos/issues/405)) ([9d52aa3](https://github.com/AraneaDev/knossos/commit/9d52aa3a273475c4e9f0ab051fa189599a5d3993))
* **gate:** allow larger architecture snapshots ([70f5ede](https://github.com/AraneaDev/knossos/commit/70f5edec4a8c153ef0a839b68371c37d8b6be93e))
* **gate:** allow larger architecture snapshots ([d855431](https://github.com/AraneaDev/knossos/commit/d8554312dc372f0c07de9e4ff36cbbfea2d4b81c))
* give each diagnostic its source and project path, mark a cut message, and say how many are not listed ([#224](https://github.com/AraneaDev/knossos/issues/224)) ([4fff877](https://github.com/AraneaDev/knossos/commit/4fff877b34d243f3b77793b781a2178f0e7ec63d))
* give Rust modules and calls the ids the code means ([#167](https://github.com/AraneaDev/knossos/issues/167)) ([c5ee5ac](https://github.com/AraneaDev/knossos/commit/c5ee5ac7c822d5eee470c0bc1e72730efd25545a))
* harden scanner dogfood paths ([a0c7ba3](https://github.com/AraneaDev/knossos/commit/a0c7ba36f4f8f661def2e92c41ef657009ee66f7))
* harden scanner dogfood paths ([a0c7ba3](https://github.com/AraneaDev/knossos/commit/a0c7ba36f4f8f661def2e92c41ef657009ee66f7))
* harden scanner dogfood paths ([5804324](https://github.com/AraneaDev/knossos/commit/58043248726c3e102e54c2afc6ebcf29267957ce))
* harden the container, CI and plugin tooling ([#145](https://github.com/AraneaDev/knossos/issues/145)) ([315526c](https://github.com/AraneaDev/knossos/commit/315526c026d08d2980c8003398120fa7afa410ec))
* **health:** lift member reachability to containers ([#105](https://github.com/AraneaDev/knossos/issues/105)) ([877cd02](https://github.com/AraneaDev/knossos/commit/877cd023c03377ac7b429c8a9be1d30a9549779c))
* **hooks:** drop PATH entries that do not resolve ([#144](https://github.com/AraneaDev/knossos/issues/144)) ([5eef0b5](https://github.com/AraneaDev/knossos/commit/5eef0b51fde976ff20211d0b5e15a555466d3f6c))
* **hooks:** make the plugin's guards refuse visibly, check shell-only edits, and test them through the engine ([#368](https://github.com/AraneaDev/knossos/issues/368)) ([db1cc81](https://github.com/AraneaDev/knossos/commit/db1cc81f4572753cf0779d455c7b68a61eb890e4))
* ignore release configuration changes ([#109](https://github.com/AraneaDev/knossos/issues/109)) ([7425156](https://github.com/AraneaDev/knossos/commit/7425156ef89dc54b9542fc286ca03d82fb2f3e02))
* import only the notes file the preview showed ([#448](https://github.com/AraneaDev/knossos/issues/448)) ([6ee90d8](https://github.com/AraneaDev/knossos/commit/6ee90d852b8c9c148b22e8461690025d75238574))
* Improve boundary inference resilience ([af1864a](https://github.com/AraneaDev/knossos/commit/af1864adc2cbf6854fcdc53020b15589c9007759))
* install the quality tools apart from Debian's Python packages ([#160](https://github.com/AraneaDev/knossos/issues/160)) ([c812c0f](https://github.com/AraneaDev/knossos/commit/c812c0f36b08207209bd5b522f074033e944e186))
* keep a killed worker's signal instead of reading it as a clean exit ([#159](https://github.com/AraneaDev/knossos/issues/159)) ([7ad0ef2](https://github.com/AraneaDev/knossos/commit/7ad0ef295e0d944fe8232715f09af91019dd0a50))
* keep a note on a scanned file on that file, present, without promising it becomes a component ([#356](https://github.com/AraneaDev/knossos/issues/356)) ([2028d17](https://github.com/AraneaDev/knossos/commit/2028d1795d6d165d5e9236345600ce6ff382e3de))
* keep a Result's type through map_err, ok_or and context, and type map to a named variant or function ([#467](https://github.com/AraneaDev/knossos/issues/467)) ([53fd35b](https://github.com/AraneaDev/knossos/commit/53fd35b15f5afa5a3f7a903323949e966bf3dc01))
* keep every discovered path out of a redacted bundle ([#183](https://github.com/AraneaDev/knossos/issues/183)) ([173767e](https://github.com/AraneaDev/knossos/commit/173767ec7ab231b97915b9fa3147112135ff57e5))
* keep the cycles inside one type off the Overview tile, and name them by their type ([#341](https://github.com/AraneaDev/knossos/issues/341)) ([bd3c8ce](https://github.com/AraneaDev/knossos/commit/bd3c8cef5b7c81268fef5667632c0aaada47d1f7))
* keep the data copy test from timing out on a busy machine ([#162](https://github.com/AraneaDev/knossos/issues/162)) ([4ae2191](https://github.com/AraneaDev/knossos/commit/4ae2191b8b7f3002729b5ba6c2d57b19569400ad))
* keep the plugin spec stable across Claude Code test kits ([#158](https://github.com/AraneaDev/knossos/issues/158)) ([6415f69](https://github.com/AraneaDev/knossos/commit/6415f698b56ce25cef786dd2b978c33a544a7715))
* keep the stored edge attributes on each list_usages row ([#238](https://github.com/AraneaDev/knossos/issues/238)) ([e259f9d](https://github.com/AraneaDev/knossos/commit/e259f9d52bc2dd9f37b9b4cf4b9b83585d6806e1))
* keep two panes of one project on one server when theirs dies ([#508](https://github.com/AraneaDev/knossos/issues/508)) ([b6c6c00](https://github.com/AraneaDev/knossos/commit/b6c6c009868749f2c961bf0151a2b81c9e50147d))
* leave recursion inside one type out of the cycles ([#328](https://github.com/AraneaDev/knossos/issues/328)) ([6f84c19](https://github.com/AraneaDev/knossos/commit/6f84c19d820f7cb4dfc54d4c8b5c2ca6003259df))
* let a call through an interface or a parent reach every implementation ([#228](https://github.com/AraneaDev/knossos/issues/228)) ([9f07675](https://github.com/AraneaDev/knossos/commit/9f076750832b953fbceeaa42a76c35ed449e0321))
* let a first scan wait for another writer's lease ([#277](https://github.com/AraneaDev/knossos/issues/277)) ([40bdc5b](https://github.com/AraneaDev/knossos/commit/40bdc5bc0824c0d5c4100e9fda146a58df81d0d9))
* let a pane or tab that was away find its project's server again ([#510](https://github.com/AraneaDev/knossos/issues/510)) ([236c07a](https://github.com/AraneaDev/knossos/commit/236c07a2dc6202e5a0c8c9690478db2de20dda93))
* let a snapshot past the row limit cost the trend its point, not the whole dashboard ([#227](https://github.com/AraneaDev/knossos/issues/227)) ([e41afa2](https://github.com/AraneaDev/knossos/commit/e41afa2efd26f926f74b724ab02a0878e2b50697))
* let a turn's brief wait out a scan the watcher is running instead of failing ([#349](https://github.com/AraneaDev/knossos/issues/349)) ([c6da7a6](https://github.com/AraneaDev/knossos/commit/c6da7a6fad7becf5a5c24ec79f87e29207f8fd8f))
* let a worker run without the core's rules leave out what a scan does ([#287](https://github.com/AraneaDev/knossos/issues/287)) ([9355f61](https://github.com/AraneaDev/knossos/commit/9355f616301110d0f448e01d30f6ce655424f01b))
* let the editor command be set, and say how it failed and where to set another ([#223](https://github.com/AraneaDev/knossos/issues/223)) ([a6acfd4](https://github.com/AraneaDev/knossos/commit/a6acfd4016e1ad5f52f5d8da1e512f8477151d98))
* let the eval's notes helper wait for a busy graph instead of failing at once ([#319](https://github.com/AraneaDev/knossos/issues/319)) ([bd12055](https://github.com/AraneaDev/knossos/commit/bd12055e7ed7f1f62cb3890c2581d4c6c83e5d06))
* let the finder find every kind of component, and keep the strongest matches inside its bound ([#220](https://github.com/AraneaDev/knossos/issues/220)) ([ea3e465](https://github.com/AraneaDev/knossos/commit/ea3e465263fb68a05830a82ae1c0ec27e7e2a968))
* let the pane's key list name all nine tabs and the v key ([#357](https://github.com/AraneaDev/knossos/issues/357)) ([5d2b08b](https://github.com/AraneaDev/knossos/commit/5d2b08b0ac9055a13b82f1697169e333c4d88f5f))
* let the PHP worker run under the memory limit it is started with ([#309](https://github.com/AraneaDev/knossos/issues/309)) ([d5b90b6](https://github.com/AraneaDev/knossos/commit/d5b90b6209e90597ce048ab0b5c141dd731382f0))
* let the quality gate follow a cycle whose members only moved ([#195](https://github.com/AraneaDev/knossos/issues/195)) ([11c43ff](https://github.com/AraneaDev/knossos/commit/11c43ff435199b571db1e1f60608f855ff0cd7d3))
* list untracked files by the tree's .gitignore only, as discovery does ([#316](https://github.com/AraneaDev/knossos/issues/316)) ([dd2a56c](https://github.com/AraneaDev/knossos/commit/dd2a56c3149a3f1d153d67838b7ab198b47eaead))
* m for a note sits in a detail's footer, where a long detail never scrolls it away ([#350](https://github.com/AraneaDev/knossos/issues/350)) ([5c2f23f](https://github.com/AraneaDev/knossos/commit/5c2f23fd8c7043c9da85694f462c869cd6c5070a))
* make every read tool answer what its summary claims ([#177](https://github.com/AraneaDev/knossos/issues/177)) ([066eb32](https://github.com/AraneaDev/knossos/commit/066eb32789776910a3d80eea7ab3c34d9e814db6))
* make the MCP transports and CLI keep their contracts ([#178](https://github.com/AraneaDev/knossos/issues/178)) ([20dc5e4](https://github.com/AraneaDev/knossos/commit/20dc5e4c3fa385b2191581a4c36870991f04c940))
* make untested_code see the tests it missed (launch helpers, prefixes, shell vars, Rust visitors, spec roots) ([#549](https://github.com/AraneaDev/knossos/issues/549)) ([5d5ff4c](https://github.com/AraneaDev/knossos/commit/5d5ff4c81f8eb270dbb80c9a7f14aa351072483e))
* name a class from an uninstalled package by its import, not as unknown ([#489](https://github.com/AraneaDev/knossos/issues/489)) ([13a8cda](https://github.com/AraneaDev/knossos/commit/13a8cda08bf31c8976e40b3ec3562eb195d7dda6))
* name a note on a file by its path, never by its extension ([#353](https://github.com/AraneaDev/knossos/issues/353)) ([418e253](https://github.com/AraneaDev/knossos/commit/418e25308e94b3ec79abf91a347ccb81aa94b4a5))
* name each side of a boundary coupling as the pane names it, and say where each is declared ([#225](https://github.com/AraneaDev/knossos/issues/225)) ([96dc68e](https://github.com/AraneaDev/knossos/commit/96dc68e81daeeace54d0029cb378de89d36a5519))
* name Python modules by the file an import finds ([#168](https://github.com/AraneaDev/knossos/issues/168)) ([dd1fb5b](https://github.com/AraneaDev/knossos/commit/dd1fb5b0e8e07e981019ee92492938c59cf06a69))
* name the recorder type source-reading.js documents ([#201](https://github.com/AraneaDev/knossos/issues/201)) ([2b58e09](https://github.com/AraneaDev/knossos/commit/2b58e09692ef5f6b9f25ced1739628a93658b2b1))
* name the review gate's baseline, and say when it is not base_ref ([#301](https://github.com/AraneaDev/knossos/issues/301)) ([298fa75](https://github.com/AraneaDev/knossos/commit/298fa7592aed22fa43be677f70a26fa2d1c09514))
* never cut a flow path or a cycle short under max_chars ([#278](https://github.com/AraneaDev/knossos/issues/278)) ([7056f2b](https://github.com/AraneaDev/knossos/commit/7056f2bc9cdf97c4d50319470900c113d5ce20ba))
* notice a stale or reinstalled plugin in the eval, whatever its version ([#284](https://github.com/AraneaDev/knossos/issues/284)) ([92ea79c](https://github.com/AraneaDev/knossos/commit/92ea79ceaf4fa097fdf3b7e38fbc4bd3fd28759b))
* one bad input no longer drops a language ([#151](https://github.com/AraneaDev/knossos/issues/151)) ([dfc7311](https://github.com/AraneaDev/knossos/commit/dfc73117a61e29ec30446ddb1d754e12e27f649f))
* open items after 0.52.5 (AnalysisHash layering, impact through Rust trait hooks, continued shell echo) ([#552](https://github.com/AraneaDev/knossos/issues/552)) ([6b6c65a](https://github.com/AraneaDev/knossos/commit/6b6c65ab750770d928e2b3dbe5162bdfd13ae512))
* order scans started in the same second by when they were made, not by their ids ([#219](https://github.com/AraneaDev/knossos/issues/219)) ([64be1a0](https://github.com/AraneaDev/knossos/commit/64be1a06da50617fe28fc5e6e98dba1663affb68))
* pane notes export/import, and a digits-only path in the drift probe ([#449](https://github.com/AraneaDev/knossos/issues/449)) ([c6a3666](https://github.com/AraneaDev/knossos/commit/c6a366688fa969cb80e2f22d430864d324acdca5))
* **pane:** allow and scan a new project from the pane ([#400](https://github.com/AraneaDev/knossos/issues/400)) ([be2b884](https://github.com/AraneaDev/knossos/commit/be2b8844681535dae1f2e75bda8a0bca0fa6e409))
* put project_id in every suggested next step ([#315](https://github.com/AraneaDev/knossos/issues/315)) ([2f13ef8](https://github.com/AraneaDev/knossos/commit/2f13ef8e08beb7205b797ba5fac58e6596646f90))
* **python:** resolve a suffixless script's own declarations ([5942e0b](https://github.com/AraneaDev/knossos/commit/5942e0b60062f2368bef4078f3e6883caf95739e))
* **python:** type a receiver by a return annotation, a model manager lookup and a with target ([#269](https://github.com/AraneaDev/knossos/issues/269)) ([882bf17](https://github.com/AraneaDev/knossos/commit/882bf1731a99f184ae94ba430a9aff38397c11f0))
* **query:** demote methods of object literals handed to unseen code ([#119](https://github.com/AraneaDev/knossos/issues/119)) ([16206d9](https://github.com/AraneaDev/knossos/commit/16206d9036ca35ae531249035cf6b560e0a9dcb1))
* **query:** find dead-code candidates over the whole project ([#117](https://github.com/AraneaDev/knossos/issues/117)) ([95c14d9](https://github.com/AraneaDev/knossos/commit/95c14d9db8f605b0be3fc3e16ebedc122db7c855))
* raise the query edge cap and check every cycle a change touches ([#329](https://github.com/AraneaDev/knossos/issues/329)) ([1f89979](https://github.com/AraneaDev/knossos/commit/1f89979597681e0cce60ec7585d907c6d258b8f0))
* raise the snapshot byte cap above what the row cap allows ([#268](https://github.com/AraneaDev/knossos/issues/268)) ([d78f84e](https://github.com/AraneaDev/knossos/commit/d78f84ed257e8041dcc6f5f75e2dfb72a1625a66))
* read a class property holding a function as a method, so the calls in its body are its own ([#252](https://github.com/AraneaDev/knossos/issues/252)) ([0ae8f71](https://github.com/AraneaDev/knossos/commit/0ae8f718c1126c57bce9f5e5a4433ff104941da3))
* read a name a Python function binds as its own local ([#188](https://github.com/AraneaDev/knossos/issues/188)) ([789881b](https://github.com/AraneaDev/knossos/commit/789881bb0bf6fe6bccf2d7b628818e334076947d))
* read the webpack config a package script names, and the base config it requires ([#239](https://github.com/AraneaDev/knossos/issues/239)) ([1e6f9f5](https://github.com/AraneaDev/knossos/commit/1e6f9f543661b1f94572eb97d8bab4a2ce7d3ba2))
* read Vue, Svelte and Astro components, and the false positives dogfooding found ([#113](https://github.com/AraneaDev/knossos/issues/113)) ([867294b](https://github.com/AraneaDev/knossos/commit/867294be42c4c209cb861f3f3a40ec1ba1f29179))
* read whole-tree git listings under a 64 MB ceiling and warn when the scanned tree cannot be listed ([#473](https://github.com/AraneaDev/knossos/issues/473)) ([f113977](https://github.com/AraneaDev/knossos/commit/f113977de005b99ef5914d13acd7be4d0d9047e2))
* rebuild the runtime image when its source changed ([#306](https://github.com/AraneaDev/knossos/issues/306)) ([ed52714](https://github.com/AraneaDev/knossos/commit/ed5271455b04bfd89db84b2c1b5e4d29e3d0cdb8))
* recompute trend figures when SharedNodeKinds changes ([#314](https://github.com/AraneaDev/knossos/issues/314)) ([b2cc7d1](https://github.com/AraneaDev/knossos/commit/b2cc7d110dfe9721d1257909b146762660676cca))
* refuse invalid budgets, and plant a violation for every numeric floor and the gate baseline ([#366](https://github.com/AraneaDev/knossos/issues/366)) ([391ea30](https://github.com/AraneaDev/knossos/commit/391ea306b2abbe10aeaaa357c76a119d2064f98e))
* replace a worker whose code changed since it started ([#275](https://github.com/AraneaDev/knossos/issues/275)) ([5230a12](https://github.com/AraneaDev/knossos/commit/5230a12147f011256b5e0a2442fad2ddb425d9a9))
* report TypeScript facts the code actually declares ([#170](https://github.com/AraneaDev/knossos/issues/170)) ([70e1675](https://github.com/AraneaDev/knossos/commit/70e167504564a2a5028547e99242b1577d12f59c))
* resolve a call through a child module's re-export to the function it names ([#478](https://github.com/AraneaDev/knossos/issues/478)) ([e6498ba](https://github.com/AraneaDev/knossos/commit/e6498bae367e17945ffbd14a3acd49afcdfcb892))
* resolve Rust glob imports and function-body use statements ([#207](https://github.com/AraneaDev/knossos/issues/207)) ([5265567](https://github.com/AraneaDev/knossos/commit/5265567ff0d9d3e54c864456e0f00ae2420abfd4))
* resolve Rust receivers and re-exports across files ([#204](https://github.com/AraneaDev/knossos/issues/204)) ([7e89a52](https://github.com/AraneaDev/knossos/commit/7e89a526797958006329981f92be121b344c88b9))
* resolve the Rust false positives found scanning theseus, and the Argos-MCP follow-ups ([#453](https://github.com/AraneaDev/knossos/issues/453)) ([db718d0](https://github.com/AraneaDev/knossos/commit/db718d0420e918232949d2ce48523551c1610708))
* **rust:** type a call on a function's result, and a receiver typed by an alias ([#270](https://github.com/AraneaDev/knossos/issues/270)) ([964a894](https://github.com/AraneaDev/knossos/commit/964a8941611be2b41a20b9c16578fd759d692245))
* say what was silent: unknown migrations and a timed-out brief ([#332](https://github.com/AraneaDev/knossos/issues/332)) ([d4995f0](https://github.com/AraneaDev/knossos/commit/d4995f0f81c88640bf0ff19736f07f7cc0ae499b))
* say why the session brief came out empty ([#285](https://github.com/AraneaDev/knossos/issues/285)) ([1ffb1a4](https://github.com/AraneaDev/knossos/commit/1ffb1a4e9ba45ad970c1e6e0e6b5e300ba4699c6))
* **scan:** address review findings on the worker diagnostics and root guard ([4528e1c](https://github.com/AraneaDev/knossos/commit/4528e1cb4b267977e6b20a1796d97621e810d05f))
* **scan:** let a dependency's own layout govern below node_modules ([5b9de11](https://github.com/AraneaDev/knossos/commit/5b9de1194ea823673276e65052039b1c73b9ae11))
* **scan:** raise the TypeScript worker's default heap to 2048 MB ([8072100](https://github.com/AraneaDev/knossos/commit/80721005692f2ff466edbbe6609cef160bc8ab67))
* **scan:** say on the summary line when a language degraded ([c42845d](https://github.com/AraneaDev/knossos/commit/c42845d0174427e59f3ef80db02380631af806af))
* **scan:** unblock scanning a project whose dependencies ship types under dist/ ([952f5da](https://github.com/AraneaDev/knossos/commit/952f5daf797809fbbd4141207dbaf35b3ac05334))
* scope git to nested projects and let watch converge or stop ([#180](https://github.com/AraneaDev/knossos/issues/180)) ([6b25570](https://github.com/AraneaDev/knossos/commit/6b25570a082a5c18939829c3532c5c585f4234fc))
* scroll a field and the note's question into view before they take the keys ([#351](https://github.com/AraneaDev/knossos/issues/351)) ([f137ddb](https://github.com/AraneaDev/knossos/commit/f137ddb53608479c3cc2dc2a2d4e6e430d63c45f))
* send a request without parameters as an object, so workers answer shutdown ([#486](https://github.com/AraneaDev/knossos/issues/486)) ([9bd0855](https://github.com/AraneaDev/knossos/commit/9bd08558d17bf1babad291fcbccd19a9fd7abab4))
* send the pane's token only to a server that proved it is this project's ([#513](https://github.com/AraneaDev/knossos/issues/513)) ([4f417e3](https://github.com/AraneaDev/knossos/commit/4f417e38d6409da9c87c3c4c26e9598d86008591))
* set the core's memory limit instead of inheriting the host's ([#154](https://github.com/AraneaDev/knossos/issues/154)) ([5bed1ec](https://github.com/AraneaDev/knossos/commit/5bed1ec10a7e3cdbb8f03d3916acca021b69deb5))
* show a scan another process runs, and stop reporting reached code as dead or untested ([#246](https://github.com/AraneaDev/knossos/issues/246)) ([d3e1893](https://github.com/AraneaDev/knossos/commit/d3e18939b23b12169ee4b43a6510b4fe3040c444))
* show a spinner while the pane reads the graph, not an error during a cold start ([#359](https://github.com/AraneaDev/knossos/issues/359)) ([2b70014](https://github.com/AraneaDev/knossos/commit/2b70014de157ba9c0c33c407dfd91fd5c0f1bf86))
* show the pane's key list in place of the tab, so nothing drawn later pushes it out of view ([#222](https://github.com/AraneaDev/knossos/issues/222)) ([2137359](https://github.com/AraneaDev/knossos/commit/21373599cbe328f52e12ba1eb7872360bf42e409))
* stop the blast radius and test reach calling tested code untested ([#218](https://github.com/AraneaDev/knossos/issues/218)) ([2d9204e](https://github.com/AraneaDev/knossos/commit/2d9204e25822381e7de204b50494662f63eb51dc))
* stop tracking a node_modules symlink and ignore it in any form ([#165](https://github.com/AraneaDev/knossos/issues/165)) ([833161b](https://github.com/AraneaDev/knossos/commit/833161b0e54b0f970393c64a216da1a439e5657a))
* take a note in the footer, where a long detail cannot scroll it away ([#352](https://github.com/AraneaDev/knossos/issues/352)) ([5428139](https://github.com/AraneaDev/knossos/commit/54281393b007f5e8921069a00d2709706cf9750a))
* take over a scan lease whose process is gone ([#233](https://github.com/AraneaDev/knossos/issues/233)) ([23e8f76](https://github.com/AraneaDev/knossos/commit/23e8f763c859d5ebc9b31e86fe8ca421cfb90e7b))
* take the no-change shortcut on projects with boundaries in knossos.json ([#445](https://github.com/AraneaDev/knossos/issues/445)) ([a2f62ba](https://github.com/AraneaDev/knossos/commit/a2f62ba00fe1e736493143938f75b75e03fcceb2))
* take the terminal's background when it answers late, and shoot the last three screenshots again ([#517](https://github.com/AraneaDev/knossos/issues/517)) ([916ded7](https://github.com/AraneaDev/knossos/commit/916ded77389e60ced223bee1ddf98fcf9a70e776))
* test-fidelity gap sweep before Momus/Nemesis retire ([#534](https://github.com/AraneaDev/knossos/issues/534)) ([79bb8ab](https://github.com/AraneaDev/knossos/commit/79bb8abf7a8ba05fcc2f84ff35eb50933d54a3f3))
* **test-fidelity:** close the gaps a self-audit found in Python, PHP and TypeScript ([#543](https://github.com/AraneaDev/knossos/issues/543)) ([d6e4faf](https://github.com/AraneaDev/knossos/commit/d6e4faf12374dfadfca3a8d343f99d452bd8b52a))
* **test-fidelity:** close the gaps the Momus/Nemesis side-by-side found ([#536](https://github.com/AraneaDev/knossos/issues/536)) ([0aa850b](https://github.com/AraneaDev/knossos/commit/0aa850b5c0a4642cc6dcc3fe494e3c9285eefca5))
* **test-fidelity:** count every class a PHP test names; one dependency per Python package import ([#545](https://github.com/AraneaDev/knossos/issues/545)) ([9995228](https://github.com/AraneaDev/knossos/commit/99952289975e142b79cce857fe6eb6969a83ab2f))
* the Python scanner follows a visitor's dispatch, a test's path-loaded fixture and a class's __init__ ([#348](https://github.com/AraneaDev/knossos/issues/348)) ([c26af05](https://github.com/AraneaDev/knossos/commit/c26af053669e3892f27ff566e570407e97d7cc86))
* the remaining false positives from the dead-code sample ([#129](https://github.com/AraneaDev/knossos/issues/129)) ([32c31b3](https://github.com/AraneaDev/knossos/commit/32c31b337b256bbe671b66c2e51edaa9f4c23b9c))
* three correctness bugs from an outside performance report ([#410](https://github.com/AraneaDev/knossos/issues/410)) ([e4d34ee](https://github.com/AraneaDev/knossos/commit/e4d34ee1aa8da06b711c17c3cf0997f6bfb7f806))
* **tools:** retry a rate-limited link and warn rather than fail on a persistent 429 ([#138](https://github.com/AraneaDev/knossos/issues/138)) ([aa003f5](https://github.com/AraneaDev/knossos/commit/aa003f56fffad0dce60cb13763458df3b1278ebb))
* treat Python imports under TYPE_CHECKING as type-only ([#197](https://github.com/AraneaDev/knossos/issues/197)) ([87d619e](https://github.com/AraneaDev/knossos/commit/87d619ee0bd72f866b492d96a5c8f843cf2afc88))
* trim notes after evidence and legends, not with them ([#326](https://github.com/AraneaDev/knossos/issues/326)) ([edfc290](https://github.com/AraneaDev/knossos/commit/edfc290cee4d33ac85eef8eda3dbbe5021864b62))
* type a loop over a property documented as a list, and a copy of a typed variable ([#296](https://github.com/AraneaDev/knossos/issues/296)) ([3180ff9](https://github.com/AraneaDev/knossos/commit/3180ff9e5ad8951ff87a72cfea692f1bcbe215a5))
* type a PHP variable assigned from a typed property ([#203](https://github.com/AraneaDev/knossos/issues/203)) ([71e4ba6](https://github.com/AraneaDev/knossos/commit/71e4ba6e4531333e7c58659cd6d16d577078b50e))
* type Python receivers held as optional collaborators ([#202](https://github.com/AraneaDev/knossos/issues/202)) ([e9c0423](https://github.com/AraneaDev/knossos/commit/e9c0423ed9fca583ffe00667a623d4cde468c936))
* type Rust receivers across cfg alternatives, block globs and Option chains, and leave untyped-only dead-code candidates out ([#465](https://github.com/AraneaDev/knossos/issues/465)) ([40a5607](https://github.com/AraneaDev/knossos/commit/40a56079cab65db1ae082dd2dba8cc4d9c717e18))
* type Rust receivers through returns, patterns and bounds, and rank untyped-only dead-code candidates last ([#461](https://github.com/AraneaDev/knossos/issues/461)) ([d4ac828](https://github.com/AraneaDev/knossos/commit/d4ac828a29bcfea1c51de69ad52af19535eef7f3))
* type the receivers behind Knossos's own dead-code candidates ([#187](https://github.com/AraneaDev/knossos/issues/187)) ([b7069c3](https://github.com/AraneaDev/knossos/commit/b7069c3a8833448cbd8879254e836661f06cce9c))
* type the variable of a catch by the class it catches, so calls on a caught exception resolve ([#236](https://github.com/AraneaDev/knossos/issues/236)) ([c0f1a9a](https://github.com/AraneaDev/knossos/commit/c0f1a9aeee807bb3e8d1a05ec634f369fb54e7e7))
* **typescript:** count a table lookup as a reference to the functions it can reach ([#370](https://github.com/AraneaDev/knossos/issues/370)) ([0ae90da](https://github.com/AraneaDev/knossos/commit/0ae90dae9d402911cb79fed5c3aeadbe6b409822))
* **typescript:** hold functions written as IIFEs, wrapped properties and literal properties ([#267](https://github.com/AraneaDev/knossos/issues/267)) ([488fc16](https://github.com/AraneaDev/knossos/commit/488fc1617fb7217916472881d370fb06c1db5984))
* unregister from Claude Code before stopping containers in uninstall.sh ([#522](https://github.com/AraneaDev/knossos/issues/522)) ([d4716fa](https://github.com/AraneaDev/knossos/commit/d4716faf429f4de14c985af1d3a77d02aae99be3))
* **web:** scroll the pane's lists with a finger on touch screens ([#432](https://github.com/AraneaDev/knossos/issues/432)) ([4d2985a](https://github.com/AraneaDev/knossos/commit/4d2985aae98b47e4ddd9de0869f997900db39b97))
* **worker:** keep a worker's dying words past the request it died in ([1f486d9](https://github.com/AraneaDev/knossos/commit/1f486d90f1af95c4e50cb20c78f4a60859c42e0d))
* **worker:** report what a worker printed before it died ([8d5e125](https://github.com/AraneaDev/knossos/commit/8d5e1254e5881aa75a7a10cf66b09061bfc0ab18))
* **workers:** attribute a uses_hook edge to vue or react by what the hook's file imports ([#412](https://github.com/AraneaDev/knossos/issues/412)) ([c909c4d](https://github.com/AraneaDev/knossos/commit/c909c4d87db61d77562c37aa1ac8c13574988b04))
* **worker:** say when a worker was killed rather than reporting exit -1 ([68e62ab](https://github.com/AraneaDev/knossos/commit/68e62ab19e6be7df3570f724a6cd7c22861aff54))
* **workers:** treat a super call of a method's own name as an override ([#403](https://github.com/AraneaDev/knossos/issues/403)) ([8c225b8](https://github.com/AraneaDev/knossos/commit/8c225b8a2ad92c78d88025b550ea3f56d715047d))
* **workers:** type a Rust binding by the return type of a function the file declares ([#408](https://github.com/AraneaDev/knossos/issues/408)) ([eab5c8e](https://github.com/AraneaDev/knossos/commit/eab5c8e3886306e61248829c79c6fda36cc77c6c))


### Performance

* build the dependency-cycle graph without a nested array per edge ([#424](https://github.com/AraneaDev/knossos/issues/424)) ([4b601f0](https://github.com/AraneaDev/knossos/commit/4b601f0769f4f973f526d9a3186341939d79f96d))
* check a scan's foreign keys over its own project and prune large tables by primary key ([#474](https://github.com/AraneaDev/knossos/issues/474)) ([bfc46ae](https://github.com/AraneaDev/knossos/commit/bfc46ae23a83a683baebf6d8c1c6a75b0095f7ad))
* count a diagram's degrees from the endpoint indexes when every confidence is admitted ([#430](https://github.com/AraneaDev/knossos/issues/430)) ([ec5e90f](https://github.com/AraneaDev/knossos/commit/ec5e90f8942bc2cf966e0795e545c1e47aa155a0))
* count hub degrees and read boundary memberships from indexes alone ([#422](https://github.com/AraneaDev/knossos/issues/422)) ([da43cdc](https://github.com/AraneaDev/knossos/commit/da43cdc7bfbacdee8ddc23da44d1bad1fbb5b02f))
* cut the text every MCP tool definition carries, so the tool list costs a quarter less context per turn ([#254](https://github.com/AraneaDev/knossos/issues/254)) ([c7ad1cd](https://github.com/AraneaDev/knossos/commit/c7ad1cd18e618d43bbf2a23af615b13360745be1))
* decode a node's attributes once and look up convention roles by key in dead-code classification ([#416](https://github.com/AraneaDev/knossos/issues/416)) ([7940f52](https://github.com/AraneaDev/knossos/commit/7940f52ceb5404daff8475a62674b351276ce6f5))
* leave nodes, edges, classifications and memberships on the scan that wrote them ([#477](https://github.com/AraneaDev/knossos/issues/477)) ([03ac2db](https://github.com/AraneaDev/knossos/commit/03ac2db03bdde74fd05a3b570a79d0e6ecf37ed9))
* let a query-time knossos.json edit reuse every cached file ([#302](https://github.com/AraneaDev/knossos/issues/302)) ([b6bc3fc](https://github.com/AraneaDev/knossos/commit/b6bc3fc17f64e95eedc719476b716cf4b2989a6c))
* rank and cut the file fan-in before reading its dependents' boundaries ([#221](https://github.com/AraneaDev/knossos/issues/221)) ([2e46345](https://github.com/AraneaDev/knossos/commit/2e4634502e4b770e44502e71f441f02c4eb2aa3f))
* read degrees and boundaries only for the nodes that stay dead-code candidates ([#418](https://github.com/AraneaDev/knossos/issues/418)) ([6305b56](https://github.com/AraneaDev/knossos/commit/6305b5652a13aa3eaf20fee08aa6f15f22d94c58))
* read file_context's edges and nodes from the file out, not from the whole project ([#426](https://github.com/AraneaDev/knossos/issues/426)) ([82530b3](https://github.com/AraneaDev/knossos/commit/82530b3b639e6f1ac61af8bc2f8923a04ac5d20d))
* read whole-project edges in source order and seek the untested walk by source ([#429](https://github.com/AraneaDev/knossos/issues/429)) ([eb8de19](https://github.com/AraneaDev/knossos/commit/eb8de1917a5ec2081a1de663df09021c71e24a5c))
* **scan:** release the program cache once a request outgrows it ([367c973](https://github.com/AraneaDev/knossos/commit/367c9734a0d297712432d652ee00550368b42fae))
* seek a node's edges once, not once per kind, in the dead-code candidate search ([#414](https://github.com/AraneaDev/knossos/issues/414)) ([7945d6a](https://github.com/AraneaDev/knossos/commit/7945d6acd60cfb14a53977cc394c5146bb09f8be))
* seek the members, top dependents and member-seeded edges changed_files_impact reads ([#427](https://github.com/AraneaDev/knossos/issues/427)) ([f3bff69](https://github.com/AraneaDev/knossos/commit/f3bff6971cf7328e019e501f5b4c7e02fb8582a6))
* state each read once in the TypeScript worker's reply ([#487](https://github.com/AraneaDev/knossos/issues/487)) ([e4962e0](https://github.com/AraneaDev/knossos/commit/e4962e083bff439ebbe366776f8bb09242c9b60f))
* stop the TypeScript worker re-walking the compiler's shared lookup lists for every file ([#485](https://github.com/AraneaDev/knossos/issues/485)) ([d03462a](https://github.com/AraneaDev/knossos/commit/d03462a11dbc0c66c0f4b72d8c603dc1c6dfbdaf))
* store a snapshot's gzip bytes as a BLOB instead of base64 text ([#476](https://github.com/AraneaDev/knossos/issues/476)) ([ad9c010](https://github.com/AraneaDev/knossos/commit/ad9c010e38d694f087e51d64836d146d92247640))


### Refactoring

* answer the pane's rings, routes and finder with the core queries ([#336](https://github.com/AraneaDev/knossos/issues/336)) ([efe5244](https://github.com/AraneaDev/knossos/commit/efe5244a0c6e29e950638c901457c6bad227a66b))
* break the namespace cycles in src and wire the query services outside the facade ([#200](https://github.com/AraneaDev/knossos/issues/200)) ([c0f274f](https://github.com/AraneaDev/knossos/commit/c0f274f38b116795446a1a14120ba82ddd90ecbf))
* deduplicate tool bindings, edge collapse and shared helpers ([#389](https://github.com/AraneaDev/knossos/issues/389)) ([3d7f88f](https://github.com/AraneaDev/knossos/commit/3d7f88f2fde97f389a4fbd1b73abef718497d12c))
* **discovery:** read enrichers.json only through load() ([#379](https://github.com/AraneaDev/knossos/issues/379)) ([c5f4811](https://github.com/AraneaDev/knossos/commit/c5f481188d0b5efec82d420d1edbcd66cab0fee7))
* extract the MCP dispatcher from the stdio server ([#194](https://github.com/AraneaDev/knossos/issues/194)) ([652faf2](https://github.com/AraneaDev/knossos/commit/652faf20d8dc80222959613459c55f354ec7d436))
* move the scan ledger and scan target into Scan ([#206](https://github.com/AraneaDev/knossos/issues/206)) ([303f3f5](https://github.com/AraneaDev/knossos/commit/303f3f5873a2602c72e973dae8ac0f224d6bdf2e))
* remove three items Knossos reports dead in its own code ([#463](https://github.com/AraneaDev/knossos/issues/463)) ([a0bd75f](https://github.com/AraneaDev/knossos/commit/a0bd75fa570ed728713aa78acad8e82e6ebc8cb7))
* second decompose pass with migration lock, CommonJS inference and one error-code table ([#388](https://github.com/AraneaDev/knossos/issues/388)) ([4bd4917](https://github.com/AraneaDev/knossos/commit/4bd491765d51185cd73d0316c539533e7c39d471))
* split ProjectDiscoverer into a walker, readers and resolvers ([#185](https://github.com/AraneaDev/knossos/issues/185)) ([ad0840f](https://github.com/AraneaDev/knossos/commit/ad0840fbe5e558ab63a01683b0c1e5c09c0707a2))
* split the complexity hotspots (TS collector, PHP FactCollector, ShellManifest) and fold duplicates ([#554](https://github.com/AraneaDev/knossos/issues/554)) ([75e9d35](https://github.com/AraneaDev/knossos/commit/75e9d3564377dd18748f9dc61bccc05cb2d293c9))
* split the dead-code inheritance graph, diagram export, tree walk and annotation writes ([#199](https://github.com/AraneaDev/knossos/issues/199)) ([24c54cd](https://github.com/AraneaDev/knossos/commit/24c54cd2cd3524846419a5f1a293189389ace786))
* split the PHP worker's fact collector ([#196](https://github.com/AraneaDev/knossos/issues/196)) ([9d490ac](https://github.com/AraneaDev/knossos/commit/9d490ac13c8cdedd824dbb520e067dc8b4ab65c1))
* split the Python worker into a package ([#192](https://github.com/AraneaDev/knossos/issues/192)) ([ccab5bd](https://github.com/AraneaDev/knossos/commit/ccab5bdbfda63b006757e65ba666c73b8dcdca98))
* split the reconciler, read-set invalidator and scan request building ([#198](https://github.com/AraneaDev/knossos/issues/198)) ([fe897b1](https://github.com/AraneaDev/knossos/commit/fe897b15dbf33d2fe9d8e3477b752787ac313fc2))
* split the Rust worker's visitor and server into modules ([#191](https://github.com/AraneaDev/knossos/issues/191)) ([5d3ae75](https://github.com/AraneaDev/knossos/commit/5d3ae755dc49fd8fb75b7ad8a66b60a3c8b0e36a))
* split the topology and catalog query services ([#189](https://github.com/AraneaDev/knossos/issues/189)) ([a550468](https://github.com/AraneaDev/knossos/commit/a55046857493a9e4d4ffef9037097ce1278ced96))
* split the TypeScript scanner into modules ([#190](https://github.com/AraneaDev/knossos/issues/190)) ([8bee6f4](https://github.com/AraneaDev/knossos/commit/8bee6f406313026c6bef482945f30ffb344c74aa))
* **test-fidelity:** drop TestFidelityAnalysis::analyze, a test-only wrapper of report() ([#547](https://github.com/AraneaDev/knossos/issues/547)) ([159450c](https://github.com/AraneaDev/knossos/commit/159450cda7a590a159aa921a6c0277478b12ee00))

## [0.55.0](https://github.com/AraneaDev/knossos/compare/v0.54.0...v0.55.0) (2026-12-02)


### ⚠ BREAKING CHANGES

* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442))
* bare knossos no longer prints the usage list; use knossos usage.
* repeated edges of one kind between the same source and target are now one edge, collapsed in the core for every language. PHP never collapsed before, so list_usages and review evidence show one site per source and target, the one with the highest confidence. The other scanners used their own rules, so their edge counts and some edge ids change once on the first rescan.
* the CLI now reports a refused root, an unsafe path or an invalid project configuration as KNOSSOS_UNSAFE_PATH instead of KNOSSOS_DISCOVERY_ERROR, and a busy database as KNOSSOS_DATABASE_BUSY with a fixed message instead of KNOSSOS_STORAGE_ERROR, matching the MCP server.

### Features

* [@external](https://github.com/external) policies, orphaned notes, container watcher, larger snapshots ([#333](https://github.com/AraneaDev/knossos/issues/333)) ([6e2698e](https://github.com/AraneaDev/knossos/commit/6e2698ea312c3d4cfdfd4cc3173e75d2762bb1ee))
* a Branch tab that says first whether the branch broke anything ([#344](https://github.com/AraneaDev/knossos/issues/344)) ([05464bb](https://github.com/AraneaDev/knossos/commit/05464bb1e48838515a03ab45cc342ca159d9b814))
* a Celery task submission dispatches the task it queues ([#241](https://github.com/AraneaDev/knossos/issues/241)) ([dc2beb4](https://github.com/AraneaDev/knossos/commit/dc2beb44a80e9a30a593f6d0e95dd96839c6f404))
* a livelier, Claude Code native look for the pane, with a width gauge ([#343](https://github.com/AraneaDev/knossos/issues/343)) ([0e54027](https://github.com/AraneaDev/knossos/commit/0e540270447fdec396976ef19a39f49870e796b9))
* a Notes tab in the pane ([#338](https://github.com/AraneaDev/knossos/issues/338)) ([09d749c](https://github.com/AraneaDev/knossos/commit/09d749c4ab7e2d6abc53a939c8e49aaa5aaec6ec))
* a Notes tab you can read as a tree of where the notes live ([#345](https://github.com/AraneaDev/knossos/issues/345)) ([c11f972](https://github.com/AraneaDev/knossos/commit/c11f9722cc85cdd74b2ea4720093fcf81d7d0414))
* add uninstall.sh, and rehearse the install lifecycle with Theseus ([#519](https://github.com/AraneaDev/knossos/issues/519)) ([115f3c0](https://github.com/AraneaDev/knossos/commit/115f3c02f3a194f81f6286920a08cce975350a51))
* **annotations:** let an agent confirm a stale note ([#394](https://github.com/AraneaDev/knossos/issues/394)) ([4d0e4eb](https://github.com/AraneaDev/knossos/commit/4d0e4eb6e05ce0380b8c208cc20d74abf761fb1c))
* **annotations:** span-level staleness and note moves ([#397](https://github.com/AraneaDev/knossos/issues/397)) ([172c6e2](https://github.com/AraneaDev/knossos/commit/172c6e25e78cbf5c8703898fb8b5dafb7c0d6b12))
* answer a function with the line to call it by ([#494](https://github.com/AraneaDev/knossos/issues/494)) ([fa6af0f](https://github.com/AraneaDev/knossos/commit/fa6af0fdf71f4bcdc071534bdd03b8c1cf26c92a))
* brief an agent on a new file from stored folder facts ([#481](https://github.com/AraneaDev/knossos/issues/481)) ([596ce9e](https://github.com/AraneaDev/knossos/commit/596ce9e5cbd0b005351ab6a13cdf580ffe9f67d1))
* **cli:** manage enrichers and mark identity hops in the pane ([#376](https://github.com/AraneaDev/knossos/issues/376)) ([d142d5b](https://github.com/AraneaDev/knossos/commit/d142d5b449743d704ed0b45106b709be5f0950a5))
* close graph gaps the notes recorded ([#395](https://github.com/AraneaDev/knossos/issues/395)) ([f288686](https://github.com/AraneaDev/knossos/commit/f288686f7a357c204d84869680812bfd05e1bd2c))
* decompose pass with branch gate, config, CLI and scanner fixes ([#382](https://github.com/AraneaDev/knossos/issues/382)) ([2165641](https://github.com/AraneaDev/knossos/commit/2165641d04c8b4cd630adce618c5f3eb3607c080))
* draw the panes on the terminal's own background, and stop reporting called TypeScript methods as dead ([#440](https://github.com/AraneaDev/knossos/issues/440)) ([d446d4a](https://github.com/AraneaDev/knossos/commit/d446d4ae2ed07278d93dd84f715915bdfee889e3))
* **eval:** add a hard tier to the eval harness, with per-tier planning, reports and calibration ([#258](https://github.com/AraneaDev/knossos/issues/258)) ([ed67cd0](https://github.com/AraneaDev/knossos/commit/ed67cd05c2fb96d59403b192491b34e912fe8391))
* **eval:** measure whether a note saves the next agent work ([#264](https://github.com/AraneaDev/knossos/issues/264)) ([9c11947](https://github.com/AraneaDev/knossos/commit/9c119473ec611f6ff72a007db400a37d3fbdebc2))
* export and import a project's notes ([#446](https://github.com/AraneaDev/knossos/issues/446)) ([bb9f70d](https://github.com/AraneaDev/knossos/commit/bb9f70d130d929be6f20144a9471ade343425234))
* find a component by the file that declares it ([#274](https://github.com/AraneaDev/knossos/issues/274)) ([efbc233](https://github.com/AraneaDev/knossos/commit/efbc233085a53c06eaa7cde3e96e6c425e7d44c8))
* find a component by the text of a note on it ([#271](https://github.com/AraneaDev/knossos/issues/271)) ([2c0f5b4](https://github.com/AraneaDev/knossos/commit/2c0f5b442a5e1e5e6bcb5951baf1b83c336e7aa0))
* find a note in search even when the graph does not hold its name ([#303](https://github.com/AraneaDev/knossos/issues/303)) ([efdcafa](https://github.com/AraneaDev/knossos/commit/efdcafa01a85c225573ee54097ffc821eb9faa4c))
* follow a flow from an interface or parent method into its implementations ([#288](https://github.com/AraneaDev/knossos/issues/288)) ([182ce42](https://github.com/AraneaDev/knossos/commit/182ce42a5979e809cd43802e8c194c2b0d4ed194))
* follow a request from its caller through the route it resolves to ([#242](https://github.com/AraneaDev/knossos/issues/242)) ([78001dd](https://github.com/AraneaDev/knossos/commit/78001dde4090837bd50740f828be49af68f8e9ba))
* follow Django include() and DRF routers to the full URL ([#291](https://github.com/AraneaDev/knossos/issues/291)) ([a30e1eb](https://github.com/AraneaDev/knossos/commit/a30e1eb015f2aec12524a4486cd5cc1fcc5fae00))
* get agents to record what a Knossos answer missed ([#266](https://github.com/AraneaDev/knossos/issues/266)) ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* give a snapshot past the row cap a partial trend point of what it still counts ([#229](https://github.com/AraneaDev/knossos/issues/229)) ([16f55df](https://github.com/AraneaDev/knossos/commit/16f55dfbd6f04eb8dd965fe071bae01c727d39ab))
* improve Laravel analysis and clarify candidate confidence in the pane ([#244](https://github.com/AraneaDev/knossos/issues/244)) ([854af84](https://github.com/AraneaDev/knossos/commit/854af842e8f5f1382cb46543e02e90fef5134ab3))
* install and update Knossos from a release ([#497](https://github.com/AraneaDev/knossos/issues/497)) ([2cf3402](https://github.com/AraneaDev/knossos/commit/2cf34023b295eb9a46220c2afe167e33a043c181))
* keep a model note another session wrote unless the write says to replace it ([#322](https://github.com/AraneaDev/knossos/issues/322)) ([b8ce2b9](https://github.com/AraneaDev/knossos/commit/b8ce2b944c6c8f2fd097bcf0b741c5ff7d97ee9e))
* keep a Rust or Flask route with parameters as its template ([#290](https://github.com/AraneaDev/knossos/issues/290)) ([8d2010d](https://github.com/AraneaDev/knossos/commit/8d2010dfb54383ba4c3832a87eeb64a503cdcd5f))
* keep the pane's dashboard read under its limit; reach plugin hooks, typed literals and helper-launched scripts in untested_code; Cargo example/test/bench mains ([#562](https://github.com/AraneaDev/knossos/issues/562)) ([7d39160](https://github.com/AraneaDev/knossos/commit/7d3916035e99002ddd4a3bad8c6e0a421dea6188))
* knossos web serves the pane in a browser tab, for the project it runs in ([#361](https://github.com/AraneaDev/knossos/issues/361)) ([b3b2df0](https://github.com/AraneaDev/knossos/commit/b3b2df0861fd2cd4c4195e4185a77d2bbe71e50b))
* let a note rest on a file no scan reads ([#273](https://github.com/AraneaDev/knossos/issues/273)) ([167e44f](https://github.com/AraneaDev/knossos/commit/167e44f7e0ac4e46a088e1f567d74d004dcf29b1))
* let a project set its refresh budget, and cost a rescan from recent scans ([#307](https://github.com/AraneaDev/knossos/issues/307)) ([fe573ae](https://github.com/AraneaDev/knossos/commit/fe573ae56f60a3e1421b88de336c385a5f479ce0))
* let a result carry 1000 characters of a note ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* let explain_flow search deeper and longer by default ([#320](https://github.com/AraneaDev/knossos/issues/320)) ([453d407](https://github.com/AraneaDev/knossos/commit/453d407653404a07b01e72f71c51fd5cb5c42906))
* let the pane rescan at any time ([#205](https://github.com/AraneaDev/knossos/issues/205)) ([8fa2a42](https://github.com/AraneaDev/knossos/commit/8fa2a427a7c27a8f66b054bc0a326c0b6a62599f))
* let the person flag a note for the model, and give the pane notes commands ([#337](https://github.com/AraneaDev/knossos/issues/337)) ([5abd857](https://github.com/AraneaDev/knossos/commit/5abd857aca9d06b52d7ecef37ce60e6e6bdc034a))
* let the wheel scroll a list's window, the marker left where it is ([#354](https://github.com/AraneaDev/knossos/issues/354)) ([183043f](https://github.com/AraneaDev/knossos/commit/183043f9ec2dc691e0b5e72e0b2575e9609c9349))
* link a Celery task sent by its name to the sender ([#294](https://github.com/AraneaDev/knossos/issues/294)) ([4f3e406](https://github.com/AraneaDev/knossos/commit/4f3e40681f195eaf55d063805be44125a6607855))
* link a console command run by name to the command that declares it ([#323](https://github.com/AraneaDev/knossos/issues/323)) ([883f903](https://github.com/AraneaDev/knossos/commit/883f9039fae019f1458d869beba5c00f15940f09))
* link Python, TypeScript and Rust code to the files the processes it starts run ([#298](https://github.com/AraneaDev/knossos/issues/298)) ([5a5e926](https://github.com/AraneaDev/knossos/commit/5a5e926092bba15a1bdaf87522c15d3dd7d2bedc))
* link the code that builds a process argv to the file it runs ([#295](https://github.com/AraneaDev/knossos/issues/295)) ([cddfcbe](https://github.com/AraneaDev/knossos/commit/cddfcbe2765391d61ea179796f88035ab88f169e))
* list dead code, diagnostics and policies from the CLI, and stop the plugin hiding the MCP server ([#140](https://github.com/AraneaDev/knossos/issues/140)) ([c932d48](https://github.com/AraneaDev/knossos/commit/c932d48424508b5f4f9ee94b041645b9d9f25f08))
* list every boundary on the Boundaries tab past twelve ([#232](https://github.com/AraneaDev/knossos/issues/232)) ([4108d58](https://github.com/AraneaDev/knossos/commit/4108d58ca952159ca2559492612ea02acc592006))
* list the files a branch touched on the Branch tab, in place of the churn hotspots ([#209](https://github.com/AraneaDev/knossos/issues/209)) ([afbded9](https://github.com/AraneaDev/knossos/commit/afbded9e61f94425b948234e0c5d0f7306d03c69))
* list the files and components no test reaches ([#406](https://github.com/AraneaDev/knossos/issues/406)) ([bb27ec3](https://github.com/AraneaDev/knossos/commit/bb27ec3cd7b64d8518d92672d57461d4a772e510))
* list usages through interface and parent methods, and leave tests out on request ([#318](https://github.com/AraneaDev/knossos/issues/318)) ([8654af6](https://github.com/AraneaDev/knossos/commit/8654af625edf2448c84edcfef74ea501879f8077))
* make a project file no worker reads a component when something names it ([#299](https://github.com/AraneaDev/knossos/issues/299)) ([00962db](https://github.com/AraneaDev/knossos/commit/00962db119f70b7732d3363ee192380e81b03685))
* match relationships in a snapshot diff by what they join, not where ([#300](https://github.com/AraneaDev/knossos/issues/300)) ([72934f0](https://github.com/AraneaDev/knossos/commit/72934f0321f0af58da64e4388f51fc7a348ccf2b))
* move a project's notes to a moved checkout ([#308](https://github.com/AraneaDev/knossos/issues/308)) ([7ca1fc8](https://github.com/AraneaDev/knossos/commit/7ca1fc8ee5270c6a8e988f55d852fbd37830a1ea))
* name the file a member is declared in when its type lives elsewhere ([#305](https://github.com/AraneaDev/knossos/issues/305)) ([31fe1d4](https://github.com/AraneaDev/knossos/commit/31fe1d4e11fbbc0bbf65037754df782e006f4e68))
* on-request test fidelity tools (phase 6) ([#533](https://github.com/AraneaDev/knossos/issues/533)) ([1bbc9be](https://github.com/AraneaDev/knossos/commit/1bbc9bea7e64aa5f9c8f3a5d53438650142f880b))
* one cycle definition for the gate and dependency_cycles with named new cycles; fix a Rust worker stack overflow on glob re-exports; type PHP foreach destructuring ([#560](https://github.com/AraneaDev/knossos/issues/560)) ([270fe40](https://github.com/AraneaDev/knossos/commit/270fe40524c91d856d2f5a394d9b3f323ea023fb))
* one spacing and wording system for the pane ([#501](https://github.com/AraneaDev/knossos/issues/501)) ([9502ea8](https://github.com/AraneaDev/knossos/commit/9502ea8f61e06d48be3542fca992aa11bb9023c4))
* open the pane in the terminal with bare knossos ([#437](https://github.com/AraneaDev/knossos/issues/437)) ([bfe4219](https://github.com/AraneaDev/knossos/commit/bfe42190b936b2a6a7044b747ff654a7097bb425))
* **pane:** stay truthful without a live watcher ([#539](https://github.com/AraneaDev/knossos/issues/539)) ([b29cedc](https://github.com/AraneaDev/knossos/commit/b29cedc7cc1bc3ad9ab723cd39afa0775d342101))
* put the graph on screen in Claude Code, rename the project to Knossos, and rewrite the docs ([#135](https://github.com/AraneaDev/knossos/issues/135)) ([d0f7fb2](https://github.com/AraneaDev/knossos/commit/d0f7fb226201378c759f10c9664154c36159b4b2))
* put the signature of a PHP function on its node ([#492](https://github.com/AraneaDev/knossos/issues/492)) ([5f335e7](https://github.com/AraneaDev/knossos/commit/5f335e75e5c877f83fd2db02522ef6d3f4caff1e))
* put the signature of a Python function on its node ([#493](https://github.com/AraneaDev/knossos/issues/493)) ([ef427ea](https://github.com/AraneaDev/knossos/commit/ef427ea7147a5be30004e85aa2b24b18a92e2cd3))
* put the signature of a Rust function on its node ([#495](https://github.com/AraneaDev/knossos/issues/495)) ([e0711d3](https://github.com/AraneaDev/knossos/commit/e0711d3fea38860012570fb01e57a833dd0a1cd2))
* put the signature of a TypeScript function on its node ([#490](https://github.com/AraneaDev/knossos/issues/490)) ([16acc3c](https://github.com/AraneaDev/knossos/commit/16acc3c630a4778d6ab1781f66919121b95dc887))
* **python:** discover FastAPI routes declared inside a register function ([1e8c308](https://github.com/AraneaDev/knossos/commit/1e8c30894d13f21ab359afadc31bcdb918a39a60))
* **python:** record a declaration held as a value, not just called ([c49847f](https://github.com/AraneaDev/knossos/commit/c49847fb8d521b9904999e33cc64f618ed794243))
* **query:** keep flow paths within one enricher profile ([#377](https://github.com/AraneaDev/knossos/issues/377)) ([5b0f231](https://github.com/AraneaDev/knossos/commit/5b0f2319c01add5bc5e2629d9dd84dc2411f9b6b))
* rank what matches most terms when no component matches them all ([#327](https://github.com/AraneaDev/knossos/issues/327)) ([5a00caf](https://github.com/AraneaDev/knossos/commit/5a00caf736d9d98c6af1c96872c93124fce368f3))
* read jsconfig.json as a TypeScript program ([#230](https://github.com/AraneaDev/knossos/issues/230)) ([e2cda4e](https://github.com/AraneaDev/knossos/commit/e2cda4e4c54bfe75aacdfae748398fe8f38c6d5e))
* read NestJS namespace-imported decorators and the global prefix ([#292](https://github.com/AraneaDev/knossos/issues/292)) ([a004dc4](https://github.com/AraneaDev/knossos/commit/a004dc422d8322fcd2dd31959ce9ac48c98e771f))
* record a class asked for with Angular's inject() as an injection ([#488](https://github.com/AraneaDev/knossos/issues/488)) ([7ca87da](https://github.com/AraneaDev/knossos/commit/7ca87dad8c0d3c72c9759e79a2ce2c812eee6d13))
* report tests that reach a change only through the wiring apart ([#289](https://github.com/AraneaDev/knossos/issues/289)) ([a62eeed](https://github.com/AraneaDev/knossos/commit/a62eeed0feb3ca976d08e50ded89af59e31d122c))
* require FFI for native installs, with a portable FFI opener ([#538](https://github.com/AraneaDev/knossos/issues/538)) ([2dc0bb2](https://github.com/AraneaDev/knossos/commit/2dc0bb2bdc3b052d165ead2f7e35fd552635c8e7))
* rescan only what a Python change reaches ([#163](https://github.com/AraneaDev/knossos/issues/163)) ([18be141](https://github.com/AraneaDev/knossos/commit/18be141c9eb836280a21d9aafe354600b86c046f))
* rescan only what a Rust change reaches ([#164](https://github.com/AraneaDev/knossos/issues/164)) ([50fcb42](https://github.com/AraneaDev/knossos/commit/50fcb42c5d1615f8f2db4152f0aa0fc2a4240a82))
* rescan only what a TypeScript change reaches ([#161](https://github.com/AraneaDev/knossos/issues/161)) ([969b32d](https://github.com/AraneaDev/knossos/commit/969b32d97494b141a56cd43932081441c41db0cf))
* resolve imports through the module roots and extensions a webpack config declares ([#231](https://github.com/AraneaDev/knossos/issues/231)) ([0b1a4a7](https://github.com/AraneaDev/knossos/commit/0b1a4a7f7621978bc490aecff9ee33689aa7c618))
* run Knossos from a container image with --mode=container ([#499](https://github.com/AraneaDev/knossos/issues/499)) ([7d2e684](https://github.com/AraneaDev/knossos/commit/7d2e684d41f0d7a68ee70d1a69a57883e63608c9))
* Rust test fidelity (phase 5) ([#532](https://github.com/AraneaDev/knossos/issues/532)) ([2eec83c](https://github.com/AraneaDev/knossos/commit/2eec83c7d2cc6bc13e8cdb48ff196ccc5d1f25a1))
* say what a usage list covers, mark test call sites, and slim compact usage rows ([#256](https://github.com/AraneaDev/knossos/issues/256)) ([5ae7da9](https://github.com/AraneaDev/knossos/commit/5ae7da9a7cc4ca65ca931b71098997ce36f75830))
* say why a scan failed, keep the reason, and retry a killed pane scan once ([#444](https://github.com/AraneaDev/knossos/issues/444)) ([4672a64](https://github.com/AraneaDev/knossos/commit/4672a644e09ef20ead46a00eb357b4666f81ece9))
* **scan:** add external enrichers and represents links ([#374](https://github.com/AraneaDev/knossos/issues/374)) ([98cd054](https://github.com/AraneaDev/knossos/commit/98cd054f743fea23dbd58200227046cf2b1807c1))
* **scan:** report how much heap the worker needed, and name the setting that raises it ([d9b55ff](https://github.com/AraneaDev/knossos/commit/d9b55ff989be4f5674b965912f2e3bfa521965ea))
* **scan:** warn about framework hints with no effect and generate the worker constants ([#398](https://github.com/AraneaDev/knossos/issues/398)) ([8f493d6](https://github.com/AraneaDev/knossos/commit/8f493d60265770d87e802f3fd9a5081c24a0e8b6))
* show how a function is called on its detail card in the pane ([#496](https://github.com/AraneaDev/knossos/issues/496)) ([d2d627c](https://github.com/AraneaDev/knossos/commit/d2d627c12e90b32729a4e98494b069274bd6650c))
* show the cycles inside one type on the Cycles tab, counted apart ([#340](https://github.com/AraneaDev/knossos/issues/340)) ([f74d289](https://github.com/AraneaDev/knossos/commit/f74d289a7d2e74cc47a1b806827e4364ea993c3e))
* start impact on a class from its members, and look six hops deep ([#304](https://github.com/AraneaDev/knossos/issues/304)) ([5b22e20](https://github.com/AraneaDev/knossos/commit/5b22e204ca219054df5be14b880c3a60fd85f530))
* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442)) ([318efd6](https://github.com/AraneaDev/knossos/commit/318efd6981f5edeeebe718c3a4f5ec71636a03b8))
* support Laravel 13 and Livewire 4 ([#393](https://github.com/AraneaDev/knossos/issues/393)) ([e750fd3](https://github.com/AraneaDev/knossos/commit/e750fd32ccd9d84b6f4c7aefa94383d16bbd632d))
* surface annotations where they apply, and mark a model's stale when its files change ([#262](https://github.com/AraneaDev/knossos/issues/262)) ([ee52b82](https://github.com/AraneaDev/knossos/commit/ee52b821e96f354780a0fd4c3aee66cb29972057))
* surface test-fidelity findings in the gate, dashboard, brief and mod ([#529](https://github.com/AraneaDev/knossos/issues/529)) ([fbd9357](https://github.com/AraneaDev/knossos/commit/fbd9357728063c1354b3d07270454955218d6232))
* teach agents to record what they had to dig for ([#263](https://github.com/AraneaDev/knossos/issues/263)) ([ba36aef](https://github.com/AraneaDev/knossos/commit/ba36aef73eb278ff769e60a38cb7da6c0ffe6a80))
* tell a person's annotations from a model's, and let the person's win ([#261](https://github.com/AraneaDev/knossos/issues/261)) ([1b30121](https://github.com/AraneaDev/knossos/commit/1b301217c79b5ef4303afd7d61fe8a6ae1fe1659))
* test fidelity for TypeScript (Momus/Nemesis checks in Knossos, phase 1) ([#528](https://github.com/AraneaDev/knossos/issues/528)) ([d9d7903](https://github.com/AraneaDev/knossos/commit/d9d7903dc2e34c00a0eea1b6347b3271b2838cef))
* **test-fidelity:** PHP test facts and rules (phase 3) ([#530](https://github.com/AraneaDev/knossos/issues/530)) ([1715bbb](https://github.com/AraneaDev/knossos/commit/1715bbbe9440d9757f49fc8d5df469814d56cb1a))
* **test-fidelity:** Python test facts and rules (phase 4) ([#531](https://github.com/AraneaDev/knossos/issues/531)) ([70ab712](https://github.com/AraneaDev/knossos/commit/70ab7128bf032bf9bf0e71e69e976ed7fe64b162))
* treat the scripts an html page loads as entry points, resolved to one file or reported ([#365](https://github.com/AraneaDev/knossos/issues/365)) ([6c65a1d](https://github.com/AraneaDev/knossos/commit/6c65a1d0613453b62799547c6584caea0834723a))
* tune the creation brief against a replay of real commits ([#484](https://github.com/AraneaDev/knossos/issues/484)) ([8480d96](https://github.com/AraneaDev/knossos/commit/8480d96b87766f6a53409bfb3e0307df836e7f71))
* type PHP receivers from docblock lists and nullsafe calls; link trait implementations; split capped files and the Python collector ([#556](https://github.com/AraneaDev/knossos/issues/556)) ([ffe3867](https://github.com/AraneaDev/knossos/commit/ffe3867767e22b92190de689567994c01dfdec54))
* **typescript:** infer untyped destructured arguments from call sites in other files ([#385](https://github.com/AraneaDev/knossos/issues/385)) ([4b15d50](https://github.com/AraneaDev/knossos/commit/4b15d503abc9d2c96fa91278f2f5d79e0c342488))
* **typescript:** module-level function bindings as graph nodes ([#121](https://github.com/AraneaDev/knossos/issues/121)) ([c29bb43](https://github.com/AraneaDev/knossos/commit/c29bb43e87ccdc98a6ef6bf9845020b63f86e1c8))
* warn in doctor when the Rust worker binary is stale ([#175](https://github.com/AraneaDev/knossos/issues/175)) ([4191dae](https://github.com/AraneaDev/knossos/commit/4191daec95da9b5c8a8e84e1620926b94ef2c465))
* warn in the scan result when a worker binary was not built from the checked-out source ([#479](https://github.com/AraneaDev/knossos/issues/479)) ([cc80f08](https://github.com/AraneaDev/knossos/commit/cc80f086bfd9703bc3474fcca294987858fcbe69))
* **web:** polish terminal workspace and document browser client ([#372](https://github.com/AraneaDev/knossos/issues/372)) ([bdda3c6](https://github.com/AraneaDev/knossos/commit/bdda3c6a7cd0c2320eb657fea379e4c14770f2a7))


### Fixes

* a click on a file's place opens its detail instead of a file:// link ([#347](https://github.com/AraneaDev/knossos/issues/347)) ([ecfeb90](https://github.com/AraneaDev/knossos/commit/ecfeb90a3b10beda1a388314e8712c0269f007bd))
* a Notes tab that fills the pane, keeps its colours and lines up, under quieter titles ([#346](https://github.com/AraneaDev/knossos/issues/346)) ([847aee4](https://github.com/AraneaDev/knossos/commit/847aee4bdbf6ecd767a721fb361daa06d65ba75b))
* address review findings ([beaeb18](https://github.com/AraneaDev/knossos/commit/beaeb186680b9e75b36033336fb94db40a3581d3))
* an incremental scan now matches a full one ([#157](https://github.com/AraneaDev/knossos/issues/157)) ([71bd5a5](https://github.com/AraneaDev/knossos/commit/71bd5a50c88dbb7260e539db4c9e9a7e6ca75948))
* anchor build excludes, read every manifest, keep boundary names ([#184](https://github.com/AraneaDev/knossos/issues/184)) ([deb9e2c](https://github.com/AraneaDev/knossos/commit/deb9e2c6337e5808aba7322cc6f3b42c01f7fab1))
* answer a request the server cannot hold during a scan ([#279](https://github.com/AraneaDev/knossos/issues/279)) ([d5e37d0](https://github.com/AraneaDev/knossos/commit/d5e37d08909e30e3930e34a28e185089395336c2))
* answer for a project file Knossos does not scan, and say a note makes it a component ([#324](https://github.com/AraneaDev/knossos/issues/324)) ([965bda7](https://github.com/AraneaDev/knossos/commit/965bda7bb5e6e522723d1b6c352f1fe4e86b7091))
* budget the pane by the text the engine draws, not its tree serialized ([#342](https://github.com/AraneaDev/knossos/issues/342)) ([2f32a05](https://github.com/AraneaDev/knossos/commit/2f32a05e0cd8994348a03c8d981bd2a02d680499))
* call a callable stored on self without inventing a method ([#281](https://github.com/AraneaDev/knossos/issues/281)) ([03c7446](https://github.com/AraneaDev/knossos/commit/03c7446971a9b2e376de3cf48db154d925d110a3))
* clear the dead code Knossos reports on itself ([#339](https://github.com/AraneaDev/knossos/issues/339)) ([1f8dde4](https://github.com/AraneaDev/knossos/commit/1f8dde4f2a7f74c0d8d0b8fd2ae7c3af4a81406a))
* **cli:** refuse to create a roots store inside the granted directory ([2b78a9a](https://github.com/AraneaDev/knossos/commit/2b78a9a008f322c3490e696c4ee8aed3751b06d2))
* close code execution through repository git config and project binaries ([#142](https://github.com/AraneaDev/knossos/issues/142)) ([788245d](https://github.com/AraneaDev/knossos/commit/788245db22fde6c3fb15993cc4fc2b1470120341))
* close the minors left from the notes re-read ([#335](https://github.com/AraneaDev/knossos/issues/335)) ([3e6a0fa](https://github.com/AraneaDev/knossos/commit/3e6a0fa9cca91304c41bc0bc8691f6f3902ab901))
* close the open review findings ([#399](https://github.com/AraneaDev/knossos/issues/399)) ([21b01f6](https://github.com/AraneaDev/knossos/commit/21b01f68318263bd3d9b0a4929450d0465653390))
* component reader and resolution follow-ups ([#115](https://github.com/AraneaDev/knossos/issues/115)) ([2af9f90](https://github.com/AraneaDev/knossos/commit/2af9f90a1987d96a5702e136dceb4d1a298ae6d1))
* **config:** declare worker_memory_mb in the published schema ([6ab7ea7](https://github.com/AraneaDev/knossos/commit/6ab7ea754fe3e94392bc96bc7f693aae5e55471a))
* count a Celery signature as a probable dispatch, and follow a REST framework view to the validator that chose its field ([#251](https://github.com/AraneaDev/knossos/issues/251)) ([98caca9](https://github.com/AraneaDev/knossos/commit/98caca9e61e2e3420de88f533d2518c244adaf2a))
* count handlers a framework invokes as conventions, and assign their roles only inside the framework ([#280](https://github.com/AraneaDev/knossos/issues/280)) ([61cc87c](https://github.com/AraneaDev/knossos/commit/61cc87cb7bd292a907820797d13f4b90cb4ccf49))
* count inferred boundaries beside declared ones in the pane ([#506](https://github.com/AraneaDev/knossos/issues/506)) ([330f385](https://github.com/AraneaDev/knossos/commit/330f38500c00af8caabb71006d7c9b713542f72b))
* credit magic methods, declarations, object literals and entry points in untested_code; type more Rust and PHP receivers; split three hotspots ([#558](https://github.com/AraneaDev/knossos/issues/558)) ([ec6918e](https://github.com/AraneaDev/knossos/commit/ec6918e20bf7a9d9489eedfb293cbf5aca6e3da9))
* dead-code false positives from main guards, union contracts and VitePress pages ([#391](https://github.com/AraneaDev/knossos/issues/391)) ([d661e8a](https://github.com/AraneaDev/knossos/commit/d661e8a329ef7890b4df02b8b9d9432e219dc502))
* **deps:** move vite to 8.3.4 for the launch-editor advisories ([#380](https://github.com/AraneaDev/knossos/issues/380)) ([7003715](https://github.com/AraneaDev/knossos/commit/70037157764088f1832f5df70fc663fe06a12228))
* **deps:** pin the php 8.5.12 image for the security release ([#387](https://github.com/AraneaDev/knossos/issues/387)) ([77838ce](https://github.com/AraneaDev/knossos/commit/77838cea4fce918860a616868b4c6cab7bdf5b85))
* derive the lint lists, never skip a check silently, and make every report-only step assert its content ([#369](https://github.com/AraneaDev/knossos/issues/369)) ([6492fb2](https://github.com/AraneaDev/knossos/commit/6492fb22fd79cfd1d0c3d69c324e96b33db01385))
* detection follow-ups (shell tests in impact, trait hooks in test reach, core-rule rebuilds, TS const scope, printed shell text, slug marks) ([#550](https://github.com/AraneaDev/knossos/issues/550)) ([5f473c2](https://github.com/AraneaDev/knossos/commit/5f473c2ce9615a45e96b39a2f0125f6ab0a48f6f))
* **discovery:** exclude Claude Code's .claude/worktrees; drop an unused method ([#541](https://github.com/AraneaDev/knossos/issues/541)) ([3e28975](https://github.com/AraneaDev/knossos/commit/3e28975161a2fd3182754777b3bc5f0129a4fb44))
* drop the web page's unused close and name the hub's contract with the port ([#363](https://github.com/AraneaDev/knossos/issues/363)) ([b363d7b](https://github.com/AraneaDev/knossos/commit/b363d7ba2d83f12813c6561375beb1aebe727c9d))
* drop three classes of false positives from TypeScript scans ([#420](https://github.com/AraneaDev/knossos/issues/420)) ([ff1c4ac](https://github.com/AraneaDev/knossos/commit/ff1c4ac4748aaffd34857a729d0f214b167ba1a8))
* **eval:** report only the comparisons a run planned, and show time in seconds ([#257](https://github.com/AraneaDev/knossos/issues/257)) ([2c658e0](https://github.com/AraneaDev/knossos/commit/2c658e0eab5a87af08a1cf248ea76249bb89f048))
* exclude only mutants that cannot be killed, pin every exclusion, and gate mutation runs on both floors and the population ([#367](https://github.com/AraneaDev/knossos/issues/367)) ([3ccec6d](https://github.com/AraneaDev/knossos/commit/3ccec6d2965fcdc976c4df1dfd64569fe993c90c))
* false positives from a stratified dead-code sample ([#127](https://github.com/AraneaDev/knossos/issues/127)) ([ee4afec](https://github.com/AraneaDev/knossos/commit/ee4afeca922df947ac3a11570f7e7e6e2b64544d))
* false positives from the full dogfood findings report ([#131](https://github.com/AraneaDev/knossos/issues/131)) ([7e52886](https://github.com/AraneaDev/knossos/commit/7e52886b568ac63ac05bab9cf146ee4d706d295e))
* find a component by its last segments, so a class and method without the namespace resolve ([#249](https://github.com/AraneaDev/knossos/issues/249)) ([182b3c0](https://github.com/AraneaDev/knossos/commit/182b3c07b685cb9a34c2792cb56342747ec17218))
* find every dependency cycle in a large graph ([#155](https://github.com/AraneaDev/knossos/issues/155)) ([3c00e2e](https://github.com/AraneaDev/knossos/commit/3c00e2ed3ea864c3b1c453753e10dcb0e2d01bdc))
* findings from another dogfood cycle ([#125](https://github.com/AraneaDev/knossos/issues/125)) ([61b80e5](https://github.com/AraneaDev/knossos/commit/61b80e50d52ffd8407d917a9f80eae117e72c430))
* findings from re-running Knossos over 53 repositories ([#123](https://github.com/AraneaDev/knossos/issues/123)) ([f049ba9](https://github.com/AraneaDev/knossos/commit/f049ba9faea6532d036aa0654709981c6b1adaec))
* Fix CLI annotation option validation ([11438e0](https://github.com/AraneaDev/knossos/commit/11438e07f81fae264e936e21dfb8a054ae8ede52))
* follow facade extern crate re-exports and inline paths, keep blanket impls, and stop guessing prelude names in Rust ([#253](https://github.com/AraneaDev/knossos/issues/253)) ([56f6d9d](https://github.com/AraneaDev/knossos/commit/56f6d9d9dbd1b1346fd0d8dcfbda6c91b2dc71fa))
* follow PHP closure scopes, route groups and case-insensitive names ([#169](https://github.com/AraneaDev/knossos/issues/169)) ([caf94f9](https://github.com/AraneaDev/knossos/commit/caf94f9e37287de1bbad1ca12415bcfe2ba82e90))
* four dead-code false positives found scanning a Rust + TypeScript project ([#405](https://github.com/AraneaDev/knossos/issues/405)) ([9d52aa3](https://github.com/AraneaDev/knossos/commit/9d52aa3a273475c4e9f0ab051fa189599a5d3993))
* **gate:** allow larger architecture snapshots ([70f5ede](https://github.com/AraneaDev/knossos/commit/70f5edec4a8c153ef0a839b68371c37d8b6be93e))
* **gate:** allow larger architecture snapshots ([d855431](https://github.com/AraneaDev/knossos/commit/d8554312dc372f0c07de9e4ff36cbbfea2d4b81c))
* give each diagnostic its source and project path, mark a cut message, and say how many are not listed ([#224](https://github.com/AraneaDev/knossos/issues/224)) ([4fff877](https://github.com/AraneaDev/knossos/commit/4fff877b34d243f3b77793b781a2178f0e7ec63d))
* give Rust modules and calls the ids the code means ([#167](https://github.com/AraneaDev/knossos/issues/167)) ([c5ee5ac](https://github.com/AraneaDev/knossos/commit/c5ee5ac7c822d5eee470c0bc1e72730efd25545a))
* harden scanner dogfood paths ([a0c7ba3](https://github.com/AraneaDev/knossos/commit/a0c7ba36f4f8f661def2e92c41ef657009ee66f7))
* harden scanner dogfood paths ([a0c7ba3](https://github.com/AraneaDev/knossos/commit/a0c7ba36f4f8f661def2e92c41ef657009ee66f7))
* harden scanner dogfood paths ([5804324](https://github.com/AraneaDev/knossos/commit/58043248726c3e102e54c2afc6ebcf29267957ce))
* harden the container, CI and plugin tooling ([#145](https://github.com/AraneaDev/knossos/issues/145)) ([315526c](https://github.com/AraneaDev/knossos/commit/315526c026d08d2980c8003398120fa7afa410ec))
* **health:** lift member reachability to containers ([#105](https://github.com/AraneaDev/knossos/issues/105)) ([877cd02](https://github.com/AraneaDev/knossos/commit/877cd023c03377ac7b429c8a9be1d30a9549779c))
* **hooks:** drop PATH entries that do not resolve ([#144](https://github.com/AraneaDev/knossos/issues/144)) ([5eef0b5](https://github.com/AraneaDev/knossos/commit/5eef0b51fde976ff20211d0b5e15a555466d3f6c))
* **hooks:** make the plugin's guards refuse visibly, check shell-only edits, and test them through the engine ([#368](https://github.com/AraneaDev/knossos/issues/368)) ([db1cc81](https://github.com/AraneaDev/knossos/commit/db1cc81f4572753cf0779d455c7b68a61eb890e4))
* ignore release configuration changes ([#109](https://github.com/AraneaDev/knossos/issues/109)) ([7425156](https://github.com/AraneaDev/knossos/commit/7425156ef89dc54b9542fc286ca03d82fb2f3e02))
* import only the notes file the preview showed ([#448](https://github.com/AraneaDev/knossos/issues/448)) ([6ee90d8](https://github.com/AraneaDev/knossos/commit/6ee90d852b8c9c148b22e8461690025d75238574))
* Improve boundary inference resilience ([af1864a](https://github.com/AraneaDev/knossos/commit/af1864adc2cbf6854fcdc53020b15589c9007759))
* install the quality tools apart from Debian's Python packages ([#160](https://github.com/AraneaDev/knossos/issues/160)) ([c812c0f](https://github.com/AraneaDev/knossos/commit/c812c0f36b08207209bd5b522f074033e944e186))
* keep a killed worker's signal instead of reading it as a clean exit ([#159](https://github.com/AraneaDev/knossos/issues/159)) ([7ad0ef2](https://github.com/AraneaDev/knossos/commit/7ad0ef295e0d944fe8232715f09af91019dd0a50))
* keep a note on a scanned file on that file, present, without promising it becomes a component ([#356](https://github.com/AraneaDev/knossos/issues/356)) ([2028d17](https://github.com/AraneaDev/knossos/commit/2028d1795d6d165d5e9236345600ce6ff382e3de))
* keep a Result's type through map_err, ok_or and context, and type map to a named variant or function ([#467](https://github.com/AraneaDev/knossos/issues/467)) ([53fd35b](https://github.com/AraneaDev/knossos/commit/53fd35b15f5afa5a3f7a903323949e966bf3dc01))
* keep every discovered path out of a redacted bundle ([#183](https://github.com/AraneaDev/knossos/issues/183)) ([173767e](https://github.com/AraneaDev/knossos/commit/173767ec7ab231b97915b9fa3147112135ff57e5))
* keep the cycles inside one type off the Overview tile, and name them by their type ([#341](https://github.com/AraneaDev/knossos/issues/341)) ([bd3c8ce](https://github.com/AraneaDev/knossos/commit/bd3c8cef5b7c81268fef5667632c0aaada47d1f7))
* keep the data copy test from timing out on a busy machine ([#162](https://github.com/AraneaDev/knossos/issues/162)) ([4ae2191](https://github.com/AraneaDev/knossos/commit/4ae2191b8b7f3002729b5ba6c2d57b19569400ad))
* keep the plugin spec stable across Claude Code test kits ([#158](https://github.com/AraneaDev/knossos/issues/158)) ([6415f69](https://github.com/AraneaDev/knossos/commit/6415f698b56ce25cef786dd2b978c33a544a7715))
* keep the stored edge attributes on each list_usages row ([#238](https://github.com/AraneaDev/knossos/issues/238)) ([e259f9d](https://github.com/AraneaDev/knossos/commit/e259f9d52bc2dd9f37b9b4cf4b9b83585d6806e1))
* keep two panes of one project on one server when theirs dies ([#508](https://github.com/AraneaDev/knossos/issues/508)) ([b6c6c00](https://github.com/AraneaDev/knossos/commit/b6c6c009868749f2c961bf0151a2b81c9e50147d))
* leave recursion inside one type out of the cycles ([#328](https://github.com/AraneaDev/knossos/issues/328)) ([6f84c19](https://github.com/AraneaDev/knossos/commit/6f84c19d820f7cb4dfc54d4c8b5c2ca6003259df))
* let a call through an interface or a parent reach every implementation ([#228](https://github.com/AraneaDev/knossos/issues/228)) ([9f07675](https://github.com/AraneaDev/knossos/commit/9f076750832b953fbceeaa42a76c35ed449e0321))
* let a first scan wait for another writer's lease ([#277](https://github.com/AraneaDev/knossos/issues/277)) ([40bdc5b](https://github.com/AraneaDev/knossos/commit/40bdc5bc0824c0d5c4100e9fda146a58df81d0d9))
* let a pane or tab that was away find its project's server again ([#510](https://github.com/AraneaDev/knossos/issues/510)) ([236c07a](https://github.com/AraneaDev/knossos/commit/236c07a2dc6202e5a0c8c9690478db2de20dda93))
* let a snapshot past the row limit cost the trend its point, not the whole dashboard ([#227](https://github.com/AraneaDev/knossos/issues/227)) ([e41afa2](https://github.com/AraneaDev/knossos/commit/e41afa2efd26f926f74b724ab02a0878e2b50697))
* let a turn's brief wait out a scan the watcher is running instead of failing ([#349](https://github.com/AraneaDev/knossos/issues/349)) ([c6da7a6](https://github.com/AraneaDev/knossos/commit/c6da7a6fad7becf5a5c24ec79f87e29207f8fd8f))
* let a worker run without the core's rules leave out what a scan does ([#287](https://github.com/AraneaDev/knossos/issues/287)) ([9355f61](https://github.com/AraneaDev/knossos/commit/9355f616301110d0f448e01d30f6ce655424f01b))
* let the editor command be set, and say how it failed and where to set another ([#223](https://github.com/AraneaDev/knossos/issues/223)) ([a6acfd4](https://github.com/AraneaDev/knossos/commit/a6acfd4016e1ad5f52f5d8da1e512f8477151d98))
* let the eval's notes helper wait for a busy graph instead of failing at once ([#319](https://github.com/AraneaDev/knossos/issues/319)) ([bd12055](https://github.com/AraneaDev/knossos/commit/bd12055e7ed7f1f62cb3890c2581d4c6c83e5d06))
* let the finder find every kind of component, and keep the strongest matches inside its bound ([#220](https://github.com/AraneaDev/knossos/issues/220)) ([ea3e465](https://github.com/AraneaDev/knossos/commit/ea3e465263fb68a05830a82ae1c0ec27e7e2a968))
* let the pane's key list name all nine tabs and the v key ([#357](https://github.com/AraneaDev/knossos/issues/357)) ([5d2b08b](https://github.com/AraneaDev/knossos/commit/5d2b08b0ac9055a13b82f1697169e333c4d88f5f))
* let the PHP worker run under the memory limit it is started with ([#309](https://github.com/AraneaDev/knossos/issues/309)) ([d5b90b6](https://github.com/AraneaDev/knossos/commit/d5b90b6209e90597ce048ab0b5c141dd731382f0))
* let the quality gate follow a cycle whose members only moved ([#195](https://github.com/AraneaDev/knossos/issues/195)) ([11c43ff](https://github.com/AraneaDev/knossos/commit/11c43ff435199b571db1e1f60608f855ff0cd7d3))
* list untracked files by the tree's .gitignore only, as discovery does ([#316](https://github.com/AraneaDev/knossos/issues/316)) ([dd2a56c](https://github.com/AraneaDev/knossos/commit/dd2a56c3149a3f1d153d67838b7ab198b47eaead))
* m for a note sits in a detail's footer, where a long detail never scrolls it away ([#350](https://github.com/AraneaDev/knossos/issues/350)) ([5c2f23f](https://github.com/AraneaDev/knossos/commit/5c2f23fd8c7043c9da85694f462c869cd6c5070a))
* make every read tool answer what its summary claims ([#177](https://github.com/AraneaDev/knossos/issues/177)) ([066eb32](https://github.com/AraneaDev/knossos/commit/066eb32789776910a3d80eea7ab3c34d9e814db6))
* make the MCP transports and CLI keep their contracts ([#178](https://github.com/AraneaDev/knossos/issues/178)) ([20dc5e4](https://github.com/AraneaDev/knossos/commit/20dc5e4c3fa385b2191581a4c36870991f04c940))
* make untested_code see the tests it missed (launch helpers, prefixes, shell vars, Rust visitors, spec roots) ([#549](https://github.com/AraneaDev/knossos/issues/549)) ([5d5ff4c](https://github.com/AraneaDev/knossos/commit/5d5ff4c81f8eb270dbb80c9a7f14aa351072483e))
* name a class from an uninstalled package by its import, not as unknown ([#489](https://github.com/AraneaDev/knossos/issues/489)) ([13a8cda](https://github.com/AraneaDev/knossos/commit/13a8cda08bf31c8976e40b3ec3562eb195d7dda6))
* name a note on a file by its path, never by its extension ([#353](https://github.com/AraneaDev/knossos/issues/353)) ([418e253](https://github.com/AraneaDev/knossos/commit/418e25308e94b3ec79abf91a347ccb81aa94b4a5))
* name each side of a boundary coupling as the pane names it, and say where each is declared ([#225](https://github.com/AraneaDev/knossos/issues/225)) ([96dc68e](https://github.com/AraneaDev/knossos/commit/96dc68e81daeeace54d0029cb378de89d36a5519))
* name Python modules by the file an import finds ([#168](https://github.com/AraneaDev/knossos/issues/168)) ([dd1fb5b](https://github.com/AraneaDev/knossos/commit/dd1fb5b0e8e07e981019ee92492938c59cf06a69))
* name the recorder type source-reading.js documents ([#201](https://github.com/AraneaDev/knossos/issues/201)) ([2b58e09](https://github.com/AraneaDev/knossos/commit/2b58e09692ef5f6b9f25ced1739628a93658b2b1))
* name the review gate's baseline, and say when it is not base_ref ([#301](https://github.com/AraneaDev/knossos/issues/301)) ([298fa75](https://github.com/AraneaDev/knossos/commit/298fa7592aed22fa43be677f70a26fa2d1c09514))
* never cut a flow path or a cycle short under max_chars ([#278](https://github.com/AraneaDev/knossos/issues/278)) ([7056f2b](https://github.com/AraneaDev/knossos/commit/7056f2bc9cdf97c4d50319470900c113d5ce20ba))
* notice a stale or reinstalled plugin in the eval, whatever its version ([#284](https://github.com/AraneaDev/knossos/issues/284)) ([92ea79c](https://github.com/AraneaDev/knossos/commit/92ea79ceaf4fa097fdf3b7e38fbc4bd3fd28759b))
* one bad input no longer drops a language ([#151](https://github.com/AraneaDev/knossos/issues/151)) ([dfc7311](https://github.com/AraneaDev/knossos/commit/dfc73117a61e29ec30446ddb1d754e12e27f649f))
* open items after 0.52.5 (AnalysisHash layering, impact through Rust trait hooks, continued shell echo) ([#552](https://github.com/AraneaDev/knossos/issues/552)) ([6b6c65a](https://github.com/AraneaDev/knossos/commit/6b6c65ab750770d928e2b3dbe5162bdfd13ae512))
* order scans started in the same second by when they were made, not by their ids ([#219](https://github.com/AraneaDev/knossos/issues/219)) ([64be1a0](https://github.com/AraneaDev/knossos/commit/64be1a06da50617fe28fc5e6e98dba1663affb68))
* pane notes export/import, and a digits-only path in the drift probe ([#449](https://github.com/AraneaDev/knossos/issues/449)) ([c6a3666](https://github.com/AraneaDev/knossos/commit/c6a366688fa969cb80e2f22d430864d324acdca5))
* **pane:** allow and scan a new project from the pane ([#400](https://github.com/AraneaDev/knossos/issues/400)) ([be2b884](https://github.com/AraneaDev/knossos/commit/be2b8844681535dae1f2e75bda8a0bca0fa6e409))
* put project_id in every suggested next step ([#315](https://github.com/AraneaDev/knossos/issues/315)) ([2f13ef8](https://github.com/AraneaDev/knossos/commit/2f13ef8e08beb7205b797ba5fac58e6596646f90))
* **python:** resolve a suffixless script's own declarations ([5942e0b](https://github.com/AraneaDev/knossos/commit/5942e0b60062f2368bef4078f3e6883caf95739e))
* **python:** type a receiver by a return annotation, a model manager lookup and a with target ([#269](https://github.com/AraneaDev/knossos/issues/269)) ([882bf17](https://github.com/AraneaDev/knossos/commit/882bf1731a99f184ae94ba430a9aff38397c11f0))
* **query:** demote methods of object literals handed to unseen code ([#119](https://github.com/AraneaDev/knossos/issues/119)) ([16206d9](https://github.com/AraneaDev/knossos/commit/16206d9036ca35ae531249035cf6b560e0a9dcb1))
* **query:** find dead-code candidates over the whole project ([#117](https://github.com/AraneaDev/knossos/issues/117)) ([95c14d9](https://github.com/AraneaDev/knossos/commit/95c14d9db8f605b0be3fc3e16ebedc122db7c855))
* raise the query edge cap and check every cycle a change touches ([#329](https://github.com/AraneaDev/knossos/issues/329)) ([1f89979](https://github.com/AraneaDev/knossos/commit/1f89979597681e0cce60ec7585d907c6d258b8f0))
* raise the snapshot byte cap above what the row cap allows ([#268](https://github.com/AraneaDev/knossos/issues/268)) ([d78f84e](https://github.com/AraneaDev/knossos/commit/d78f84ed257e8041dcc6f5f75e2dfb72a1625a66))
* read a class property holding a function as a method, so the calls in its body are its own ([#252](https://github.com/AraneaDev/knossos/issues/252)) ([0ae8f71](https://github.com/AraneaDev/knossos/commit/0ae8f718c1126c57bce9f5e5a4433ff104941da3))
* read a name a Python function binds as its own local ([#188](https://github.com/AraneaDev/knossos/issues/188)) ([789881b](https://github.com/AraneaDev/knossos/commit/789881bb0bf6fe6bccf2d7b628818e334076947d))
* read the webpack config a package script names, and the base config it requires ([#239](https://github.com/AraneaDev/knossos/issues/239)) ([1e6f9f5](https://github.com/AraneaDev/knossos/commit/1e6f9f543661b1f94572eb97d8bab4a2ce7d3ba2))
* read Vue, Svelte and Astro components, and the false positives dogfooding found ([#113](https://github.com/AraneaDev/knossos/issues/113)) ([867294b](https://github.com/AraneaDev/knossos/commit/867294be42c4c209cb861f3f3a40ec1ba1f29179))
* read whole-tree git listings under a 64 MB ceiling and warn when the scanned tree cannot be listed ([#473](https://github.com/AraneaDev/knossos/issues/473)) ([f113977](https://github.com/AraneaDev/knossos/commit/f113977de005b99ef5914d13acd7be4d0d9047e2))
* rebuild the runtime image when its source changed ([#306](https://github.com/AraneaDev/knossos/issues/306)) ([ed52714](https://github.com/AraneaDev/knossos/commit/ed5271455b04bfd89db84b2c1b5e4d29e3d0cdb8))
* recompute trend figures when SharedNodeKinds changes ([#314](https://github.com/AraneaDev/knossos/issues/314)) ([b2cc7d1](https://github.com/AraneaDev/knossos/commit/b2cc7d110dfe9721d1257909b146762660676cca))
* refuse invalid budgets, and plant a violation for every numeric floor and the gate baseline ([#366](https://github.com/AraneaDev/knossos/issues/366)) ([391ea30](https://github.com/AraneaDev/knossos/commit/391ea306b2abbe10aeaaa357c76a119d2064f98e))
* replace a worker whose code changed since it started ([#275](https://github.com/AraneaDev/knossos/issues/275)) ([5230a12](https://github.com/AraneaDev/knossos/commit/5230a12147f011256b5e0a2442fad2ddb425d9a9))
* report TypeScript facts the code actually declares ([#170](https://github.com/AraneaDev/knossos/issues/170)) ([70e1675](https://github.com/AraneaDev/knossos/commit/70e167504564a2a5028547e99242b1577d12f59c))
* resolve a call through a child module's re-export to the function it names ([#478](https://github.com/AraneaDev/knossos/issues/478)) ([e6498ba](https://github.com/AraneaDev/knossos/commit/e6498bae367e17945ffbd14a3acd49afcdfcb892))
* resolve Rust glob imports and function-body use statements ([#207](https://github.com/AraneaDev/knossos/issues/207)) ([5265567](https://github.com/AraneaDev/knossos/commit/5265567ff0d9d3e54c864456e0f00ae2420abfd4))
* resolve Rust receivers and re-exports across files ([#204](https://github.com/AraneaDev/knossos/issues/204)) ([7e89a52](https://github.com/AraneaDev/knossos/commit/7e89a526797958006329981f92be121b344c88b9))
* resolve the Rust false positives found scanning theseus, and the Argos-MCP follow-ups ([#453](https://github.com/AraneaDev/knossos/issues/453)) ([db718d0](https://github.com/AraneaDev/knossos/commit/db718d0420e918232949d2ce48523551c1610708))
* **rust:** type a call on a function's result, and a receiver typed by an alias ([#270](https://github.com/AraneaDev/knossos/issues/270)) ([964a894](https://github.com/AraneaDev/knossos/commit/964a8941611be2b41a20b9c16578fd759d692245))
* say what was silent: unknown migrations and a timed-out brief ([#332](https://github.com/AraneaDev/knossos/issues/332)) ([d4995f0](https://github.com/AraneaDev/knossos/commit/d4995f0f81c88640bf0ff19736f07f7cc0ae499b))
* say why the session brief came out empty ([#285](https://github.com/AraneaDev/knossos/issues/285)) ([1ffb1a4](https://github.com/AraneaDev/knossos/commit/1ffb1a4e9ba45ad970c1e6e0e6b5e300ba4699c6))
* **scan:** address review findings on the worker diagnostics and root guard ([4528e1c](https://github.com/AraneaDev/knossos/commit/4528e1cb4b267977e6b20a1796d97621e810d05f))
* **scan:** let a dependency's own layout govern below node_modules ([5b9de11](https://github.com/AraneaDev/knossos/commit/5b9de1194ea823673276e65052039b1c73b9ae11))
* **scan:** raise the TypeScript worker's default heap to 2048 MB ([8072100](https://github.com/AraneaDev/knossos/commit/80721005692f2ff466edbbe6609cef160bc8ab67))
* **scan:** say on the summary line when a language degraded ([c42845d](https://github.com/AraneaDev/knossos/commit/c42845d0174427e59f3ef80db02380631af806af))
* **scan:** unblock scanning a project whose dependencies ship types under dist/ ([952f5da](https://github.com/AraneaDev/knossos/commit/952f5daf797809fbbd4141207dbaf35b3ac05334))
* scope git to nested projects and let watch converge or stop ([#180](https://github.com/AraneaDev/knossos/issues/180)) ([6b25570](https://github.com/AraneaDev/knossos/commit/6b25570a082a5c18939829c3532c5c585f4234fc))
* scroll a field and the note's question into view before they take the keys ([#351](https://github.com/AraneaDev/knossos/issues/351)) ([f137ddb](https://github.com/AraneaDev/knossos/commit/f137ddb53608479c3cc2dc2a2d4e6e430d63c45f))
* send a request without parameters as an object, so workers answer shutdown ([#486](https://github.com/AraneaDev/knossos/issues/486)) ([9bd0855](https://github.com/AraneaDev/knossos/commit/9bd08558d17bf1babad291fcbccd19a9fd7abab4))
* send the pane's token only to a server that proved it is this project's ([#513](https://github.com/AraneaDev/knossos/issues/513)) ([4f417e3](https://github.com/AraneaDev/knossos/commit/4f417e38d6409da9c87c3c4c26e9598d86008591))
* set the core's memory limit instead of inheriting the host's ([#154](https://github.com/AraneaDev/knossos/issues/154)) ([5bed1ec](https://github.com/AraneaDev/knossos/commit/5bed1ec10a7e3cdbb8f03d3916acca021b69deb5))
* show a scan another process runs, and stop reporting reached code as dead or untested ([#246](https://github.com/AraneaDev/knossos/issues/246)) ([d3e1893](https://github.com/AraneaDev/knossos/commit/d3e18939b23b12169ee4b43a6510b4fe3040c444))
* show a spinner while the pane reads the graph, not an error during a cold start ([#359](https://github.com/AraneaDev/knossos/issues/359)) ([2b70014](https://github.com/AraneaDev/knossos/commit/2b70014de157ba9c0c33c407dfd91fd5c0f1bf86))
* show the pane's key list in place of the tab, so nothing drawn later pushes it out of view ([#222](https://github.com/AraneaDev/knossos/issues/222)) ([2137359](https://github.com/AraneaDev/knossos/commit/21373599cbe328f52e12ba1eb7872360bf42e409))
* stop the blast radius and test reach calling tested code untested ([#218](https://github.com/AraneaDev/knossos/issues/218)) ([2d9204e](https://github.com/AraneaDev/knossos/commit/2d9204e25822381e7de204b50494662f63eb51dc))
* stop tracking a node_modules symlink and ignore it in any form ([#165](https://github.com/AraneaDev/knossos/issues/165)) ([833161b](https://github.com/AraneaDev/knossos/commit/833161b0e54b0f970393c64a216da1a439e5657a))
* take a note in the footer, where a long detail cannot scroll it away ([#352](https://github.com/AraneaDev/knossos/issues/352)) ([5428139](https://github.com/AraneaDev/knossos/commit/54281393b007f5e8921069a00d2709706cf9750a))
* take over a scan lease whose process is gone ([#233](https://github.com/AraneaDev/knossos/issues/233)) ([23e8f76](https://github.com/AraneaDev/knossos/commit/23e8f763c859d5ebc9b31e86fe8ca421cfb90e7b))
* take the no-change shortcut on projects with boundaries in knossos.json ([#445](https://github.com/AraneaDev/knossos/issues/445)) ([a2f62ba](https://github.com/AraneaDev/knossos/commit/a2f62ba00fe1e736493143938f75b75e03fcceb2))
* take the terminal's background when it answers late, and shoot the last three screenshots again ([#517](https://github.com/AraneaDev/knossos/issues/517)) ([916ded7](https://github.com/AraneaDev/knossos/commit/916ded77389e60ced223bee1ddf98fcf9a70e776))
* test-fidelity gap sweep before Momus/Nemesis retire ([#534](https://github.com/AraneaDev/knossos/issues/534)) ([79bb8ab](https://github.com/AraneaDev/knossos/commit/79bb8abf7a8ba05fcc2f84ff35eb50933d54a3f3))
* **test-fidelity:** close the gaps a self-audit found in Python, PHP and TypeScript ([#543](https://github.com/AraneaDev/knossos/issues/543)) ([d6e4faf](https://github.com/AraneaDev/knossos/commit/d6e4faf12374dfadfca3a8d343f99d452bd8b52a))
* **test-fidelity:** close the gaps the Momus/Nemesis side-by-side found ([#536](https://github.com/AraneaDev/knossos/issues/536)) ([0aa850b](https://github.com/AraneaDev/knossos/commit/0aa850b5c0a4642cc6dcc3fe494e3c9285eefca5))
* **test-fidelity:** count every class a PHP test names; one dependency per Python package import ([#545](https://github.com/AraneaDev/knossos/issues/545)) ([9995228](https://github.com/AraneaDev/knossos/commit/99952289975e142b79cce857fe6eb6969a83ab2f))
* the Python scanner follows a visitor's dispatch, a test's path-loaded fixture and a class's __init__ ([#348](https://github.com/AraneaDev/knossos/issues/348)) ([c26af05](https://github.com/AraneaDev/knossos/commit/c26af053669e3892f27ff566e570407e97d7cc86))
* the remaining false positives from the dead-code sample ([#129](https://github.com/AraneaDev/knossos/issues/129)) ([32c31b3](https://github.com/AraneaDev/knossos/commit/32c31b337b256bbe671b66c2e51edaa9f4c23b9c))
* three correctness bugs from an outside performance report ([#410](https://github.com/AraneaDev/knossos/issues/410)) ([e4d34ee](https://github.com/AraneaDev/knossos/commit/e4d34ee1aa8da06b711c17c3cf0997f6bfb7f806))
* **tools:** retry a rate-limited link and warn rather than fail on a persistent 429 ([#138](https://github.com/AraneaDev/knossos/issues/138)) ([aa003f5](https://github.com/AraneaDev/knossos/commit/aa003f56fffad0dce60cb13763458df3b1278ebb))
* treat Python imports under TYPE_CHECKING as type-only ([#197](https://github.com/AraneaDev/knossos/issues/197)) ([87d619e](https://github.com/AraneaDev/knossos/commit/87d619ee0bd72f866b492d96a5c8f843cf2afc88))
* trim notes after evidence and legends, not with them ([#326](https://github.com/AraneaDev/knossos/issues/326)) ([edfc290](https://github.com/AraneaDev/knossos/commit/edfc290cee4d33ac85eef8eda3dbbe5021864b62))
* type a loop over a property documented as a list, and a copy of a typed variable ([#296](https://github.com/AraneaDev/knossos/issues/296)) ([3180ff9](https://github.com/AraneaDev/knossos/commit/3180ff9e5ad8951ff87a72cfea692f1bcbe215a5))
* type a PHP variable assigned from a typed property ([#203](https://github.com/AraneaDev/knossos/issues/203)) ([71e4ba6](https://github.com/AraneaDev/knossos/commit/71e4ba6e4531333e7c58659cd6d16d577078b50e))
* type Python receivers held as optional collaborators ([#202](https://github.com/AraneaDev/knossos/issues/202)) ([e9c0423](https://github.com/AraneaDev/knossos/commit/e9c0423ed9fca583ffe00667a623d4cde468c936))
* type Rust receivers across cfg alternatives, block globs and Option chains, and leave untyped-only dead-code candidates out ([#465](https://github.com/AraneaDev/knossos/issues/465)) ([40a5607](https://github.com/AraneaDev/knossos/commit/40a56079cab65db1ae082dd2dba8cc4d9c717e18))
* type Rust receivers through returns, patterns and bounds, and rank untyped-only dead-code candidates last ([#461](https://github.com/AraneaDev/knossos/issues/461)) ([d4ac828](https://github.com/AraneaDev/knossos/commit/d4ac828a29bcfea1c51de69ad52af19535eef7f3))
* type the receivers behind Knossos's own dead-code candidates ([#187](https://github.com/AraneaDev/knossos/issues/187)) ([b7069c3](https://github.com/AraneaDev/knossos/commit/b7069c3a8833448cbd8879254e836661f06cce9c))
* type the variable of a catch by the class it catches, so calls on a caught exception resolve ([#236](https://github.com/AraneaDev/knossos/issues/236)) ([c0f1a9a](https://github.com/AraneaDev/knossos/commit/c0f1a9aeee807bb3e8d1a05ec634f369fb54e7e7))
* **typescript:** count a table lookup as a reference to the functions it can reach ([#370](https://github.com/AraneaDev/knossos/issues/370)) ([0ae90da](https://github.com/AraneaDev/knossos/commit/0ae90dae9d402911cb79fed5c3aeadbe6b409822))
* **typescript:** hold functions written as IIFEs, wrapped properties and literal properties ([#267](https://github.com/AraneaDev/knossos/issues/267)) ([488fc16](https://github.com/AraneaDev/knossos/commit/488fc1617fb7217916472881d370fb06c1db5984))
* unregister from Claude Code before stopping containers in uninstall.sh ([#522](https://github.com/AraneaDev/knossos/issues/522)) ([d4716fa](https://github.com/AraneaDev/knossos/commit/d4716faf429f4de14c985af1d3a77d02aae99be3))
* **web:** scroll the pane's lists with a finger on touch screens ([#432](https://github.com/AraneaDev/knossos/issues/432)) ([4d2985a](https://github.com/AraneaDev/knossos/commit/4d2985aae98b47e4ddd9de0869f997900db39b97))
* **worker:** keep a worker's dying words past the request it died in ([1f486d9](https://github.com/AraneaDev/knossos/commit/1f486d90f1af95c4e50cb20c78f4a60859c42e0d))
* **worker:** report what a worker printed before it died ([8d5e125](https://github.com/AraneaDev/knossos/commit/8d5e1254e5881aa75a7a10cf66b09061bfc0ab18))
* **workers:** attribute a uses_hook edge to vue or react by what the hook's file imports ([#412](https://github.com/AraneaDev/knossos/issues/412)) ([c909c4d](https://github.com/AraneaDev/knossos/commit/c909c4d87db61d77562c37aa1ac8c13574988b04))
* **worker:** say when a worker was killed rather than reporting exit -1 ([68e62ab](https://github.com/AraneaDev/knossos/commit/68e62ab19e6be7df3570f724a6cd7c22861aff54))
* **workers:** treat a super call of a method's own name as an override ([#403](https://github.com/AraneaDev/knossos/issues/403)) ([8c225b8](https://github.com/AraneaDev/knossos/commit/8c225b8a2ad92c78d88025b550ea3f56d715047d))
* **workers:** type a Rust binding by the return type of a function the file declares ([#408](https://github.com/AraneaDev/knossos/issues/408)) ([eab5c8e](https://github.com/AraneaDev/knossos/commit/eab5c8e3886306e61248829c79c6fda36cc77c6c))


### Performance

* build the dependency-cycle graph without a nested array per edge ([#424](https://github.com/AraneaDev/knossos/issues/424)) ([4b601f0](https://github.com/AraneaDev/knossos/commit/4b601f0769f4f973f526d9a3186341939d79f96d))
* check a scan's foreign keys over its own project and prune large tables by primary key ([#474](https://github.com/AraneaDev/knossos/issues/474)) ([bfc46ae](https://github.com/AraneaDev/knossos/commit/bfc46ae23a83a683baebf6d8c1c6a75b0095f7ad))
* count a diagram's degrees from the endpoint indexes when every confidence is admitted ([#430](https://github.com/AraneaDev/knossos/issues/430)) ([ec5e90f](https://github.com/AraneaDev/knossos/commit/ec5e90f8942bc2cf966e0795e545c1e47aa155a0))
* count hub degrees and read boundary memberships from indexes alone ([#422](https://github.com/AraneaDev/knossos/issues/422)) ([da43cdc](https://github.com/AraneaDev/knossos/commit/da43cdc7bfbacdee8ddc23da44d1bad1fbb5b02f))
* cut the text every MCP tool definition carries, so the tool list costs a quarter less context per turn ([#254](https://github.com/AraneaDev/knossos/issues/254)) ([c7ad1cd](https://github.com/AraneaDev/knossos/commit/c7ad1cd18e618d43bbf2a23af615b13360745be1))
* decode a node's attributes once and look up convention roles by key in dead-code classification ([#416](https://github.com/AraneaDev/knossos/issues/416)) ([7940f52](https://github.com/AraneaDev/knossos/commit/7940f52ceb5404daff8475a62674b351276ce6f5))
* leave nodes, edges, classifications and memberships on the scan that wrote them ([#477](https://github.com/AraneaDev/knossos/issues/477)) ([03ac2db](https://github.com/AraneaDev/knossos/commit/03ac2db03bdde74fd05a3b570a79d0e6ecf37ed9))
* let a query-time knossos.json edit reuse every cached file ([#302](https://github.com/AraneaDev/knossos/issues/302)) ([b6bc3fc](https://github.com/AraneaDev/knossos/commit/b6bc3fc17f64e95eedc719476b716cf4b2989a6c))
* rank and cut the file fan-in before reading its dependents' boundaries ([#221](https://github.com/AraneaDev/knossos/issues/221)) ([2e46345](https://github.com/AraneaDev/knossos/commit/2e4634502e4b770e44502e71f441f02c4eb2aa3f))
* read degrees and boundaries only for the nodes that stay dead-code candidates ([#418](https://github.com/AraneaDev/knossos/issues/418)) ([6305b56](https://github.com/AraneaDev/knossos/commit/6305b5652a13aa3eaf20fee08aa6f15f22d94c58))
* read file_context's edges and nodes from the file out, not from the whole project ([#426](https://github.com/AraneaDev/knossos/issues/426)) ([82530b3](https://github.com/AraneaDev/knossos/commit/82530b3b639e6f1ac61af8bc2f8923a04ac5d20d))
* read whole-project edges in source order and seek the untested walk by source ([#429](https://github.com/AraneaDev/knossos/issues/429)) ([eb8de19](https://github.com/AraneaDev/knossos/commit/eb8de1917a5ec2081a1de663df09021c71e24a5c))
* **scan:** release the program cache once a request outgrows it ([367c973](https://github.com/AraneaDev/knossos/commit/367c9734a0d297712432d652ee00550368b42fae))
* seek a node's edges once, not once per kind, in the dead-code candidate search ([#414](https://github.com/AraneaDev/knossos/issues/414)) ([7945d6a](https://github.com/AraneaDev/knossos/commit/7945d6acd60cfb14a53977cc394c5146bb09f8be))
* seek the members, top dependents and member-seeded edges changed_files_impact reads ([#427](https://github.com/AraneaDev/knossos/issues/427)) ([f3bff69](https://github.com/AraneaDev/knossos/commit/f3bff6971cf7328e019e501f5b4c7e02fb8582a6))
* state each read once in the TypeScript worker's reply ([#487](https://github.com/AraneaDev/knossos/issues/487)) ([e4962e0](https://github.com/AraneaDev/knossos/commit/e4962e083bff439ebbe366776f8bb09242c9b60f))
* stop the TypeScript worker re-walking the compiler's shared lookup lists for every file ([#485](https://github.com/AraneaDev/knossos/issues/485)) ([d03462a](https://github.com/AraneaDev/knossos/commit/d03462a11dbc0c66c0f4b72d8c603dc1c6dfbdaf))
* store a snapshot's gzip bytes as a BLOB instead of base64 text ([#476](https://github.com/AraneaDev/knossos/issues/476)) ([ad9c010](https://github.com/AraneaDev/knossos/commit/ad9c010e38d694f087e51d64836d146d92247640))


### Refactoring

* answer the pane's rings, routes and finder with the core queries ([#336](https://github.com/AraneaDev/knossos/issues/336)) ([efe5244](https://github.com/AraneaDev/knossos/commit/efe5244a0c6e29e950638c901457c6bad227a66b))
* break the namespace cycles in src and wire the query services outside the facade ([#200](https://github.com/AraneaDev/knossos/issues/200)) ([c0f274f](https://github.com/AraneaDev/knossos/commit/c0f274f38b116795446a1a14120ba82ddd90ecbf))
* deduplicate tool bindings, edge collapse and shared helpers ([#389](https://github.com/AraneaDev/knossos/issues/389)) ([3d7f88f](https://github.com/AraneaDev/knossos/commit/3d7f88f2fde97f389a4fbd1b73abef718497d12c))
* **discovery:** read enrichers.json only through load() ([#379](https://github.com/AraneaDev/knossos/issues/379)) ([c5f4811](https://github.com/AraneaDev/knossos/commit/c5f481188d0b5efec82d420d1edbcd66cab0fee7))
* extract the MCP dispatcher from the stdio server ([#194](https://github.com/AraneaDev/knossos/issues/194)) ([652faf2](https://github.com/AraneaDev/knossos/commit/652faf20d8dc80222959613459c55f354ec7d436))
* move the scan ledger and scan target into Scan ([#206](https://github.com/AraneaDev/knossos/issues/206)) ([303f3f5](https://github.com/AraneaDev/knossos/commit/303f3f5873a2602c72e973dae8ac0f224d6bdf2e))
* remove three items Knossos reports dead in its own code ([#463](https://github.com/AraneaDev/knossos/issues/463)) ([a0bd75f](https://github.com/AraneaDev/knossos/commit/a0bd75fa570ed728713aa78acad8e82e6ebc8cb7))
* second decompose pass with migration lock, CommonJS inference and one error-code table ([#388](https://github.com/AraneaDev/knossos/issues/388)) ([4bd4917](https://github.com/AraneaDev/knossos/commit/4bd491765d51185cd73d0316c539533e7c39d471))
* split ProjectDiscoverer into a walker, readers and resolvers ([#185](https://github.com/AraneaDev/knossos/issues/185)) ([ad0840f](https://github.com/AraneaDev/knossos/commit/ad0840fbe5e558ab63a01683b0c1e5c09c0707a2))
* split the complexity hotspots (TS collector, PHP FactCollector, ShellManifest) and fold duplicates ([#554](https://github.com/AraneaDev/knossos/issues/554)) ([75e9d35](https://github.com/AraneaDev/knossos/commit/75e9d3564377dd18748f9dc61bccc05cb2d293c9))
* split the dead-code inheritance graph, diagram export, tree walk and annotation writes ([#199](https://github.com/AraneaDev/knossos/issues/199)) ([24c54cd](https://github.com/AraneaDev/knossos/commit/24c54cd2cd3524846419a5f1a293189389ace786))
* split the PHP worker's fact collector ([#196](https://github.com/AraneaDev/knossos/issues/196)) ([9d490ac](https://github.com/AraneaDev/knossos/commit/9d490ac13c8cdedd824dbb520e067dc8b4ab65c1))
* split the Python worker into a package ([#192](https://github.com/AraneaDev/knossos/issues/192)) ([ccab5bd](https://github.com/AraneaDev/knossos/commit/ccab5bdbfda63b006757e65ba666c73b8dcdca98))
* split the reconciler, read-set invalidator and scan request building ([#198](https://github.com/AraneaDev/knossos/issues/198)) ([fe897b1](https://github.com/AraneaDev/knossos/commit/fe897b15dbf33d2fe9d8e3477b752787ac313fc2))
* split the Rust worker's visitor and server into modules ([#191](https://github.com/AraneaDev/knossos/issues/191)) ([5d3ae75](https://github.com/AraneaDev/knossos/commit/5d3ae755dc49fd8fb75b7ad8a66b60a3c8b0e36a))
* split the topology and catalog query services ([#189](https://github.com/AraneaDev/knossos/issues/189)) ([a550468](https://github.com/AraneaDev/knossos/commit/a55046857493a9e4d4ffef9037097ce1278ced96))
* split the TypeScript scanner into modules ([#190](https://github.com/AraneaDev/knossos/issues/190)) ([8bee6f4](https://github.com/AraneaDev/knossos/commit/8bee6f406313026c6bef482945f30ffb344c74aa))
* **test-fidelity:** drop TestFidelityAnalysis::analyze, a test-only wrapper of report() ([#547](https://github.com/AraneaDev/knossos/issues/547)) ([159450c](https://github.com/AraneaDev/knossos/commit/159450cda7a590a159aa921a6c0277478b12ee00))

## [0.54.0](https://github.com/AraneaDev/knossos/compare/v0.53.1...v0.54.0) (2026-12-01)


### Features

* one cycle definition for the gate and dependency_cycles with named new cycles; fix a Rust worker stack overflow on glob re-exports; type PHP foreach destructuring ([#560](https://github.com/AraneaDev/knossos/issues/560)) ([270fe40](https://github.com/AraneaDev/knossos/commit/270fe40524c91d856d2f5a394d9b3f323ea023fb))

## [0.53.1](https://github.com/AraneaDev/knossos/compare/v0.53.0...v0.53.1) (2026-12-01)


### Fixes

* credit magic methods, declarations, object literals and entry points in untested_code; type more Rust and PHP receivers; split three hotspots ([#558](https://github.com/AraneaDev/knossos/issues/558)) ([ec6918e](https://github.com/AraneaDev/knossos/commit/ec6918e20bf7a9d9489eedfb293cbf5aca6e3da9))

## [0.53.0](https://github.com/AraneaDev/knossos/compare/v0.52.7...v0.53.0) (2026-11-30)


### Features

* type PHP receivers from docblock lists and nullsafe calls; link trait implementations; split capped files and the Python collector ([#556](https://github.com/AraneaDev/knossos/issues/556)) ([ffe3867](https://github.com/AraneaDev/knossos/commit/ffe3867767e22b92190de689567994c01dfdec54))

## [0.52.7](https://github.com/AraneaDev/knossos/compare/v0.52.6...v0.52.7) (2026-11-30)


### Refactoring

* split the complexity hotspots (TS collector, PHP FactCollector, ShellManifest) and fold duplicates ([#554](https://github.com/AraneaDev/knossos/issues/554)) ([75e9d35](https://github.com/AraneaDev/knossos/commit/75e9d3564377dd18748f9dc61bccc05cb2d293c9))

## [0.52.6](https://github.com/AraneaDev/knossos/compare/v0.52.5...v0.52.6) (2026-11-30)


### Fixes

* open items after 0.52.5 (AnalysisHash layering, impact through Rust trait hooks, continued shell echo) ([#552](https://github.com/AraneaDev/knossos/issues/552)) ([6b6c65a](https://github.com/AraneaDev/knossos/commit/6b6c65ab750770d928e2b3dbe5162bdfd13ae512))

## [0.52.5](https://github.com/AraneaDev/knossos/compare/v0.52.4...v0.52.5) (2026-11-30)


### Fixes

* detection follow-ups (shell tests in impact, trait hooks in test reach, core-rule rebuilds, TS const scope, printed shell text, slug marks) ([#550](https://github.com/AraneaDev/knossos/issues/550)) ([5f473c2](https://github.com/AraneaDev/knossos/commit/5f473c2ce9615a45e96b39a2f0125f6ab0a48f6f))

## [0.52.4](https://github.com/AraneaDev/knossos/compare/v0.52.3...v0.52.4) (2026-11-30)


### Fixes

* make untested_code see the tests it missed (launch helpers, prefixes, shell vars, Rust visitors, spec roots) ([#549](https://github.com/AraneaDev/knossos/issues/549)) ([5d5ff4c](https://github.com/AraneaDev/knossos/commit/5d5ff4c81f8eb270dbb80c9a7f14aa351072483e))


### Refactoring

* **test-fidelity:** drop TestFidelityAnalysis::analyze, a test-only wrapper of report() ([#547](https://github.com/AraneaDev/knossos/issues/547)) ([159450c](https://github.com/AraneaDev/knossos/commit/159450cda7a590a159aa921a6c0277478b12ee00))

## [0.52.3](https://github.com/AraneaDev/knossos/compare/v0.52.2...v0.52.3) (2026-11-29)


### Fixes

* **test-fidelity:** count every class a PHP test names; one dependency per Python package import ([#545](https://github.com/AraneaDev/knossos/issues/545)) ([9995228](https://github.com/AraneaDev/knossos/commit/99952289975e142b79cce857fe6eb6969a83ab2f))

## [0.52.2](https://github.com/AraneaDev/knossos/compare/v0.52.1...v0.52.2) (2026-11-29)


### Fixes

* **test-fidelity:** close the gaps a self-audit found in Python, PHP and TypeScript ([#543](https://github.com/AraneaDev/knossos/issues/543)) ([d6e4faf](https://github.com/AraneaDev/knossos/commit/d6e4faf12374dfadfca3a8d343f99d452bd8b52a))

## [0.52.1](https://github.com/AraneaDev/knossos/compare/v0.52.0...v0.52.1) (2026-11-29)


### Fixes

* **discovery:** exclude Claude Code's .claude/worktrees; drop an unused method ([#541](https://github.com/AraneaDev/knossos/issues/541)) ([3e28975](https://github.com/AraneaDev/knossos/commit/3e28975161a2fd3182754777b3bc5f0129a4fb44))

## [0.52.0](https://github.com/AraneaDev/knossos/compare/v0.51.0...v0.52.0) (2026-11-29)


### Features

* **pane:** stay truthful without a live watcher ([#539](https://github.com/AraneaDev/knossos/issues/539)) ([b29cedc](https://github.com/AraneaDev/knossos/commit/b29cedc7cc1bc3ad9ab723cd39afa0775d342101))

## [0.51.0](https://github.com/AraneaDev/knossos/compare/v0.50.1...v0.51.0) (2026-11-29)


### Features

* on-request test fidelity tools (phase 6) ([#533](https://github.com/AraneaDev/knossos/issues/533)) ([1bbc9be](https://github.com/AraneaDev/knossos/commit/1bbc9bea7e64aa5f9c8f3a5d53438650142f880b))
* require FFI for native installs, with a portable FFI opener ([#538](https://github.com/AraneaDev/knossos/issues/538)) ([2dc0bb2](https://github.com/AraneaDev/knossos/commit/2dc0bb2bdc3b052d165ead2f7e35fd552635c8e7))
* Rust test fidelity (phase 5) ([#532](https://github.com/AraneaDev/knossos/issues/532)) ([2eec83c](https://github.com/AraneaDev/knossos/commit/2eec83c7d2cc6bc13e8cdb48ff196ccc5d1f25a1))
* surface test-fidelity findings in the gate, dashboard, brief and mod ([#529](https://github.com/AraneaDev/knossos/issues/529)) ([fbd9357](https://github.com/AraneaDev/knossos/commit/fbd9357728063c1354b3d07270454955218d6232))
* test fidelity for TypeScript (Momus/Nemesis checks in Knossos, phase 1) ([#528](https://github.com/AraneaDev/knossos/issues/528)) ([d9d7903](https://github.com/AraneaDev/knossos/commit/d9d7903dc2e34c00a0eea1b6347b3271b2838cef))
* **test-fidelity:** PHP test facts and rules (phase 3) ([#530](https://github.com/AraneaDev/knossos/issues/530)) ([1715bbb](https://github.com/AraneaDev/knossos/commit/1715bbbe9440d9757f49fc8d5df469814d56cb1a))
* **test-fidelity:** Python test facts and rules (phase 4) ([#531](https://github.com/AraneaDev/knossos/issues/531)) ([70ab712](https://github.com/AraneaDev/knossos/commit/70ab7128bf032bf9bf0e71e69e976ed7fe64b162))


### Fixes

* test-fidelity gap sweep before Momus/Nemesis retire ([#534](https://github.com/AraneaDev/knossos/issues/534)) ([79bb8ab](https://github.com/AraneaDev/knossos/commit/79bb8abf7a8ba05fcc2f84ff35eb50933d54a3f3))
* **test-fidelity:** close the gaps the Momus/Nemesis side-by-side found ([#536](https://github.com/AraneaDev/knossos/issues/536)) ([0aa850b](https://github.com/AraneaDev/knossos/commit/0aa850b5c0a4642cc6dcc3fe494e3c9285eefca5))

## [0.50.1](https://github.com/AraneaDev/knossos/compare/v0.50.0...v0.50.1) (2026-11-16)


### Fixes

* unregister from Claude Code before stopping containers in uninstall.sh ([#522](https://github.com/AraneaDev/knossos/issues/522)) ([d4716fa](https://github.com/AraneaDev/knossos/commit/d4716faf429f4de14c985af1d3a77d02aae99be3))

## [0.50.0](https://github.com/AraneaDev/knossos/compare/v0.49.2...v0.50.0) (2026-11-16)


### Features

* add uninstall.sh, and rehearse the install lifecycle with Theseus ([#519](https://github.com/AraneaDev/knossos/issues/519)) ([115f3c0](https://github.com/AraneaDev/knossos/commit/115f3c02f3a194f81f6286920a08cce975350a51))

## [0.49.2](https://github.com/AraneaDev/knossos/compare/v0.49.1...v0.49.2) (2026-11-15)


### Fixes

* send the pane's token only to a server that proved it is this project's ([#513](https://github.com/AraneaDev/knossos/issues/513)) ([4f417e3](https://github.com/AraneaDev/knossos/commit/4f417e38d6409da9c87c3c4c26e9598d86008591))
* take the terminal's background when it answers late, and shoot the last three screenshots again ([#517](https://github.com/AraneaDev/knossos/issues/517)) ([916ded7](https://github.com/AraneaDev/knossos/commit/916ded77389e60ced223bee1ddf98fcf9a70e776))

## [0.49.1](https://github.com/AraneaDev/knossos/compare/v0.49.0...v0.49.1) (2026-11-15)


### Fixes

* keep two panes of one project on one server when theirs dies ([#508](https://github.com/AraneaDev/knossos/issues/508)) ([b6c6c00](https://github.com/AraneaDev/knossos/commit/b6c6c009868749f2c961bf0151a2b81c9e50147d))
* let a pane or tab that was away find its project's server again ([#510](https://github.com/AraneaDev/knossos/issues/510)) ([236c07a](https://github.com/AraneaDev/knossos/commit/236c07a2dc6202e5a0c8c9690478db2de20dda93))

## [0.49.0](https://github.com/AraneaDev/knossos/compare/v0.48.0...v0.49.0) (2026-11-15)


### Features

* one spacing and wording system for the pane ([#501](https://github.com/AraneaDev/knossos/issues/501)) ([9502ea8](https://github.com/AraneaDev/knossos/commit/9502ea8f61e06d48be3542fca992aa11bb9023c4))
* run Knossos from a container image with --mode=container ([#499](https://github.com/AraneaDev/knossos/issues/499)) ([7d2e684](https://github.com/AraneaDev/knossos/commit/7d2e684d41f0d7a68ee70d1a69a57883e63608c9))


### Fixes

* count inferred boundaries beside declared ones in the pane ([#506](https://github.com/AraneaDev/knossos/issues/506)) ([330f385](https://github.com/AraneaDev/knossos/commit/330f38500c00af8caabb71006d7c9b713542f72b))

## [0.48.0](https://github.com/AraneaDev/knossos/compare/v0.47.0...v0.48.0) (2026-11-14)


### Features

* install and update Knossos from a release ([#497](https://github.com/AraneaDev/knossos/issues/497)) ([2cf3402](https://github.com/AraneaDev/knossos/commit/2cf34023b295eb9a46220c2afe167e33a043c181))

## [0.47.0](https://github.com/AraneaDev/knossos/compare/v0.46.0...v0.47.0) (2026-11-14)


### Features

* answer a function with the line to call it by ([#494](https://github.com/AraneaDev/knossos/issues/494)) ([fa6af0f](https://github.com/AraneaDev/knossos/commit/fa6af0fdf71f4bcdc071534bdd03b8c1cf26c92a))
* put the signature of a PHP function on its node ([#492](https://github.com/AraneaDev/knossos/issues/492)) ([5f335e7](https://github.com/AraneaDev/knossos/commit/5f335e75e5c877f83fd2db02522ef6d3f4caff1e))
* put the signature of a Python function on its node ([#493](https://github.com/AraneaDev/knossos/issues/493)) ([ef427ea](https://github.com/AraneaDev/knossos/commit/ef427ea7147a5be30004e85aa2b24b18a92e2cd3))
* put the signature of a Rust function on its node ([#495](https://github.com/AraneaDev/knossos/issues/495)) ([e0711d3](https://github.com/AraneaDev/knossos/commit/e0711d3fea38860012570fb01e57a833dd0a1cd2))
* put the signature of a TypeScript function on its node ([#490](https://github.com/AraneaDev/knossos/issues/490)) ([16acc3c](https://github.com/AraneaDev/knossos/commit/16acc3c630a4778d6ab1781f66919121b95dc887))
* record a class asked for with Angular's inject() as an injection ([#488](https://github.com/AraneaDev/knossos/issues/488)) ([7ca87da](https://github.com/AraneaDev/knossos/commit/7ca87dad8c0d3c72c9759e79a2ce2c812eee6d13))
* show how a function is called on its detail card in the pane ([#496](https://github.com/AraneaDev/knossos/issues/496)) ([d2d627c](https://github.com/AraneaDev/knossos/commit/d2d627c12e90b32729a4e98494b069274bd6650c))


### Fixes

* name a class from an uninstalled package by its import, not as unknown ([#489](https://github.com/AraneaDev/knossos/issues/489)) ([13a8cda](https://github.com/AraneaDev/knossos/commit/13a8cda08bf31c8976e40b3ec3562eb195d7dda6))

## [0.46.0](https://github.com/AraneaDev/knossos/compare/v0.45.0...v0.46.0) (2026-11-14)


### Features

* brief an agent on a new file from stored folder facts ([#481](https://github.com/AraneaDev/knossos/issues/481)) ([596ce9e](https://github.com/AraneaDev/knossos/commit/596ce9e5cbd0b005351ab6a13cdf580ffe9f67d1))
* tune the creation brief against a replay of real commits ([#484](https://github.com/AraneaDev/knossos/issues/484)) ([8480d96](https://github.com/AraneaDev/knossos/commit/8480d96b87766f6a53409bfb3e0307df836e7f71))


### Fixes

* send a request without parameters as an object, so workers answer shutdown ([#486](https://github.com/AraneaDev/knossos/issues/486)) ([9bd0855](https://github.com/AraneaDev/knossos/commit/9bd08558d17bf1babad291fcbccd19a9fd7abab4))


### Performance

* state each read once in the TypeScript worker's reply ([#487](https://github.com/AraneaDev/knossos/issues/487)) ([e4962e0](https://github.com/AraneaDev/knossos/commit/e4962e083bff439ebbe366776f8bb09242c9b60f))
* stop the TypeScript worker re-walking the compiler's shared lookup lists for every file ([#485](https://github.com/AraneaDev/knossos/issues/485)) ([d03462a](https://github.com/AraneaDev/knossos/commit/d03462a11dbc0c66c0f4b72d8c603dc1c6dfbdaf))

## [0.45.0](https://github.com/AraneaDev/knossos/compare/v0.44.7...v0.45.0) (2026-11-13)


### Features

* warn in the scan result when a worker binary was not built from the checked-out source ([#479](https://github.com/AraneaDev/knossos/issues/479)) ([cc80f08](https://github.com/AraneaDev/knossos/commit/cc80f086bfd9703bc3474fcca294987858fcbe69))


### Fixes

* resolve a call through a child module's re-export to the function it names ([#478](https://github.com/AraneaDev/knossos/issues/478)) ([e6498ba](https://github.com/AraneaDev/knossos/commit/e6498bae367e17945ffbd14a3acd49afcdfcb892))

## [0.44.7](https://github.com/AraneaDev/knossos/compare/v0.44.6...v0.44.7) (2026-11-13)


### Fixes

* read whole-tree git listings under a 64 MB ceiling and warn when the scanned tree cannot be listed ([#473](https://github.com/AraneaDev/knossos/issues/473)) ([f113977](https://github.com/AraneaDev/knossos/commit/f113977de005b99ef5914d13acd7be4d0d9047e2))


### Performance

* check a scan's foreign keys over its own project and prune large tables by primary key ([#474](https://github.com/AraneaDev/knossos/issues/474)) ([bfc46ae](https://github.com/AraneaDev/knossos/commit/bfc46ae23a83a683baebf6d8c1c6a75b0095f7ad))
* leave nodes, edges, classifications and memberships on the scan that wrote them ([#477](https://github.com/AraneaDev/knossos/issues/477)) ([03ac2db](https://github.com/AraneaDev/knossos/commit/03ac2db03bdde74fd05a3b570a79d0e6ecf37ed9))
* store a snapshot's gzip bytes as a BLOB instead of base64 text ([#476](https://github.com/AraneaDev/knossos/issues/476)) ([ad9c010](https://github.com/AraneaDev/knossos/commit/ad9c010e38d694f087e51d64836d146d92247640))

## [0.44.6](https://github.com/AraneaDev/knossos/compare/v0.44.5...v0.44.6) (2026-11-13)


### Fixes

* keep a Result's type through map_err, ok_or and context, and type map to a named variant or function ([#467](https://github.com/AraneaDev/knossos/issues/467)) ([53fd35b](https://github.com/AraneaDev/knossos/commit/53fd35b15f5afa5a3f7a903323949e966bf3dc01))

## [0.44.5](https://github.com/AraneaDev/knossos/compare/v0.44.4...v0.44.5) (2026-11-12)


### Fixes

* type Rust receivers across cfg alternatives, block globs and Option chains, and leave untyped-only dead-code candidates out ([#465](https://github.com/AraneaDev/knossos/issues/465)) ([40a5607](https://github.com/AraneaDev/knossos/commit/40a56079cab65db1ae082dd2dba8cc4d9c717e18))

## [0.44.4](https://github.com/AraneaDev/knossos/compare/v0.44.3...v0.44.4) (2026-11-12)


### Refactoring

* remove three items Knossos reports dead in its own code ([#463](https://github.com/AraneaDev/knossos/issues/463)) ([a0bd75f](https://github.com/AraneaDev/knossos/commit/a0bd75fa570ed728713aa78acad8e82e6ebc8cb7))

## [0.44.3](https://github.com/AraneaDev/knossos/compare/v0.44.2...v0.44.3) (2026-11-12)


### Fixes

* type Rust receivers through returns, patterns and bounds, and rank untyped-only dead-code candidates last ([#461](https://github.com/AraneaDev/knossos/issues/461)) ([d4ac828](https://github.com/AraneaDev/knossos/commit/d4ac828a29bcfea1c51de69ad52af19535eef7f3))

## [0.44.2](https://github.com/AraneaDev/knossos/compare/v0.44.1...v0.44.2) (2026-11-12)


### Fixes

* resolve the Rust false positives found scanning theseus, and the Argos-MCP follow-ups ([#453](https://github.com/AraneaDev/knossos/issues/453)) ([db718d0](https://github.com/AraneaDev/knossos/commit/db718d0420e918232949d2ce48523551c1610708))

## [0.44.1](https://github.com/AraneaDev/knossos/compare/v0.44.0...v0.44.1) (2026-11-05)


### Fixes

* pane notes export/import, and a digits-only path in the drift probe ([#449](https://github.com/AraneaDev/knossos/issues/449)) ([c6a3666](https://github.com/AraneaDev/knossos/commit/c6a366688fa969cb80e2f22d430864d324acdca5))

## [0.44.0](https://github.com/AraneaDev/knossos/compare/v0.43.0...v0.44.0) (2026-11-05)


### Features

* export and import a project's notes ([#446](https://github.com/AraneaDev/knossos/issues/446)) ([bb9f70d](https://github.com/AraneaDev/knossos/commit/bb9f70d130d929be6f20144a9471ade343425234))


### Fixes

* import only the notes file the preview showed ([#448](https://github.com/AraneaDev/knossos/issues/448)) ([6ee90d8](https://github.com/AraneaDev/knossos/commit/6ee90d852b8c9c148b22e8461690025d75238574))

## [0.43.0](https://github.com/AraneaDev/knossos/compare/v0.42.0...v0.43.0) (2026-11-04)


### ⚠ BREAKING CHANGES

* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442))

### Features

* say why a scan failed, keep the reason, and retry a killed pane scan once ([#444](https://github.com/AraneaDev/knossos/issues/444)) ([4672a64](https://github.com/AraneaDev/knossos/commit/4672a644e09ef20ead46a00eb357b4666f81ece9))
* starting Knossos in a folder adds and scans it, and the pane opens per project ([#442](https://github.com/AraneaDev/knossos/issues/442)) ([318efd6](https://github.com/AraneaDev/knossos/commit/318efd6981f5edeeebe718c3a4f5ec71636a03b8))


### Fixes

* take the no-change shortcut on projects with boundaries in knossos.json ([#445](https://github.com/AraneaDev/knossos/issues/445)) ([a2f62ba](https://github.com/AraneaDev/knossos/commit/a2f62ba00fe1e736493143938f75b75e03fcceb2))

## [0.42.0](https://github.com/AraneaDev/knossos/compare/v0.41.0...v0.42.0) (2026-10-30)


### Features

* draw the panes on the terminal's own background, and stop reporting called TypeScript methods as dead ([#440](https://github.com/AraneaDev/knossos/issues/440)) ([d446d4a](https://github.com/AraneaDev/knossos/commit/d446d4ae2ed07278d93dd84f715915bdfee889e3))

## [0.41.0](https://github.com/AraneaDev/knossos/compare/v0.40.10...v0.41.0) (2026-10-28)


### ⚠ BREAKING CHANGES

* bare knossos no longer prints the usage list; use knossos usage.

### Features

* open the pane in the terminal with bare knossos ([#437](https://github.com/AraneaDev/knossos/issues/437)) ([bfe4219](https://github.com/AraneaDev/knossos/commit/bfe42190b936b2a6a7044b747ff654a7097bb425))

## [0.40.10](https://github.com/AraneaDev/knossos/compare/v0.40.9...v0.40.10) (2026-10-28)


### Fixes

* **web:** scroll the pane's lists with a finger on touch screens ([#432](https://github.com/AraneaDev/knossos/issues/432)) ([4d2985a](https://github.com/AraneaDev/knossos/commit/4d2985aae98b47e4ddd9de0869f997900db39b97))

## [0.40.9](https://github.com/AraneaDev/knossos/compare/v0.40.8...v0.40.9) (2026-10-27)


### Performance

* count a diagram's degrees from the endpoint indexes when every confidence is admitted ([#430](https://github.com/AraneaDev/knossos/issues/430)) ([ec5e90f](https://github.com/AraneaDev/knossos/commit/ec5e90f8942bc2cf966e0795e545c1e47aa155a0))
* read file_context's edges and nodes from the file out, not from the whole project ([#426](https://github.com/AraneaDev/knossos/issues/426)) ([82530b3](https://github.com/AraneaDev/knossos/commit/82530b3b639e6f1ac61af8bc2f8923a04ac5d20d))
* read whole-project edges in source order and seek the untested walk by source ([#429](https://github.com/AraneaDev/knossos/issues/429)) ([eb8de19](https://github.com/AraneaDev/knossos/commit/eb8de1917a5ec2081a1de663df09021c71e24a5c))
* seek the members, top dependents and member-seeded edges changed_files_impact reads ([#427](https://github.com/AraneaDev/knossos/issues/427)) ([f3bff69](https://github.com/AraneaDev/knossos/commit/f3bff6971cf7328e019e501f5b4c7e02fb8582a6))

## [0.40.8](https://github.com/AraneaDev/knossos/compare/v0.40.7...v0.40.8) (2026-10-27)


### Performance

* build the dependency-cycle graph without a nested array per edge ([#424](https://github.com/AraneaDev/knossos/issues/424)) ([4b601f0](https://github.com/AraneaDev/knossos/commit/4b601f0769f4f973f526d9a3186341939d79f96d))

## [0.40.7](https://github.com/AraneaDev/knossos/compare/v0.40.6...v0.40.7) (2026-10-27)


### Performance

* count hub degrees and read boundary memberships from indexes alone ([#422](https://github.com/AraneaDev/knossos/issues/422)) ([da43cdc](https://github.com/AraneaDev/knossos/commit/da43cdc7bfbacdee8ddc23da44d1bad1fbb5b02f))

## [0.40.6](https://github.com/AraneaDev/knossos/compare/v0.40.5...v0.40.6) (2026-10-27)


### Fixes

* drop three classes of false positives from TypeScript scans ([#420](https://github.com/AraneaDev/knossos/issues/420)) ([ff1c4ac](https://github.com/AraneaDev/knossos/commit/ff1c4ac4748aaffd34857a729d0f214b167ba1a8))

## [0.40.5](https://github.com/AraneaDev/knossos/compare/v0.40.4...v0.40.5) (2026-10-27)


### Performance

* read degrees and boundaries only for the nodes that stay dead-code candidates ([#418](https://github.com/AraneaDev/knossos/issues/418)) ([6305b56](https://github.com/AraneaDev/knossos/commit/6305b5652a13aa3eaf20fee08aa6f15f22d94c58))

## [0.40.4](https://github.com/AraneaDev/knossos/compare/v0.40.3...v0.40.4) (2026-10-27)


### Performance

* decode a node's attributes once and look up convention roles by key in dead-code classification ([#416](https://github.com/AraneaDev/knossos/issues/416)) ([7940f52](https://github.com/AraneaDev/knossos/commit/7940f52ceb5404daff8475a62674b351276ce6f5))

## [0.40.3](https://github.com/AraneaDev/knossos/compare/v0.40.2...v0.40.3) (2026-10-27)


### Performance

* seek a node's edges once, not once per kind, in the dead-code candidate search ([#414](https://github.com/AraneaDev/knossos/issues/414)) ([7945d6a](https://github.com/AraneaDev/knossos/commit/7945d6acd60cfb14a53977cc394c5146bb09f8be))

## [0.40.2](https://github.com/AraneaDev/knossos/compare/v0.40.1...v0.40.2) (2026-10-27)


### Fixes

* **workers:** attribute a uses_hook edge to vue or react by what the hook's file imports ([#412](https://github.com/AraneaDev/knossos/issues/412)) ([c909c4d](https://github.com/AraneaDev/knossos/commit/c909c4d87db61d77562c37aa1ac8c13574988b04))

## [0.40.1](https://github.com/AraneaDev/knossos/compare/v0.40.0...v0.40.1) (2026-10-27)


### Fixes

* three correctness bugs from an outside performance report ([#410](https://github.com/AraneaDev/knossos/issues/410)) ([e4d34ee](https://github.com/AraneaDev/knossos/commit/e4d34ee1aa8da06b711c17c3cf0997f6bfb7f806))

## [0.40.0](https://github.com/AraneaDev/knossos/compare/v0.39.2...v0.40.0) (2026-10-24)


### Features

* list the files and components no test reaches ([#406](https://github.com/AraneaDev/knossos/issues/406)) ([bb27ec3](https://github.com/AraneaDev/knossos/commit/bb27ec3cd7b64d8518d92672d57461d4a772e510))


### Fixes

* four dead-code false positives found scanning a Rust + TypeScript project ([#405](https://github.com/AraneaDev/knossos/issues/405)) ([9d52aa3](https://github.com/AraneaDev/knossos/commit/9d52aa3a273475c4e9f0ab051fa189599a5d3993))
* **workers:** type a Rust binding by the return type of a function the file declares ([#408](https://github.com/AraneaDev/knossos/issues/408)) ([eab5c8e](https://github.com/AraneaDev/knossos/commit/eab5c8e3886306e61248829c79c6fda36cc77c6c))

## [0.39.2](https://github.com/AraneaDev/knossos/compare/v0.39.1...v0.39.2) (2026-10-23)


### Fixes

* **workers:** treat a super call of a method's own name as an override ([#403](https://github.com/AraneaDev/knossos/issues/403)) ([8c225b8](https://github.com/AraneaDev/knossos/commit/8c225b8a2ad92c78d88025b550ea3f56d715047d))

## [0.39.1](https://github.com/AraneaDev/knossos/compare/v0.39.0...v0.39.1) (2026-10-23)


### Fixes

* **pane:** allow and scan a new project from the pane ([#400](https://github.com/AraneaDev/knossos/issues/400)) ([be2b884](https://github.com/AraneaDev/knossos/commit/be2b8844681535dae1f2e75bda8a0bca0fa6e409))

## [0.39.0](https://github.com/AraneaDev/knossos/compare/v0.38.0...v0.39.0) (2026-10-23)


### Features

* **annotations:** span-level staleness and note moves ([#397](https://github.com/AraneaDev/knossos/issues/397)) ([172c6e2](https://github.com/AraneaDev/knossos/commit/172c6e25e78cbf5c8703898fb8b5dafb7c0d6b12))
* close graph gaps the notes recorded ([#395](https://github.com/AraneaDev/knossos/issues/395)) ([f288686](https://github.com/AraneaDev/knossos/commit/f288686f7a357c204d84869680812bfd05e1bd2c))
* **scan:** warn about framework hints with no effect and generate the worker constants ([#398](https://github.com/AraneaDev/knossos/issues/398)) ([8f493d6](https://github.com/AraneaDev/knossos/commit/8f493d60265770d87e802f3fd9a5081c24a0e8b6))


### Fixes

* close the open review findings ([#399](https://github.com/AraneaDev/knossos/issues/399)) ([21b01f6](https://github.com/AraneaDev/knossos/commit/21b01f68318263bd3d9b0a4929450d0465653390))

## [0.38.0](https://github.com/AraneaDev/knossos/compare/v0.37.0...v0.38.0) (2026-10-22)


### Features

* **annotations:** let an agent confirm a stale note ([#394](https://github.com/AraneaDev/knossos/issues/394)) ([4d0e4eb](https://github.com/AraneaDev/knossos/commit/4d0e4eb6e05ce0380b8c208cc20d74abf761fb1c))
* support Laravel 13 and Livewire 4 ([#393](https://github.com/AraneaDev/knossos/issues/393)) ([e750fd3](https://github.com/AraneaDev/knossos/commit/e750fd32ccd9d84b6f4c7aefa94383d16bbd632d))


### Fixes

* dead-code false positives from main guards, union contracts and VitePress pages ([#391](https://github.com/AraneaDev/knossos/issues/391)) ([d661e8a](https://github.com/AraneaDev/knossos/commit/d661e8a329ef7890b4df02b8b9d9432e219dc502))

## [0.37.0](https://github.com/AraneaDev/knossos/compare/v0.36.0...v0.37.0) (2026-10-21)


### ⚠ BREAKING CHANGES

* repeated edges of one kind between the same source and target are now one edge, collapsed in the core for every language. PHP never collapsed before, so list_usages and review evidence show one site per source and target, the one with the highest confidence. The other scanners used their own rules, so their edge counts and some edge ids change once on the first rescan.
* the CLI now reports a refused root, an unsafe path or an invalid project configuration as KNOSSOS_UNSAFE_PATH instead of KNOSSOS_DISCOVERY_ERROR, and a busy database as KNOSSOS_DATABASE_BUSY with a fixed message instead of KNOSSOS_STORAGE_ERROR, matching the MCP server.

### Features

* decompose pass with branch gate, config, CLI and scanner fixes ([#382](https://github.com/AraneaDev/knossos/issues/382)) ([2165641](https://github.com/AraneaDev/knossos/commit/2165641d04c8b4cd630adce618c5f3eb3607c080))
* **typescript:** infer untyped destructured arguments from call sites in other files ([#385](https://github.com/AraneaDev/knossos/issues/385)) ([4b15d50](https://github.com/AraneaDev/knossos/commit/4b15d503abc9d2c96fa91278f2f5d79e0c342488))


### Fixes

* **deps:** pin the php 8.5.12 image for the security release ([#387](https://github.com/AraneaDev/knossos/issues/387)) ([77838ce](https://github.com/AraneaDev/knossos/commit/77838cea4fce918860a616868b4c6cab7bdf5b85))


### Refactoring

* deduplicate tool bindings, edge collapse and shared helpers ([#389](https://github.com/AraneaDev/knossos/issues/389)) ([3d7f88f](https://github.com/AraneaDev/knossos/commit/3d7f88f2fde97f389a4fbd1b73abef718497d12c))
* second decompose pass with migration lock, CommonJS inference and one error-code table ([#388](https://github.com/AraneaDev/knossos/issues/388)) ([4bd4917](https://github.com/AraneaDev/knossos/commit/4bd491765d51185cd73d0316c539533e7c39d471))

## [0.36.0](https://github.com/AraneaDev/knossos/compare/v0.34.0...v0.36.0) (2026-10-21)

0.35.0 was cut but never published: its release commit failed the release gate on a vite advisory published the same day. This release carries its changes together with the fix.


### Features

* **cli:** manage enrichers and mark identity hops in the pane ([#376](https://github.com/AraneaDev/knossos/issues/376)) ([d142d5b](https://github.com/AraneaDev/knossos/commit/d142d5b449743d704ed0b45106b709be5f0950a5))
* **query:** keep flow paths within one enricher profile ([#377](https://github.com/AraneaDev/knossos/issues/377)) ([5b0f231](https://github.com/AraneaDev/knossos/commit/5b0f2319c01add5bc5e2629d9dd84dc2411f9b6b))
* **scan:** add external enrichers and represents links ([#374](https://github.com/AraneaDev/knossos/issues/374)) ([98cd054](https://github.com/AraneaDev/knossos/commit/98cd054f743fea23dbd58200227046cf2b1807c1))


### Fixes

* **deps:** move vite to 8.3.4 for the launch-editor advisories ([#380](https://github.com/AraneaDev/knossos/issues/380)) ([7003715](https://github.com/AraneaDev/knossos/commit/70037157764088f1832f5df70fc663fe06a12228))


### Refactoring

* **discovery:** read enrichers.json only through load() ([#379](https://github.com/AraneaDev/knossos/issues/379)) ([c5f4811](https://github.com/AraneaDev/knossos/commit/c5f481188d0b5efec82d420d1edbcd66cab0fee7))

## [0.34.0](https://github.com/AraneaDev/knossos/compare/v0.33.1...v0.34.0) (2026-10-19)


### Features

* **web:** polish terminal workspace and document browser client ([#372](https://github.com/AraneaDev/knossos/issues/372)) ([bdda3c6](https://github.com/AraneaDev/knossos/commit/bdda3c6a7cd0c2320eb657fea379e4c14770f2a7))

## [0.33.1](https://github.com/AraneaDev/knossos/compare/v0.33.0...v0.33.1) (2026-10-19)


### Fixes

* **typescript:** count a table lookup as a reference to the functions it can reach ([#370](https://github.com/AraneaDev/knossos/issues/370)) ([0ae90da](https://github.com/AraneaDev/knossos/commit/0ae90dae9d402911cb79fed5c3aeadbe6b409822))

## [0.33.0](https://github.com/AraneaDev/knossos/compare/v0.32.1...v0.33.0) (2026-10-19)


### Features

* knossos web serves the pane in a browser tab, for the project it runs in ([#361](https://github.com/AraneaDev/knossos/issues/361)) ([b3b2df0](https://github.com/AraneaDev/knossos/commit/b3b2df0861fd2cd4c4195e4185a77d2bbe71e50b))
* treat the scripts an html page loads as entry points, resolved to one file or reported ([#365](https://github.com/AraneaDev/knossos/issues/365)) ([6c65a1d](https://github.com/AraneaDev/knossos/commit/6c65a1d0613453b62799547c6584caea0834723a))


### Fixes

* derive the lint lists, never skip a check silently, and make every report-only step assert its content ([#369](https://github.com/AraneaDev/knossos/issues/369)) ([6492fb2](https://github.com/AraneaDev/knossos/commit/6492fb22fd79cfd1d0c3d69c324e96b33db01385))
* drop the web page's unused close and name the hub's contract with the port ([#363](https://github.com/AraneaDev/knossos/issues/363)) ([b363d7b](https://github.com/AraneaDev/knossos/commit/b363d7ba2d83f12813c6561375beb1aebe727c9d))
* exclude only mutants that cannot be killed, pin every exclusion, and gate mutation runs on both floors and the population ([#367](https://github.com/AraneaDev/knossos/issues/367)) ([3ccec6d](https://github.com/AraneaDev/knossos/commit/3ccec6d2965fcdc976c4df1dfd64569fe993c90c))
* **hooks:** make the plugin's guards refuse visibly, check shell-only edits, and test them through the engine ([#368](https://github.com/AraneaDev/knossos/issues/368)) ([db1cc81](https://github.com/AraneaDev/knossos/commit/db1cc81f4572753cf0779d455c7b68a61eb890e4))
* refuse invalid budgets, and plant a violation for every numeric floor and the gate baseline ([#366](https://github.com/AraneaDev/knossos/issues/366)) ([391ea30](https://github.com/AraneaDev/knossos/commit/391ea306b2abbe10aeaaa357c76a119d2064f98e))

## [0.32.1](https://github.com/AraneaDev/knossos/compare/v0.32.0...v0.32.1) (2026-10-18)


### Fixes

* show a spinner while the pane reads the graph, not an error during a cold start ([#359](https://github.com/AraneaDev/knossos/issues/359)) ([2b70014](https://github.com/AraneaDev/knossos/commit/2b70014de157ba9c0c33c407dfd91fd5c0f1bf86))

## [0.32.0](https://github.com/AraneaDev/knossos/compare/v0.31.0...v0.32.0) (2026-10-17)


### Features

* [@external](https://github.com/external) policies, orphaned notes, container watcher, larger snapshots ([#333](https://github.com/AraneaDev/knossos/issues/333)) ([6e2698e](https://github.com/AraneaDev/knossos/commit/6e2698ea312c3d4cfdfd4cc3173e75d2762bb1ee))
* a Branch tab that says first whether the branch broke anything ([#344](https://github.com/AraneaDev/knossos/issues/344)) ([05464bb](https://github.com/AraneaDev/knossos/commit/05464bb1e48838515a03ab45cc342ca159d9b814))
* a livelier, Claude Code native look for the pane, with a width gauge ([#343](https://github.com/AraneaDev/knossos/issues/343)) ([0e54027](https://github.com/AraneaDev/knossos/commit/0e540270447fdec396976ef19a39f49870e796b9))
* a Notes tab in the pane ([#338](https://github.com/AraneaDev/knossos/issues/338)) ([09d749c](https://github.com/AraneaDev/knossos/commit/09d749c4ab7e2d6abc53a939c8e49aaa5aaec6ec))
* a Notes tab you can read as a tree of where the notes live ([#345](https://github.com/AraneaDev/knossos/issues/345)) ([c11f972](https://github.com/AraneaDev/knossos/commit/c11f9722cc85cdd74b2ea4720093fcf81d7d0414))
* let the person flag a note for the model, and give the pane notes commands ([#337](https://github.com/AraneaDev/knossos/issues/337)) ([5abd857](https://github.com/AraneaDev/knossos/commit/5abd857aca9d06b52d7ecef37ce60e6e6bdc034a))
* let the wheel scroll a list's window, the marker left where it is ([#354](https://github.com/AraneaDev/knossos/issues/354)) ([183043f](https://github.com/AraneaDev/knossos/commit/183043f9ec2dc691e0b5e72e0b2575e9609c9349))
* show the cycles inside one type on the Cycles tab, counted apart ([#340](https://github.com/AraneaDev/knossos/issues/340)) ([f74d289](https://github.com/AraneaDev/knossos/commit/f74d289a7d2e74cc47a1b806827e4364ea993c3e))


### Fixes

* a click on a file's place opens its detail instead of a file:// link ([#347](https://github.com/AraneaDev/knossos/issues/347)) ([ecfeb90](https://github.com/AraneaDev/knossos/commit/ecfeb90a3b10beda1a388314e8712c0269f007bd))
* a Notes tab that fills the pane, keeps its colours and lines up, under quieter titles ([#346](https://github.com/AraneaDev/knossos/issues/346)) ([847aee4](https://github.com/AraneaDev/knossos/commit/847aee4bdbf6ecd767a721fb361daa06d65ba75b))
* budget the pane by the text the engine draws, not its tree serialized ([#342](https://github.com/AraneaDev/knossos/issues/342)) ([2f32a05](https://github.com/AraneaDev/knossos/commit/2f32a05e0cd8994348a03c8d981bd2a02d680499))
* clear the dead code Knossos reports on itself ([#339](https://github.com/AraneaDev/knossos/issues/339)) ([1f8dde4](https://github.com/AraneaDev/knossos/commit/1f8dde4f2a7f74c0d8d0b8fd2ae7c3af4a81406a))
* close the minors left from the notes re-read ([#335](https://github.com/AraneaDev/knossos/issues/335)) ([3e6a0fa](https://github.com/AraneaDev/knossos/commit/3e6a0fa9cca91304c41bc0bc8691f6f3902ab901))
* keep a note on a scanned file on that file, present, without promising it becomes a component ([#356](https://github.com/AraneaDev/knossos/issues/356)) ([2028d17](https://github.com/AraneaDev/knossos/commit/2028d1795d6d165d5e9236345600ce6ff382e3de))
* keep the cycles inside one type off the Overview tile, and name them by their type ([#341](https://github.com/AraneaDev/knossos/issues/341)) ([bd3c8ce](https://github.com/AraneaDev/knossos/commit/bd3c8cef5b7c81268fef5667632c0aaada47d1f7))
* let a turn's brief wait out a scan the watcher is running instead of failing ([#349](https://github.com/AraneaDev/knossos/issues/349)) ([c6da7a6](https://github.com/AraneaDev/knossos/commit/c6da7a6fad7becf5a5c24ec79f87e29207f8fd8f))
* let the pane's key list name all nine tabs and the v key ([#357](https://github.com/AraneaDev/knossos/issues/357)) ([5d2b08b](https://github.com/AraneaDev/knossos/commit/5d2b08b0ac9055a13b82f1697169e333c4d88f5f))
* m for a note sits in a detail's footer, where a long detail never scrolls it away ([#350](https://github.com/AraneaDev/knossos/issues/350)) ([5c2f23f](https://github.com/AraneaDev/knossos/commit/5c2f23fd8c7043c9da85694f462c869cd6c5070a))
* name a note on a file by its path, never by its extension ([#353](https://github.com/AraneaDev/knossos/issues/353)) ([418e253](https://github.com/AraneaDev/knossos/commit/418e25308e94b3ec79abf91a347ccb81aa94b4a5))
* raise the query edge cap and check every cycle a change touches ([#329](https://github.com/AraneaDev/knossos/issues/329)) ([1f89979](https://github.com/AraneaDev/knossos/commit/1f89979597681e0cce60ec7585d907c6d258b8f0))
* say what was silent: unknown migrations and a timed-out brief ([#332](https://github.com/AraneaDev/knossos/issues/332)) ([d4995f0](https://github.com/AraneaDev/knossos/commit/d4995f0f81c88640bf0ff19736f07f7cc0ae499b))
* scroll a field and the note's question into view before they take the keys ([#351](https://github.com/AraneaDev/knossos/issues/351)) ([f137ddb](https://github.com/AraneaDev/knossos/commit/f137ddb53608479c3cc2dc2a2d4e6e430d63c45f))
* take a note in the footer, where a long detail cannot scroll it away ([#352](https://github.com/AraneaDev/knossos/issues/352)) ([5428139](https://github.com/AraneaDev/knossos/commit/54281393b007f5e8921069a00d2709706cf9750a))
* the Python scanner follows a visitor's dispatch, a test's path-loaded fixture and a class's __init__ ([#348](https://github.com/AraneaDev/knossos/issues/348)) ([c26af05](https://github.com/AraneaDev/knossos/commit/c26af053669e3892f27ff566e570407e97d7cc86))


### Refactoring

* answer the pane's rings, routes and finder with the core queries ([#336](https://github.com/AraneaDev/knossos/issues/336)) ([efe5244](https://github.com/AraneaDev/knossos/commit/efe5244a0c6e29e950638c901457c6bad227a66b))

## [0.31.0](https://github.com/AraneaDev/knossos/compare/v0.30.0...v0.31.0) (2026-10-15)


### Features

* keep a model note another session wrote unless the write says to replace it ([#322](https://github.com/AraneaDev/knossos/issues/322)) ([b8ce2b9](https://github.com/AraneaDev/knossos/commit/b8ce2b944c6c8f2fd097bcf0b741c5ff7d97ee9e))
* let explain_flow search deeper and longer by default ([#320](https://github.com/AraneaDev/knossos/issues/320)) ([453d407](https://github.com/AraneaDev/knossos/commit/453d407653404a07b01e72f71c51fd5cb5c42906))
* link a console command run by name to the command that declares it ([#323](https://github.com/AraneaDev/knossos/issues/323)) ([883f903](https://github.com/AraneaDev/knossos/commit/883f9039fae019f1458d869beba5c00f15940f09))
* list usages through interface and parent methods, and leave tests out on request ([#318](https://github.com/AraneaDev/knossos/issues/318)) ([8654af6](https://github.com/AraneaDev/knossos/commit/8654af625edf2448c84edcfef74ea501879f8077))
* rank what matches most terms when no component matches them all ([#327](https://github.com/AraneaDev/knossos/issues/327)) ([5a00caf](https://github.com/AraneaDev/knossos/commit/5a00caf736d9d98c6af1c96872c93124fce368f3))


### Fixes

* answer for a project file Knossos does not scan, and say a note makes it a component ([#324](https://github.com/AraneaDev/knossos/issues/324)) ([965bda7](https://github.com/AraneaDev/knossos/commit/965bda7bb5e6e522723d1b6c352f1fe4e86b7091))
* leave recursion inside one type out of the cycles ([#328](https://github.com/AraneaDev/knossos/issues/328)) ([6f84c19](https://github.com/AraneaDev/knossos/commit/6f84c19d820f7cb4dfc54d4c8b5c2ca6003259df))
* let the eval's notes helper wait for a busy graph instead of failing at once ([#319](https://github.com/AraneaDev/knossos/issues/319)) ([bd12055](https://github.com/AraneaDev/knossos/commit/bd12055e7ed7f1f62cb3890c2581d4c6c83e5d06))
* let the PHP worker run under the memory limit it is started with ([#309](https://github.com/AraneaDev/knossos/issues/309)) ([d5b90b6](https://github.com/AraneaDev/knossos/commit/d5b90b6209e90597ce048ab0b5c141dd731382f0))
* list untracked files by the tree's .gitignore only, as discovery does ([#316](https://github.com/AraneaDev/knossos/issues/316)) ([dd2a56c](https://github.com/AraneaDev/knossos/commit/dd2a56c3149a3f1d153d67838b7ab198b47eaead))
* put project_id in every suggested next step ([#315](https://github.com/AraneaDev/knossos/issues/315)) ([2f13ef8](https://github.com/AraneaDev/knossos/commit/2f13ef8e08beb7205b797ba5fac58e6596646f90))
* recompute trend figures when SharedNodeKinds changes ([#314](https://github.com/AraneaDev/knossos/issues/314)) ([b2cc7d1](https://github.com/AraneaDev/knossos/commit/b2cc7d110dfe9721d1257909b146762660676cca))
* trim notes after evidence and legends, not with them ([#326](https://github.com/AraneaDev/knossos/issues/326)) ([edfc290](https://github.com/AraneaDev/knossos/commit/edfc290cee4d33ac85eef8eda3dbbe5021864b62))

## [0.30.0](https://github.com/AraneaDev/knossos/compare/v0.29.0...v0.30.0) (2026-10-15)


### Features

* find a component by the file that declares it ([#274](https://github.com/AraneaDev/knossos/issues/274)) ([efbc233](https://github.com/AraneaDev/knossos/commit/efbc233085a53c06eaa7cde3e96e6c425e7d44c8))
* find a note in search even when the graph does not hold its name ([#303](https://github.com/AraneaDev/knossos/issues/303)) ([efdcafa](https://github.com/AraneaDev/knossos/commit/efdcafa01a85c225573ee54097ffc821eb9faa4c))
* follow a flow from an interface or parent method into its implementations ([#288](https://github.com/AraneaDev/knossos/issues/288)) ([182ce42](https://github.com/AraneaDev/knossos/commit/182ce42a5979e809cd43802e8c194c2b0d4ed194))
* follow Django include() and DRF routers to the full URL ([#291](https://github.com/AraneaDev/knossos/issues/291)) ([a30e1eb](https://github.com/AraneaDev/knossos/commit/a30e1eb015f2aec12524a4486cd5cc1fcc5fae00))
* keep a Rust or Flask route with parameters as its template ([#290](https://github.com/AraneaDev/knossos/issues/290)) ([8d2010d](https://github.com/AraneaDev/knossos/commit/8d2010dfb54383ba4c3832a87eeb64a503cdcd5f))
* let a project set its refresh budget, and cost a rescan from recent scans ([#307](https://github.com/AraneaDev/knossos/issues/307)) ([fe573ae](https://github.com/AraneaDev/knossos/commit/fe573ae56f60a3e1421b88de336c385a5f479ce0))
* link a Celery task sent by its name to the sender ([#294](https://github.com/AraneaDev/knossos/issues/294)) ([4f3e406](https://github.com/AraneaDev/knossos/commit/4f3e40681f195eaf55d063805be44125a6607855))
* link Python, TypeScript and Rust code to the files the processes it starts run ([#298](https://github.com/AraneaDev/knossos/issues/298)) ([5a5e926](https://github.com/AraneaDev/knossos/commit/5a5e926092bba15a1bdaf87522c15d3dd7d2bedc))
* link the code that builds a process argv to the file it runs ([#295](https://github.com/AraneaDev/knossos/issues/295)) ([cddfcbe](https://github.com/AraneaDev/knossos/commit/cddfcbe2765391d61ea179796f88035ab88f169e))
* make a project file no worker reads a component when something names it ([#299](https://github.com/AraneaDev/knossos/issues/299)) ([00962db](https://github.com/AraneaDev/knossos/commit/00962db119f70b7732d3363ee192380e81b03685))
* match relationships in a snapshot diff by what they join, not where ([#300](https://github.com/AraneaDev/knossos/issues/300)) ([72934f0](https://github.com/AraneaDev/knossos/commit/72934f0321f0af58da64e4388f51fc7a348ccf2b))
* move a project's notes to a moved checkout ([#308](https://github.com/AraneaDev/knossos/issues/308)) ([7ca1fc8](https://github.com/AraneaDev/knossos/commit/7ca1fc8ee5270c6a8e988f55d852fbd37830a1ea))
* name the file a member is declared in when its type lives elsewhere ([#305](https://github.com/AraneaDev/knossos/issues/305)) ([31fe1d4](https://github.com/AraneaDev/knossos/commit/31fe1d4e11fbbc0bbf65037754df782e006f4e68))
* read NestJS namespace-imported decorators and the global prefix ([#292](https://github.com/AraneaDev/knossos/issues/292)) ([a004dc4](https://github.com/AraneaDev/knossos/commit/a004dc422d8322fcd2dd31959ce9ac48c98e771f))
* report tests that reach a change only through the wiring apart ([#289](https://github.com/AraneaDev/knossos/issues/289)) ([a62eeed](https://github.com/AraneaDev/knossos/commit/a62eeed0feb3ca976d08e50ded89af59e31d122c))
* start impact on a class from its members, and look six hops deep ([#304](https://github.com/AraneaDev/knossos/issues/304)) ([5b22e20](https://github.com/AraneaDev/knossos/commit/5b22e204ca219054df5be14b880c3a60fd85f530))


### Fixes

* answer a request the server cannot hold during a scan ([#279](https://github.com/AraneaDev/knossos/issues/279)) ([d5e37d0](https://github.com/AraneaDev/knossos/commit/d5e37d08909e30e3930e34a28e185089395336c2))
* call a callable stored on self without inventing a method ([#281](https://github.com/AraneaDev/knossos/issues/281)) ([03c7446](https://github.com/AraneaDev/knossos/commit/03c7446971a9b2e376de3cf48db154d925d110a3))
* count handlers a framework invokes as conventions, and assign their roles only inside the framework ([#280](https://github.com/AraneaDev/knossos/issues/280)) ([61cc87c](https://github.com/AraneaDev/knossos/commit/61cc87cb7bd292a907820797d13f4b90cb4ccf49))
* let a first scan wait for another writer's lease ([#277](https://github.com/AraneaDev/knossos/issues/277)) ([40bdc5b](https://github.com/AraneaDev/knossos/commit/40bdc5bc0824c0d5c4100e9fda146a58df81d0d9))
* let a worker run without the core's rules leave out what a scan does ([#287](https://github.com/AraneaDev/knossos/issues/287)) ([9355f61](https://github.com/AraneaDev/knossos/commit/9355f616301110d0f448e01d30f6ce655424f01b))
* name the review gate's baseline, and say when it is not base_ref ([#301](https://github.com/AraneaDev/knossos/issues/301)) ([298fa75](https://github.com/AraneaDev/knossos/commit/298fa7592aed22fa43be677f70a26fa2d1c09514))
* never cut a flow path or a cycle short under max_chars ([#278](https://github.com/AraneaDev/knossos/issues/278)) ([7056f2b](https://github.com/AraneaDev/knossos/commit/7056f2bc9cdf97c4d50319470900c113d5ce20ba))
* notice a stale or reinstalled plugin in the eval, whatever its version ([#284](https://github.com/AraneaDev/knossos/issues/284)) ([92ea79c](https://github.com/AraneaDev/knossos/commit/92ea79ceaf4fa097fdf3b7e38fbc4bd3fd28759b))
* rebuild the runtime image when its source changed ([#306](https://github.com/AraneaDev/knossos/issues/306)) ([ed52714](https://github.com/AraneaDev/knossos/commit/ed5271455b04bfd89db84b2c1b5e4d29e3d0cdb8))
* replace a worker whose code changed since it started ([#275](https://github.com/AraneaDev/knossos/issues/275)) ([5230a12](https://github.com/AraneaDev/knossos/commit/5230a12147f011256b5e0a2442fad2ddb425d9a9))
* say why the session brief came out empty ([#285](https://github.com/AraneaDev/knossos/issues/285)) ([1ffb1a4](https://github.com/AraneaDev/knossos/commit/1ffb1a4e9ba45ad970c1e6e0e6b5e300ba4699c6))
* type a loop over a property documented as a list, and a copy of a typed variable ([#296](https://github.com/AraneaDev/knossos/issues/296)) ([3180ff9](https://github.com/AraneaDev/knossos/commit/3180ff9e5ad8951ff87a72cfea692f1bcbe215a5))


### Performance

* let a query-time knossos.json edit reuse every cached file ([#302](https://github.com/AraneaDev/knossos/issues/302)) ([b6bc3fc](https://github.com/AraneaDev/knossos/commit/b6bc3fc17f64e95eedc719476b716cf4b2989a6c))

## [0.29.0](https://github.com/AraneaDev/knossos/compare/v0.28.0...v0.29.0) (2026-10-14)


### Features

* find a component by the text of a note on it ([#271](https://github.com/AraneaDev/knossos/issues/271)) ([2c0f5b4](https://github.com/AraneaDev/knossos/commit/2c0f5b442a5e1e5e6bcb5951baf1b83c336e7aa0))
* let a note rest on a file no scan reads ([#273](https://github.com/AraneaDev/knossos/issues/273)) ([167e44f](https://github.com/AraneaDev/knossos/commit/167e44f7e0ac4e46a088e1f567d74d004dcf29b1))

## [0.28.0](https://github.com/AraneaDev/knossos/compare/v0.27.2...v0.28.0) (2026-10-14)


### Features

* **eval:** add a hard tier to the eval harness, with per-tier planning, reports and calibration ([#258](https://github.com/AraneaDev/knossos/issues/258)) ([ed67cd0](https://github.com/AraneaDev/knossos/commit/ed67cd05c2fb96d59403b192491b34e912fe8391))
* **eval:** measure whether a note saves the next agent work ([#264](https://github.com/AraneaDev/knossos/issues/264)) ([9c11947](https://github.com/AraneaDev/knossos/commit/9c119473ec611f6ff72a007db400a37d3fbdebc2))
* get agents to record what a Knossos answer missed ([#266](https://github.com/AraneaDev/knossos/issues/266)) ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* let a result carry 1000 characters of a note ([dc799c3](https://github.com/AraneaDev/knossos/commit/dc799c3d11b3c9089f1d7b95bd3062ba5ccd17ba))
* say what a usage list covers, mark test call sites, and slim compact usage rows ([#256](https://github.com/AraneaDev/knossos/issues/256)) ([5ae7da9](https://github.com/AraneaDev/knossos/commit/5ae7da9a7cc4ca65ca931b71098997ce36f75830))
* surface annotations where they apply, and mark a model's stale when its files change ([#262](https://github.com/AraneaDev/knossos/issues/262)) ([ee52b82](https://github.com/AraneaDev/knossos/commit/ee52b821e96f354780a0fd4c3aee66cb29972057))
* teach agents to record what they had to dig for ([#263](https://github.com/AraneaDev/knossos/issues/263)) ([ba36aef](https://github.com/AraneaDev/knossos/commit/ba36aef73eb278ff769e60a38cb7da6c0ffe6a80))
* tell a person's annotations from a model's, and let the person's win ([#261](https://github.com/AraneaDev/knossos/issues/261)) ([1b30121](https://github.com/AraneaDev/knossos/commit/1b301217c79b5ef4303afd7d61fe8a6ae1fe1659))


### Fixes

* **eval:** report only the comparisons a run planned, and show time in seconds ([#257](https://github.com/AraneaDev/knossos/issues/257)) ([2c658e0](https://github.com/AraneaDev/knossos/commit/2c658e0eab5a87af08a1cf248ea76249bb89f048))
* **python:** type a receiver by a return annotation, a model manager lookup and a with target ([#269](https://github.com/AraneaDev/knossos/issues/269)) ([882bf17](https://github.com/AraneaDev/knossos/commit/882bf1731a99f184ae94ba430a9aff38397c11f0))
* raise the snapshot byte cap above what the row cap allows ([#268](https://github.com/AraneaDev/knossos/issues/268)) ([d78f84e](https://github.com/AraneaDev/knossos/commit/d78f84ed257e8041dcc6f5f75e2dfb72a1625a66))
* **rust:** type a call on a function's result, and a receiver typed by an alias ([#270](https://github.com/AraneaDev/knossos/issues/270)) ([964a894](https://github.com/AraneaDev/knossos/commit/964a8941611be2b41a20b9c16578fd759d692245))
* **typescript:** hold functions written as IIFEs, wrapped properties and literal properties ([#267](https://github.com/AraneaDev/knossos/issues/267)) ([488fc16](https://github.com/AraneaDev/knossos/commit/488fc1617fb7217916472881d370fb06c1db5984))


### Performance

* cut the text every MCP tool definition carries, so the tool list costs a quarter less context per turn ([#254](https://github.com/AraneaDev/knossos/issues/254)) ([c7ad1cd](https://github.com/AraneaDev/knossos/commit/c7ad1cd18e618d43bbf2a23af615b13360745be1))

## [0.27.2](https://github.com/AraneaDev/knossos/compare/v0.27.1...v0.27.2) (2026-10-13)


### Fixes

* count a Celery signature as a probable dispatch, and follow a REST framework view to the validator that chose its field ([#251](https://github.com/AraneaDev/knossos/issues/251)) ([98caca9](https://github.com/AraneaDev/knossos/commit/98caca9e61e2e3420de88f533d2518c244adaf2a))
* find a component by its last segments, so a class and method without the namespace resolve ([#249](https://github.com/AraneaDev/knossos/issues/249)) ([182b3c0](https://github.com/AraneaDev/knossos/commit/182b3c07b685cb9a34c2792cb56342747ec17218))
* follow facade extern crate re-exports and inline paths, keep blanket impls, and stop guessing prelude names in Rust ([#253](https://github.com/AraneaDev/knossos/issues/253)) ([56f6d9d](https://github.com/AraneaDev/knossos/commit/56f6d9d9dbd1b1346fd0d8dcfbda6c91b2dc71fa))
* read a class property holding a function as a method, so the calls in its body are its own ([#252](https://github.com/AraneaDev/knossos/issues/252)) ([0ae8f71](https://github.com/AraneaDev/knossos/commit/0ae8f718c1126c57bce9f5e5a4433ff104941da3))

## [0.27.1](https://github.com/AraneaDev/knossos/compare/v0.27.0...v0.27.1) (2026-10-12)


### Fixes

* show a scan another process runs, and stop reporting reached code as dead or untested ([#246](https://github.com/AraneaDev/knossos/issues/246)) ([d3e1893](https://github.com/AraneaDev/knossos/commit/d3e18939b23b12169ee4b43a6510b4fe3040c444))

## [0.27.0](https://github.com/AraneaDev/knossos/compare/v0.26.0...v0.27.0) (2026-10-12)


### Features

* improve Laravel analysis and clarify candidate confidence in the pane ([#244](https://github.com/AraneaDev/knossos/issues/244)) ([854af84](https://github.com/AraneaDev/knossos/commit/854af842e8f5f1382cb46543e02e90fef5134ab3))

## [0.26.0](https://github.com/AraneaDev/knossos/compare/v0.25.0...v0.26.0) (2026-10-12)


### Features

* follow a request from its caller through the route it resolves to ([#242](https://github.com/AraneaDev/knossos/issues/242)) ([78001dd](https://github.com/AraneaDev/knossos/commit/78001dde4090837bd50740f828be49af68f8e9ba))

## [0.25.0](https://github.com/AraneaDev/knossos/compare/v0.24.1...v0.25.0) (2026-10-11)


### Features

* a Celery task submission dispatches the task it queues ([#241](https://github.com/AraneaDev/knossos/issues/241)) ([dc2beb4](https://github.com/AraneaDev/knossos/commit/dc2beb44a80e9a30a593f6d0e95dd96839c6f404))


### Fixes

* keep the stored edge attributes on each list_usages row ([#238](https://github.com/AraneaDev/knossos/issues/238)) ([e259f9d](https://github.com/AraneaDev/knossos/commit/e259f9d52bc2dd9f37b9b4cf4b9b83585d6806e1))
* read the webpack config a package script names, and the base config it requires ([#239](https://github.com/AraneaDev/knossos/issues/239)) ([1e6f9f5](https://github.com/AraneaDev/knossos/commit/1e6f9f543661b1f94572eb97d8bab4a2ce7d3ba2))

## [0.24.1](https://github.com/AraneaDev/knossos/compare/v0.24.0...v0.24.1) (2026-10-11)


### Fixes

* take over a scan lease whose process is gone ([#233](https://github.com/AraneaDev/knossos/issues/233)) ([23e8f76](https://github.com/AraneaDev/knossos/commit/23e8f763c859d5ebc9b31e86fe8ca421cfb90e7b))
* type the variable of a catch by the class it catches, so calls on a caught exception resolve ([#236](https://github.com/AraneaDev/knossos/issues/236)) ([c0f1a9a](https://github.com/AraneaDev/knossos/commit/c0f1a9aeee807bb3e8d1a05ec634f369fb54e7e7))

## [0.24.0](https://github.com/AraneaDev/knossos/compare/v0.23.0...v0.24.0) (2026-10-11)


### Features

* give a snapshot past the row cap a partial trend point of what it still counts ([#229](https://github.com/AraneaDev/knossos/issues/229)) ([16f55df](https://github.com/AraneaDev/knossos/commit/16f55dfbd6f04eb8dd965fe071bae01c727d39ab))
* list every boundary on the Boundaries tab past twelve ([#232](https://github.com/AraneaDev/knossos/issues/232)) ([4108d58](https://github.com/AraneaDev/knossos/commit/4108d58ca952159ca2559492612ea02acc592006))
* read jsconfig.json as a TypeScript program ([#230](https://github.com/AraneaDev/knossos/issues/230)) ([e2cda4e](https://github.com/AraneaDev/knossos/commit/e2cda4e4c54bfe75aacdfae748398fe8f38c6d5e))
* resolve imports through the module roots and extensions a webpack config declares ([#231](https://github.com/AraneaDev/knossos/issues/231)) ([0b1a4a7](https://github.com/AraneaDev/knossos/commit/0b1a4a7f7621978bc490aecff9ee33689aa7c618))


### Fixes

* give each diagnostic its source and project path, mark a cut message, and say how many are not listed ([#224](https://github.com/AraneaDev/knossos/issues/224)) ([4fff877](https://github.com/AraneaDev/knossos/commit/4fff877b34d243f3b77793b781a2178f0e7ec63d))
* let a call through an interface or a parent reach every implementation ([#228](https://github.com/AraneaDev/knossos/issues/228)) ([9f07675](https://github.com/AraneaDev/knossos/commit/9f076750832b953fbceeaa42a76c35ed449e0321))
* let a snapshot past the row limit cost the trend its point, not the whole dashboard ([#227](https://github.com/AraneaDev/knossos/issues/227)) ([e41afa2](https://github.com/AraneaDev/knossos/commit/e41afa2efd26f926f74b724ab02a0878e2b50697))
* let the editor command be set, and say how it failed and where to set another ([#223](https://github.com/AraneaDev/knossos/issues/223)) ([a6acfd4](https://github.com/AraneaDev/knossos/commit/a6acfd4016e1ad5f52f5d8da1e512f8477151d98))
* let the finder find every kind of component, and keep the strongest matches inside its bound ([#220](https://github.com/AraneaDev/knossos/issues/220)) ([ea3e465](https://github.com/AraneaDev/knossos/commit/ea3e465263fb68a05830a82ae1c0ec27e7e2a968))
* name each side of a boundary coupling as the pane names it, and say where each is declared ([#225](https://github.com/AraneaDev/knossos/issues/225)) ([96dc68e](https://github.com/AraneaDev/knossos/commit/96dc68e81daeeace54d0029cb378de89d36a5519))
* order scans started in the same second by when they were made, not by their ids ([#219](https://github.com/AraneaDev/knossos/issues/219)) ([64be1a0](https://github.com/AraneaDev/knossos/commit/64be1a06da50617fe28fc5e6e98dba1663affb68))
* show the pane's key list in place of the tab, so nothing drawn later pushes it out of view ([#222](https://github.com/AraneaDev/knossos/issues/222)) ([2137359](https://github.com/AraneaDev/knossos/commit/21373599cbe328f52e12ba1eb7872360bf42e409))
* stop the blast radius and test reach calling tested code untested ([#218](https://github.com/AraneaDev/knossos/issues/218)) ([2d9204e](https://github.com/AraneaDev/knossos/commit/2d9204e25822381e7de204b50494662f63eb51dc))


### Performance

* rank and cut the file fan-in before reading its dependents' boundaries ([#221](https://github.com/AraneaDev/knossos/issues/221)) ([2e46345](https://github.com/AraneaDev/knossos/commit/2e4634502e4b770e44502e71f441f02c4eb2aa3f))

## [0.23.0](https://github.com/AraneaDev/knossos/compare/v0.22.0...v0.23.0) (2026-10-10)


### Features

* list the files a branch touched on the Branch tab, in place of the churn hotspots ([#209](https://github.com/AraneaDev/knossos/issues/209)) ([afbded9](https://github.com/AraneaDev/knossos/commit/afbded9e61f94425b948234e0c5d0f7306d03c69))

## [0.22.0](https://github.com/AraneaDev/knossos/compare/v0.21.3...v0.22.0) (2026-10-10)


### Features

* let the pane rescan at any time ([#205](https://github.com/AraneaDev/knossos/issues/205)) ([8fa2a42](https://github.com/AraneaDev/knossos/commit/8fa2a427a7c27a8f66b054bc0a326c0b6a62599f))


### Fixes

* let the quality gate follow a cycle whose members only moved ([#195](https://github.com/AraneaDev/knossos/issues/195)) ([11c43ff](https://github.com/AraneaDev/knossos/commit/11c43ff435199b571db1e1f60608f855ff0cd7d3))
* name the recorder type source-reading.js documents ([#201](https://github.com/AraneaDev/knossos/issues/201)) ([2b58e09](https://github.com/AraneaDev/knossos/commit/2b58e09692ef5f6b9f25ced1739628a93658b2b1))
* read a name a Python function binds as its own local ([#188](https://github.com/AraneaDev/knossos/issues/188)) ([789881b](https://github.com/AraneaDev/knossos/commit/789881bb0bf6fe6bccf2d7b628818e334076947d))
* resolve Rust glob imports and function-body use statements ([#207](https://github.com/AraneaDev/knossos/issues/207)) ([5265567](https://github.com/AraneaDev/knossos/commit/5265567ff0d9d3e54c864456e0f00ae2420abfd4))
* resolve Rust receivers and re-exports across files ([#204](https://github.com/AraneaDev/knossos/issues/204)) ([7e89a52](https://github.com/AraneaDev/knossos/commit/7e89a526797958006329981f92be121b344c88b9))
* treat Python imports under TYPE_CHECKING as type-only ([#197](https://github.com/AraneaDev/knossos/issues/197)) ([87d619e](https://github.com/AraneaDev/knossos/commit/87d619ee0bd72f866b492d96a5c8f843cf2afc88))
* type a PHP variable assigned from a typed property ([#203](https://github.com/AraneaDev/knossos/issues/203)) ([71e4ba6](https://github.com/AraneaDev/knossos/commit/71e4ba6e4531333e7c58659cd6d16d577078b50e))
* type Python receivers held as optional collaborators ([#202](https://github.com/AraneaDev/knossos/issues/202)) ([e9c0423](https://github.com/AraneaDev/knossos/commit/e9c0423ed9fca583ffe00667a623d4cde468c936))
* type the receivers behind Knossos's own dead-code candidates ([#187](https://github.com/AraneaDev/knossos/issues/187)) ([b7069c3](https://github.com/AraneaDev/knossos/commit/b7069c3a8833448cbd8879254e836661f06cce9c))


### Refactoring

* break the namespace cycles in src and wire the query services outside the facade ([#200](https://github.com/AraneaDev/knossos/issues/200)) ([c0f274f](https://github.com/AraneaDev/knossos/commit/c0f274f38b116795446a1a14120ba82ddd90ecbf))
* extract the MCP dispatcher from the stdio server ([#194](https://github.com/AraneaDev/knossos/issues/194)) ([652faf2](https://github.com/AraneaDev/knossos/commit/652faf20d8dc80222959613459c55f354ec7d436))
* move the scan ledger and scan target into Scan ([#206](https://github.com/AraneaDev/knossos/issues/206)) ([303f3f5](https://github.com/AraneaDev/knossos/commit/303f3f5873a2602c72e973dae8ac0f224d6bdf2e))
* split the dead-code inheritance graph, diagram export, tree walk and annotation writes ([#199](https://github.com/AraneaDev/knossos/issues/199)) ([24c54cd](https://github.com/AraneaDev/knossos/commit/24c54cd2cd3524846419a5f1a293189389ace786))
* split the PHP worker's fact collector ([#196](https://github.com/AraneaDev/knossos/issues/196)) ([9d490ac](https://github.com/AraneaDev/knossos/commit/9d490ac13c8cdedd824dbb520e067dc8b4ab65c1))
* split the Python worker into a package ([#192](https://github.com/AraneaDev/knossos/issues/192)) ([ccab5bd](https://github.com/AraneaDev/knossos/commit/ccab5bdbfda63b006757e65ba666c73b8dcdca98))
* split the reconciler, read-set invalidator and scan request building ([#198](https://github.com/AraneaDev/knossos/issues/198)) ([fe897b1](https://github.com/AraneaDev/knossos/commit/fe897b15dbf33d2fe9d8e3477b752787ac313fc2))
* split the Rust worker's visitor and server into modules ([#191](https://github.com/AraneaDev/knossos/issues/191)) ([5d3ae75](https://github.com/AraneaDev/knossos/commit/5d3ae755dc49fd8fb75b7ad8a66b60a3c8b0e36a))
* split the topology and catalog query services ([#189](https://github.com/AraneaDev/knossos/issues/189)) ([a550468](https://github.com/AraneaDev/knossos/commit/a55046857493a9e4d4ffef9037097ce1278ced96))
* split the TypeScript scanner into modules ([#190](https://github.com/AraneaDev/knossos/issues/190)) ([8bee6f4](https://github.com/AraneaDev/knossos/commit/8bee6f406313026c6bef482945f30ffb344c74aa))

## [0.21.3](https://github.com/AraneaDev/knossos/compare/v0.21.2...v0.21.3) (2026-10-10)


### Refactoring

* split ProjectDiscoverer into a walker, readers and resolvers ([#185](https://github.com/AraneaDev/knossos/issues/185)) ([ad0840f](https://github.com/AraneaDev/knossos/commit/ad0840fbe5e558ab63a01683b0c1e5c09c0707a2))

## [0.21.2](https://github.com/AraneaDev/knossos/compare/v0.21.1...v0.21.2) (2026-10-09)


### Fixes

* anchor build excludes, read every manifest, keep boundary names ([#184](https://github.com/AraneaDev/knossos/issues/184)) ([deb9e2c](https://github.com/AraneaDev/knossos/commit/deb9e2c6337e5808aba7322cc6f3b42c01f7fab1))
* keep every discovered path out of a redacted bundle ([#183](https://github.com/AraneaDev/knossos/issues/183)) ([173767e](https://github.com/AraneaDev/knossos/commit/173767ec7ab231b97915b9fa3147112135ff57e5))
* scope git to nested projects and let watch converge or stop ([#180](https://github.com/AraneaDev/knossos/issues/180)) ([6b25570](https://github.com/AraneaDev/knossos/commit/6b25570a082a5c18939829c3532c5c585f4234fc))

## [0.21.1](https://github.com/AraneaDev/knossos/compare/v0.21.0...v0.21.1) (2026-10-09)


### Fixes

* make the MCP transports and CLI keep their contracts ([#178](https://github.com/AraneaDev/knossos/issues/178)) ([20dc5e4](https://github.com/AraneaDev/knossos/commit/20dc5e4c3fa385b2191581a4c36870991f04c940))

## [0.21.0](https://github.com/AraneaDev/knossos/compare/v0.20.1...v0.21.0) (2026-10-09)


### Features

* warn in doctor when the Rust worker binary is stale ([#175](https://github.com/AraneaDev/knossos/issues/175)) ([4191dae](https://github.com/AraneaDev/knossos/commit/4191daec95da9b5c8a8e84e1620926b94ef2c465))


### Fixes

* make every read tool answer what its summary claims ([#177](https://github.com/AraneaDev/knossos/issues/177)) ([066eb32](https://github.com/AraneaDev/knossos/commit/066eb32789776910a3d80eea7ab3c34d9e814db6))

## [0.20.1](https://github.com/AraneaDev/knossos/compare/v0.20.0...v0.20.1) (2026-10-09)


### Fixes

* follow PHP closure scopes, route groups and case-insensitive names ([#169](https://github.com/AraneaDev/knossos/issues/169)) ([caf94f9](https://github.com/AraneaDev/knossos/commit/caf94f9e37287de1bbad1ca12415bcfe2ba82e90))
* give Rust modules and calls the ids the code means ([#167](https://github.com/AraneaDev/knossos/issues/167)) ([c5ee5ac](https://github.com/AraneaDev/knossos/commit/c5ee5ac7c822d5eee470c0bc1e72730efd25545a))
* name Python modules by the file an import finds ([#168](https://github.com/AraneaDev/knossos/issues/168)) ([dd1fb5b](https://github.com/AraneaDev/knossos/commit/dd1fb5b0e8e07e981019ee92492938c59cf06a69))
* report TypeScript facts the code actually declares ([#170](https://github.com/AraneaDev/knossos/issues/170)) ([70e1675](https://github.com/AraneaDev/knossos/commit/70e167504564a2a5028547e99242b1577d12f59c))
* stop tracking a node_modules symlink and ignore it in any form ([#165](https://github.com/AraneaDev/knossos/issues/165)) ([833161b](https://github.com/AraneaDev/knossos/commit/833161b0e54b0f970393c64a216da1a439e5657a))

## [0.20.0](https://github.com/AraneaDev/knossos/compare/v0.19.2...v0.20.0) (2026-10-08)


### Features

* rescan only what a Python change reaches ([#163](https://github.com/AraneaDev/knossos/issues/163)) ([18be141](https://github.com/AraneaDev/knossos/commit/18be141c9eb836280a21d9aafe354600b86c046f))
* rescan only what a Rust change reaches ([#164](https://github.com/AraneaDev/knossos/issues/164)) ([50fcb42](https://github.com/AraneaDev/knossos/commit/50fcb42c5d1615f8f2db4152f0aa0fc2a4240a82))
* rescan only what a TypeScript change reaches ([#161](https://github.com/AraneaDev/knossos/issues/161)) ([969b32d](https://github.com/AraneaDev/knossos/commit/969b32d97494b141a56cd43932081441c41db0cf))


### Fixes

* an incremental scan now matches a full one ([#157](https://github.com/AraneaDev/knossos/issues/157)) ([71bd5a5](https://github.com/AraneaDev/knossos/commit/71bd5a50c88dbb7260e539db4c9e9a7e6ca75948))
* find every dependency cycle in a large graph ([#155](https://github.com/AraneaDev/knossos/issues/155)) ([3c00e2e](https://github.com/AraneaDev/knossos/commit/3c00e2ed3ea864c3b1c453753e10dcb0e2d01bdc))
* install the quality tools apart from Debian's Python packages ([#160](https://github.com/AraneaDev/knossos/issues/160)) ([c812c0f](https://github.com/AraneaDev/knossos/commit/c812c0f36b08207209bd5b522f074033e944e186))
* keep a killed worker's signal instead of reading it as a clean exit ([#159](https://github.com/AraneaDev/knossos/issues/159)) ([7ad0ef2](https://github.com/AraneaDev/knossos/commit/7ad0ef295e0d944fe8232715f09af91019dd0a50))
* keep the data copy test from timing out on a busy machine ([#162](https://github.com/AraneaDev/knossos/issues/162)) ([4ae2191](https://github.com/AraneaDev/knossos/commit/4ae2191b8b7f3002729b5ba6c2d57b19569400ad))
* keep the plugin spec stable across Claude Code test kits ([#158](https://github.com/AraneaDev/knossos/issues/158)) ([6415f69](https://github.com/AraneaDev/knossos/commit/6415f698b56ce25cef786dd2b978c33a544a7715))
* set the core's memory limit instead of inheriting the host's ([#154](https://github.com/AraneaDev/knossos/issues/154)) ([5bed1ec](https://github.com/AraneaDev/knossos/commit/5bed1ec10a7e3cdbb8f03d3916acca021b69deb5))

## [0.19.2](https://github.com/AraneaDev/knossos/compare/v0.19.1...v0.19.2) (2026-10-07)


### Fixes

* one bad input no longer drops a language ([#151](https://github.com/AraneaDev/knossos/issues/151)) ([dfc7311](https://github.com/AraneaDev/knossos/commit/dfc73117a61e29ec30446ddb1d754e12e27f649f))

## [0.19.1](https://github.com/AraneaDev/knossos/compare/v0.19.0...v0.19.1) (2026-10-07)


### Fixes

* close code execution through repository git config and project binaries ([#142](https://github.com/AraneaDev/knossos/issues/142)) ([788245d](https://github.com/AraneaDev/knossos/commit/788245db22fde6c3fb15993cc4fc2b1470120341))
* harden the container, CI and plugin tooling ([#145](https://github.com/AraneaDev/knossos/issues/145)) ([315526c](https://github.com/AraneaDev/knossos/commit/315526c026d08d2980c8003398120fa7afa410ec))
* **hooks:** drop PATH entries that do not resolve ([#144](https://github.com/AraneaDev/knossos/issues/144)) ([5eef0b5](https://github.com/AraneaDev/knossos/commit/5eef0b51fde976ff20211d0b5e15a555466d3f6c))

## [0.19.0](https://github.com/AraneaDev/knossos/compare/v0.18.1...v0.19.0) (2026-10-06)


### Features

* list dead code, diagnostics and policies from the CLI, and stop the plugin hiding the MCP server ([#140](https://github.com/AraneaDev/knossos/issues/140)) ([c932d48](https://github.com/AraneaDev/knossos/commit/c932d48424508b5f4f9ee94b041645b9d9f25f08))

## [0.18.1](https://github.com/AraneaDev/knossos/compare/v0.18.0...v0.18.1) (2026-10-05)


### Fixes

* **tools:** retry a rate-limited link and warn rather than fail on a persistent 429 ([#138](https://github.com/AraneaDev/knossos/issues/138)) ([aa003f5](https://github.com/AraneaDev/knossos/commit/aa003f56fffad0dce60cb13763458df3b1278ebb))

## [0.18.0](https://github.com/AraneaDev/knossos/compare/v0.17.5...v0.18.0) (2026-10-05)


### Features

* put the graph on screen in Claude Code, rename the project to Knossos, and rewrite the docs ([#135](https://github.com/AraneaDev/knossos/issues/135)) ([d0f7fb2](https://github.com/AraneaDev/knossos/commit/d0f7fb226201378c759f10c9664154c36159b4b2))

## [0.17.5](https://github.com/AraneaDev/Knossos-MCP/compare/v0.17.4...v0.17.5) (2026-09-24)


### Fixes

* false positives from the full dogfood findings report ([#131](https://github.com/AraneaDev/Knossos-MCP/issues/131)) ([7e52886](https://github.com/AraneaDev/Knossos-MCP/commit/7e52886b568ac63ac05bab9cf146ee4d706d295e))

## [0.17.4](https://github.com/AraneaDev/Knossos-MCP/compare/v0.17.3...v0.17.4) (2026-09-24)


### Fixes

* the remaining false positives from the dead-code sample ([#129](https://github.com/AraneaDev/Knossos-MCP/issues/129)) ([32c31b3](https://github.com/AraneaDev/Knossos-MCP/commit/32c31b337b256bbe671b66c2e51edaa9f4c23b9c))

## [0.17.3](https://github.com/AraneaDev/Knossos-MCP/compare/v0.17.2...v0.17.3) (2026-09-24)


### Fixes

* false positives from a stratified dead-code sample ([#127](https://github.com/AraneaDev/Knossos-MCP/issues/127)) ([ee4afec](https://github.com/AraneaDev/Knossos-MCP/commit/ee4afeca922df947ac3a11570f7e7e6e2b64544d))

## [0.17.2](https://github.com/AraneaDev/Knossos-MCP/compare/v0.17.1...v0.17.2) (2026-09-24)


### Fixes

* findings from another dogfood cycle ([#125](https://github.com/AraneaDev/Knossos-MCP/issues/125)) ([61b80e5](https://github.com/AraneaDev/Knossos-MCP/commit/61b80e50d52ffd8407d917a9f80eae117e72c430))

## [0.17.1](https://github.com/AraneaDev/Knossos-MCP/compare/v0.17.0...v0.17.1) (2026-09-23)


### Fixes

* findings from re-running Knossos over 53 repositories ([#123](https://github.com/AraneaDev/Knossos-MCP/issues/123)) ([f049ba9](https://github.com/AraneaDev/Knossos-MCP/commit/f049ba9faea6532d036aa0654709981c6b1adaec))

## [0.17.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.12...v0.17.0) (2026-09-23)


### Features

* **typescript:** module-level function bindings as graph nodes ([#121](https://github.com/AraneaDev/Knossos-MCP/issues/121)) ([c29bb43](https://github.com/AraneaDev/Knossos-MCP/commit/c29bb43e87ccdc98a6ef6bf9845020b63f86e1c8))

## [0.16.12](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.11...v0.16.12) (2026-09-23)


### Fixes

* **query:** demote methods of object literals handed to unseen code ([#119](https://github.com/AraneaDev/Knossos-MCP/issues/119)) ([16206d9](https://github.com/AraneaDev/Knossos-MCP/commit/16206d9036ca35ae531249035cf6b560e0a9dcb1))

## [0.16.11](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.10...v0.16.11) (2026-09-23)


### Fixes

* **query:** find dead-code candidates over the whole project ([#117](https://github.com/AraneaDev/Knossos-MCP/issues/117)) ([95c14d9](https://github.com/AraneaDev/Knossos-MCP/commit/95c14d9db8f605b0be3fc3e16ebedc122db7c855))

## [0.16.10](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.9...v0.16.10) (2026-09-23)


### Fixes

* component reader and resolution follow-ups ([#115](https://github.com/AraneaDev/Knossos-MCP/issues/115)) ([2af9f90](https://github.com/AraneaDev/Knossos-MCP/commit/2af9f90a1987d96a5702e136dceb4d1a298ae6d1))

## [0.16.9](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.8...v0.16.9) (2026-09-23)


### Fixes

* read Vue, Svelte and Astro components, and the false positives dogfooding found ([#113](https://github.com/AraneaDev/Knossos-MCP/issues/113)) ([867294b](https://github.com/AraneaDev/Knossos-MCP/commit/867294be42c4c209cb861f3f3a40ec1ba1f29179))

## [0.16.8](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.7...v0.16.8) (2026-09-21)


### Fixes

* ignore release configuration changes ([#109](https://github.com/AraneaDev/Knossos-MCP/issues/109)) ([7425156](https://github.com/AraneaDev/Knossos-MCP/commit/7425156ef89dc54b9542fc286ca03d82fb2f3e02))

## [0.16.7](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.6...v0.16.7) (2026-09-16)


### Fixes

* **health:** lift member reachability to containers ([#105](https://github.com/AraneaDev/Knossos-MCP/issues/105)) ([877cd02](https://github.com/AraneaDev/Knossos-MCP/commit/877cd023c03377ac7b429c8a9be1d30a9549779c))

## [0.16.6](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.5...v0.16.6) (2026-09-16)


### Continuous integration

* **release:** allow Release Please to be run by hand ([#103](https://github.com/AraneaDev/Knossos-MCP/issues/103)) ([f9ce513](https://github.com/AraneaDev/Knossos-MCP/commit/f9ce513ff1ca7568fd3dcd3f59a36a4145361d4e))

## [0.16.5](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.4...v0.16.5) (2026-09-16)


### Continuous integration

* **pr-title:** check out the base branch, not the pull request's pinned base commit ([#101](https://github.com/AraneaDev/Knossos-MCP/issues/101)) ([0c447dc](https://github.com/AraneaDev/Knossos-MCP/commit/0c447dcefdf8199e6531d293b89b80994f05f3f0))

## [0.16.4](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.3...v0.16.4) (2026-09-16)


### Continuous integration

* **pr-title:** share one commit-style rule between CI and the hook ([#99](https://github.com/AraneaDev/Knossos-MCP/issues/99)) ([f01d356](https://github.com/AraneaDev/Knossos-MCP/commit/f01d356531260039427c90fd11af4217ba94dab3))

## [0.16.3](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.2...v0.16.3) (2026-09-15)


### Documentation

* **readme:** credit the author and link the write-up ([#96](https://github.com/AraneaDev/Knossos-MCP/issues/96)) ([ddd5e17](https://github.com/AraneaDev/Knossos-MCP/commit/ddd5e172e152dbbc588ac050fa674e2c4fbd4e23))


### Continuous integration

* **release:** list the changelog sections the other tools use ([#97](https://github.com/AraneaDev/Knossos-MCP/issues/97)) ([6b95980](https://github.com/AraneaDev/Knossos-MCP/commit/6b959805a32782edb9fd702adf1981128351c2ba))

## [0.16.2](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.1...v0.16.2) (2026-09-15)


### Bug Fixes

* Fix CLI annotation option validation ([11438e0](https://github.com/AraneaDev/Knossos-MCP/commit/11438e07f81fae264e936e21dfb8a054ae8ede52))

## [0.16.1](https://github.com/AraneaDev/Knossos-MCP/compare/v0.16.0...v0.16.1) (2026-09-15)


### Bug Fixes

* Improve boundary inference resilience ([af1864a](https://github.com/AraneaDev/Knossos-MCP/commit/af1864adc2cbf6854fcdc53020b15589c9007759))

## [0.16.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.15.2...v0.16.0) (2026-09-15)


### Features

* **python:** discover FastAPI routes declared inside a register function ([1e8c308](https://github.com/AraneaDev/Knossos-MCP/commit/1e8c30894d13f21ab359afadc31bcdb918a39a60))
* **python:** record a declaration held as a value, not just called ([c49847f](https://github.com/AraneaDev/Knossos-MCP/commit/c49847fb8d521b9904999e33cc64f618ed794243))
* **scan:** report how much heap the worker needed, and name the setting that raises it ([d9b55ff](https://github.com/AraneaDev/Knossos-MCP/commit/d9b55ff989be4f5674b965912f2e3bfa521965ea))


### Bug Fixes

* **cli:** refuse to create a roots store inside the granted directory ([2b78a9a](https://github.com/AraneaDev/Knossos-MCP/commit/2b78a9a008f322c3490e696c4ee8aed3751b06d2))
* **config:** declare worker_memory_mb in the published schema ([6ab7ea7](https://github.com/AraneaDev/Knossos-MCP/commit/6ab7ea754fe3e94392bc96bc7f693aae5e55471a))
* **python:** resolve a suffixless script's own declarations ([5942e0b](https://github.com/AraneaDev/Knossos-MCP/commit/5942e0b60062f2368bef4078f3e6883caf95739e))
* **scan:** address review findings on the worker diagnostics and root guard ([4528e1c](https://github.com/AraneaDev/Knossos-MCP/commit/4528e1cb4b267977e6b20a1796d97621e810d05f))
* **scan:** let a dependency's own layout govern below node_modules ([5b9de11](https://github.com/AraneaDev/Knossos-MCP/commit/5b9de1194ea823673276e65052039b1c73b9ae11))
* **scan:** raise the TypeScript worker's default heap to 2048 MB ([8072100](https://github.com/AraneaDev/Knossos-MCP/commit/80721005692f2ff466edbbe6609cef160bc8ab67))
* **scan:** say on the summary line when a language degraded ([c42845d](https://github.com/AraneaDev/Knossos-MCP/commit/c42845d0174427e59f3ef80db02380631af806af))
* **scan:** unblock scanning a project whose dependencies ship types under dist/ ([952f5da](https://github.com/AraneaDev/Knossos-MCP/commit/952f5daf797809fbbd4141207dbaf35b3ac05334))
* **worker:** keep a worker's dying words past the request it died in ([1f486d9](https://github.com/AraneaDev/Knossos-MCP/commit/1f486d90f1af95c4e50cb20c78f4a60859c42e0d))
* **worker:** report what a worker printed before it died ([8d5e125](https://github.com/AraneaDev/Knossos-MCP/commit/8d5e1254e5881aa75a7a10cf66b09061bfc0ab18))
* **worker:** say when a worker was killed rather than reporting exit -1 ([68e62ab](https://github.com/AraneaDev/Knossos-MCP/commit/68e62ab19e6be7df3570f724a6cd7c22861aff54))


### Performance Improvements

* **scan:** release the program cache once a request outgrows it ([367c973](https://github.com/AraneaDev/Knossos-MCP/commit/367c9734a0d297712432d652ee00550368b42fae))

## [0.15.2](https://github.com/AraneaDev/Knossos-MCP/compare/v0.15.1...v0.15.2) (2026-09-14)


### Bug Fixes

* address review findings ([beaeb18](https://github.com/AraneaDev/Knossos-MCP/commit/beaeb186680b9e75b36033336fb94db40a3581d3))
* harden scanner dogfood paths ([a0c7ba3](https://github.com/AraneaDev/Knossos-MCP/commit/a0c7ba36f4f8f661def2e92c41ef657009ee66f7))
* harden scanner dogfood paths ([a0c7ba3](https://github.com/AraneaDev/Knossos-MCP/commit/a0c7ba36f4f8f661def2e92c41ef657009ee66f7))
* harden scanner dogfood paths ([5804324](https://github.com/AraneaDev/Knossos-MCP/commit/58043248726c3e102e54c2afc6ebcf29267957ce))

## [0.15.1](https://github.com/AraneaDev/Knossos-MCP/compare/v0.15.0...v0.15.1) (2026-09-14)


### Bug Fixes

* **gate:** allow larger architecture snapshots ([70f5ede](https://github.com/AraneaDev/Knossos-MCP/commit/70f5edec4a8c153ef0a839b68371c37d8b6be93e))
* **gate:** allow larger architecture snapshots ([d855431](https://github.com/AraneaDev/Knossos-MCP/commit/d8554312dc372f0c07de9e4ff36cbbfea2d4b81c))

## [0.15.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.14.1...v0.15.0) (2026-09-14)


### Features

* **query:** make refresh_if_stale work, and turn it on by default ([#76](https://github.com/AraneaDev/Knossos-MCP/issues/76)) ([6647cc5](https://github.com/AraneaDev/Knossos-MCP/commit/6647cc54a9ba093cde5e2cd0fc735525cdbe5836))
* **typescript-worker:** report node_modules reads so the scan can verify them at commit ([66faed5](https://github.com/AraneaDev/Knossos-MCP/commit/66faed574962de4f6fe62881c935bef3e1d3ec9b))


### Bug Fixes

* **build:** retry pinned tool downloads ([fce07a8](https://github.com/AraneaDev/Knossos-MCP/commit/fce07a85fb276b1dd08f81ac411680b4fc28985f))
* **build:** use direct pcov codeload URL ([6b0ab60](https://github.com/AraneaDev/Knossos-MCP/commit/6b0ab6026ac24b391c57d7e43c379ad59788671b))
* **discovery:** read a path swapped for a FIFO as unreadable in the full fingerprint instead of blocking ([d0fe3c0](https://github.com/AraneaDev/Knossos-MCP/commit/d0fe3c04fadf389ef9532d83e84cfa126b0de0c7))
* **discovery:** report a broken symlink inside the root as broken, not as an escape ([d73de3f](https://github.com/AraneaDev/Knossos-MCP/commit/d73de3fc2bec2505ca554b4f5817670fa74016fc))
* **python-worker:** bump the worker version to 0.5.1 for its changed input_hashes keys and non-regular module handling ([c5881ab](https://github.com/AraneaDev/Knossos-MCP/commit/c5881aba3a61d68d910589582a2e7c90c6007a35))
* **python-worker:** key links below node_modules so the scan verifies them at commit ([6ae2230](https://github.com/AraneaDev/Knossos-MCP/commit/6ae223095b52e332c3d85370757dad09d24cdf9a))
* **python-worker:** refuse a FIFO where a module is expected instead of blocking the request ([5750e25](https://github.com/AraneaDev/Knossos-MCP/commit/5750e2557074219ebc8ca36fdc354cf0192681f1))
* **quality:** document file opener helpers ([7243185](https://github.com/AraneaDev/Knossos-MCP/commit/724318571b5fe940a8ecccc3e749c42325315142))
* **quality:** keep drift guard below duplicate budget ([f474ac1](https://github.com/AraneaDev/Knossos-MCP/commit/f474ac16e7d00d12b4d40c9dcad90c164c720d3a))
* **query:** keep the session brief's identity line when a long path outgrows the budget ([f9324a9](https://github.com/AraneaDev/Knossos-MCP/commit/f9324a96bd5f68afbeab5a6e539519b12e739f51))
* **scan:** address CodeRabbit review findings ([9dba449](https://github.com/AraneaDev/Knossos-MCP/commit/9dba4498decd23b563cde61c65ef5ebe73994470))
* **scan:** fail rather than hang when a verified path is swapped for a FIFO ([8f765df](https://github.com/AraneaDev/Knossos-MCP/commit/8f765dfef60c94a9c4a52994fb3bb70559066454))
* **scan:** refuse facts a worker parsed from bytes discovery did not hash ([#81](https://github.com/AraneaDev/Knossos-MCP/issues/81)) ([728ed1f](https://github.com/AraneaDev/Knossos-MCP/commit/728ed1f6c98fc8c083b04287d4c755c2784f7d43))
* **scan:** track worker dependency inputs for freshness ([edd9fb1](https://github.com/AraneaDev/Knossos-MCP/commit/edd9fb1ab7132be7c83f3d4dd69ad13d96962d46))
* **scan:** verify the snapshot the workers read before writing ([#79](https://github.com/AraneaDev/Knossos-MCP/issues/79)) ([b3f6724](https://github.com/AraneaDev/Knossos-MCP/commit/b3f6724e0a0c3ee37142f56d623af88377be14ec))
* **scan:** verify undiscovered worker reads at commit ([f61b50e](https://github.com/AraneaDev/Knossos-MCP/commit/f61b50e63227618c1605c7fbc1e7b14f50d9d1f3))
* **scan:** verify worker reads of files discovery never hashed before the scan commits ([b048987](https://github.com/AraneaDev/Knossos-MCP/commit/b048987b66cf81f16f94546b5e0a1d126ac387e9))
* **typescript-worker:** key file links, FIFOs and top-level node_modules consistently ([2c4c3d5](https://github.com/AraneaDev/Knossos-MCP/commit/2c4c3d5962eac7dc271deb56980759372667ce25))
* **typescript-worker:** probe a shebang without blocking on a FIFO and state the commit-time rule for undiscovered keys ([64b7d2d](https://github.com/AraneaDev/Knossos-MCP/commit/64b7d2d084ce8c8e1dcc537b4a153a8a2d5f1145))
* **typescript-worker:** rethrow a stack overflow from host callbacks so it reaches the TS_PROGRAM_TOO_DEEP backstop ([c2bdf47](https://github.com/AraneaDev/Knossos-MCP/commit/c2bdf47fef0a06242cd87ecfa032f952165b6014))
* **typescript:** scan deep import chains in a thread with a larger stack ([0a4fe19](https://github.com/AraneaDev/Knossos-MCP/commit/0a4fe19a9b89579157004a6d21bf4276b0c0be26))

## [0.14.1](https://github.com/AraneaDev/Knossos-MCP/compare/v0.14.0...v0.14.1) (2026-09-10)


### Bug Fixes

* **ci:** give the gate lane history in the release run, and never self-baseline ([#71](https://github.com/AraneaDev/Knossos-MCP/issues/71)) ([9a45ae6](https://github.com/AraneaDev/Knossos-MCP/commit/9a45ae637c196bab92fd01cd30c42f13e3912907))

## [0.14.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.13.1...v0.14.0) (2026-09-10)


### Features

* **cli:** orient each session on the architecture it is working in ([#69](https://github.com/AraneaDev/Knossos-MCP/issues/69)) ([4fedc2a](https://github.com/AraneaDev/Knossos-MCP/commit/4fedc2abde7c0b3e400de7c5f8d7b0aed88bdcc4))

## [0.13.1](https://github.com/AraneaDev/Knossos-MCP/compare/v0.13.0...v0.13.1) (2026-09-08)


### Bug Fixes

* **scanner:** reach a function republished through a facade ([#65](https://github.com/AraneaDev/Knossos-MCP/issues/65)) ([1d8a57a](https://github.com/AraneaDev/Knossos-MCP/commit/1d8a57abe3eade29a90792da84018c710f80353f)), closes [#64](https://github.com/AraneaDev/Knossos-MCP/issues/64)

## [0.13.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.12.1...v0.13.0) (2026-09-08)


### Features

* **query:** classify dead code by reachability and stop reporting reachable code ([#59](https://github.com/AraneaDev/Knossos-MCP/issues/59)) ([113f2ea](https://github.com/AraneaDev/Knossos-MCP/commit/113f2ea9ae7ffd9805078c697453c1cd3df77345))

## [0.12.1](https://github.com/AraneaDev/Knossos-MCP/compare/v0.12.0...v0.12.1) (2026-08-24)


### Bug Fixes

* **config:** give the Rust worker a boundary of its own ([2049a84](https://github.com/AraneaDev/Knossos-MCP/commit/2049a84caf5e5b3d77114efb1fe5c9ec5d5f3cdc))
* **config:** give the Rust worker a boundary of its own ([b72757f](https://github.com/AraneaDev/Knossos-MCP/commit/b72757fd1a92f858d6aa7035f94a2de1ff6f00f9))

## [0.12.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.11.0...v0.12.0) (2026-08-24)


### Features

* bring the Python and Rust workers to parity with PHP and TypeScript ([dbfdf81](https://github.com/AraneaDev/Knossos-MCP/commit/dbfdf81d805b3e27f7be93d7e69a1da9f9819165))
* bring the Python and Rust workers to parity with PHP and TypeScript ([0544d21](https://github.com/AraneaDev/Knossos-MCP/commit/0544d212e967116c3a75f5dd295a4715b166b9b1))


### Bug Fixes

* **ci:** stop the quality gate depending on badge-host availability ([4b03dbf](https://github.com/AraneaDev/Knossos-MCP/commit/4b03dbf8e4606379dc13f1f9a4272ab98afcdd69))
* close the manifest, classification, and cache gaps found in review ([c76ed97](https://github.com/AraneaDev/Knossos-MCP/commit/c76ed97af60cc06ab46edcc8d845499148e4c9f5))
* **discovery:** anchor Python and Cargo entry points to their manifest ([0cb7aca](https://github.com/AraneaDev/Knossos-MCP/commit/0cb7acacc56580bbce41cc846e4f93d12af56169))
* **discovery:** follow Cargo's own binary auto-discovery rules ([423ce41](https://github.com/AraneaDev/Knossos-MCP/commit/423ce413c90369ee15e051bf4b1bf587bd51441d))
* **discovery:** record the real crate behind a renamed Cargo dependency ([a0284c3](https://github.com/AraneaDev/Knossos-MCP/commit/a0284c3bdd84fb3dabac09098641f9b09c959648))

## [0.11.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.10.6...v0.11.0) (2026-08-23)


### Features

* **discovery:** classify Rust sources and Cargo manifests ([a60d42c](https://github.com/AraneaDev/Knossos-MCP/commit/a60d42cdb0dc3771001a75710975af0b604946f6))
* **doctor:** report an absent optional worker as skipped, not silent ([4cc32ea](https://github.com/AraneaDev/Knossos-MCP/commit/4cc32ea065a5648e877f73a0b2837805616c19cc))
* **rust:** add the Rust scanner worker protocol skeleton ([3be8c0e](https://github.com/AraneaDev/Knossos-MCP/commit/3be8c0eeed198c0648ce8a2e2cd968eb6edb2988))
* **rust:** emit a module node per scanned file ([f48e8dd](https://github.com/AraneaDev/Knossos-MCP/commit/f48e8dd2948937a43b08b6be5a36b2c9a6a73e5b))
* **rust:** emit declaration nodes and containment edges ([0812767](https://github.com/AraneaDev/Knossos-MCP/commit/081276756f8f429cc4d47294f7b7e23a3db51caf))
* **rust:** emit implements and supertrait edges ([abbab90](https://github.com/AraneaDev/Knossos-MCP/commit/abbab906bad1467ff2c61510aa14bc0136674e1d))
* **rust:** resolve call expressions into calls edges ([de0bb34](https://github.com/AraneaDev/Knossos-MCP/commit/de0bb344c94e9406e1fe082f362498b0aac9bb16))
* **rust:** resolve use declarations into import edges ([9ac4159](https://github.com/AraneaDev/Knossos-MCP/commit/9ac41596840eeed35ed0e8ca204e03941a0f3546))
* **scan:** add a Rust scanner worker ([730e7d0](https://github.com/AraneaDev/Knossos-MCP/commit/730e7d0e32c8e0ab2cbb00831122b2fc4c0efb13))
* **scan:** register Rust as an optional packaged language ([2af0a60](https://github.com/AraneaDev/Knossos-MCP/commit/2af0a60e96002855e7af30cbf85fdaca3c75b742))


### Bug Fixes

* **boundary:** infer a boundary for a cargo manifest ([180e271](https://github.com/AraneaDev/Knossos-MCP/commit/180e2716bbafb4d78a253dee64c75ede97fbcd8d))
* **discovery:** scope the Cargo package-name regex to the [package] table ([aee7847](https://github.com/AraneaDev/Knossos-MCP/commit/aee78479b717781456a0a6dd847df4eeace14408))
* narrowly suppress false-positive shellcheck findings in tools/install ([d10705c](https://github.com/AraneaDev/Knossos-MCP/commit/d10705ca9104b863fd8d20114b877220cd660485))
* resolve rust compilation and update CI node version ([46bde69](https://github.com/AraneaDev/Knossos-MCP/commit/46bde69d2d1ef4067b300f832344f0c72c1a4252))
* **rust:** add missing docstring for current_impl_target ([fe18409](https://github.com/AraneaDev/Knossos-MCP/commit/fe184098cc79b1bd0c4fdc851819ac8859391693))
* **rust:** collapse repeated edges to the persistence identity ([6746ee3](https://github.com/AraneaDev/Knossos-MCP/commit/6746ee32ea1e61bd6f2137ecd4142b947346f869))
* **rust:** drop an unresolved qualified call target instead of guessing ([c9872df](https://github.com/AraneaDev/Knossos-MCP/commit/c9872df223925bb4f32d38bbf25e6ce6e0d8e4f8))
* **rust:** namespace local ids, stop duplicating mod nodes, drop dangling source edges ([f7bef9a](https://github.com/AraneaDev/Knossos-MCP/commit/f7bef9a43514b9d6c2cb21340b9e3bb7001860e7))
* **rust:** never trust a single-segment call target ([d938a23](https://github.com/AraneaDev/Knossos-MCP/commit/d938a23baa81f0b1ab58d4d568e49f5411542d67))
* **rust:** point imports edges at the module holding the symbol ([1495dbc](https://github.com/AraneaDev/Knossos-MCP/commit/1495dbcb5e9d5a438b03024afc773edc66539131))
* **rust:** poison colliding aliases and resolve `self` leaves correctly ([fa17396](https://github.com/AraneaDev/Knossos-MCP/commit/fa1739678fb23462c3216b8d071ca3c32fdf16ef))
* **rust:** refuse backslash, NUL, dot, and empty scan path segments ([e043be9](https://github.com/AraneaDev/Knossos-MCP/commit/e043be98bf9001bc24955b7da38945289766c099))
* **rust:** resolve calls against their own container, drop closure/fn-pointer phantoms ([fee34b8](https://github.com/AraneaDev/Knossos-MCP/commit/fee34b83dfc44e43c7de6a48885dc3e7e4bcba33))
* **rust:** resolve ExprStruct and Self inside impl blocks ([3751bd7](https://github.com/AraneaDev/Knossos-MCP/commit/3751bd77ebad82472003264caa57e035db01c8bf))
* **rust:** resolve impl self types through path_target ([2263433](https://github.com/AraneaDev/Knossos-MCP/commit/22634331f9b627c901436f54871d7f802c7cba97))
* **rust:** stop path_target guessing through a poisoned alias ([c0db4f8](https://github.com/AraneaDev/Knossos-MCP/commit/c0db4f805298d4475e204c1698f9b42ce33c80f2))

## [0.10.6](https://github.com/AraneaDev/Knossos-MCP/compare/v0.10.5...v0.10.6) (2026-08-18)


### Bug Fixes

* **docker:** upgrade runtime base packages so the CVE gate can clear ([09dfca7](https://github.com/AraneaDev/Knossos-MCP/commit/09dfca7b26136709d6ef136132e95dc2128a566c))

## [0.10.5](https://github.com/AraneaDev/Knossos-MCP/compare/v0.10.4...v0.10.5) (2026-08-10)


### Bug Fixes

* **discovery:** exclude the whole .knossos namespace from discovery ([93c0d23](https://github.com/AraneaDev/Knossos-MCP/commit/93c0d23aeff320254f0aaafadf1e5ca1a63b4f51))
* **discovery:** exclude the whole .knossos namespace from discovery ([4259bfd](https://github.com/AraneaDev/Knossos-MCP/commit/4259bfd57d7a4604e2d5cc82110781a98ce9ef40))

## [0.10.4](https://github.com/AraneaDev/Knossos-MCP/compare/v0.10.3...v0.10.4) (2026-08-09)


### Bug Fixes

* **docs:** stop link-checking git-ignored working-copy files ([53f9881](https://github.com/AraneaDev/Knossos-MCP/commit/53f988119df7337c7d9204a72402e117c249862a))
* **health:** count role-based dead-code exclusions and stop gates scanning git-ignored files ([aed63a4](https://github.com/AraneaDev/Knossos-MCP/commit/aed63a47dc1eb208b079e63b919030ef7f0d61a8))
* **health:** count role-based dead-code exclusions instead of dropping them silently ([548f41c](https://github.com/AraneaDev/Knossos-MCP/commit/548f41c3ad986e9dd6020b5f24003660bdf0315c))
* **health:** reconcile convention exclusions before counting them ([518165a](https://github.com/AraneaDev/Knossos-MCP/commit/518165a77f95445823b8c3f59eef06f8015f6e91))
* **mutation:** stop crediting the suite for an impossible break-level mutant ([cf02215](https://github.com/AraneaDev/Knossos-MCP/commit/cf02215acdcd689e9d63dffbda73967425dcfecf))
* **tools:** stop repository checks from inspecting git-ignored files ([4150f85](https://github.com/AraneaDev/Knossos-MCP/commit/4150f856e0a0d87d5eb17c0b5b85cce95791011f))
* **tools:** stop the git-ignore filter deadlocking on a large path list ([6a738a5](https://github.com/AraneaDev/Knossos-MCP/commit/6a738a50ffbc0b2c14fb3e29a77bd215f43a3055))

## [0.10.3](https://github.com/AraneaDev/Knossos-MCP/compare/v0.10.2...v0.10.3) (2026-08-08)


### Bug Fixes

* **boundary:** close the id-collision fallback and restore display names ([ea54646](https://github.com/AraneaDev/Knossos-MCP/commit/ea546468ee62e485fb2c59cce6054dedff84dace))
* **boundary:** key inferred rules by manifest path, not declared package name ([4f5aeae](https://github.com/AraneaDev/Knossos-MCP/commit/4f5aeae48e1f0164fb30e94260a44bb214cc518b))
* close 22 audit findings, including an RCE when scanning an untrusted repository ([ddcda6d](https://github.com/AraneaDev/Knossos-MCP/commit/ddcda6d4c696f05b4c258f5a3f726fd02fd6d95b))
* **discovery:** escape bracket classes and reject ignore patterns that cannot compile ([2744fbe](https://github.com/AraneaDev/Knossos-MCP/commit/2744fbe11c3c0bbe0f6fb75d8e51ba6df2cb258a))
* **discovery:** fix negated-class scanning and pin ignore-loader attribution ([a4cae77](https://github.com/AraneaDev/Knossos-MCP/commit/a4cae771cd3f6b35ab6dc9a38d5bf9da819845b3))
* **discovery:** match POSIX character classes in ignore patterns ([3efaaf9](https://github.com/AraneaDev/Knossos-MCP/commit/3efaaf97a7a390222622bc5a51f8e10f2799328d))
* **git:** bound the driver overrides by bytes and keep the spawn failure reason ([6d6c88f](https://github.com/AraneaDev/Knossos-MCP/commit/6d6c88f401f03b8bb524f30694b228f45ed5aca9))
* **git:** close include/worktree/equals-name bypasses in driver enumeration ([f42b5bf](https://github.com/AraneaDev/Knossos-MCP/commit/f42b5bf363fcbd9cbdb46d36d37c33c01ee5df94))
* **git:** drop the active commit when a malformed header follows it ([9bc1996](https://github.com/AraneaDev/Knossos-MCP/commit/9bc199619d0675ab6f09fd315c3baddfd243acca))
* **git:** force repository-controlled command hooks off and drop the inherited environment ([e6f99a2](https://github.com/AraneaDev/Knossos-MCP/commit/e6f99a249adfbca93c21da3f42da4fd4791e26c1))
* **git:** keep required filters from failing the diff and bound driver overrides ([9299fc2](https://github.com/AraneaDev/Knossos-MCP/commit/9299fc2802d6c650eeb053dfda36e5b9a109680d))
* **git:** neutralise repository-controlled filter/textconv drivers and make hardening opt-out explicit ([d764923](https://github.com/AraneaDev/Knossos-MCP/commit/d764923854f8b697063a987644c09171732885a2))
* **git:** order commit history by epoch instead of offset-bearing ISO strings ([f8b67c3](https://github.com/AraneaDev/Knossos-MCP/commit/f8b67c351dfacc87170385fc8fc995ce081807fa))
* **git:** refuse the two ambiguous shapes the runner used to resolve quietly ([0536f8d](https://github.com/AraneaDev/Knossos-MCP/commit/0536f8df667c76837b7d3a03c4b713ca76997889))
* **mcp:** normalise verbosity like every other string argument ([e46ed6f](https://github.com/AraneaDev/Knossos-MCP/commit/e46ed6f2ee318614f953a1a075498bd242d94af2))
* **mcp:** trim nested boundary and list-of-string arguments too ([c26c41d](https://github.com/AraneaDev/Knossos-MCP/commit/c26c41d81fa093fb0c81879c353ef779d2d9de21))
* **mcp:** trim string arguments and validate keys only against the catalog ([edc6ac8](https://github.com/AraneaDev/Knossos-MCP/commit/edc6ac8c0d9a25323c937ffba3d2573053ac25ff))
* **python:** report a parentless relative import instead of emitting py:module: ([0dddd07](https://github.com/AraneaDev/Knossos-MCP/commit/0dddd0784517ae153dd09e18650a198ca1b48f28))
* **query:** bound the staleness probe's enumeration, not just its stat calls ([aa1723b](https://github.com/AraneaDev/Knossos-MCP/commit/aa1723b73b754e994eeb658743bab332bca3f116))
* **query:** count the entries that appeared, not the directories that drifted ([66cf408](https://github.com/AraneaDev/Knossos-MCP/commit/66cf408c3eb18aaec9df1d77882586a28f89f941))
* **query:** remove unnecessary staleness grace period, fix flake in tests ([5ccc196](https://github.com/AraneaDev/Knossos-MCP/commit/5ccc1963ec58af68d34791ae34992801dcbeb5f7))
* **query:** report added, deleted, and rewound files as staleness ([10b1cbc](https://github.com/AraneaDev/Knossos-MCP/commit/10b1cbcfe307c0264b699ad126b2a62791304e35))
* **query:** stop a bounded architecture-health report reading as an exhaustive one ([b52895b](https://github.com/AraneaDev/Knossos-MCP/commit/b52895b450a7ce8f85ca920f92bc507fc089bcd8))
* **reconciliation:** drop an unresolvable edge target instead of aborting the scan ([21adb48](https://github.com/AraneaDev/Knossos-MCP/commit/21adb48d696c3c2888aec1ff619a59898c5286b6))
* **scan:** a file no worker emitted costs that file, not the scan ([12d640a](https://github.com/AraneaDev/Knossos-MCP/commit/12d640af3306aa16ba46aefaa008cf8881962af3))
* **scan:** bound scan batches by source bytes and per-language cost ([9ef059d](https://github.com/AraneaDev/Knossos-MCP/commit/9ef059dbedcea7c0d112fa45201080b0d8227149))
* **scan:** degrade a failed language worker to a diagnostic instead of failing the scan ([94acee5](https://github.com/AraneaDev/Knossos-MCP/commit/94acee516265c01f8ef1c50cef71f5f192803b82))
* **scan:** give a misattributed worker contribution its own diagnostic ([b0a78b1](https://github.com/AraneaDev/Knossos-MCP/commit/b0a78b1d0c583f3c1659bf5f7c3b783ce3054b75))
* **scan:** halve the scan batch budget on overflow instead of guessing it ([56fe87d](https://github.com/AraneaDev/Knossos-MCP/commit/56fe87db5ee119e10811ada66dd257841f2f88ac))
* **scanner:** reap worker descendants through a process group that actually exists ([214f1c4](https://github.com/AraneaDev/Knossos-MCP/commit/214f1c4099fa90e8bd41ac0ff8a5434e5674a52d))
* **scanner:** report a failed read during send() instead of reselecting it ([bd48b8e](https://github.com/AraneaDev/Knossos-MCP/commit/bd48b8e372ad2fb5f3846b84629e7b9a73b324e5))
* **scanner:** stop selecting on an exhausted stderr descriptor ([afa92ee](https://github.com/AraneaDev/Knossos-MCP/commit/afa92ee2b0170c5fcf0df0cec71ad9fcd8c7be74))
* **scanner:** stop the send loop spinning on an exhausted stdout ([5f31100](https://github.com/AraneaDev/Knossos-MCP/commit/5f3110081ab56985c5ad4a12fc5d36861568f3f9))
* **scan:** report every invalid contribution cardinality, not just the visible one ([73fc46c](https://github.com/AraneaDev/Knossos-MCP/commit/73fc46c84861e876932d3bd1d37df63077e96b97))
* **scan:** restamp the active scan when the fast path verifies the graph ([ae22368](https://github.com/AraneaDev/Knossos-MCP/commit/ae223686ae3e7cb222d28f6f8e7f75345d3649e5))
* **scan:** scope a reduced batch budget to the batch that overflowed ([9d1e313](https://github.com/AraneaDev/Knossos-MCP/commit/9d1e31348531433cdbaa4660ada631e1a7d69922))
* **scan:** send worker scan requests in bounded batches ([4944694](https://github.com/AraneaDev/Knossos-MCP/commit/4944694d13543eb844d89995bb0a88063202b5a2))
* **scan:** stop a degraded scan taking the no-change fast path ([d3e80fd](https://github.com/AraneaDev/Knossos-MCP/commit/d3e80fd873139452ba542f2444dce8c374800b3f))
* **tests:** make the liveness probe answer on hosts without procfs ([325bef3](https://github.com/AraneaDev/Knossos-MCP/commit/325bef39e9c82c09e0114c1207d001cc119dd682))


### Performance Improvements

* **mcp:** trim result payloads in proportion to the overage ([36858e9](https://github.com/AraneaDev/Knossos-MCP/commit/36858e948fbba8507f9e639d40ddd25bf8ee9aa9))
* **query:** stream traversal rows so timeout_ms bounds the fetch it documents ([02cd6d6](https://github.com/AraneaDev/Knossos-MCP/commit/02cd6d62418837a90874bf78fc3149030d378a7c))

## [0.10.2](https://github.com/AraneaDev/Knossos-MCP/compare/v0.10.1...v0.10.2) (2026-08-02)


### Bug Fixes

* **mcp:** drop project staleness from server-scoped tools ([4e094bc](https://github.com/AraneaDev/Knossos-MCP/commit/4e094bcaf2484667ce6108e3cc02873b0cc820bf))
* **query,scanner:** address the review findings on flow, tokens and reads ([d1c3cd3](https://github.com/AraneaDev/Knossos-MCP/commit/d1c3cd31ab99a2e237caf38b7b33842bc910737e))
* **query:** dedupe flow paths and exclude script modules from dead code ([1c68473](https://github.com/AraneaDev/Knossos-MCP/commit/1c684735fe2f3798bff964863b054072cdf60eeb))
* **query:** drop test components from the agent brief's entry points ([63eb105](https://github.com/AraneaDev/Knossos-MCP/commit/63eb105846a607be36ed8af114f01dc4bc2593cd))
* **query:** grow diagrams along relationships and draw one arrow per edge ([0d77ed3](https://github.com/AraneaDev/Knossos-MCP/commit/0d77ed3c0753636cfb4297516bab687095e10307))
* **query:** let the architecture context summary reclaim spare budget ([0ca844e](https://github.com/AraneaDev/Knossos-MCP/commit/0ca844ed21a1f969c7dcef06f082af603cf8b5c3))
* **query:** rank locations by relevance density and match identifier words ([a0afb61](https://github.com/AraneaDev/Knossos-MCP/commit/a0afb6113c04f86586cf576f24966243c8de19e9))
* **query:** report the true usage total when results are capped ([a08f282](https://github.com/AraneaDev/Knossos-MCP/commit/a08f28284ac25c18b09d2736bfee4af15e998e31))
* **query:** stop the quality gate counting entry scripts as unreferenced ([aa4a084](https://github.com/AraneaDev/Knossos-MCP/commit/aa4a084dba3d085f6874a5c7fb2f34c9e8ff80e7))
* **query:** treat a returned interface as the contract a factory satisfies ([57fb18d](https://github.com/AraneaDev/Knossos-MCP/commit/57fb18d286ca3d5aff77f7392df0b3945b15e81c))
* **reconciliation:** resolve deferred receivers through traits and ancestors ([36c9570](https://github.com/AraneaDev/Knossos-MCP/commit/36c9570f86b1dbfd8318161d88195aaaef61511d))
* scanner and query accuracy findings from real-project runs ([185deaa](https://github.com/AraneaDev/Knossos-MCP/commit/185deaa4ac705e080f798e7ee7309dacaec85320))
* **scanner:** attribute PHP file-scope calls to a file module node ([f082738](https://github.com/AraneaDev/Knossos-MCP/commit/f082738311cf812e574a2c1c1faf311ecaa8aad5))
* **scanner:** key React and Vue roles on JSX and imports, not file extension ([8f3824e](https://github.com/AraneaDev/Knossos-MCP/commit/8f3824e4155f74a500e3707e4b266cac7c93dd94))
* **scanner:** mark Python and TypeScript script modules executable ([413299c](https://github.com/AraneaDev/Knossos-MCP/commit/413299c9608e2e42d7ba14cbe3271635c7c02c8e))
* **scanner:** resolve unqualified function calls against their namespace ([ca7aff7](https://github.com/AraneaDev/Knossos-MCP/commit/ca7aff78a3ee11acd92e3a6a126e9596f6ecb6f0))
* **scanner:** spell the byte-order mark out instead of importing codecs ([4d7cb9a](https://github.com/AraneaDev/Knossos-MCP/commit/4d7cb9abb982d7ab63baf0e8ce48f202017c7d7e))

## [0.10.1](https://github.com/AraneaDev/Knossos-MCP/compare/v0.10.0...v0.10.1) (2026-08-02)


### Bug Fixes

* **scanner:** resolve Python calls through their receiver and load the TypeScript compiler lazily ([#32](https://github.com/AraneaDev/Knossos-MCP/issues/32)) ([e9793dc](https://github.com/AraneaDev/Knossos-MCP/commit/e9793dc4d126e9d2da0cd4c2d2b8b45aa73ea096))

## [0.10.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.9.1...v0.10.0) (2026-08-02)


### Features

* **scanner:** resolve calls on values a method in another file returned ([5881a70](https://github.com/AraneaDev/Knossos-MCP/commit/5881a70f921529f4bf7c402563f51ca3de629a13))
* **scanner:** resolve cross-file receivers, and fix what auditing Knossos with Knossos found ([076e3ec](https://github.com/AraneaDev/Knossos-MCP/commit/076e3ec8d1bb122a864264c14d94df709e761d32))


### Bug Fixes

* address review findings and cover the paths the floors caught ([f2fd27c](https://github.com/AraneaDev/Knossos-MCP/commit/f2fd27c367509bd7390e71ee3591a87b8da4d22c))
* address the second review round ([02ba8ae](https://github.com/AraneaDev/Knossos-MCP/commit/02ba8aeccfdecaddfc88c5e2d60b375a72abf131))
* **php-scanner:** resolve receivers typed by a method's declared return type ([6a5bb60](https://github.com/AraneaDev/Knossos-MCP/commit/6a5bb6048cca18af5812b944208d58f608a13a53))
* **query:** count quality-gate budgets over the components health reports ([c2c973b](https://github.com/AraneaDev/Knossos-MCP/commit/c2c973b14990cb236539ca637ae714f616fff1ac))
* **query:** scan every edge when the quality gate checks boundary policies ([008258b](https://github.com/AraneaDev/Knossos-MCP/commit/008258b6807cd6560435434d5db4dfb4a311f93f))
* **query:** stop the repository-wide boundary from hiding every cross-boundary edge ([4a46eb0](https://github.com/AraneaDev/Knossos-MCP/commit/4a46eb06219322946a6bcec78e74607d4ce612c5))
* **runtime:** treat supported runtime versions as floors, not ranges ([6e39b3a](https://github.com/AraneaDev/Knossos-MCP/commit/6e39b3a96e0f049ac93b496fb8f68a33462d2ce3))


### Performance Improvements

* **query:** stream the boundary-policy check instead of collecting its edges ([722b7cd](https://github.com/AraneaDev/Knossos-MCP/commit/722b7cd0e5db466a7c9aee4b3b3f1e411002f2d7))
* **reconciliation:** report the commit as a phase of its own ([f3fd82d](https://github.com/AraneaDev/Knossos-MCP/commit/f3fd82de6da767bac2fc56228e2bcdb0fedb8018))
* **reconciliation:** write the graph difference instead of rewriting the graph ([9f5662d](https://github.com/AraneaDev/Knossos-MCP/commit/9f5662de817d87d582daefea416f419d73c3c477))
* **store:** cap the write-ahead log so its peak size is not permanent ([7ab1fae](https://github.com/AraneaDev/Knossos-MCP/commit/7ab1fae71845b647af8c7ff41bac86cd8864d2bf))
* **store:** compress archived snapshots and add a vacuum action ([b13c210](https://github.com/AraneaDev/Knossos-MCP/commit/b13c2108375a131c7a8929851bcb4ab5168b9f28))
* **store:** compress the snapshot as it is read rather than building it whole ([a3136d3](https://github.com/AraneaDev/Knossos-MCP/commit/a3136d37974b39fd5923725b8fa9209a5df7deba))
* **store:** verify graph integrity once per rewrite instead of per statement ([a788f84](https://github.com/AraneaDev/Knossos-MCP/commit/a788f841d2442b9b7d260c7b3b7ee36e55a49d05))

## [0.9.1](https://github.com/AraneaDev/Knossos-MCP/compare/v0.9.0...v0.9.1) (2026-08-01)


### Bug Fixes

* **boundary:** keep external packages out of path-prefix boundaries ([3562cae](https://github.com/AraneaDev/Knossos-MCP/commit/3562cae40239faa7931bbeaa1c0075d5d6974bbb))
* **boundary:** keep external packages out of path-prefix boundaries ([f48f9e6](https://github.com/AraneaDev/Knossos-MCP/commit/f48f9e6503654d7081f27cf3e22682d66e19f03f))

## [0.9.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.8.0...v0.9.0) (2026-07-30)


### Features

* **quality:** enforce docstring coverage, and fix what running Knossos over Knossos found ([#26](https://github.com/AraneaDev/Knossos-MCP/issues/26)) ([4e7027a](https://github.com/AraneaDev/Knossos-MCP/commit/4e7027aa5b252333238f786c344cb09570c16d2e))

## [0.8.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.7.0...v0.8.0) (2026-07-30)


### Features

* **discovery:** resolve allowed roots per request so one install serves any project ([2e1f9cf](https://github.com/AraneaDev/Knossos-MCP/commit/2e1f9cf5ca72b9efaa77d137a68ebc429182f0d3))
* **mcp:** serve protocol revision 2026-07-28 alongside 2025-11-25 ([5bda580](https://github.com/AraneaDev/Knossos-MCP/commit/5bda5808bf5f67f5456ea94501a23a70685e8f6a))
* **mcp:** support protocol 2026-07-28 and serve any project from one install ([0886ed1](https://github.com/AraneaDev/Knossos-MCP/commit/0886ed10d36855ece88ae129485d48a213b7d4f3))


### Bug Fixes

* **discovery:** detect narrowed roots by content, and preserve a "/" grant ([0dde7d3](https://github.com/AraneaDev/Knossos-MCP/commit/0dde7d3b089ecdad23d5e0a2e5c5d61532f82134))
* **discovery:** one grant per directory, and safe JSON on non-UTF-8 paths ([9392f2b](https://github.com/AraneaDev/Knossos-MCP/commit/9392f2b28758fffe5795e5d368c22e7c4eaca88a))
* **quality:** check every interface contract, not only those one level deep ([156286d](https://github.com/AraneaDev/Knossos-MCP/commit/156286db8469d11cf4693be51ffd1396619f5284))
* **quality:** run the covered suite unprivileged, and stop the deliberate 500 printing a SQLSTATE ([f32716c](https://github.com/AraneaDev/Knossos-MCP/commit/f32716c1eaa504d12d1ace80f76959df52bae48b))
* **tests:** declare nullable test-helper parameters explicitly ([3451996](https://github.com/AraneaDev/Knossos-MCP/commit/3451996d44ba3ff5a64523903829cf0b066222fb))

## [0.7.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.6.0...v0.7.0) (2026-07-27)


### Features

* **classification:** tag manifest entry points so scripts stop reading as dead ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))


### Bug Fixes

* **classification:** drop unreachable guard and pin the path rules ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **cli:** render CLI diagnostics to an injectable stream ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **discovery:** keep a leading dot in a nested manifest's directory ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **docs-gate:** check every doc file instead of skipping an ignored path ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **health:** exclude contract declarations an implementation carries ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **health:** stop reporting engine-invoked members and tool config as dead ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **php-scanner:** edge calls on constructed and nullsafe receivers ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **quality:** fail on warnings so mutation scores stop reporting phantoms ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **query:** exclude constructors of referenced types from dead-code candidates ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **query:** stop reporting dead code from a truncated edge scan ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **reconciler:** resolve member references through used traits ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **reconciler:** resolve members through parents and interfaces ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **reconciler:** resolve type references to interface, enum, and trait declarations ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **review:** harden the PR title check and stop overclaiming it ([5058f25](https://github.com/AraneaDev/Knossos-MCP/commit/5058f253b471aa64aa06def368a69abac1200507))
* **scanner:** emit references for callables used as values ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **scanner:** reference the class named by PHP static access ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **tools:** anchor the API documentation gate to real interface declarations ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **tools:** bound chaos-loop's --timeoutMs below Node's timer limit ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **tools:** raise the MCP request timeout in chaos-loop ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **ts-worker:** free a program cache slot before building the next program ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))


### Build System

* **deps:** move the TypeScript worker to vitest 4 ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))
* **deps:** take the patched brace-expansion in the quality lockfile, clearing GHSA-mh99-v99m-4gvg ([#21](https://github.com/AraneaDev/Knossos-MCP/issues/21)) ([066d93f](https://github.com/AraneaDev/Knossos-MCP/commit/066d93fd5eda7b86d0341b00b42abec7dcd90bb8))


### Continuous Integration

* require conventional pull request titles ([3db958e](https://github.com/AraneaDev/Knossos-MCP/commit/3db958e015971a94771937436681701d8db5d655))

## [0.6.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.5.1...v0.6.0) (2026-07-24)


### Features

* **mcp:** token-efficient response envelopes for agents ([#18](https://github.com/AraneaDev/Knossos-MCP/issues/18)) ([e2e4060](https://github.com/AraneaDev/Knossos-MCP/commit/e2e406034311e14c99c7051b5afbc7ba6a27a63b))

## [0.5.1](https://github.com/AraneaDev/Knossos-MCP/compare/v0.5.0...v0.5.1) (2026-07-24)


### Bug Fixes

* **mcp:** keep idle stdio connections warm with ping keepalives ([#16](https://github.com/AraneaDev/Knossos-MCP/issues/16)) ([a6e1955](https://github.com/AraneaDev/Knossos-MCP/commit/a6e1955f9aac705b6bf88faeb8c45453ccd5c5d9))

## [0.5.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.4.0...v0.5.0) (2026-07-23)


### Features

* **reconcile:** report per-phase timings through scan stage metrics ([7a03322](https://github.com/AraneaDev/Knossos-MCP/commit/7a0332254c46d3a6827f5314ab57558962513e1d))
* **scan:** persist failed and cancelled scans (audit batch 10) ([703e4a6](https://github.com/AraneaDev/Knossos-MCP/commit/703e4a69ef9a934f19bcd5d8be6ac12e55863898))


### Bug Fixes

* **boundary:** keep merged suffix display-only; stable id from primary rule name ([76e97f9](https://github.com/AraneaDev/Knossos-MCP/commit/76e97f9a1529b728045efb832f1ee4b7ca3b7494))
* **boundary:** merge inferred rules sharing an identical matcher ([18c5e1c](https://github.com/AraneaDev/Knossos-MCP/commit/18c5e1ca9e467c565b7f00f46ab422dd28c4db54))
* **boundary:** only symbol-shaped nodes seed inferred prefix rules ([a3bbc23](https://github.com/AraneaDev/Knossos-MCP/commit/a3bbc23f0a21864e045c87a7dbc55bce8914a102))
* **bundle:** validate untrusted imports and torn exports (audit batch 8) ([cd0287a](https://github.com/AraneaDev/Knossos-MCP/commit/cd0287adb343e0ecd5b221cdd9c43a49d1722077))
* **ci:** copy workers/python/tests into quality image so pytest collects them ([6b88580](https://github.com/AraneaDev/Knossos-MCP/commit/6b885805ba620d37b2a7ca09c0b6ce246af8ed5a))
* **cli:** option validation, git/doctor robustness, boundary anchoring (audit batch 7) ([b46aef3](https://github.com/AraneaDev/Knossos-MCP/commit/b46aef3f802102c878d58c630aca5aa98f62fa1e))
* **flow:** expand class endpoints to contained members in explain_flow ([0d329a8](https://github.com/AraneaDev/Knossos-MCP/commit/0d329a8cfdfc248676e916ecbf95d9eacd3e87a6))
* **mcp:** transport resilience, session safety, protocol conformance (audit batch 3) ([76f2d5d](https://github.com/AraneaDev/Knossos-MCP/commit/76f2d5dc6752ac6cfe6316983fad4bd95addad94))
* **query:** correctness, truncation honesty, and bounded fan-out (audit batch 2) ([6b3ab0f](https://github.com/AraneaDev/Knossos-MCP/commit/6b3ab0ff10ad85018c832b25903b970d2568b2ea))
* reconcile branch with upstream 0.4.0 (post-rebase) ([2ef14a1](https://github.com/AraneaDev/Knossos-MCP/commit/2ef14a18a933485e0d80b1373fc9bfaf95679569))
* **reconcile:** scope duplicate-symbol warning to non-shared kinds, once per id ([5e5d2be](https://github.com/AraneaDev/Knossos-MCP/commit/5e5d2beee83eb1c8375643907aaf48af5891f1bc))
* **reconcile:** start prepare phase timer before pre-transaction work ([768d29f](https://github.com/AraneaDev/Knossos-MCP/commit/768d29f411623c2b13838de6c10a22a796258f69))
* resolve four findings from testing the MCP against itself ([1843aed](https://github.com/AraneaDev/Knossos-MCP/commit/1843aed2d77d1e1b192d42814f6cb575bec95874))
* **scan:** fast-path staleness, discovery resilience, lock safety (audit batch 4) ([2283e6e](https://github.com/AraneaDev/Knossos-MCP/commit/2283e6ee431e5aaa72749685072e3bb849baa7c5))
* **suggest:** filter stop words and short tokens with permissive fallback ([ed85ec3](https://github.com/AraneaDev/Knossos-MCP/commit/ed85ec3b89e085948f293cd02f197a6d4936cd58))
* **test:** inject KNOSSOS_PHP_COVERAGE_DIR into php worker via env wrapper ([d7b2e80](https://github.com/AraneaDev/Knossos-MCP/commit/d7b2e809dc45ee391a370496556cbd89fcfae38b))
* **test:** repair audit-batch permission/DB tests exposed by non-root run ([6ca24d9](https://github.com/AraneaDev/Knossos-MCP/commit/6ca24d9d1435f6ad917498f6aa9711a3204dd792))
* **worker:** resolve send/crash/orphan/watch defects (audit batch 5) ([925b525](https://github.com/AraneaDev/Knossos-MCP/commit/925b525d3417d76c7354453577a343227ca4570a))
* **workers:** harden PHP/TS/Python scanners against hostile source (audit batch 6) ([9fd352e](https://github.com/AraneaDev/Knossos-MCP/commit/9fd352ed1c920a563e5abfb713591fbb09f0bd60))


### Performance Improvements

* **reconcile:** batch fact inserts; remove dead deleteFactsByOwner ([df9d516](https://github.com/AraneaDev/Knossos-MCP/commit/df9d516bb5b5d1945c707fdd03e4f9d78e76afc9))
* **reconcile:** clear_graph — 24179ms -&gt; 541ms on self-scan ([3c23d02](https://github.com/AraneaDev/Knossos-MCP/commit/3c23d02530d16d33b3f24504354c049e0febecd8))
* **store:** fix O(N^2) reconciliation and harden transactions (audit batch 1) ([9541d98](https://github.com/AraneaDev/Knossos-MCP/commit/9541d983bee5d11c5aa9e78441b38384713b0b74))

## [0.4.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.3.0...v0.4.0) (2026-07-23)


### Features

* **config:** checked-in dead_code_suppressions honored by architecture_health ([45f9206](https://github.com/AraneaDev/Knossos-MCP/commit/45f920652c9d328e91bccc66e21d75d9d06ab008))
* **mcp:** advertise and serve per-project resources (summary, boundaries, agent brief) ([f2c203e](https://github.com/AraneaDev/Knossos-MCP/commit/f2c203e1a5a3f9773edf93bbe53c64b5bd0183df))
* **mcp:** boundary legend in compact responses and single dead-code uncertainty warning ([554deba](https://github.com/AraneaDev/Knossos-MCP/commit/554deba5b63f61789127a6dfc609cbdbe71e6f96))
* **mcp:** honor a max_chars result budget on every read tool ([69d72a3](https://github.com/AraneaDev/Knossos-MCP/commit/69d72a325baf379073685ab348ee4b88f62e72a9))
* **mcp:** opt-in refresh_if_stale rescans stale graphs before answering read tools ([2e6541c](https://github.com/AraneaDev/Knossos-MCP/commit/2e6541cee838a30626d5c0cb7b0163435e06a6ce))
* **mcp:** orient and review_diff prompts ([3f8e053](https://github.com/AraneaDev/Knossos-MCP/commit/3f8e0534ff32a392c2e9f175b8f9b858eec7c6e5))
* **query:** annotations shape dead-code candidates and component dossiers ([86544c6](https://github.com/AraneaDev/Knossos-MCP/commit/86544c6db797ad5f351dc7314082f5dba9a80bf0))
* **query:** architecture_context optionally inlines RootGuard-contained source snippets ([858f69c](https://github.com/AraneaDev/Knossos-MCP/commit/858f69c94ee5fd118603528bfbda196d7fb32ba5))
* **query:** exclude external and test-role nodes from hubs and hotspots by default ([bf72640](https://github.com/AraneaDev/Knossos-MCP/commit/bf726401f3d7caf5e6979a1dd662ceb8752e4a0a))
* **query:** exclude interface-implementing methods from dead-code candidates and demote external-hierarchy methods ([9b5e577](https://github.com/AraneaDev/Knossos-MCP/commit/9b5e577c158a70d520dea5c848696752733cb706))
* **query:** export_agent_brief renders a markdown orientation brief for agent memory files ([81b95f4](https://github.com/AraneaDev/Knossos-MCP/commit/81b95f431e635321b37b81ae06d4a042e4585596))
* **query:** list_usages returns every usage occurrence with file:line evidence ([73524f5](https://github.com/AraneaDev/Knossos-MCP/commit/73524f5773ed246c5add27591b9fc5c85347c8a4))
* **query:** review_diff composes change impact, policy, gate, and cycle review in one call ([491c63e](https://github.com/AraneaDev/Knossos-MCP/commit/491c63e2cfd036056a550c4974705c11c68ff6c2))
* **query:** test_impact ranks test files that statically exercise a change ([ce47325](https://github.com/AraneaDev/Knossos-MCP/commit/ce47325f9f5a083d71162234d867972df68b1259))
* **store:** durable component annotations with annotate_component and list_annotations tools ([34675b6](https://github.com/AraneaDev/Knossos-MCP/commit/34675b6780511c08fb231d01bbc5fe1f909b22db))


### Bug Fixes

* address CodeRabbit review on PR [#11](https://github.com/AraneaDev/Knossos-MCP/issues/11) ([1a7ab3c](https://github.com/AraneaDev/Knossos-MCP/commit/1a7ab3cdaca521b4eabb9f8c3dcb7533251319c1))
* **cli:** wire the git working-tree provider into review-diff ([884b89d](https://github.com/AraneaDev/Knossos-MCP/commit/884b89de2e3700d86231ae93f25e66e320426d41))
* **mcp:** enforce max_chars against the full serialized envelope and always surface unmet budgets ([5b32e33](https://github.com/AraneaDev/Knossos-MCP/commit/5b32e33db9c7368ae347415d1b05277ff6d896d7))
* **mcp:** express BoundaryLegend list narrowing to phpstan ([c517132](https://github.com/AraneaDev/Knossos-MCP/commit/c5171328cd500f537c8f221122d6c2e345e1cd50))
* **query:** make export_agent_brief max_chars a hard bound and prove section omission in tests ([fcc1e89](https://github.com/AraneaDev/Knossos-MCP/commit/fcc1e89bc7a4cee3f8ef575247de11f4e6714f0b))
* **query:** refuse non-positive start lines in source excerpts; scope README parity claim to tools ([c0ba8eb](https://github.com/AraneaDev/Knossos-MCP/commit/c0ba8eb1438e2401c66afec42f0c89e489d204e2))
* **query:** review_diff degrades cycle-scan failures and unions sub-check warnings and evidence ([f33e957](https://github.com/AraneaDev/Knossos-MCP/commit/f33e9578c877c6f3d6041d82df24187428894876))
* **query:** scope ancestor metadata lookup by project in inheritedMethodContext ([1ad3363](https://github.com/AraneaDev/Knossos-MCP/commit/1ad336352a8ab8ae58002c97acfebc226eb29fbc))
* scope node uniqueness by language and log MCP server lifecycle ([4d16cfc](https://github.com/AraneaDev/Knossos-MCP/commit/4d16cfc8189a94794e0acfb8c224155f94ae3ed9))
* **test:** assert VERSION against version.txt instead of a release-breaking literal ([317e762](https://github.com/AraneaDev/Knossos-MCP/commit/317e76256b16d93fd63348f909231643d6e62b8b))


### Performance Improvements

* **scan:** skip graph rebuild and snapshot archiving when an incremental scan changed nothing ([1b75700](https://github.com/AraneaDev/Knossos-MCP/commit/1b757000971e53a003dba828c7cf5789b4e0e68e))
* **store:** batch node and edge upserts during reconciliation ([f98f562](https://github.com/AraneaDev/Knossos-MCP/commit/f98f56224ac25c3552d1d4fa7a92bfd272411cd5))

## [0.3.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.2.0...v0.3.0) (2026-07-20)


### Features

* **quality:** add a PHPUnit suite and Infection mutation testing ([8edcea9](https://github.com/AraneaDev/Knossos-MCP/commit/8edcea9291e74c29c0067a3d9260650978827bd1))
* **quality:** add a PHPUnit suite and Infection mutation testing ([c7e939b](https://github.com/AraneaDev/Knossos-MCP/commit/c7e939b3625486e5111ad8a2ffc4fb1a0d104875))

## [0.2.0](https://github.com/AraneaDev/Knossos-MCP/compare/v0.1.0...v0.2.0) (2026-07-20)


### Features

* **docker:** add compose profiles for CLI, MCP stdio, and loopback HTTP ([b5cfa19](https://github.com/AraneaDev/Knossos-MCP/commit/b5cfa19e2224ab319d4bd4ec583edf1a17e27057))
* **envelope:** add optional staleness, next_steps, meta enrichment fields ([b63a610](https://github.com/AraneaDev/Knossos-MCP/commit/b63a6108a373461f7f1d3370fa62087d5ca510ec))
* **mcp:** add NextStepPlanner for per-tool follow-up suggestions ([f237d6a](https://github.com/AraneaDev/Knossos-MCP/commit/f237d6ab457daaacd8ab610702f601377244f9dd))
* **mcp:** add ResultEnricher composing staleness, next_steps, verbosity, meta ([d14c0ad](https://github.com/AraneaDev/Knossos-MCP/commit/d14c0ad318be948c2033010086e7f1546485311c))
* **mcp:** commit portable project-scoped stdio registration ([3971886](https://github.com/AraneaDev/Knossos-MCP/commit/3971886945aaf5964006d7f893d212634f336b7b))
* **mcp:** enrich all tool results with staleness, next_steps, verbosity, meta ([953a7d5](https://github.com/AraneaDev/Knossos-MCP/commit/953a7d51abeb20c742494293abf4e9359b485936))
* **mcp:** intent-first tool descriptions and verbosity input; regenerate reference ([129cc31](https://github.com/AraneaDev/Knossos-MCP/commit/129cc312915a88eb4511857d8134e91de4860f4f))
* **query:** add read-only StalenessProbe for project freshness ([a83882b](https://github.com/AraneaDev/Knossos-MCP/commit/a83882ba3e1188c06e469e5a7cc2d541f42c9563))


### Bug Fixes

* **ci:** build pcov from a checksum-pinned tarball instead of pecl ([eccae29](https://github.com/AraneaDev/Knossos-MCP/commit/eccae2965124250529435d4aaacb8da6dad0c96b))
* **ci:** build pcov from a checksum-pinned tarball instead of pecl ([b7e9055](https://github.com/AraneaDev/Knossos-MCP/commit/b7e9055b6a36bc2488a456615e0d6bc5f2d428c5))
* **ci:** drop the MCP Observatory link waiver now that the badge resolves ([77d3a54](https://github.com/AraneaDev/Knossos-MCP/commit/77d3a545da6de20facc8520091ee47256f8550bd))
* **ci:** drop the MCP Observatory link waiver now that the badge resolves ([b9cffd0](https://github.com/AraneaDev/Knossos-MCP/commit/b9cffd05c1c5144afb16693bbebca525d2e6a36f))
* **ci:** stop binding host paths from inside the quality container ([188e93b](https://github.com/AraneaDev/Knossos-MCP/commit/188e93b727aaaf80224714ba521159e0e61e86f4))
* **cli:** emit architecture-summary JSON payload once ([7b0a147](https://github.com/AraneaDev/Knossos-MCP/commit/7b0a1470ed4544dc6ac87d5f56ecab68212c0f52))
* **discovery:** exclude build output and mutation-test sandboxes ([7982e46](https://github.com/AraneaDev/Knossos-MCP/commit/7982e46e0a50107b378e5b573d5c1e999cb9460f))
* **docker:** copy compose file and MCP registration into the quality image ([c61ab10](https://github.com/AraneaDev/Knossos-MCP/commit/c61ab10be875ee40cbd10b1186d36732dc6a41f8))
* **docker:** install pinned compose plugin in quality stage ([de40f44](https://github.com/AraneaDev/Knossos-MCP/commit/de40f44115038e316829c9af992862170c083806))
* **docker:** purge build headers so the runtime image clears the CVE gate ([6170cb6](https://github.com/AraneaDev/Knossos-MCP/commit/6170cb6fa8be77ce32253c627de41799c312a674))
* **query:** exclude test modules from dead-code nomination ([ab8a5e9](https://github.com/AraneaDev/Knossos-MCP/commit/ab8a5e93886a2b23540dfd8215a80ea203b280fb))
* **query:** report dead-code reasons as unfound, not proven absent ([e2bfbd2](https://github.com/AraneaDev/Knossos-MCP/commit/e2bfbd2a35174389f2c5bb728a417672f390e4a4))
* **ts-scanner:** prevent OOM and timeouts on real TypeScript projects ([7dcbc56](https://github.com/AraneaDev/Knossos-MCP/commit/7dcbc56ad0d02e3c1bbc3da95629e4575c95ffaa))
