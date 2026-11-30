# PR4 — Guides integrations

This change connects the PR1 content model and PR3 templates to existing SEO, navigation, article curation and callback behaviour. It neither imports the final content nor creates a release candidate. PR5 provides the importer/content package; the next staging candidate follows that work.

## Ownership and SEO

`Guide_Integration` in Greendawn Core registers optional Rank Math filters. Rank Math owns all rendered SEO tags and the JSON-LD script. The theme emits no additional SEO graph and remains usable without Rank Math or SCF.

| Record | Primary entity | Identity and limits |
| --- | --- | --- |
| Guide (`gdguide`) | Article | Corporate author and publisher: Greendawn Power Limited. Actual WordPress publication/modification timestamps. Optional genuine review date and published sources. |
| Guides hub Page | CollectionPage | Page-owned URL; no competing CPT archive or topic archive. |
| Regional Page | Service | Existing organisation as provider; named administrative area as service coverage. No invented branch, office, address, pricing or local project claims. |

The adapter reuses Rank Math's organisation ID, logo and existing organisation details. Within these managed records it replaces incompatible primary Article/BlogPosting/Service/Product/Event entries and removes personal editor/profile entities. Social author tags also use configured company profiles, omitting personal publishing-editor accounts. It does not change schema on existing Posts, service pages, campaigns or products. Explicit per-record `rank_math_rich_snippet=off` is honoured.

Native titles, descriptions, canonicals, social images and robots settings remain under Rank Math's control. The structured intro supplies a missing description. The SCF hero supplies a social image only when no explicit social image or featured image is set, with the attachment dimensions and alt text. The schema uses the structured hero photograph. A saved review date becomes `lastReviewed`; an empty date remains empty.

Hub search, topic and pagination parameters become `noindex`; other robots restrictions are preserved. The canonical filter resolves to the owning hub unless an explicit canonical is saved. **Rank Math suppresses its HTML canonical tag on noindex pages**; PR4 preserves that native behaviour. The graph still uses the owning URL. Draft, private, password-protected and preview records receive no extra managed schema; non-public records are rejected from the sitemap adapter even for signed-in editors.

## SCF content analysis

Verified with real **Secure Custom Fields 6.9.8** and **Rank Math 1.0.283**. Rank Math's native ACF module reads nested SCF repeater children, including paragraph, list, table-cell and FAQ text, exactly once. It refreshes edited values without saving. PR4 only supplies field heading levels through `rank_math/acf/config`; it adds no JavaScript analyser or duplicate hidden body.

In WordPress, keep Rank Math's **ACF module** enabled and the Guide/Page SEO controls enabled in Titles & Meta. Manual SEO overrides stay in the existing Rank Math panel. Its checks and scores are editorial assistance, not a guarantee of indexing, rankings or AI citations. The private search projection remains outside post content and outside the analyser.

Official integration references: [content analysis API](https://rankmath.com/kb/content-analysis-api/), [schema filters](https://rankmath.com/docs/filters-and-hooks/frontend/rich-snippets/), [metadata filters](https://rankmath.com/docs/filters-and-hooks/frontend/meta-data/), [breadcrumb filters](https://rankmath.com/docs/filters-and-hooks/frontend/breadcrumbs/).

## Existing shared components

| Component | PR4 behaviour |
| --- | --- |
| Theme/Rank Math breadcrumbs | Actual published Guides hub inserted before the Guide. Falls back to theme breadcrumbs if Rank Math breadcrumbs are disabled. No assumed hub URL or thin topic archive. |
| About, Workplace, Fleet, Public Charging, Aftercare related articles | Existing SCF selector accepts published Posts and Guides, with a post-type filter. Retains saved order, saved blanks and legacy Post selections; excludes non-public selections. Unset legacy slug defaults also resolve migrated Guides. |
| Homepage article cards | Already use manually curated title/URL/image records. Keep that editor model; no automatic replacement of destinations. |
| Related article track | Same shared card component; Guide card styles now belong to the existing internal-page stylesheet so mixed tracks work on service pages. |
| Reading-page CTAs | Ordinary enquiry links progressively enhance through the existing callback launcher, with validated EV charging intent. No additional form or submission endpoint. |

## Callback and campaign behaviour

Reading-page hero/supporting/final CTAs identify their existing controlled entry point and preselect EV charging. Visitors can return to the intent chooser. Unknown intent hints are ignored. Reopening the same journey preserves answers; an explicit change of intent clears previous project answers, notes, location, charger count and the hidden transport form, retaining common contact details. Product and campaign entry points retain their established priority.

The featured campaign notice remains available on hub, Guide and regional templates. Its pop-up still uses the existing session, delay/scroll and menu/drawer guards. The EV journey retains the drawer grant notice; aftercare and successful confirmation omit it. Optional charger count and notes remain directly visible on the contact step; aftercare uses its own count label.

Submissions still use native CF7, existing validation, email routing, consent gates and attribution capture. Controlled funnel events carry no names, contact details, notes or advertising identifiers. Sales submissions generate the existing conversion event once; aftercare keeps its established support classification.

## Verification and staging hand-off

`tests/integration/guides-integration.php` checks mixed selectors, public order, schema references, explicit schema disable, dates, staging restrictions and canonical overrides. The browser suite uses the real Rank Math plugin and native SCF editor to verify rendered graphs, metadata, nested analysis, mixed cards, intent handling, CF7 attribution/conversions and global notices on the new templates. Test fixtures run only in disposable `http://localhost:8080` WordPress, intercept outgoing email and are excluded from release ZIPs.

After the PR5 candidate is installed, review the imported content and its normal WordPress/Rank Math controls: title/description/social previews, intended indexability, sitemap membership, the corporate author, genuine review dates, sources and the selected organisation details. Also check mixed related articles, all three CTA journeys and featured notices on desktop, tablet and mobile. Keep staging's sitewide noindex protection. No staging or production content is changed by PR4.
