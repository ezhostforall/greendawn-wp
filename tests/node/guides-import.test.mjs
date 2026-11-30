import assert from 'node:assert/strict';
import { test } from 'node:test';
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
const root = fileURLToPath(new URL('../../', import.meta.url));

test('pilot/full WXR and manifest are deterministic outputs of the installed field contract', () => {
	const generated = spawnSync(process.execPath, ['scripts/generate-guides.mjs', '--check'], { cwd: root, encoding: 'utf8' });
	assert.equal(generated.status, 0, generated.stdout + generated.stderr);
	const manifest = JSON.parse(readFileSync(new URL('../../content/guides/import/Greendawn_Guides_Import_Manifest.json', import.meta.url)));
	assert.deepEqual(manifest.counts, { hubs: 1, guides: 12, regions: 5, topics: 7, media: 1, routing_parents: 1 });
	assert.equal(Object.keys(manifest.question_coverage).length, 50);
	for (const [name, expected] of Object.entries(manifest.files)) {
		const bytes = readFileSync(new URL(`../../content/guides/import/${name}`, import.meta.url));
		assert.equal(createHash('sha256').update(bytes).digest('hex'), expected.sha256);
		const parsed = spawnSync(process.env.PHP_BINARY ?? 'php', ['-r', '$d=new DOMDocument(); if(!$d->loadXML(stream_get_contents(STDIN),LIBXML_NONET)){exit(1);} echo $d->getElementsByTagName("item")->length;'], { input: bytes, encoding: 'utf8' });
		assert.equal(parsed.status, 0, parsed.stderr);
		assert.equal(Number(parsed.stdout), name.includes('Pilot') ? 6 : 20);
	}
});
