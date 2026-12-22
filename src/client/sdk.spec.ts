import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { expect, test } from 'vitest';

/**
 * The manifest asks for panel ^2.0.0, which the betas satisfy too. These came with 2.0.0-beta.3,
 * and importing something the panel does not have keeps the whole page from loading. The types
 * do not tell, because they are those of the panel in .dev.
 */
const TOO_NEW = ['PasswordInput', 'generateSecurePassword'];

test('uses nothing that the first panels it can be installed on do not have', () => {
    const files = readdirSync('src/client', { recursive: true, encoding: 'utf8' }).filter((file) => /(?<!\.spec)\.tsx?$/.test(file));
    const imported = files.flatMap((file) =>
        [...readFileSync(join('src/client', file), 'utf8').matchAll(/import\s*\{([^}]*)\}\s*from '@pterodactyl\/sdk'/g)].flatMap(([, names]) => names!.split(',').map((name) => name.trim())),
    );
    expect(imported).toContain('Input');
    expect(imported.filter((name) => TOO_NEW.includes(name))).toEqual([]);
});
