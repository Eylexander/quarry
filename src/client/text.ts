import { useSuspenseQuery } from '@tanstack/react-query';
import { useMemo } from 'react';
import { textsQuery, type Texts } from './api';

type Values = Record<string, string | number>;

export type Translate = (key: string, values?: Values) => string;

/** The texts are in resources/lang, where they can be translated. */
export function useText(): Translate {
    const { locale, texts } = useSuspenseQuery(textsQuery).data;
    return useMemo(() => translator(locale, texts), [locale, texts]);
}

export const useLocale = () => useSuspenseQuery(textsQuery).data.locale;

export function translator(locale: string, texts: Texts): Translate {
    const plurals = new Intl.PluralRules(locale);
    const find = (key: string) => key.split('.').reduce<string | Texts | undefined>((found, part) => (typeof found === 'object' ? found[part] : undefined), texts);

    return (key, values = {}) => {
        const found = find(key) ?? find(`${key}_${plurals.select(Number(values.count)) === 'one' ? 'one' : 'other'}`);
        return typeof found === 'string' ? found.replace(/:(\w+)/g, (whole, name: string) => String(values[name] ?? whole)) : key;
    };
}
