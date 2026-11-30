# Guides content import

The operational hand-off is [Greendawn Guides Import Readme](../content/guides/import/Greendawn_Guides_Import_Readme.md). The canonical reviewed dataset, deterministic pilot/full WXR files, checksums, question ownership and proposed route list live in `content/guides/`.

Core owns the portable package validator, narrowly scoped WordPress Importer adapter and nonce/capability-protected Tools screen. No import runs on activation. Marked packages require a read-only preflight, native draft staging and explicit finalisation. Stable source keys and native-ID maps keep pilot/full and repeat imports consistent. Canonical field validation occurs before mutation; baseline comparisons preserve editor changes. Original snapshots and checkpoints support guarded recovery without deleting shared attachments or terms. Exact-path migration redirects resolve to native published IDs and retain query attribution.

The theme only adds optional plain-text URL linking to reading sections and regional FAQs. Existing component behaviour remains unchanged unless requested.

Verification includes deterministic compiler tests, real native WordPress Importer lifecycle tests in `tests/integration/guides-import.php`, and browser coverage of administrator preflight/staging and migration redirects. The PHP integration fixture is limited to the disposable local environment and cleans up its content records. Ordinary public requests do not parse the pack or run import work.

WordPress Importer 0.9.7 and 0.9.4 are explicitly verified. The disposable setup runs the full native import lifecycle on both versions and leaves 0.9.7 active for browser upload tests. Preflight reports an unsupported installed version, rather than implying that the plugin is missing.

For the current Guidance/Insights namespace correction and existing-site checks, see [Guidance and Insights migration](guidance-insights-migration.md).
