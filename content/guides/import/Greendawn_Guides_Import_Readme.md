# Greendawn Guides — staging import guide

This pack supplies one Guides hub, twelve national Guides and five regional Pages. It accounts for all fifty approved questions. Grant amounts and eligibility remain maintained on the existing Workplace Charging Grant campaign, linked from G07. The twelve unresolved items are deferred in `docs/guides-deferred-items.md`; no survey pricing is included. The visible corporate author is **Greendawn Power Limited**.

## Files and prerequisites

- `Greendawn_Guides_Pilot.xml`: hub, G02, G03 and R01, plus a routing parent and shared media reference.
- `Greendawn_Guides_Content.xml`: all eighteen content records, plus that parent and media reference.
- `Greendawn_Guides_Import_Manifest.json`: stable keys, proposed routes, source provenance, question coverage and file checksums.
- `Greendawn_Guides_Routes.csv`: proposed route review list. The target site's preflight report determines actual ownership and mappings.

Install the matching PR5 candidate of **both Greendawn theme and Greendawn Core** before importing. PR1–PR4 alone do not include the adapter. The tested stack is WordPress 7.1, Secure Custom Fields 6.9.8 and WordPress Importer 0.9.7 (with 0.9.4 also supported and tested). The adapter checks Importer compatibility, SCF, PHP DOM, templates and pretty permalinks before proceeding. Take a database and uploads backup. Use protected, non-indexable staging first.

Installing or activating the candidate does not import or publish content. These files have not been run against staging, so existing staging IDs and route owners must be checked there.

## 1. Preflight the pilot

1. Open **Tools → Greendawn Guides Import** as an administrator. Select `Greendawn_Guides_Pilot.xml` and choose **Run read-only preflight**.
2. Review every row, including the actual URL, existing route owner and suggested legacy articles. This step only saves a private report; it does not change page content.
3. Where a matching existing Page or Guide should receive the approved content, enter its native WordPress ID. A matching legacy Post requires an explicit ID and migration acknowledgement. Enter `create` only when deliberately retaining a similarly named article and creating a separate Guide. An occupied target route must still be resolved.
4. Re-run **Preflight these record mappings** until the report is `prepared`. Do not rename URLs to bypass a collision. The adapter blocks unintended `-2` routes.

The `/guidance/` hub must be mapped if it already exists. Existing `/areas/` is reused without changes; otherwise a draft routing parent is added. This parent is separate from the eighteen content records. An explicitly mapped regional Page keeps its current URL and ID, including a root-level URL; proposed `/areas/.../` routes apply to newly created regional Pages.

## 2. Stage through the standard WordPress importer

1. From the prepared report, open **WordPress Import** and upload the **same XML file**.
2. Map the transport author to an existing administrator. Do not create a new user. The public corporate author comes from the approved SCF content.
3. Submit the import. The adapter prevents remote attachment fetching and native term/meta/comment writes for this marked pack. It records target IDs and stages new records as drafts. Existing mapped content remains unchanged at this point.
4. Return to the batch report. Its status should be `imported` and offer **Finalise reviewed batch**.

Uploading this marked XML without a prepared report is blocked. Unrelated WordPress imports retain their ordinary behaviour. Pilot and full files use the same permanent source keys, so the full import recognises the pilot's records.

## 3. Finalise and review

1. Read the mappings again, acknowledge the backup and finalise **without publishing** first. This resolves native target IDs, nested SCF rows, related Guides, topic terms, links and media.
2. Preview the new drafts. Existing published/private/scheduled records retain their status when their approved content is applied, so map and finalise them only when ready to change them.
3. Check the hub, a long Guide, a comparison table, FAQs, sources, related cards and the regional template. Check desktop, tablet and mobile; verify contact/callback journeys, campaign links, breadcrumbs and attribution.
4. Confirm the grant campaign remains the maintained owner of grant eligibility and amounts. Review the twelve deferred subjects before adding any new claims. Imported review dates are deliberately blank; source check dates come from the reviewed copy, not the import date.
5. When satisfied, use the batch's explicit publish option to publish complete drafts. The adapter validates the complete batch before applying it and admits only that batch's valid related draft Guides during publication. Check public URLs, internal links and Rank Math output with and without optional plugins.

The generic company engineers image is copied only from the matching theme's verified bundled asset, or reused from a matching native attachment. Existing attachment alt text is retained. No arbitrary remote media is downloaded. Local proof appears only where the source copy supports it; the pack does not imply that the generic photo documents a regional project.

## 4. Import the full pack

Repeat preflight, standard WordPress import and finalisation using `Greendawn_Guides_Content.xml`. Review all additional route owners and any explicit legacy Post migrations. Pilot records retain their IDs. New Guides and regional Pages remain drafts until explicitly published. The routing parent may remain draft: it is not an index landing page to publish automatically.

For an acknowledged published legacy Post migration, the adapter preserves its native ID and unrelated metadata, moves the approved content to the Guide type, and adds an exact old-path 301 to the new public permalink. Advertising and UTM query parameters survive the redirect. Test these redirects before changing menus or removing old links.

## Repeat imports and editor changes

An unchanged payload is a no-op, including when an editor has subsequently changed its content. A changed payload is compared field by field with the last imported baseline. A differing editor value creates a conflict and blocks finalisation by default. Review the private report; explicitly choosing **keep editor changes** retains conflicting fields while applying the other incoming fields. Nested repeater structures are compared as a field, not silently merged row by row. Download reports before substantial edits.

Do not remove the protected source-key or baseline metadata. Do not manually import the raw JSON into SCF: the adapter performs reference remapping and validation.

## Interrupted imports and recovery

If native WordPress import stops, upload the same file again while its prepared checkpoint is current (within 24 hours, same administrator). The adapter resumes staged IDs rather than allocating duplicates. Refresh the report first to establish which stage completed.

Finalisation records original snapshots and per-record checkpoints. A failure attempts to restore only values the batch can prove it wrote. If a process died while holding a lock, wait until the operation has stopped; recovery becomes available after ten minutes. Use the batch's restore action before preparing a fresh batch. A partial write that cannot be proved to match the original or intended values is flagged for manual review against the private snapshot and backup; it is not overwritten automatically.

Rollback restores managed fields, original native content/type/status, template and topic assignments for existing records whose checkpoint still matches. New imported records return to draft rather than being deleted. Shared media and terms are retained. Later editor changes cause a rollback conflict and are preserved. Batch-owned redirects are removed only for successfully restored records. Keep reports private: they contain content snapshots. A full database/uploads backup remains the recovery method for unrelated changes or an unresolvable partial write.

## Release sequence

Merge PR5 after its checks pass, build the matching candidate, install theme and Core on staging, and run the pilot before the full pack. Record actual IDs, redirects and checks in the downloaded reports. Production publication and promotion require their own staging approval; this PR performs neither.

## Maintaining the pack

The canonical source is `content/guides/greendawn-guides.json`, derived from the reviewed 27 November 2026 copy deck with provenance and exclusions recorded. After an approved content edit, run `pnpm guides:generate`, then `pnpm guides:check` and the import tests. The compiler reads the installed PHP field definitions; generated XML and the manifest must be committed together. PHP with DOM is needed for validation. Do not edit generated XML independently.

## Upload troubleshooting

The complete XML is about 131 KB, below the importer's 2 MB package limit. Preflight distinguishes a wrong filename extension, an empty or oversized file, PHP's upload errors, and an unavailable temporary HTTP upload. A PHP error is a hosting/upload failure, rather than proof that the XML exceeds the importer limit. Retain the exact error text and code when reporting a problem. No temporary server paths are shown. The same nonce, administrator permissions, genuine-HTTP-upload check, bounded read and strict XML validation still apply.
