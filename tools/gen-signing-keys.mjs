// Creates the release signing keys (run once, on your own computer).
// Needs Node.js 24+ (OpenSSL 3.5) for ML-DSA.
//
// Usage: node tools/gen-signing-keys.mjs
//
// Writes the public keys to config/keys/ (commit these) and the private keys
// to ./signing-keys-PRIVATE/ (never commit; store them safely, e.g. in a password manager).
// Then add them as repository secrets:
//   gh secret set PATCHTRACKER_SIGN_ED25519 < signing-keys-PRIVATE/release-ed25519.key.pem
//   gh secret set PATCHTRACKER_SIGN_MLDSA   < signing-keys-PRIVATE/release-mldsa65.key.pem

import { generateKeyPairSync } from 'node:crypto';
import { existsSync, mkdirSync, writeFileSync } from 'node:fs';

const pub = 'config/keys';
const priv = 'signing-keys-PRIVATE';

if (existsSync(`${pub}/release-ed25519.pub.pem`) && !process.argv.includes('--force')) {
    console.error(`${pub}/release-ed25519.pub.pem already exists. Use --force to replace the keys.`);
    console.error('Replacing keys means installed copies older than the new keys cannot verify the next update.');
    process.exit(1);
}

mkdirSync(pub, { recursive: true });
mkdirSync(priv, { recursive: true, mode: 0o700 });

for (const [type, file] of [['ed25519', 'release-ed25519'], ['ml-dsa-65', 'release-mldsa65']]) {
    const { publicKey, privateKey } = generateKeyPairSync(type, {
        publicKeyEncoding: { type: 'spki', format: 'pem' },
        privateKeyEncoding: { type: 'pkcs8', format: 'pem' },
    });
    writeFileSync(`${pub}/${file}.pub.pem`, publicKey);
    writeFileSync(`${priv}/${file}.key.pem`, privateKey, { mode: 0o600 });
    console.log(`${type}: ${pub}/${file}.pub.pem + ${priv}/${file}.key.pem`);
}

console.log('\nNext:');
console.log('  gh secret set PATCHTRACKER_SIGN_ED25519 < signing-keys-PRIVATE/release-ed25519.key.pem');
console.log('  gh secret set PATCHTRACKER_SIGN_MLDSA   < signing-keys-PRIVATE/release-mldsa65.key.pem');
console.log('  git add config/keys && git commit -m "Add release signing public keys"');
