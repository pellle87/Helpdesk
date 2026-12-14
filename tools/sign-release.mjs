// Signs a release zip with Ed25519 and ML-DSA-65 (post-quantum) and writes <zip>.sig (JSON).
// Needs Node.js 24+ (OpenSSL 3.5) for ML-DSA.
//
// Usage: node tools/sign-release.mjs Helpdesk_0.56.zip
//        node tools/sign-release.mjs --integrity helpdesk/integrity.json
// Private keys (PEM, PKCS#8) come from the environment variables HELPDESK_SIGN_ED25519 and HELPDESK_SIGN_MLDSA.
//
// The signed message is "helpdesk-release:v1:<file name>:<sha256 of the zip in hex>",
// or for the integrity manifest "helpdesk-integrity:v1:<version>:<sha256 of integrity.json in hex>".
// helpdesk/src/ReleaseSignature.php builds the same messages and checks both signatures.

import { createHash, createPrivateKey, sign } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { basename } from 'node:path';

const integrity = process.argv[2] === '--integrity';
const zipPath = integrity ? process.argv[3] : process.argv[2];

if (!zipPath) {
    console.error('Usage: node tools/sign-release.mjs <zip> | --integrity <integrity.json>');
    process.exit(2);
}

const ed25519Pem = process.env.HELPDESK_SIGN_ED25519 || '';
const mldsaPem = process.env.HELPDESK_SIGN_MLDSA || '';

if (!ed25519Pem || !mldsaPem) {
    console.error('HELPDESK_SIGN_ED25519 and HELPDESK_SIGN_MLDSA must both be set.');
    process.exit(3);
}

const name = basename(zipPath);
const content = readFileSync(zipPath);
const sha256 = createHash('sha256').update(content).digest('hex');
let version = '';

if (integrity) {
    version = JSON.parse(content.toString('utf8')).version || '';

    if (!/^[0-9.]+$/.test(version)) {
        console.error('The manifest has no valid version.');
        process.exit(5);
    }
}

const message = Buffer.from(integrity
    ? `helpdesk-integrity:v1:${version}:${sha256}`
    : `helpdesk-release:v1:${name}:${sha256}`);

const ed25519Key = createPrivateKey(ed25519Pem);
const mldsaKey = createPrivateKey(mldsaPem);

if (ed25519Key.asymmetricKeyType !== 'ed25519' || mldsaKey.asymmetricKeyType !== 'ml-dsa-65') {
    console.error('Wrong key types: expected ed25519 and ml-dsa-65.');
    process.exit(4);
}

const signature = integrity ? {
    format: 'helpdesk-integrity-sig/1',
    version: version,
    sha256: sha256,
    ed25519: sign(null, message, ed25519Key).toString('base64'),
    mldsa65: sign(null, message, mldsaKey).toString('base64'),
} : {
    format: 'helpdesk-release-sig/1',
    file: name,
    sha256: sha256,
    ed25519: sign(null, message, ed25519Key).toString('base64'),
    mldsa65: sign(null, message, mldsaKey).toString('base64'),
};

writeFileSync(`${zipPath}.sig`, JSON.stringify(signature, null, 2) + '\n');
console.log(`${zipPath}.sig written (sha256 ${sha256})`);
