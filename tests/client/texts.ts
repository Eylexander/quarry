import { readFileSync } from 'node:fs';
import type { Texts } from '../../src/client/api';

/** Reads the real texts, so that tests see what users see. */
function read(file: string): Texts {
    const source = readFileSync(file, 'utf8');
    const tokens = [...source.slice(source.indexOf('return [')).matchAll(/'((?:[^'\\]|\\.)*)'|(\[)|(\])|\/\/.*/g)].filter(([token]) => !token.startsWith('//'));
    let at = 1;
    const list = (): Texts => {
        const texts: Texts = {};
        for (; tokens[at]![0] !== ']'; at++) {
            const key = tokens[at++]![1]!;
            const isList = tokens[at]![0] === '[';
            if (isList) at++;
            texts[key] = isList ? list() : tokens[at]![1]!.replace(/\\(['\\])/g, '$1');
        }
        return texts;
    };
    return list();
}

/** What the server answers for a language. */
export const textsIn = (locale: string) => ({ locale, texts: read(`resources/lang/${locale}/messages.php`) });
