# Graph Report - Airlines  (2026-12-17)

## Corpus Check
- 65 files · ~183,168 words
- Verdict: corpus is large enough that graph structure adds value.
- Unclassified: 3 file(s) not represented in the graph (top: (none) 3)

## Summary
- 714 nodes · 1451 edges · 53 communities (22 shown, 31 thin omitted)
- Extraction: 97% EXTRACTED · 3% INFERRED · 0% AMBIGUOUS · INFERRED: 39 edges (avg confidence: 0.85)
- Token cost: 0 input · 0 output

## Graph Freshness
- Built from commit: `72aa8063`
- Run `git rev-parse HEAD` and compare to check if the graph is stale.
- Run `graphify update .` after code changes (no API cost).

## Community Hubs (Navigation)
- FDatepicker
- FDatepicker
- FDatepicker
- FDatepicker
- FDatepicker
- quizmaker.php
- ticket.php
- super_admin.php
- materialize.min.js
- materialize.js
- theme.js
- _classCallCheck
- index.php
- admin.php
- da
- QuizMaker/admin.php
- submissions.php
- db_connect.php
- fa
- q
- interface
- theme.php
- cash
- Improve UI
- materialize/README.md
- CHANGELOG.md
- fDatepicker
- CLAUDE.md
- .claude/CLAUDE.md

## God Nodes (most connected - your core abstractions)
1. `FDatepicker` - 52 edges
2. `FDatepicker` - 52 edges
3. `FDatepicker` - 52 edges
4. `FDatepicker` - 52 edges
5. `FDatepicker` - 52 edges
6. `_classCallCheck()` - 24 edges
7. `_possibleConstructorReturn()` - 22 edges
8. `n()` - 18 edges
9. `attachAutocompleteTo()` - 12 edges
10. `createItemBlock()` - 10 edges

## Surprising Connections (you probably didn't know these)
- `is_super_admin()` --calls--> `auth_role()`  [INFERRED]
  students.php → includes/auth.php
- `is_admin()` --calls--> `auth_role()`  [INFERRED]
  super_admin.php → includes/auth.php
- `is_super_admin()` --calls--> `auth_role()`  [INFERRED]
  super_admin.php → includes/auth.php
- `is_admin()` --calls--> `auth_role()`  [INFERRED]
  students.php → includes/auth.php
- `f()` --indirect_call--> `g()`  [INFERRED]
  materialize/js/materialize.js → materialize/js/materialize.min.js

## Import Cycles
- None detected.

## Communities (53 total, 31 thin omitted)

### Community 5 - "quizmaker.php"
Cohesion: 0.07
Nodes (41): addItem(), addLegRowToItem(), applyCabinFilter(), attachAutocompleteTo(), ensureAllAirportsLoaded(), escapeHtml(), getMatches(), getMatchesSync() (+33 more)

### Community 6 - "ticket.php"
Cohesion: 0.08
Nodes (22): addLeg(), applyCabinFilter(), attachSeatNumberPickerHandlers(), openSeatPicker(), buildSummaryAndOpen(), clearSeatSelections(), createCabinHeader(), createLegRow() (+14 more)

### Community 7 - "super_admin.php"
Cohesion: 0.07
Nodes (18): _allowed_roles(), _auth_normalize_session(), _auth_redirect(), auth_role(), require_auth(), areAllCollapsed(), is_admin(), is_super_admin() (+10 more)

### Community 8 - "materialize.min.js"
Cohesion: 0.16
Nodes (34): L(), a(), b(), C(), _classCallCheck(), D(), E(), f() (+26 more)

### Community 9 - "materialize.js"
Cohesion: 0.09
Nodes (19): a(), ba(), each(), find(), getSelectMultiple_(), getSelectSingle_(), getValue(), getWavesEffectElement() (+11 more)

### Community 10 - "theme.js"
Cohesion: 0.44
Nodes (8): apply(), cookiePath(), getCookie(), getTheme(), init(), normalize(), persist(), updateControls()

### Community 11 - "_classCallCheck"
Cohesion: 0.16
Nodes (24): Autocomplete(), Carousel(), CharacterCounter(), Chips(), _classCallCheck(), Collapsible(), Datepicker(), Dropdown() (+16 more)

### Community 12 - "index.php"
Cohesion: 0.21
Nodes (13): applyCabinFilter(), computeType(), createCabinHeader(), fixFloatingLabels(), generateSeatLayout(), getTakenSeatsExcludingCurrent(), handleAge(), markTakenSeatsDisabled() (+5 more)

### Community 13 - "admin.php"
Cohesion: 0.16
Nodes (6): closeModal(), go(), render(), startAutoplay(), stopAutoplay(), updateSaveState()

### Community 14 - "da"
Cohesion: 0.18
Nodes (11): ca(), da(), ea(), J(), K(), O(), T(), u() (+3 more)

### Community 15 - "QuizMaker/admin.php"
Cohesion: 0.28
Nodes (11): buildAirportCard(), buildCardShell(), compileQuestions(), container, el(), fetchCountries(), moveDown(), moveUp() (+3 more)

### Community 16 - "submissions.php"
Cohesion: 0.18
Nodes (4): code_to_label(), norm_code(), norm_date(), normalize_legs_to_codes()

### Community 17 - "db_connect.php"
Cohesion: 0.38
Nodes (8): __call(), db_connect(), db_try_connect(), __get(), __isset(), real(), __set(), unwrap()

### Community 18 - "fa"
Cohesion: 0.31
Nodes (9): aa(), C(), D(), e(), F(), fa(), m(), N() (+1 more)

### Community 19 - "q"
Cohesion: 0.42
Nodes (9): p(), q(), b(), c(), d(), e(), f(), k() (+1 more)

### Community 20 - "interface"
Cohesion: 0.25
Nodes (7): interface, default_prompt, display_name, short_description, policy, allow_implicit_invocation, products

### Community 21 - "theme.php"
Cohesion: 0.53
Nodes (4): tours_theme_cookie_path(), tours_theme_current(), tours_theme_set(), tours_theme_valid()

### Community 22 - "cash"
Cohesion: 0.32
Nodes (8): cash(), Component(), getData(), getDataCache(), registerEvent(), removeData(), setData(), unique()

### Community 45 - "Improve UI"
Cohesion: 0.18
Nodes (9): Design plan template, 1. Select the surface, 2. Reconstruct the local system, 3. Prove findings, 4. Vet findings, 5. Report, 6. Specify selected changes, Boundaries (+1 more)

### Community 46 - "materialize/README.md"
Cohesion: 0.18
Nodes (10): Changelog, Contributing, Copyright and license, Documentation, Documentation for previous releases, Quickstart:, Running documentation locally, Supported Browsers: (+2 more)

### Community 47 - "CHANGELOG.md"
Cohesion: 0.20
Nodes (9): 2025-07-11, 2025-07-20, 2025-08-02, Fri Feb 28 2020, Fri Nov 01 2019, Tue Nov 05 2019, Tue Nov 15 2019, Tue Nov 23 2019 (+1 more)

### Community 48 - "fDatepicker"
Cohesion: 0.33
Nodes (5): Description, Documentation, fDatepicker, Installation, Usage

## Knowledge Gaps
- **31 thin communities (<3 nodes) omitted from report** — run `graphify query` to explore isolated nodes.

## Suggested Questions
_Questions this graph is uniquely positioned to answer:_

- **Why does `cash()` connect `cash` to `materialize.min.js`, `materialize.js`?**
  _High betweenness centrality (0.007) - this node is a cross-community bridge._
- **Should `FDatepicker` be split into smaller, more focused modules?**
  _Cohesion score 0.10412299091544375 - nodes in this community are weakly interconnected._
- **Why does `n()` connect `materialize.min.js` to `q`?**
  _High betweenness centrality (0.006) - this node is a cross-community bridge._
- **Should `FDatepicker` be split into smaller, more focused modules?**
  _Cohesion score 0.10412299091544375 - nodes in this community are weakly interconnected._
- **Should `FDatepicker` be split into smaller, more focused modules?**
  _Cohesion score 0.10740203193033382 - nodes in this community are weakly interconnected._
- **Should `FDatepicker` be split into smaller, more focused modules?**
  _Cohesion score 0.10740203193033382 - nodes in this community are weakly interconnected._
- **Should `FDatepicker` be split into smaller, more focused modules?**
  _Cohesion score 0.10740203193033382 - nodes in this community are weakly interconnected._