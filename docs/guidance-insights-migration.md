# Guidance and Insights route correction

| Content | Canonical route |
| --- | --- |
| Structured hub Page | `/guidance/` |
| Structured Guide (`gdguide`) | `/guidance/{slug}/` |
| Existing Guides blog category | `/guides/` with the current category-base configuration |
| Existing blog posts | Their existing category-based `/guides/{slug}/` or `/editorial/{slug}/` URLs |
| Assigned Posts index Page | Its editable Page permalink, intended to become `/insights/` |

Core's CPT base is now `Guides::BASE`. Collision checks and import preflight use that same base. A separate rewrite version refreshes the rules once on upgrade, without requiring a manual Permalinks save or a field-schema change. Public permalinks, related cards, schema and sitemap entries follow WordPress's new CPT permalink. Existing explicit SEO overrides are preserved and should be reviewed on staging.

Exact unresolved `/guides/{slug}/` aliases redirect only to an existing published, unprotected Guide's current permalink. Existing resolved Pages, categories and native Posts take precedence. There is no blanket `/guides/` redirect. Previously approved importer migration redirects continue resolving their destination by native ID, so they follow the new Guide permalink directly. GET/HEAD attribution queries survive redirects; submissions are not redirected by Core.

The theme reads its listing H1 from the Page assigned under Settings → Reading, with an Insights fallback when no title exists. It does not hard-code an Insights title over an editor's chosen title. Native breadcrumbs, pagination and category return links already derive from that Page. New default footer/homepage links now do too; deliberately saved field/menu URLs remain editable.

## Staging installation and checks

1. Merge the PR after CI passes, then build and install a matching candidate of **both theme and Greendawn Core** on staging33. This PR does not publish, rename or re-import existing WordPress records.
2. Keep the existing hub Page at `/guidance/`, using the Greendawn Guides template. Keep the Guides category slug `guides`; preserve the existing category-base setting and blog post permalink structure.
3. Rename the existing assigned Posts Page to **Insights**, with slug `insights`. Keep that same Page assigned under Settings → Reading. No new Posts index Page is required. Check Page-linked menu items; update any manually saved custom links or SCF destinations still pointing at `/blog/`.
4. Confirm `/guidance/` lists all twelve Guides. Test topic/search filters, a Guide, related cards and all five regional Pages. Verify `/guidance/{slug}/` returns 200 and its canonical/schema/sitemap URLs agree, with any intentional SEO overrides accounted for.
5. Confirm the existing Guides and Editorial blog archives and their articles return 200. In particular test `/guides/ozev-ev-charger-grants-from-april-2026/` and `/guides/ev-charging-for-car-dealership/`, which returned 404 during the audit. Their URLs must not move to Guidance.
6. Test a moved Guide's old `/guides/{slug}/?utm_source=ads&gclid=test` URL: one 301 directly to the new Guide, retaining the query. Existing native content wins if it occupies the old URL. No root `/guides/` → `/guidance/` rule should be added in Rank Math.
7. Confirm Insights uses its Page title on its first and paginated listing pages. Test `/blog/` and `/blog/page/2/` redirect directly to the equivalent assigned index URL after the rename, with attribution retained. Individual blog article URLs remain unchanged.
8. In the existing G08 Guide, **Owning, financing or using an operator-funded model**, remove the SCF **Sources** row titled **Published finance and payment options**, linking to `/funding-and-finance/`. Save the Guide. Leave the Guide copy and the Funding and Finance Page unchanged. This is the only existing content edit required by this PR; installing code does not overwrite SCF content.
9. Check desktop, tablet and mobile navigation, layout and callback launchers without submitting test leads. Clear the staging page cache after installation and Page renames.

## Import pack compatibility

The regenerated pilot/full XML, route CSV and manifest use `/guidance/` while retaining stable source keys such as `hub:guides` and `guide:G08`. There is no need to re-import installed content for this route change. The G08 source is absent in the updated full pack. Old XML proposing `/guides/` is rejected with an instruction to obtain the updated pack, so it cannot move the hub back onto the blog category. Existing imported records and batch snapshots are retained.

Review optional Rank Math redirects for stale root `/guides/` or broad Advice rules left from temporary staging changes. Core does not edit third-party redirect settings or production content. Promotion to production remains a separate step after staging verification.
