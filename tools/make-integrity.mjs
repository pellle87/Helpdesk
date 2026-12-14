// Writes helpdesk/integrity.json: the SHA-256 of every program file in the release.
// The helpdesk compares its files with it (Administration → Update → Integrity check)
// and points out changed, missing and extra files. The manifest is signed with
// tools/sign-release.mjs --integrity (helpdesk/integrity.json.sig).
//
// Usage: node tools/make-integrity.mjs
//
// Excluded (data that the installation writes itself): config.php, storage/, *.log,
// .git and the manifest files themselves. helpdesk/src/Integrity.php uses the same rules.

import { createHash } from 'node:crypto';
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const root = 'helpdesk';

function skip(relative) {
    return relative === 'config.php'
        || relative === 'integrity.json'
        || relative === 'integrity.json.sig'
        || relative === 'storage'
        || relative.startsWith('storage/')
        || relative.endsWith('.log')
        || relative.split('/').includes('.git');
}

function walk(dir, prefix, files) {
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const relative = prefix === '' ? entry.name : `${prefix}/${entry.name}`;

        if (skip(relative)) {
            continue;
        }

        const path = join(dir, entry.name);

        if (entry.isDirectory()) {
            walk(path, relative, files);
        } else if (entry.isFile()) {
            files[relative] = createHash('sha256').update(readFileSync(path)).digest('hex');
        }
    }

    return files;
}

const bootstrap = readFileSync(join(root, 'src/bootstrap.php'), 'utf8');
const match = bootstrap.match(/APP_VERSION', '([0-9.]+)'/);

if (!match) {
    console.error('APP_VERSION not found in helpdesk/src/bootstrap.php');
    process.exit(2);
}

const found = walk(root, '', {});
const files = {};

// Sorted, so that the same files always give the same manifest
for (const name of Object.keys(found).sort()) {
    files[name] = found[name];
}

const manifest = {
    format: 'helpdesk-integrity/1',
    version: match[1],
    files: files,
};

writeFileSync(join(root, 'integrity.json'), JSON.stringify(manifest, null, 1) + '\n');
console.log(`${root}/integrity.json written (${Object.keys(files).length} files, version ${match[1]})`);
