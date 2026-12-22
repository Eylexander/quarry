import { expect, test } from 'vitest';
import { textsIn } from '../../tests/client/texts';
import { translator } from './text';

test('texts are filled in, and counted the way the language does', () => {
    const { locale, texts } = textsIn('fr');
    const french = translator(locale, texts);
    const english = translator('en', textsIn('en').texts);
    expect(french('install_named', { title: 'Lithium' })).toBe('Installer Lithium');
    expect(french('modpacks.is_installed', { version: '1.0' })).toBe('Version installée\u00a0: 1.0');
    // In French, none is singular.
    expect([0, 1, 2].map((count) => french('mods.update', { count }))).toEqual(['Mettre à jour 0 mod', 'Mettre à jour 1 mod', 'Mettre à jour 2 mods']);
    expect([0, 1, 2].map((count) => english('mods.update', { count }))).toEqual(['Update 0 mods', 'Update 1 mod', 'Update 2 mods']);
    // What users name things is left as it is, and so is what has no text.
    expect(english('install_named', { title: ':count $& x' })).toBe('Install :count $& x');
    expect(english('no.such.text')).toBe('no.such.text');
});
