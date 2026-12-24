import { bytesToString, http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

export type Say = (key: string, values?: Record<string, string | number>) => string;
type Words = { [key: string]: string | Words };

const GROUP = 'ext-saves::ui';

async function load(language: string): Promise<Words> {
    const { data } = await http.get<Record<string, Record<string, Words>>>('/locales/locale.json', { params: { locale: language, namespace: GROUP } });
    return data[language]?.[GROUP] ?? {};
}

/** "title", or "stops.busy" for a word in a group, with its values put in. */
function say(words: Words, key: string, values: Record<string, string | number>): string {
    const found = key.split('.').reduce<string | Words | undefined>((from, part) => (typeof from === 'object' ? from[part] : undefined), words);
    return typeof found === 'string' ? found.replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => String(values[name] ?? all)) : key;
}

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * The panel's own `t` gives back the name of a word while the words are on their way, and for any language but English: it asks
 * for two languages at once ("ar+en") and its own route refuses that. So unless it really knows the words, they are asked for
 * here, one language at a time. While they are on their way `t` says nothing and `silent` is true: show a spinner where a
 * heading would stand empty, and nothing where a part of one of the panel's pages would.
 */
export function useWords() {
    const { t: panel, locale, ready } = useExtensionTranslation('ui');
    const missing = panel('title') === 'title';
    const language = locale.slice(0, 2).toLowerCase();
    const { data } = useQuery({
        queryKey: ['ext', 'saves', 'words', language],
        queryFn: async () => {
            // English underneath: it stands in when the reader's language cannot be had.
            const [theirs, english] = await Promise.all([load(language).catch((): Words => ({})), load('en').catch((): Words => ({}))]);
            const all = { ...english, ...theirs };
            if (!all.title) throw new Error('No words');
            return all;
        },
        // Not before the panel has tried.
        enabled: ready && missing,
        retry: true,
        retryDelay: 2500,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const t: Say = missing ? (key, values = {}) => (data ? say(data, key, values) : '') : panel;
    // The panel itself always reads from left to right, so a page says how its own words run.
    const dir = ['ar', 'he', 'fa', 'ur'].includes(language) ? ('rtl' as const) : undefined;
    return { t, silent: missing && !data, locale, dir };
}

/** A name of the person's own, kept together in a sentence that runs the other way. */
export const apart = (name: string) => `\u2068${name}\u2069`;
export const bytes = (size: number) => `\u2066${bytesToString(size)}\u2069`;
export const count = (number: number, locale: string) => new Intl.NumberFormat(locale).format(number);
export const exactly = (date: string | number, locale: string) => new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(date));
export function ago(seconds: number, locale: string): string {
    const past = seconds - Date.now() / 1000;
    const [value, unit] = Math.abs(past) < 3600 ? [past / 60, 'minute' as const] : Math.abs(past) < 86400 ? [past / 3600, 'hour' as const] : [past / 86400, 'day' as const];
    return new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(Math.round(value), unit);
}
