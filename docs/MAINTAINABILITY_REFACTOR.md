# Maintainability refactor

## Rules

- Move existing behavior before redesigning it.
- Keep WordPress hook names, callback signatures, public class methods, and stored data compatible during extraction.
- Move one cohesive responsibility at a time and run the existing checks after each move.
- Add or update an integration check when a moved workflow crosses a WordPress boundary.
- Do not combine refactoring with release-version changes or unrelated fixes.

## Progress

- [x] Extract social share definitions, normalization, and signed image URL generation into `FEU_Einsatz_Social_Share_Settings`; keep deprecated `FEU_Einsatz_Template_Helpers` forwarding methods for compatibility.
- [x] Move map preview methods into `FEU_Einsatz_Admin_Map_Preview_Trait`, preserving their methods on `FEU_Einsatz_Admin`.
- [x] Move report create/edit, URL review, and submission methods into `FEU_Einsatz_Admin_Report_Workflow_Trait`, preserving existing hook callbacks.
- [x] Move the setup wizard, setup status, settings history, and controlled reset flows into `FEU_Einsatz_Admin_Setup_Trait`.
- [x] Move participant administration and Mannschaft linkage handlers into `FEU_Einsatz_Admin_Participants_Trait`.
- [x] Move plugin and WordPress dashboard summaries into `FEU_Einsatz_Admin_Dashboard_Trait`.
- [x] Move address geocoding and OSM street geometry into `FEU_Einsatz_Admin_Street_Geometry_Trait`.
- [x] Split the former template helper monolith into focused area, report asset, map settings, map markup, street geometry, map cache, and report context traits.
- [x] Add an integration assertion for the new social share service and its compatibility facade.
- [ ] Move remaining settings-page actions and data preparation out of `FEU_Einsatz_Admin` and its large template.
- [ ] Separate statistics and report-list query responsibilities from `FEU_Einsatz_Admin`.
- [ ] Review trait boundaries and convert groups with independent data needs to injected services where doing so meaningfully reduces coupling.
- [ ] Apply a consistent PHP style and static-analysis baseline to new or touched code, then address legacy areas incrementally.
- [ ] Run the complete PHP lint and WordPress integration workflow in CI before release.

## Current constraints

The local environment does not have PHP CLI installed. Node-based tests can run locally; PHP lint and WordPress integration checks are configured in `.github/workflows/ci.yml` and require CI or a PHP/WordPress environment.
