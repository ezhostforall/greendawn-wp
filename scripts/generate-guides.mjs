import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const args = process.argv.slice(2);
const data = JSON.parse(fs.readFileSync(path.join(root, 'content/guides/greendawn-guides.json'), 'utf8'));
const php = spawnSync(process.env.PHP_BINARY ?? 'php', [path.join(root, 'scripts/export-guide-fields.php')], { encoding: 'utf8' });
if (php.status !== 0) throw new Error(php.stderr || 'PHP field contract unavailable.');
const contract = JSON.parse(php.stdout);
const fail = message => { throw new Error(message); };
const keys = new Set(data.records.map(record => record.key));
if (keys.size !== data.records.length || data.schema !== contract.version || data.author !== 'Greendawn Power Limited') fail('Dataset identity/contract mismatch.');
function fields(values, definitions, top = false, prefix = '') {
 const allowed = new Set(definitions.map(field => top ? field.name.slice(prefix.length) : field.name));
 for (const key of Object.keys(values)) if (!allowed.has(key)) fail(`Unknown field ${key}`);
 for (const field of definitions) {
  const key = top ? field.name.slice(prefix.length) : field.name;
  if (!(key in values)) continue;
  const value = values[key];
  if (field.type === 'repeater') {
   if (!Array.isArray(value) || value.length > field.max) fail(`Invalid repeater ${key}`);
   for (const row of value) fields(row, field.sub_fields);
  } else if (field.type === 'relationship' || (field.type === 'taxonomy' && field.multiple)) {
   if (!Array.isArray(value) || value.length > (field.max ?? 100)) fail(`Invalid relationship ${key}`);
   for (const ref of value) if (!keys.has(ref) && !data.topics.some(topic => topic.key === ref)) fail(`Missing reference ${ref}`);
  } else if (['image', 'post_object', 'taxonomy'].includes(field.type)) {
   if (value !== 0 && !keys.has(value) && !data.topics.some(topic => topic.key === value)) fail(`Missing reference ${value}`);
  } else if (typeof value !== 'string') fail(`Expected text in ${key}`);
 }
}
for (const record of data.records) {
 if (contract.fields[record.kind]) fields(record.fields, contract.fields[record.kind], true, contract.prefixes[record.kind]);
 else if (!['container', 'media'].includes(record.kind)) fail('Unsupported kind.');
 if (record.kind !== 'media' && !/^\/(?:[a-z0-9-]+\/)+$/.test(record.path)) fail(`Invalid path ${record.path}`);
}
const corpus = JSON.stringify(data.records);
if (/Review note|Suggested reviewer|C\d\d\b|£250|£300|£1,600|two-to-six-year/.test(corpus)) fail('Editorial/withheld material in public payload.');
const coverage = Object.keys(data.question_coverage).sort();
if (coverage.join(',') !== Array.from({ length: 50 }, (_, i) => `Q${String(i + 1).padStart(2, '0')}`).join(',')) fail('Fifty-question coverage incomplete.');
const escape = value => String(value).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;').replaceAll("'", '&apos;');
const cdata = value => `<![CDATA[${String(value).replaceAll(']]>', ']]]]><![CDATA[>')}]]>`;
const idFor = key => 81000 + data.records.findIndex(record => record.key === key);
function compile(pilot) {
 const selected = pilot ? data.records.filter(record => data.pilot.includes(record.key)) : data.records;
 const included = new Set(selected.map(record => record.key));
 const records = selected.map(record => {
  const item = structuredClone(record);
  for (const key of ['related', 'guides']) if (item.fields[key]) item.fields[key] = item.fields[key].filter(ref => included.has(ref));
  return item;
 });
 let xml = '<?xml version="1.0" encoding="UTF-8"?>\n<rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/">\n<channel>\n<title>Greendawn Guides</title><link>https://greendawn.co.uk/</link><description>Structured draft import</description><language>en-GB</language><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://greendawn.co.uk/</wp:base_site_url><wp:base_blog_url>https://greendawn.co.uk/</wp:base_blog_url>\n';
 xml += '<wp:author><wp:author_id>1</wp:author_id><wp:author_login>greendawn-content</wp:author_login><wp:author_email></wp:author_email><wp:author_display_name>Greendawn Power Limited</wp:author_display_name><wp:author_first_name></wp:author_first_name><wp:author_last_name></wp:author_last_name></wp:author>\n';
 for (const [index, topic] of data.topics.entries()) xml += `<wp:term><wp:term_id>${91000 + index}</wp:term_id><wp:term_taxonomy>gdguide_topic</wp:term_taxonomy><wp:term_slug>${escape(topic.slug)}</wp:term_slug><wp:term_parent></wp:term_parent><wp:term_name>${cdata(topic.name)}</wp:term_name><wp:term_description></wp:term_description></wp:term>\n`;
 for (const record of records) {
  const payload = { dataset: data.dataset, format: data.format, schema: data.schema, revision: data.revision, topic_definitions: data.topics, ...record };
  const type = record.kind === 'guide' ? 'gdguide' : record.kind === 'media' ? 'attachment' : 'page';
  xml += `<item><title>${cdata(record.title)}</title><link>${escape(`https://greendawn.co.uk${record.path || '/'}`)}</link><dc:creator>greendawn-content</dc:creator><guid isPermaLink="false">${escape(`https://greendawn.co.uk/?greendawn-import=${record.key}`)}</guid><content:encoded></content:encoded><excerpt:encoded></excerpt:encoded><wp:post_id>${idFor(record.key)}</wp:post_id><wp:post_date>2026-11-27 00:00:00</wp:post_date><wp:post_date_gmt>2026-11-27 00:00:00</wp:post_date_gmt><wp:comment_status>closed</wp:comment_status><wp:ping_status>closed</wp:ping_status><wp:post_name>${escape(record.path.split('/').filter(Boolean).at(-1) ?? 'greendawn-import-media')}</wp:post_name><wp:status>draft</wp:status><wp:post_parent>${record.parent ? idFor(record.parent) : 0}</wp:post_parent><wp:menu_order>0</wp:menu_order><wp:post_type>${type}</wp:post_type><wp:post_password></wp:post_password><wp:is_sticky>0</wp:is_sticky>`;
  if (record.kind === 'media') xml += `<wp:attachment_url>${escape(record.source_url)}</wp:attachment_url>`;
  xml += `<wp:postmeta><wp:meta_key>_greendawn_guides_payload</wp:meta_key><wp:meta_value>${cdata(JSON.stringify(payload))}</wp:meta_value></wp:postmeta></item>\n`;
 }
 xml += '</channel></rss>\n';
 return { xml, records };
}
const full = compile(false); const pilot = compile(true);
const manifest = { dataset: data.dataset, format: data.format, schema: data.schema, revision: data.revision, author: data.author, source_document: data.source_document, source_sha256: data.source_sha256, counts: { hubs: 1, guides: 12, regions: 5, topics: data.topics.length, media: 1, routing_parents: 1 }, pilot_keys: data.pilot, files: Object.fromEntries([['Greendawn_Guides_Pilot.xml', pilot.xml], ['Greendawn_Guides_Content.xml', full.xml]].map(([name, xml]) => [name, { sha256: createHash('sha256').update(xml).digest('hex'), bytes: Buffer.byteLength(xml) }])), routes: full.records.filter(record => record.kind !== 'media').map(({ key, kind, title, path, parent, topics, fields: values }) => ({ key, kind, title, path, parent, topics, related: values.related ?? values.guides ?? [], route_status: 'proposed; target-site preflight required' })), topics: data.topics, media: full.records.filter(record => record.kind === 'media'), question_coverage: data.question_coverage, editorial_adjustments: data.editorial_adjustments };
const csv = value => `"${String(value ?? '').replaceAll('"', '""')}"`;
const routes = [['stable_key', 'kind', 'title', 'proposed_path', 'initial_status'], ...full.records.filter(record => record.kind !== 'media').map(record => [record.key, record.kind, record.title, record.path, 'draft'])].map(row => row.map(csv).join(',')).join('\n') + '\n';
const outputs = { 'Greendawn_Guides_Routes.csv': routes, 'Greendawn_Guides_Pilot.xml': pilot.xml, 'Greendawn_Guides_Content.xml': full.xml, 'Greendawn_Guides_Import_Manifest.json': `${JSON.stringify(manifest, null, 2)}\n` };
for (const [name, bytes] of Object.entries(outputs)) {
 const file = path.join(root, 'content/guides/import', name);
 if (args.includes('--check')) { if (!fs.existsSync(file) || fs.readFileSync(file, 'utf8') !== bytes) fail(`Regenerate ${name}`); }
 else fs.writeFileSync(file, bytes);
}
console.log(`Guides pack ${args.includes('--check') ? 'verified' : 'generated'}: 1 hub, 12 Guides, 5 regions; pilot has 4 content records; 50 questions mapped.`);
